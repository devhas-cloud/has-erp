<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Division;
use App\Models\Module;
use App\Models\TaskRole;
use App\Models\User;
use App\Models\UserAccessControl;
use App\Support\SidebarMenu;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Export / import user + hak akses dalam satu CSV: satu baris per user,
 * satu kolom per modul berisi huruf hak akses C/R/U/D/A (kosong = tanpa akses).
 *
 * Aturan import:
 * - User dicocokkan lewat username; baru = dibuat (password wajib), lama = diperbarui
 *   (password/email/nama kosong = tidak diubah).
 * - Hanya modul yang kolomnya ada di file yang diganti aksesnya; modul lain tetap.
 * - Semua baris divalidasi dulu: satu error saja = tidak ada yang disimpan.
 * - Importer non-Admin: hanya kolom modul yang bisa ia akses, tidak boleh memberi
 *   role Admin maupun mengubah user Admin, dan butuh can_update untuk mengubah user lama.
 */
class UserAccessCsvService
{
    public const BASE_COLUMNS = ['username', 'full_name', 'email', 'password', 'division', 'role', 'branch'];

    /** Huruf hak akses -> kolom user_access_controls. */
    public const PERMISSION_LETTERS = [
        'C' => 'can_create',
        'R' => 'can_read',
        'U' => 'can_update',
        'D' => 'can_delete',
        'A' => 'can_approve',
    ];

    private const MAX_ERRORS = 100;

    public function __construct(private User $actor) {}

    private function isAdmin(): bool
    {
        return $this->actor->role === 'Admin';
    }

    /** Modul yang boleh dipakai importer/exporter, urut seperti sidebar. */
    public function modules(): Collection
    {
        return SidebarMenu::forUser($this->actor)->flatten(1)->values();
    }

    public function headers(): array
    {
        return array_merge(self::BASE_COLUMNS, $this->modules()->pluck('module_name')->all());
    }

    /** Baris export (tanpa header); password selalu kosong karena tersimpan sebagai hash. */
    public function exportRows(): \Generator
    {
        $modules = $this->modules();

        $users = User::with(['division', 'branch', 'accessControls'])->orderBy('username')->get();
        foreach ($users as $user) {
            $access = $user->accessControls->keyBy('module_id');
            $row = [
                $user->username,
                $user->full_name,
                $user->email,
                '',
                $user->division?->division_name ?? '',
                $user->role,
                $user->branch?->name ?? '',
            ];
            foreach ($modules as $module) {
                $row[] = self::lettersOf($access->get($module->id));
            }
            yield $row;
        }
    }

    public static function lettersOf(?UserAccessControl $access): string
    {
        if (! $access) {
            return '';
        }
        $letters = '';
        foreach (self::PERMISSION_LETTERS as $letter => $field) {
            if ($access->{$field}) {
                $letters .= $letter;
            }
        }

        return $letters;
    }

    /**
     * @return array{created:int, updated:int, errors:string[]}  errors terisi = tidak ada yang disimpan
     */
    public function import(string $path): array
    {
        $result = ['created' => 0, 'updated' => 0, 'errors' => []];

        $rows = $this->readCsv($path);
        if (count($rows) < 1 || ! array_filter($rows[0]['cells'], fn ($v) => trim((string) $v) !== '')) {
            $result['errors'][] = 'The file is empty.';

            return $result;
        }

        // ── Header ──
        $header = array_shift($rows);
        [$columns, $moduleColumns, $headerErrors] = $this->mapHeader($header['cells']);
        if ($headerErrors) {
            $result['errors'] = $headerErrors;

            return $result;
        }

        $divisions = Division::where('status', 'Active')->get()
            ->keyBy(fn ($d) => mb_strtolower(trim($d->division_name)));
        $branches = Branch::all()->keyBy(fn ($b) => mb_strtolower(trim($b->name)));
        $existing = User::whereIn('username', collect($rows)->map(fn ($r) => trim((string) ($r['cells'][$columns['username']] ?? '')))->filter()->all())
            ->get()->keyBy(fn ($u) => mb_strtolower($u->username));
        $canUpdate = $this->isAdmin() || UserAccessControl::where('user_id', $this->actor->id)
            ->whereHas('module', fn ($q) => $q->where('route_name', 'user-management'))
            ->where('can_update', true)->exists();

        $plans = [];
        $seenUsernames = [];
        $seenEmails = [];
        $errors = [];
        $addError = function (int $line, string $message) use (&$errors) {
            $errors[] = "Row {$line}: {$message}";
        };

        foreach ($rows as $row) {
            $line = $row['line'];
            $cell = fn (string $col) => array_key_exists($col, $columns) ? trim((string) ($row['cells'][$columns[$col]] ?? '')) : null;

            // Baris kosong total dilewati.
            if (! array_filter($row['cells'], fn ($v) => trim((string) $v) !== '')) {
                continue;
            }

            $username = $cell('username');
            if ($username === '') {
                $addError($line, 'username is required.');

                continue;
            }
            if (mb_strlen($username) > 50) {
                $addError($line, "username \"{$username}\" exceeds 50 characters.");
            }
            $key = mb_strtolower($username);
            if (isset($seenUsernames[$key])) {
                $addError($line, "username \"{$username}\" also appears on row {$seenUsernames[$key]}.");

                continue;
            }
            $seenUsernames[$key] = $line;

            $user = $existing->get($key);
            $isNew = ! $user;
            $data = [];

            if (! $isNew) {
                if (! $canUpdate) {
                    $addError($line, "user \"{$username}\" already exists and you do not have permission to update users.");
                }
                if (! $this->isAdmin() && $user->role === 'Admin') {
                    $addError($line, "user \"{$username}\" is an Admin; only an Admin may change it.");
                }
            } else {
                $data['username'] = $username;
            }

            // Nama lengkap
            $fullName = $cell('full_name');
            if ($fullName !== null && $fullName !== '') {
                if (mb_strlen($fullName) > 150) {
                    $addError($line, 'full_name exceeds 150 characters.');
                }
                $data['full_name'] = $fullName;
            } elseif ($isNew) {
                $addError($line, 'full_name is required for a new user.');
            }

            // Email
            $email = $cell('email');
            if ($email !== null && $email !== '') {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                    $addError($line, "email \"{$email}\" is not valid.");
                } else {
                    $emailKey = mb_strtolower($email);
                    if (isset($seenEmails[$emailKey])) {
                        $addError($line, "email \"{$email}\" also appears on row {$seenEmails[$emailKey]}.");
                    }
                    $seenEmails[$emailKey] = $line;
                    $taken = User::where('email', $email)->when($user, fn ($q) => $q->where('id', '!=', $user->id))->exists();
                    if ($taken) {
                        $addError($line, "email \"{$email}\" is already used by another user.");
                    }
                    $data['email'] = $email;
                }
            } elseif ($isNew) {
                $addError($line, 'email is required for a new user.');
            }

            // Password: kosong = tidak diubah (user lama)
            $password = $cell('password');
            if ($password !== null && $password !== '') {
                if (mb_strlen($password) < 6) {
                    $addError($line, 'password must be at least 6 characters.');
                }
                $data['password'] = $password;
            } elseif ($isNew) {
                $addError($line, 'password is required for a new user.');
            }

            // Divisi (kosong = tanpa divisi)
            $division = $cell('division');
            if ($division !== null) {
                if ($division === '') {
                    $data['division_id'] = null;
                } elseif ($found = $divisions->get(mb_strtolower($division))) {
                    $data['division_id'] = $found->id;
                } else {
                    $addError($line, "division \"{$division}\" was not found.");
                }
            }

            // Role (kosong = tetap / User untuk user baru)
            $role = $cell('role');
            if ($role !== null && $role !== '') {
                $normalized = ucfirst(mb_strtolower($role));
                if (! in_array($normalized, ['Admin', 'User'], true)) {
                    $addError($line, "role \"{$role}\" must be Admin or User.");
                } elseif ($normalized === 'Admin' && ! $this->isAdmin()) {
                    $addError($line, 'only an Admin may assign the Admin role.');
                } else {
                    $data['role'] = $normalized;
                }
            } elseif ($isNew) {
                $data['role'] = 'User';
            }

            // Branch (kosong = semua branch); branch nonaktif hanya boleh bila memang branch user saat ini.
            $branch = $cell('branch');
            if ($branch !== null) {
                if ($branch === '') {
                    $data['branch_id'] = null;
                } else {
                    $found = $branches->get(mb_strtolower($branch));
                    if (! $found || ($found->status !== Branch::STATUS_ACTIVE && $found->id !== $user?->branch_id)) {
                        $addError($line, "branch \"{$branch}\" was not found or is inactive.");
                    } else {
                        $data['branch_id'] = $found->id;
                    }
                }
            }

            // Hak akses per modul
            $access = [];
            foreach ($moduleColumns as $index => $module) {
                $raw = strtoupper(preg_replace('/[\s,\/\-.]+/', '', (string) ($row['cells'][$index] ?? '')));
                $flags = array_fill_keys(array_values(self::PERMISSION_LETTERS), false);
                foreach (str_split($raw) as $letter) {
                    if ($letter === '') {
                        continue;
                    }
                    if (! isset(self::PERMISSION_LETTERS[$letter])) {
                        $addError($line, "\"{$row['cells'][$index]}\" in column {$module->module_name} is not valid (use C, R, U, D, A).");

                        continue 2;
                    }
                    $flags[self::PERMISSION_LETTERS[$letter]] = true;
                }
                $access[$module->id] = $flags;
            }

            $plans[] = ['user' => $user, 'data' => $data, 'access' => $access];

            if (count($errors) >= self::MAX_ERRORS) {
                $errors[] = 'Too many errors; checking stopped.';
                break;
            }
        }

        if ($errors) {
            $result['errors'] = $errors;

            return $result;
        }
        if (! $plans) {
            $result['errors'][] = 'No user rows found below the header.';

            return $result;
        }

        DB::transaction(function () use ($plans, $moduleColumns, &$result) {
            $moduleIds = collect($moduleColumns)->pluck('id')->all();
            $taskRoles = TaskRole::pluck('id', 'role_name');

            foreach ($plans as $plan) {
                $data = $plan['data'];
                // Task role mengikuti role, sama seperti form user.
                if (isset($data['role']) && isset($taskRoles[$data['role']])) {
                    $data['task_role_id'] = $taskRoles[$data['role']];
                }

                if ($plan['user']) {
                    $user = $plan['user'];
                    $user->update($data);
                    $result['updated']++;
                } else {
                    $user = User::create($data);
                    $result['created']++;
                }

                // Ganti akses hanya untuk modul yang kolomnya ada di file.
                UserAccessControl::where('user_id', $user->id)->whereIn('module_id', $moduleIds)->delete();
                foreach ($plan['access'] as $moduleId => $flags) {
                    if (in_array(true, $flags, true)) {
                        UserAccessControl::create(['user_id' => $user->id, 'module_id' => $moduleId] + $flags);
                    }
                }
            }
        });

        return $result;
    }

    /**
     * Petakan header: kolom dasar (nama bebas besar/kecil, spasi = _) dan kolom modul
     * (nama modul atau module_code).
     *
     * @return array{0: array<string,int>, 1: array<int,Module>, 2: string[]}
     */
    private function mapHeader(array $cells): array
    {
        $columns = [];
        $moduleColumns = [];
        $errors = [];

        $allowed = $this->modules();
        $byName = $allowed->keyBy(fn ($m) => mb_strtolower(trim($m->module_name)));
        $byCode = $allowed->keyBy(fn ($m) => mb_strtolower(trim($m->module_code)));
        // Modul yang ada tetapi di luar akses importer -> pesan khusus.
        $all = Module::all();
        $allByName = $all->keyBy(fn ($m) => mb_strtolower(trim($m->module_name)));
        $allByCode = $all->keyBy(fn ($m) => mb_strtolower(trim($m->module_code)));

        $seenModules = [];
        foreach ($cells as $index => $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            $base = str_replace([' ', '-'], '_', mb_strtolower($label));
            if (in_array($base, self::BASE_COLUMNS, true)) {
                if (isset($columns[$base])) {
                    $errors[] = "Header: column \"{$label}\" appears more than once.";
                }
                $columns[$base] = $index;

                continue;
            }

            $key = mb_strtolower($label);
            $module = $byName->get($key) ?? $byCode->get($key);
            if (! $module) {
                $errors[] = ($allByName->has($key) || $allByCode->has($key))
                    ? "Header: you do not have access to module \"{$label}\", so you cannot set it."
                    : "Header: column \"{$label}\" is not a known column or module.";

                continue;
            }
            if (isset($seenModules[$module->id])) {
                $errors[] = "Header: module \"{$label}\" appears more than once.";

                continue;
            }
            $seenModules[$module->id] = true;
            $moduleColumns[$index] = $module;
        }

        if (! isset($columns['username'])) {
            $errors[] = 'Header: the "username" column is required.';
        }

        return [$columns, $moduleColumns, $errors];
    }

    /**
     * Baca CSV (pemisah , ; atau tab dideteksi dari baris pertama; BOM dibuang;
     * file non-UTF-8 dari Excel dikonversi dari Windows-1252).
     *
     * @return array<int, array{line:int, cells:array}>
     */
    private function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $counts = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delimiter = array_key_first($counts);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $line++;
            $rows[] = ['line' => $line, 'cells' => $cells];
        }
        fclose($handle);

        return $rows;
    }
}
