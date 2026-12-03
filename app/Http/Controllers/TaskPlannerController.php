<?php

namespace App\Http\Controllers;

use App\Models\AccountContact;
use App\Models\HandlingGroup;
use App\Models\Log;
use App\Models\Notification;
use App\Models\Project;
use App\Models\QuoteConfiguration;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskCategory;
use App\Models\TaskProposal;
use App\Models\TaskRole;
use App\Models\TaskVisit;
use App\Models\User;
use App\Models\UserAccessControl;
use App\Models\WhatsAppGroup;
use App\Services\MentionParser;
use App\Services\TaskExportService;
use App\Services\TaskImportService;
use App\Services\TaskWhatsAppNotifier;
use App\Services\TaskXlsxTemplateGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class TaskPlannerController extends Controller
{
    private const ACTIVITY_MIME_RULE = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/octet-stream';

    public function index()
    {
        $whatsappGroups = WhatsAppGroup::with('division')->where('status', 'Active')->get();
        $users = User::all();

        $user = Auth::user();
        $userId = $user->id;

        $categories = self::categoriesFor($user);
        // Filter "Person": diri sendiri + bawahan (global delegator: semua user).
        $people = Task::peopleVisibleTo($user);

        return view('task-planner.index', compact(
            'whatsappGroups', 'users', 'categories', 'userId', 'people'
        ));
    }

    /**
     * Query task yang terlihat oleh user (pembuat / assignee / bawahan satu
     * divisi; global delegator melihat semua) beserta filter daftar. Dipakai
     * tabel dan Kanban.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Builder, 1: int} query & jumlah sebelum filter
     */
    private function visibleTaskQuery(Request $request, bool $applyStatus = true): array
    {
        // Cakupan: milik sendiri + bawahan satu divisi; global delegator semua (Task::scopeVisibleTo).
        $query = Task::with(['creator', 'category', 'whatsappGroup.division', 'assignees', 'project'])
            ->visibleTo(Auth::user());

        $recordsTotal = (clone $query)->count();

        $searchValue = $request->input('search.value', $request->input('q'));
        if ($searchValue) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('title', 'like', "%{$searchValue}%")
                    ->orWhere('description', 'like', "%{$searchValue}%")
                    ->orWhereHas('creator', function ($q) use ($searchValue) {
                        $q->where('username', 'like', "%{$searchValue}%")
                            ->orWhere('full_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('category', function ($q) use ($searchValue) {
                        $q->where('name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('project', function ($q) use ($searchValue) {
                        $q->where('project_number', 'like', "%{$searchValue}%")
                            ->orWhere('project_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('assignees', function ($q) use ($searchValue) {
                        $q->where('username', 'like', "%{$searchValue}%")
                            ->orWhere('full_name', 'like', "%{$searchValue}%");
                    });
            });
        }

        if ($applyStatus && $request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }
        $this->applyPersonFilter($query, $request);
        if ($request->filled('project_id')) {
            $query->where('project_id', $request->input('project_id'));
        }
        if ($request->filled('due_date_from')) {
            $query->where('due_date', '>=', $request->input('due_date_from'));
        }
        if ($request->filled('due_date_to')) {
            $query->where('due_date', '<=', $request->input('due_date_to').' 23:59:59');
        }

        return [$query, $recordsTotal];
    }

    public function data(Request $request): JsonResponse
    {
        [$query, $recordsTotal] = $this->visibleTaskQuery($request);
        $userId = Auth::id();

        $recordsFiltered = $query->count();

        $orderColumnIndex = $request->input('order.0.column', 0);
        $orderDirection = $request->input('order.0.dir', 'desc');

        $columnOrderMap = [
            1 => 'title',
            2 => 'category_id',
            3 => 'status',
            5 => 'due_date',
        ];

        if (isset($columnOrderMap[$orderColumnIndex])) {
            $query->orderBy($columnOrderMap[$orderColumnIndex], $orderDirection);
        }
        $query->orderBy('id', 'desc');

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);

        $tasks = $query->offset($start)->limit($length)->get();

        $data = [];
        foreach ($tasks as $i => $task) {
            $assigneeNames = $task->assignees->pluck('display_name')->join(', ');
            $canCancel = $task->canBeCancelled() && $task->creator_id === $userId;

            $data[] = [
                'DT_RowIndex' => $start + $i + 1,
                'id' => $task->id,
                'creator_id' => $task->creator_id,
                'title' => $task->title,
                'project_id' => $task->project_id,
                'project_number' => $task->project?->project_number,
                'project_name' => $task->project?->project_name,
                'category_name' => $task->category?->name ?? '—',
                'status' => $task->status,
                'status_label' => $this->renderStatusBadge($task->status),
                'creator_name' => $task->creator?->display_name ?? '—',
                'assignees' => $assigneeNames ?: '—',
                'time' => $task->time ?? '',
                'due_date' => $task->due_date?->format('d M Y') ?? '—',
                'due_date_raw' => $task->due_date?->format('Y-m-d') ?? '',
                'is_overdue' => $task->due_date && $task->due_date->endOfDay()->isPast()
                    && ! in_array($task->status, ['done', 'cancelled'], true),
                'can_cancel' => $canCancel,
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    /** Kolom Kanban Done hanya menampilkan task yang selesai dalam N hari terakhir. */
    public const KANBAN_DONE_DAYS = 30;

    /**
     * Data tampilan Kanban: task terlihat (filter sama dengan tabel, tanpa status)
     * dikelompokkan per status. Kolom Done dibatasi 30 hari terakhir berdasarkan
     * waktu task terakhir diubah (tidak ada kolom tanggal selesai).
     */
    public function kanban(Request $request): JsonResponse
    {
        [$query] = $this->visibleTaskQuery($request, false);
        $userId = Auth::id();
        $today = now()->startOfDay();

        $tasks = $query
            ->where('status', '!=', Task::STATUS_CANCELLED)
            ->where(fn ($q) => $q->where('status', '!=', 'done')
                ->orWhere('updated_at', '>=', now()->subDays(self::KANBAN_DONE_DAYS)))
            ->orderBy('due_date')
            ->orderByRaw('time IS NULL, time')
            ->orderBy('id')
            ->limit(500)
            ->get();

        $columns = array_fill_keys(['todo', 'in_progress', 'waiting_approval', 'done'], []);
        foreach ($tasks as $task) {
            if (! array_key_exists($task->status, $columns)) {
                continue;
            }
            $category = strtolower((string) $task->category?->name);
            $columns[$task->status][] = [
                'id' => $task->id,
                'title' => $task->title,
                'category' => $task->category?->name,
                'is_visit' => (bool) $task->category?->visit,
                // Selesai lewat halaman detail (lokasi / quotation / proposal).
                'needs_detail' => (bool) $task->category?->visit || in_array($category, ['quote', 'proposal'], true),
                'project_number' => $task->project?->project_number,
                'due_date' => $task->due_date?->format('d M Y'),
                'time' => $task->time ? substr($task->time, 0, 5) : null,
                'is_overdue' => $task->status !== 'done' && $task->due_date && $task->due_date->lt($today),
                'assignees' => $task->assignees->map(fn ($u) => ['id' => $u->id, 'name' => $u->display_name])->values(),
                'is_creator' => $task->creator_id === $userId,
                'is_assignee' => $task->assignees->contains('id', $userId),
                'requires_approval' => (bool) $task->requires_approval,
            ];
        }

        return response()->json([
            'columns' => $columns,
            'done_days' => self::KANBAN_DONE_DAYS,
        ]);
    }

    private function mergeHandlingGroupAssignees(array $assigneeIds, $handlingGroupId): array
    {
        if (! $handlingGroupId) {
            return $assigneeIds;
        }

        $group = HandlingGroup::with('users')->find($handlingGroupId);
        if (! $group) {
            return $assigneeIds;
        }

        $roster = $group->users->pluck('id')->all();

        return array_values(array_unique(array_merge($assigneeIds, $roster)));
    }

    /** ID assignee unik (integer), agar pembuat yang memilih dirinya tidak tercatat dobel. */
    private function uniqueIds($ids): array
    {
        return array_values(array_unique(array_map('intval', array_filter((array) $ids, fn ($id) => $id !== null && $id !== ''))));
    }

    /**
     * Normalisasi input "time" lintas browser: "H:MM" / "HH:MM" / "HH:MM:SS"
     * menjadi "HH:MM". Nilai tak valid dibiarkan agar validasi memberi pesan.
     */
    private function normalizeTime(?string $time): ?string
    {
        $time = trim((string) $time);
        if ($time === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $time;
    }

    private function renderStatusBadge(string $status): string
    {
        return match ($status) {
            'todo' => '<span class="status-badge status-pending">To Do</span>',
            'in_progress' => '<span class="status-badge" style="background:var(--info-soft);color:#1e40af;">In Progress</span>',
            'waiting_approval' => '<span class="status-badge" style="background:#fef3c7;color:#92400e;">Waiting Approval</span>',
            'done' => '<span class="status-badge status-active">Done</span>',
            'cancelled' => '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">Cancelled</span>',
            default => '<span class="status-badge">'.$status.'</span>',
        };
    }

    /**
     * Filter "Person": task yang dibuat ATAU ditugaskan ke orang itu. Hanya
     * mempersempit cakupan visibleTo, jadi aman untuk id mana pun.
     */
    private function applyPersonFilter($query, Request $request): void
    {
        if ($personId = $request->integer('person_id')) {
            $query->where(fn ($q) => $q->where('creator_id', $personId)
                ->orWhereHas('assignees', fn ($a) => $a->where('users.id', $personId)));
        }
    }

    /** Manager Division ke atas (level <= Manager Division) atau global delegator. */
    private function seesAllSalesContacts(User $user): bool
    {
        $role = $user->hierarchyRole;
        if (! $role) {
            return false;
        }
        if ($role->is_global_delegator) {
            return true;
        }
        $managerLevel = TaskRole::where('role_name', 'Manager Division')->value('hierarchy_level') ?? 20;

        return $role->hierarchy_level <= $managerLevel;
    }

    /** Task dalam cakupan user (Task::scopeVisibleTo); di luar cakupan -> 403. */
    private function visibleTaskOrFail($id): Task
    {
        $task = Task::findOrFail($id);
        abort_unless($task->isVisibleTo(Auth::user()), 403, 'Task ini di luar cakupan Anda.');

        return $task;
    }

    public function fetchAssignees(Request $request): JsonResponse
    {
        $userId = Auth::id();
        $user = User::with(['hierarchyRole', 'division'])->find($userId);
        $userDivision = $user->division;
        $userRole = $user->hierarchyRole;
        $query = User::where('id', '!=', $userId);

        if ($userRole && ! $userRole->is_global_delegator) {

            $query->where(function ($q) use ($userDivision) {
                if ($userDivision) {
                    $q->where('division_id', $userDivision->id);
                }
            });

            $query->whereHas('hierarchyRole', function ($q) use ($userRole) {
                $q->where('hierarchy_level', '>', $userRole->hierarchy_level);
            });
        }

        if ($q = $request->get('q')) {
            $query->where(function ($qry) use ($q) {
                $qry->where('username', 'like', "%{$q}%")
                    ->orWhere('full_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%");
            });
        }

        $results = $query->with('hierarchyRole')->limit(30)->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'text' => $u->display_name.($u->hierarchyRole ? ' ('.$u->hierarchyRole->role_name.')' : ''),
            ]);

        // Pembuat boleh ikut menjadi assignee: tampil paling atas, di luar filter
        // hierarki. Query di atas sudah mengecualikan diri sendiri, jadi tidak dobel.
        $term = mb_strtolower(trim((string) $request->get('q', '')));
        $selfMatches = $term === ''
            || str_contains(mb_strtolower((string) $user->username), $term)
            || str_contains(mb_strtolower((string) $user->full_name), $term)
            || str_contains(mb_strtolower((string) $user->email), $term);
        if ($selfMatches) {
            $results->prepend(['id' => $user->id, 'text' => $user->display_name.' (Saya)']);
        }

        return response()->json(['results' => $results->unique('id')->values()]);
    }

    public function fetchHandlingGroupUsers(Request $request): JsonResponse
    {
        $request->validate([
            'handling_group_id' => 'required|exists:handling_groups,id',
        ]);

        $group = HandlingGroup::with('users.hierarchyRole')->find($request->input('handling_group_id'));

        $users = $group->users->map(fn ($user) => [
            'id' => $user->id,
            'text' => $user->display_name.($user->hierarchyRole ? ' ('.$user->hierarchyRole->role_name.')' : ''),
        ]);

        return response()->json(['results' => $users]);
    }

    public function fetchWhatsAppGroups(Request $request): JsonResponse
    {
        $query = WhatsAppGroup::with('division')->where('status', 'Active');

        if ($q = $request->get('q')) {
            $query->where(function ($qry) use ($q) {
                $qry->where('group_name', 'like', "%{$q}%")
                    ->orWhereHas('division', fn ($d) => $d->where('division_name', 'like', "%{$q}%"));
            });
        }

        $results = $query->limit(30)->get()
            ->map(fn ($g) => [
                'id' => $g->id,
                'text' => $g->group_name.' ('.$g->division?->division_name.')',
            ]);

        return response()->json(['results' => $results]);
    }

    /**
     * Picker "Account Contact" (kontak yang dikunjungi) — hanya relevan
     * untuk task kategori Visit, opsional.
     */
    /**
     * Pilihan project untuk task: hanya project Active. Terbuka untuk semua
     * pengguna Task Planner (tidak perlu akses modul Project).
     */
    public function fetchProjects(Request $request): JsonResponse
    {
        $q = trim((string) $request->get('q', ''));

        $projects = Project::with('company')
            ->where('status', Project::STATUS_ACTIVE)
            ->when($q !== '', fn ($query) => $query->where(function ($qry) use ($q) {
                $qry->where('project_number', 'like', "%{$q}%")
                    ->orWhere('project_name', 'like', "%{$q}%")
                    ->orWhere('po_number_company', 'like', "%{$q}%")
                    ->orWhereHas('company', fn ($c) => $c->where('account_name', 'like', "%{$q}%"));
            }))
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json([
            'results' => $projects->map(fn (Project $p) => [
                'id' => $p->id,
                'text' => self::projectLabel($p),
            ])->values(),
        ]);
    }

    /** Kategori task yang bisa dipakai user: global + divisinya. */
    public static function categoriesFor(User $user)
    {
        return TaskCategory::with('division')->where(function ($q) use ($user) {
            $q->whereNull('division_id')->orWhere('division_id', $user->division_id)->orderBy('division_id', 'asc');
        })->get();
    }

    /**
     * Data form "Tambah Task" di halaman detail Project / IMS Project. Task
     * disimpan lewat task-planner.store, jadi tombol hanya untuk pengguna
     * dengan can_create Task Planner dan project yang masih Active.
     */
    public static function projectTaskContext(Project $project): array
    {
        $user = Auth::user();
        $canCreate = $user->role === 'Admin' || UserAccessControl::where('user_id', $user->id)
            ->whereHas('module', fn ($q) => $q->where('route_name', 'task-planner'))
            ->where('can_create', true)
            ->exists();

        return [
            'canCreateTask' => $canCreate,
            'projectActive' => $project->status === Project::STATUS_ACTIVE,
            'taskCategories' => $canCreate ? self::categoriesFor($user) : collect(),
        ];
    }

    public static function projectLabel(Project $project): string
    {
        return $project->project_number.' — '.$project->project_name
            .($project->company ? ' · '.$project->company->account_name : '');
    }

    /**
     * Tautan detail project sesuai hak akses: modul Project, atau IMS Project
     * untuk project hybrid. Tanpa akses keduanya -> null (label saja).
     */
    private function projectUrl(Project $project): ?string
    {
        $user = Auth::user();
        $canRead = fn (string $route) => $user->role === 'Admin' || UserAccessControl::where('user_id', $user->id)
            ->whereHas('module', fn ($q) => $q->where('route_name', $route))
            ->where('can_read', true)
            ->exists();

        if ($canRead('project')) {
            return route('project.show', $project->id);
        }
        if ($project->isImsHybrid() && $canRead('ims-project')) {
            return route('ims-project.show', $project->id);
        }

        return null;
    }

    /**
     * Project baru harus Active; project yang sudah terpasang di task boleh
     * dipertahankan walau statusnya berubah (Completed/Cancelled).
     */
    private function projectRule(?int $currentProjectId): array
    {
        return [
            'nullable', 'integer',
            Rule::exists('projects', 'id')->where(fn ($q) => $q->where('status', Project::STATUS_ACTIVE)
                ->when($currentProjectId, fn ($qq) => $qq->orWhere('id', $currentProjectId))),
        ];
    }

    public function fetchAccountContacts(Request $request): JsonResponse
    {


        $query = AccountContact::with('accountCompany');

        // Divisi Sales: Staff (dan level di bawah Manager Division) hanya melihat kontak
        // miliknya; Manager Division ke atas & global delegator melihat semua kontak.
        $user = Auth::user()->loadMissing(['division', 'hierarchyRole']);
        if (strtolower((string) $user->division?->division_name) === 'sales' && ! $this->seesAllSalesContacts($user)) {
            $query->where(function ($q) {
                $q->where('assigned_to_id', Auth::id())
                    ->orWhere('contact_owner_id', Auth::id());
            });
        }

        if ($q = $request->get('q')) {
            $query->where(function ($qry) use ($q) {
                $qry->where('full_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('mobile', 'like', "%{$q}%");
            });
        }

        $results = $query->limit(30)->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'text' => $c->full_name.($c->accountCompany ? ' — '.$c->accountCompany->account_name : ''),
            ]);

        return response()->json(['results' => $results]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('time')) {
            $request->merge(['time' => $this->normalizeTime($request->input('time'))]);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'category_id' => 'required|exists:task_categories,id',
            'account_contact_id' => 'nullable|exists:account_contacts,id',
            'project_id' => $this->projectRule(null),
            'handling_group_id' => 'nullable|exists:handling_groups,id',
            'whatsapp_group_id' => 'nullable|exists:whatsapp_groups,id',
            'due_date' => 'required|date',
            'time' => 'nullable|date_format:H:i',
            'assignees' => 'nullable|array',
            'assignees.*' => 'exists:users,id',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240|mimetypes:'.self::ACTIVITY_MIME_RULE,
            'alert_type' => 'required|in:none,email,whatsapp,both',
            'alert_target' => 'required|in:personal,group,both',
        ], [
            'project_id.exists' => 'Project tidak ditemukan atau sudah tidak aktif.',
        ]);

        $category = TaskCategory::findOrFail($validated['category_id']);
        $isLog = str_contains(mb_strtolower($category->name), 'log');

        $validated['creator_id'] = Auth::id();
        $validated['status'] = $isLog ? 'done' : 'todo';

        if ($isLog) {
            $validated['due_date'] = now()->toDateString();
            $validated['time'] = now()->format('H:i');
            $validated['alert_type'] = 'none';
            $validated['alert_target'] = 'personal';
            $validated['whatsapp_group_id'] = null;
            $validated['handling_group_id'] = null;
        }

        $assigneeIds = $isLog ? [] : $this->uniqueIds($request->input('assignees', []));

        if (! $isLog) {
            $assigneeIds = $this->mergeHandlingGroupAssignees($assigneeIds, $request->input('handling_group_id'));
        }

        if (empty($assigneeIds)) {
            $assigneeIds = [Auth::id()];
        }

        $otherAssignees = array_values(array_diff($assigneeIds, [Auth::id()]));
        $validated['requires_approval'] = ! empty($otherAssignees);
        $notifiedAssignees = [];

        DB::beginTransaction();

        try {
            $task = Task::create($validated);
            $task->assignees()->sync($assigneeIds);

            $task->load('creator');
            foreach ($otherAssignees as $assigneeId) {
                $assignee = User::find($assigneeId);
                if ($assignee) {
                    Notification::create([
                        'user_id' => $assignee->id,
                        'type' => 'task_assigned',
                        'title' => "Tugas baru: {$task->title}",
                        'body' => "{$task->creator->display_name} menugaskan Anda",
                        'notifiable_type' => Task::class,
                        'notifiable_id' => $task->id,
                        'data' => ['task_id' => $task->id, 'creator' => $task->creator->display_name],
                    ]);
                    $notifiedAssignees[] = $assignee;
                }
            }

            $hasDescription = filled($validated['description'] ?? null);
            $hasAttachments = $request->hasFile('attachments');

            if ($isLog && ($hasDescription || $hasAttachments)) {
                $taskActivity = TaskActivity::create([
                    'task_id' => $task->id,
                    'user_id' => Auth::id(),
                    'content' => $validated['description'] ?? null,
                ]);

                foreach ($request->file('attachments', []) as $file) {
                    $path = $file->store('task-activities', 'public');
                    $taskActivity->attachments()->create([
                        'attachment_path' => $path,
                        'attachment_type' => str_starts_with((string) $file->getMimeType(), 'image/') ? 'image' : 'file',
                        'attachment_name' => $file->getClientOriginalName(),
                    ]);
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat task: '.$e->getMessage(),
            ], 500);
        }

        // Notifikasi WhatsApp: penanganan -> grup WA, tanpa penanganan -> personal.
        // Task log tidak dikirim karena hanya catatan aktivitas.
        if (! $isLog) {
            app(TaskWhatsAppNotifier::class)->notifyNewTask($task, $notifiedAssignees);
        }

        Log::record('create_task', " {$task->title}", 'MOD_TASK_PLANNER', $task);

        return response()->json([
            'success' => true,
            'message' => 'Task berhasil dibuat.',
        ]);
    }

    public function edit($id)
    {
        $task = Task::with(['assignees', 'category', 'whatsappGroup', 'accountContact', 'project.company'])->findOrFail($id);

        if (! $task->isVisibleTo(Auth::user())) {
            return redirect()->route('task-planner.index')->with('error', 'Task ini di luar cakupan Anda.');
        }

        if ($task->isCancelled()) {
            return redirect()->route('task-planner.show', $task->id)
                ->with('error', 'Task yang dibatalkan tidak bisa diedit.');
        }

        $whatsappGroups = WhatsAppGroup::with('division')->where('status', 'Active')->get();
        $categories = TaskCategory::all();
        $users = User::all();
        $statuses = self::editableStatuses($task, Auth::id());

        return view('task-planner.edit', compact(
            'task', 'whatsappGroups', 'categories', 'users', 'statuses'
        ));
    }

    /**
     * Pilihan status di form Edit. Waiting Approval tidak bisa dipilih manual
     * (otomatis saat assignee menandai Done); task Visit diselesaikan hanya
     * lewat Complete Task (check-in lokasi); Waiting Approval dikembalikan hanya
     * lewat tombol Reject. Status saat ini selalu ada agar tidak berubah diam-diam.
     */
    public static function editableStatuses(Task $task, ?int $userId): array
    {
        $statuses = $task->category?->visit ? ['todo', 'in_progress'] : ['todo', 'in_progress', 'done'];

        if ($task->status === 'waiting_approval' && $task->creator_id !== $userId) {
            $statuses = $task->category?->visit ? [] : ['done'];
        }

        if (! in_array($task->status, $statuses, true)) {
            array_unshift($statuses, $task->status);
        }

        $order = ['todo', 'in_progress', 'waiting_approval', 'done'];

        return array_values(array_filter($order, fn ($s) => in_array($s, $statuses, true)));
    }

    public function update(Request $request, $id): JsonResponse
    {
        $task = Task::findOrFail($id);

        if ($task->isCancelled()) {
            return response()->json([
                'success' => false,
                'message' => 'Task yang dibatalkan tidak bisa diubah.',
            ], 422);
        }

        if ($request->has('time')) {
            $request->merge(['time' => $this->normalizeTime($request->input('time'))]);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'category_id' => 'required|exists:task_categories,id',
            'account_contact_id' => 'nullable|exists:account_contacts,id',
            'project_id' => $this->projectRule($task->project_id),
            'handling_group_id' => 'nullable|exists:handling_groups,id',
            'whatsapp_group_id' => 'nullable|exists:whatsapp_groups,id',
            'due_date' => 'required|date',
            'time' => 'nullable|date_format:H:i',
            'status' => 'required|in:todo,in_progress,waiting_approval,done',
            'assignees' => 'nullable|array',
            'assignees.*' => 'exists:users,id',
            'alert_type' => 'required|in:none,email,whatsapp,both',
            'alert_target' => 'required|in:personal,group,both',
        ], [
            'project_id.exists' => 'Project tidak ditemukan atau sudah tidak aktif.',
        ]);

        // Select project yang dikosongkan tidak terkirim -> lepas kaitan project.
        $validated['project_id'] = $validated['project_id'] ?? null;

        $userId = Auth::id();
        $isCreator = $task->creator_id === $userId;
        $newStatus = $validated['status'];

        // Penolakan hasil kerja hanya lewat tombol Reject (wajib alasan), bukan form Edit.
        if (! $isCreator && $task->status === 'waiting_approval' && in_array($newStatus, ['todo', 'in_progress'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Task Waiting Approval hanya bisa dikembalikan lewat tombol Reject oleh pembuat task.',
            ], 422);
        }
        // Waiting Approval terjadi otomatis, tidak dipilih manual.
        if ($newStatus === 'waiting_approval' && $task->status !== 'waiting_approval') {
            return response()->json([
                'success' => false,
                'message' => 'Status Waiting Approval terjadi otomatis saat assignee menandai Done, tidak bisa dipilih manual.',
            ], 422);
        }
        // Task Visit selesai hanya lewat tombol Complete Task (wajib check-in lokasi).
        $isVisit = (bool) TaskCategory::find($validated['category_id'])?->visit;
        if ($isVisit && in_array($newStatus, ['done', 'waiting_approval'], true) && $newStatus !== $task->status) {
            return response()->json([
                'success' => false,
                'message' => 'Task Visit diselesaikan lewat tombol Complete Task di halaman detail (check-in lokasi).',
            ], 422);
        }

        if ($isCreator && $task->status === 'waiting_approval' && ! $isVisit) {
            $validated['status'] = 'done';
        } elseif ($task->requires_approval && ! $isCreator && $newStatus === 'done') {
            $validated['status'] = 'waiting_approval';
        }

        $assigneeIds = $this->uniqueIds($request->input('assignees', []));
        $assigneeIds = $this->mergeHandlingGroupAssignees($assigneeIds, $request->input('handling_group_id'));

        if (empty($assigneeIds)) {
            $assigneeIds = [$task->creator_id];
        }

        $otherAssignees = array_values(array_diff($assigneeIds, [$task->creator_id]));
        $validated['requires_approval'] = ! empty($otherAssignees);

        $oldAssigneeIds = $task->assignees()->pluck('user_id')->all();
        $oldDue = $task->due_date?->toDateString();
        $oldTime = $task->time;

        // Assignee disinkronkan dulu: notifikasi perubahan status di Observer
        // memakai daftar assignee terbaru (yang dihapus tidak ikut menerima).
        $task->assignees()->sync($assigneeIds);
        $task->unsetRelation('assignees');
        $task->update($validated);

        // Assignee yang baru ditambahkan saat edit: notif in-app + WhatsApp personal.
        $addedIds = array_values(array_diff($assigneeIds, $oldAssigneeIds, [$task->creator_id]));
        $addedAssignees = User::whereIn('id', $addedIds)->get();

        if ($addedAssignees->isNotEmpty()) {
            $task->loadMissing('creator');
            foreach ($addedAssignees as $assignee) {
                Notification::create([
                    'user_id' => $assignee->id,
                    'type' => 'task_assigned',
                    'title' => "Tugas baru: {$task->title}",
                    'body' => "{$task->creator->display_name} menugaskan Anda",
                    'notifiable_type' => Task::class,
                    'notifiable_id' => $task->id,
                    'data' => ['task_id' => $task->id, 'creator' => $task->creator->display_name],
                ]);
            }

            app(TaskWhatsAppNotifier::class)->notifyAssigneesAdded($task, $addedAssignees->all());
        }

        // Tenggat / jam diubah: WA ke assignee lama (assignee baru sudah menerima
        // pesan tugas baru), tidak untuk task yang Done / Cancelled.
        $dueChanged = $oldDue !== $task->due_date?->toDateString() || ($oldTime ?? null) !== ($task->time ?? null);
        if ($dueChanged && ! in_array($task->status, ['done', Task::STATUS_CANCELLED], true)) {
            $recipients = User::whereIn('id', array_diff($assigneeIds, $addedIds, [$userId]))->get()->all();
            app(TaskWhatsAppNotifier::class)->notifyDueChanged($task, Auth::user(), $oldDue, $oldTime, $recipients);
        }

        Log::record('update_task', " {$task->title}", 'MOD_TASK_PLANNER', $task);

        return response()->json([
            'success' => true,
            'message' => 'Task berhasil diupdate.',
        ]);
    }

    public function show($id)
    {
        $task = Task::with([
            'creator.hierarchyRole',
            'cancelledBy',
            'category',
            'whatsappGroup.division',
            'assignees.hierarchyRole',
            'proposals.uploader',
            'handlingGroup.users',
            'project.company',
        ])->findOrFail($id);

        // Di luar cakupan (bukan milik sendiri / bawahan satu divisi): kembali ke daftar.
        // Banyak modul lain menautkan ke halaman ini, jadi beri pesan, bukan 403 kosong.
        if (! $task->isVisibleTo(Auth::user())) {
            return redirect()->route('task-planner.index')
                ->with('error', 'Task "'.$task->title.'" di luar cakupan Anda: hanya pembuat, assignee, dan atasannya di divisi yang sama yang bisa melihatnya.');
        }

        // Config terbaru per group (riwayat/versi) untuk task ini.
        $latestIds = QuoteConfiguration::query()
            ->selectRaw('MAX(id) as id')
            ->where('task_id', $task->id)
            ->groupBy(DB::raw('COALESCE(group_id, id)'))
            ->pluck('id');

        $quoteConfigurations = QuoteConfiguration::with(['division', 'creator.division'])
            ->whereIn('id', $latestIds)
            ->orderByDesc('created_at')
            ->get();

        // Quotation terbaru per group (riwayat/versi) untuk task ini.
        $quotationLatestIds = Quotation::query()
            ->selectRaw('MAX(id) as id')
            ->where('task_id', $task->id)
            ->groupBy(DB::raw('COALESCE(group_id, id)'))
            ->pluck('id');

        $quotations = Quotation::with('creator.division')
            ->whereIn('id', $quotationLatestIds)
            ->orderByDesc('created_at')
            ->get();

        // Final quotation: hanya ketika task sudah done dan ada quotation
        // berstatus Approved (yang paling akhir disetujui).
        $finalQuotation = null;
        if ($task->status === 'done') {
            $finalQuotation = Quotation::with(['creator.division', 'finalChecker'])
                ->where('task_id', $task->id)
                ->where('status', Quotation::STATUS_APPROVED)
                ->orderByDesc('approved_at')
                ->orderByDesc('id')
                ->first();
        }

        // Jika is global delegator, maka bisa edit task walau bukan creator.
        $isGlobalDelegator = Auth::user()->load('hierarchyRole')->hierarchyRole?->is_global_delegator ?? false;

        $projectUrl = $task->project ? $this->projectUrl($task->project) : null;

        return view('task-planner.show', compact('task', 'quoteConfigurations', 'quotations', 'finalQuotation', 'projectUrl', 'isGlobalDelegator'));
    }

    public function approve($id): JsonResponse
    {
        $task = Task::findOrFail($id);

        if ($task->isCancelled()) {
            return response()->json(['success' => false, 'message' => 'Task yang dibatalkan tidak bisa di-approve.'], 422);
        }

        if ($task->creator_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Hanya creator yang bisa approve.'], 403);
        }

        if ($task->status !== 'waiting_approval' && $task->category?->visit !== true) {
            return response()->json(['success' => false, 'message' => 'Task tidak dalam status waiting approval.'], 422);
        }


        // jika task category ditandai visit maka wajib record google map location saat transition status done

        if ($task->category?->visit === true) {
            $cekLocation = TaskVisit::where('task_id', $task->id)->where('user_id', Auth::id())->first();
            if (! $cekLocation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Task complete harus record lokasi sebelum menandai selesai.',
                ], 422);
            }
        }


        // jika task category = "proposal" maka wajib ada proposal PDF
        $taskCategory = $task->category;
        if ($taskCategory && strtolower($taskCategory->name) === 'proposal') {
            $hasProposal = TaskProposal::where('task_id', $task->id)->exists();
            if (! $hasProposal) {
                return response()->json([
                    'success' => false,
                    'message' => 'Task kategori Proposal harus upload file proposal (.pdf) sebelum approve.',
                ], 422);
            }
        }

        // jika task category = "quote" maka wajib ada quotation berstatus approved
        if ($taskCategory && strtolower($taskCategory->name) === 'quote') {
            $hasApprovedQuotation = Quotation::where('task_id', $task->id)
                ->where('status', Quotation::STATUS_APPROVED)
                ->exists();
            if (! $hasApprovedQuotation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Task kategori Quote harus memiliki quotation berstatus Approved sebelum approve.',
                ], 422);
            }

            // update opportunity, quote Redy menjadi true
            $quotation = Quotation::where('task_id', $task->id)
                ->where('status', Quotation::STATUS_APPROVED)
                ->latest()
                ->first();
            if ($quotation && $quotation->opportunity) {
                $quotation->opportunity->update(['quote_ready' => true,'stage_id' => 2]); //maka status opportunity menjadi stage_id = 2 (Proposal/Quote)
            }
        }

        $task->update(['status' => 'done']);


        // cek apakah task terikat dengan lead
        $lead = $task->lead;
        // jika status lead adalah "New", dan Task diubah menjadi "done", maka ubah status lead menjadi "approach"
        if ($lead && $task->status === 'done' && $lead->lead_status === 'New') {
            $lead->update(['lead_status' => 'Approach']);
        }

        // Task kategori quote/proposal diselesaikan lewat tombol "Complete Task",
        // sehingga log & pesan menyesuaikan (bukan approve).
        $isCompleteCategory = $taskCategory && in_array(strtolower($taskCategory->name), ['quote', 'proposal'], true);

        $action = $isCompleteCategory ? 'complete_task' : 'approve_task';
        $description = $isCompleteCategory
            ? "{$task->title} di-complete"
            : "{$task->title} disetujui";


        // jika task category->visit true, maka log Task Complete
         if ($task->category?->visit === true) {
            $action = 'complete_task';
            $description = "{$task->title} di-complete";
        }


        Log::record($action, $description, 'MOD_TASK_PLANNER', $task);
        return response()->json([
            'success' => true,
            'message' => $isCompleteCategory ? 'Task berhasil di-complete.' : 'Task disetujui.',
        ]);
    }

    public function reject(Request $request, $id): JsonResponse
    {
        $task = Task::findOrFail($id);

        if ($task->creator_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Hanya creator yang bisa reject.'], 403);
        }

        if ($task->status !== 'waiting_approval') {
            return response()->json(['success' => false, 'message' => 'Task tidak dalam status waiting approval.'], 422);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ], [
            'reason.required' => 'Alasan penolakan wajib diisi.',
        ]);
        $reason = trim($validated['reason']);

        $task->update(['status' => 'in_progress']);

        TaskActivity::create([
            'task_id' => $task->id,
            'user_id' => Auth::id(),
            'content' => '↩️ Task ditolak: '.$reason,
        ]);

        // WA reject dikirim di sini (bukan Observer) agar alasan ikut terkirim.
        app(TaskWhatsAppNotifier::class)->notifyRejected($task, Auth::user(), $reason);

        Log::record('reject_task', " {$task->title} ditolak: {$reason}", 'MOD_TASK_PLANNER', $task);
        return response()->json(['success' => true, 'message' => 'Task ditolak, status kembali ke In Progress.']);
    }

    public function transition(Request $request, $id): JsonResponse
    {
        $task = Task::with('assignees')->findOrFail($id);

        if ($task->isCancelled()) {
            return response()->json([
                'success' => false,
                'message' => 'Task yang dibatalkan tidak bisa diubah statusnya.',
            ], 422);
        }

        if ($task->creator_id !== Auth::id() && ! $task->assignees->contains('id', Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pembuat atau assignee yang bisa mengubah status task.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:todo,in_progress,done',
        ]);

        $taskCategory = $task->category;

        // Task Visit selesai hanya lewat Complete Task (check-in lokasi), tanpa Waiting Approval.
        if ($taskCategory?->visit && $validated['status'] === 'done') {
            return response()->json([
                'success' => false,
                'message' => 'Task Visit diselesaikan lewat tombol Complete Task di halaman detail (check-in lokasi).',
            ], 422);
        }

        // jika task category = "proposal" maka wajib upload proposal PDF sebelum mark as done
        if ($taskCategory && strtolower($taskCategory->name) === 'proposal' && $validated['status'] === 'done') {
            $hasProposal = TaskProposal::where('task_id', $task->id)->exists();
            if (! $hasProposal) {
                return response()->json([
                    'success' => false,
                    'message' => 'Task kategori Proposal harus upload file proposal (.pdf) sebelum menandai selesai.',
                ], 422);
            }
        }

        // jika task category = "quote" maka wajib ada quotation berstatus approved sebelum mark as done
        if ($taskCategory && strtolower($taskCategory->name) === 'quote' && $validated['status'] === 'done') {
            $hasApprovedQuotation = Quotation::where('task_id', $task->id)
                ->where('status', Quotation::STATUS_APPROVED)
                ->exists();
            if (! $hasApprovedQuotation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Task kategori Quote harus memiliki quotation berstatus Approved sebelum menandai selesai.',
                ], 422);
            }
        }

        $newStatus = $validated['status'];
        $oldStatus = $task->status;
        $isCreator = $task->creator_id === Auth::id();

        $statusLabels = [
            'todo' => 'To Do',
            'in_progress' => 'In Progress',
            'waiting_approval' => 'Waiting Approval',
            'done' => 'Done',
        ];

        if ($task->requires_approval && ! $isCreator && $newStatus === 'done') {
            $task->update(['status' => 'waiting_approval']);

            $oldLabel = $statusLabels[$oldStatus] ?? $oldStatus;
            Log::record('transition_task', " {$oldLabel} → Waiting Approval", 'MOD_TASK_PLANNER', $task);
            return response()->json([
                'success' => true,
                'message' => 'Task dikirim ke creator untuk approval.',
            ]);
        }

        $task->update(['status' => $newStatus]);

        // cek apakah task terikat dengan lead
        $lead = $task->lead;
        // jika status lead adalah "New", dan Task diubah menjadi "done", maka ubah status lead menjadi "approach"
        if ($lead && $oldStatus !== 'done' && $newStatus === 'done' && $lead->lead_status === 'New') {
            $lead->update(['lead_status' => 'Approach']);
        }

        // jika status lead adalah "Unqualified", dan Task diubah menjadi "done", maka ubah status lead menjadi "Qualified"
        // if ($lead && $oldStatus !== 'done' && $newStatus === 'done' && $lead->lead_status === 'Unqualified') {
        //     $lead->update(['lead_status' => 'Qualified']);
        // }

        $oldLabel = $statusLabels[$oldStatus] ?? $oldStatus;
        $newLabel = $statusLabels[$newStatus] ?? $newStatus;
        Log::record('transition_task', " {$oldLabel} → {$newLabel}", 'MOD_TASK_PLANNER', $task);
        return response()->json([
            'success' => true,
            'message' => 'Status diupdate.',
        ]);
    }

    /**
     * Batalkan task yang masih To Do / In Progress. Task cancelled bersifat terminal.
     */
    public function cancel(Request $request, $id): JsonResponse
    {
        $task = Task::with('assignees')->findOrFail($id);

        if ($task->creator_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pembuat task yang bisa membatalkan task.',
            ], 403);
        }

        if (! $task->canBeCancelled()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya task berstatus To Do atau In Progress yang bisa dibatalkan.',
            ], 422);
        }

        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:1000',
        ], [
            'cancel_reason.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        $reason = trim($validated['cancel_reason']);

        DB::beginTransaction();

        try {
            $task->update([
                'status' => Task::STATUS_CANCELLED,
                'cancel_reason' => $reason,
                'cancelled_by' => Auth::id(),
                'cancelled_at' => now(),
            ]);

            TaskActivity::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'content' => '🚫 Task dibatalkan: '.$reason,
            ]);

            Log::record('cancel_task', "{$task->title} dibatalkan: {$reason}", 'MOD_TASK_PLANNER', $task);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal membatalkan task: '.$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Task berhasil dibatalkan.',
        ]);
    }

    /**
     * Buka kembali task kategori Quote yang sudah Done menjadi In Progress.
     * Hanya creator/assignee. Alasan disimpan sebagai activity & log,
     * dan notifikasi dikirim ke creator/assignee lain.
     */
    public function open(Request $request, $id): JsonResponse
    {
        $task = Task::with('assignees')->findOrFail($id);

        if (! $task->category || strtolower($task->category->name) !== 'quote') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya task kategori Quote yang bisa dibuka kembali.',
            ], 422);
        }

        if ($task->status !== 'done') {
            return response()->json([
                'success' => false,
                'message' => 'Task tidak dalam status Done.',
            ], 422);
        }

        $isCreator = $task->creator_id === Auth::id();
        $isAssignee = $task->assignees->contains('id', Auth::id());

        if (! $isCreator && ! $isAssignee) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya creator atau assignee yang bisa membuka task.',
            ], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);
        $reason = trim($validated['reason']);

        $task->update(['status' => 'in_progress']);

        // Simpan alasan sebagai activity
        TaskActivity::create([
            'task_id' => $task->id,
            'user_id' => Auth::id(),
            'content' => '🔄 Task dibuka kembali: '.$reason,
        ]);


        // Simpan ke log (task + opportunity bila terikat)
        Log::record(
            'open_task',
            "{$task->title} dibuka kembali — {$reason}",
            'MOD_TASK_PLANNER',
            $task
        );



        // Notifikasi ke creator & assignee lain (selain pembuka)
        // $openerId = Auth::id();
        // $notifiedIds = [$openerId];
        // $task->load('creator');

        // if ($task->creator_id !== $openerId) {
        //     Notification::create([
        //         'user_id' => $task->creator_id,
        //         'type' => 'task_opened',
        //         'title' => "Task dibuka kembali: {$task->title}",
        //         'body' => Auth::user()->username.' membuka task: '.$reason,
        //         'notifiable_type' => Task::class,
        //         'notifiable_id' => $task->id,
        //         'data' => ['task_id' => $task->id, 'opened_by' => $openerId, 'reason' => $reason],
        //     ]);
        //     $notifiedIds[] = $task->creator_id;
        // }

        // foreach ($task->assignees as $assignee) {
        //     if (in_array($assignee->id, $notifiedIds)) {
        //         continue;
        //     }
        //     Notification::create([
        //         'user_id' => $assignee->id,
        //         'type' => 'task_opened',
        //         'title' => "Task dibuka kembali: {$task->title}",
        //         'body' => Auth::user()->username.' membuka task: '.$reason,
        //         'notifiable_type' => Task::class,
        //         'notifiable_id' => $task->id,
        //         'data' => ['task_id' => $task->id, 'opened_by' => $openerId, 'reason' => $reason],
        //     ]);
        // }

        return response()->json([
            'success' => true,
            'message' => 'Task dibuka kembali ke In Progress.',
        ]);
    }

    public function activities($id): JsonResponse
    {
        $task = $this->visibleTaskOrFail($id);
        $activities = $task->activities()->with(['user', 'attachments', 'replyTo.user', 'replies.user', 'replies.attachments'])->whereNull('reply_to_id')->orderBy('created_at', 'asc')->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'user_id' => $a->user_id,
                'username' => $a->user->display_name,
                'initials' => strtoupper(substr($a->user->display_name, 0, 2)),
                'avatar_url' => $a->user->avatar_url,
                'content' => $a->content,
                'attachments' => $a->attachments->map(fn ($att) => [
                    'url' => $att->attachment_url,
                    'type' => $att->attachment_type,
                    'name' => $att->attachment_name,
                ])->toArray(),
                'reply_to' => $a->reply_to_id ? [
                    'id' => $a->replyTo->id,
                    'username' => $a->replyTo->user?->display_name,
                    'avatar_url' => $a->replyTo->user?->avatar_url,
                    'content' => Str::limit($a->replyTo->content ?? '', 120),
                ] : null,
                'replies' => $a->replies->map(fn ($r) => [
                    'id' => $r->id,
                    'user_id' => $r->user_id,
                    'username' => $r->user->display_name,
                    'avatar_url' => $r->user->avatar_url,
                    'content' => $r->content,
                    'created_at' => $r->created_at->toIso8601String(),
                    'attachments' => $r->attachments->map(fn ($att) => [
                        'url' => $att->attachment_url,
                        'type' => $att->attachment_type,
                        'name' => $att->attachment_name,
                    ])->toArray(),
                ])->toArray(),
                'created_at' => $a->created_at->toIso8601String(),
                'time' => $a->created_at->diffForHumans(),
                'timestamp' => $a->created_at->format('d M Y H:i'),
            ]);

        return response()->json(['data' => $activities]);
    }

    public function storeActivity(Request $request, $id): JsonResponse
    {
        $task = $this->visibleTaskOrFail($id);

        $mimeRule = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/octet-stream';
        $validated = $request->validate([
            'content' => 'nullable|string|max:2000',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240|mimetypes:'.$mimeRule,
            'reply_to_id' => 'nullable|exists:task_activities,id',
        ]);

        $hasContent = ! empty($validated['content'] ?? null);
        $hasFiles = $request->hasFile('attachments');

        if (! $hasContent && ! $hasFiles) {
            return response()->json([
                'success' => false,
                'message' => 'Isi teks atau lampirkan file.',
            ], 422);
        }

        $activity = TaskActivity::create([
            'task_id' => $id,
            'user_id' => Auth::id(),
            'content' => $validated['content'] ?? null,
            'reply_to_id' => $validated['reply_to_id'] ?? null,
        ]);

        if ($hasFiles) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store('task-activities', 'public');
                $mime = $file->getMimeType();
                $activity->attachments()->create([
                    'attachment_path' => $path,
                    'attachment_type' => str_starts_with($mime, 'image/') ? 'image' : 'file',
                    'attachment_name' => $file->getClientOriginalName(),
                ]);
            }
        }

        $activity->load(['user', 'attachments']);

        // Mention notifications
        $mentionedIds = MentionParser::extractMentionedIds($activity->content ?? '');
        if ($mentionedIds) {
            app(TaskWhatsAppNotifier::class)->notifyMentioned($task, $activity, Auth::user(), User::whereIn('id', $mentionedIds)->get()->all());
        }
        foreach ($mentionedIds as $uid) {
            if ((int) $uid !== Auth::id()) {
                Notification::create([
                    'user_id' => $uid,
                    'type' => 'mention',
                    'title' => 'You were mentioned by '.Auth::user()->display_name,
                    'body' => Str::limit($activity->content ?? '', 120),
                    'notifiable_type' => TaskActivity::class,
                    'notifiable_id' => $activity->id,
                    'data' => ['activity_id' => $activity->id, 'task_id' => $activity->task_id, 'mentioned_by' => Auth::id()],
                ]);
            }
        }

        // Notify parent activity author on reply
        if ($activity->reply_to_id) {
            $parent = TaskActivity::find($activity->reply_to_id);
            if ($parent && $parent->user_id !== Auth::id()) {
                Notification::create([
                    'user_id' => $parent->user_id,
                    'type' => 'mention',
                    'title' => 'Balasan pada aktivitas Anda',
                    'body' => Auth::user()->display_name.' membalas: '.Str::limit($activity->content ?? '', 80),
                    'notifiable_type' => TaskActivity::class,
                    'notifiable_id' => $parent->id,
                    'data' => ['activity_id' => $activity->id, 'task_id' => $activity->task_id, 'mentioned_by' => Auth::id()],
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Aktivitas ditambahkan.',
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $task = Task::findOrFail($id);

        Log::record('delete_task', " {$task->title} dihapus", 'MOD_TASK_PLANNER', $task);

        $task->delete();

        return response()->json([
            'success' => true,
            'message' => 'Task berhasil dihapus.',
        ]);
    }

    public function export(Request $request)
    {
        // Cakupan sama dengan daftar (Task::scopeVisibleTo).
        $query = Task::with(['creator', 'category', 'whatsappGroup.division', 'assignees', 'project'])
            ->visibleTo(Auth::user());

        $statusFilter = $request->input('status');
        if ($statusFilter) {
            $query->where('status', $statusFilter);
        }

        $categoryFilter = $request->input('category_id');
        if ($categoryFilter) {
            $query->where('category_id', $categoryFilter);
        }

        $this->applyPersonFilter($query, $request);

        $projectFilter = $request->input('project_id');
        if ($projectFilter) {
            $query->where('project_id', $projectFilter);
        }

        $dueDateFrom = $request->input('due_date_from');
        if ($dueDateFrom) {
            $query->where('due_date', '>=', $dueDateFrom);
        }

        $dueDateTo = $request->input('due_date_to');
        if ($dueDateTo) {
            $query->where('due_date', '<=', $dueDateTo.' 23:59:59');
        }

        $tasks = $query->orderBy('id', 'desc')->get();

        $headers = [
            'ID', 'Title', 'Project', 'Description', 'Category', 'Status',
            'Creator', 'Assignees', 'WhatsApp Group', 'Due Date', 'Time',
            'Requires Approval', 'Alert Type', 'Alert Target', 'Created At',
        ];

        $service = new TaskExportService;
        $filePath = $service->export($tasks, $headers);

        return response()->download($filePath, 'tasks-export-'.date('Y-m-d').'.xlsx')
            ->deleteFileAfterSend(true);
    }

    public function downloadTemplate()
    {
        $references = TaskImportService::getReferenceData();
        $filePath = storage_path('app/temp/task-template-'.uniqid().'.xlsx');
        $dir = dirname($filePath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $generator = new TaskXlsxTemplateGenerator;
        $generator->generate($references, $filePath);

        return response()->download($filePath, 'task-import-template.xlsx')
            ->deleteFileAfterSend(true);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
        ]);

        $file = $request->file('file');
        $filePath = $file->storeAs('imports', 'task-import-'.uniqid().'.'.$file->getClientOriginalExtension());

        $fullPath = Storage::path($filePath);

        try {
            $service = new TaskImportService;
            $result = $service->import($fullPath);

            return response()->json([
                'success' => $result['failed'] === 0,
                'message' => "Import selesai. {$result['success']} berhasil, {$result['failed']} gagal.",
                'result' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimpor: '.$e->getMessage(),
            ], 422);
        } finally {
            if (file_exists($fullPath)) {
                unlink($fullPath);
            }
        }
    }

    public function storeVisit(Request $request, $id): JsonResponse
    {
        $task = Task::findOrFail($id);
        $isCreator = $task->creator_id === Auth::id();
        $isAssignee = $task->assignees->contains('id', Auth::id());
        if (! $isCreator && ! $isAssignee) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if (in_array($task->status, ['done', Task::STATUS_CANCELLED], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Task yang sudah selesai atau dibatalkan tidak bisa record visit.',
            ], 422);
        }

        $validated = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'address' => 'nullable|string|max:255',
        ]);

        $visit = $task->visits()->create([
            'user_id' => Auth::id(),
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'address' => $validated['address'] ?? null,
        ]);

        TaskActivity::create([
            'task_id' => $task->id,
            'user_id' => Auth::id(),
            'content' => '📍 Recorded a visit (lat: '.$validated['latitude'].', lng: '.$validated['longitude'].')',
        ]);

        // Notify creator and other assignees about the visit
        $visitorId = Auth::id();
        $notifiedIds = [$visitorId];
        $task->load(['creator', 'assignees']);

        if ($task->creator_id !== $visitorId) {
            Notification::create([
                'user_id' => $task->creator_id,
                'type' => 'visit_recorded',
                'title' => "Kunjungan: {$task->title}",
                'body' => Auth::user()->display_name.' merekam kunjungan',
                'notifiable_type' => Task::class,
                'notifiable_id' => $task->id,
                'data' => ['task_id' => $task->id, 'visitor_id' => $visitorId],
            ]);
            $notifiedIds[] = $task->creator_id;
        }

        foreach ($task->assignees as $assignee) {
            if (in_array($assignee->id, $notifiedIds)) {
                continue;
            }
            Notification::create([
                'user_id' => $assignee->id,
                'type' => 'visit_recorded',
                'title' => "Kunjungan: {$task->title}",
                'body' => Auth::user()->display_name.' merekam kunjungan',
                'notifiable_type' => Task::class,
                'notifiable_id' => $task->id,
                'data' => ['task_id' => $task->id, 'visitor_id' => $visitorId],
            ]);
        }

        $visit->load('user');

        return response()->json(['success' => true, 'message' => 'Visit recorded.', 'visit' => $visit]);
    }

    public function visits($id): JsonResponse
    {
        $task = $this->visibleTaskOrFail($id);
        $visits = $task->visits()->with('user')->latest()->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'user_id' => $v->user_id,
                'username' => $v->user->display_name,
                'initials' => strtoupper(substr($v->user->display_name, 0, 2)),
                'latitude' => (float) $v->latitude,
                'longitude' => (float) $v->longitude,
                'address' => $v->address,
                'created_at' => $v->created_at->toIso8601String(),
                'time' => $v->created_at->diffForHumans(),
            ]);

        return response()->json($visits);
    }

    public function fetchProposals($id): JsonResponse
    {
        $this->visibleTaskOrFail($id);

        $proposals = TaskProposal::where('task_id', $id)
            ->with('uploader')
            ->orderByDesc('version')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'version' => $p->version,
                'original_name' => $p->original_name,
                'notes' => $p->notes,
                'file_url' => route('task-planner.proposal-view', ['id' => $id, 'proposal' => $p->id], false),
                'file_size' => $p->file_size_formatted,
                'uploader_name' => $p->uploader?->display_name ?? '—',
                'created_at' => $p->created_at->toIso8601String(),
                'time' => $p->created_at->diffForHumans(),
                'exists' => $p->file_path && Storage::disk('public')->exists($p->file_path),
            ]);

        return response()->json(['data' => $proposals]);
    }

    /**
     * Sajikan file proposal lewat route Laravel (streaming inline), menghindari
     * ketergantungan static /storage yang bisa 403 karena origin/proxy.
     */
    public function viewProposal($id, $proposal)
    {
        $this->visibleTaskOrFail($id);
        $proposal = TaskProposal::where('id', $proposal)->where('task_id', $id)->firstOrFail();

        if (! Storage::disk('public')->exists($proposal->file_path)) {
            abort(404, 'File proposal tidak ditemukan.');
        }

        return Storage::disk('public')->response($proposal->file_path, $proposal->original_name, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$proposal->original_name.'"',
        ]);
    }

    public function storeProposal(Request $request, $id): JsonResponse
    {
        $task = $this->visibleTaskOrFail($id);

        if (in_array($task->status, ['done', Task::STATUS_CANCELLED], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Task yang sudah selesai atau dibatalkan tidak bisa upload proposal.',
            ], 422);
        }

        $maxUpload = UploadedFile::getMaxFilesize();

        $request->validate([
            'file' => 'required|file|mimes:pdf|max:20480',
            'notes' => 'nullable|string|max:500',
        ], [
            'file.uploaded' => 'File gagal diupload oleh server. Kemungkinan file melebihi batas upload server ('.round($maxUpload / 1024 / 1024).' MB). Periksa ukuran file lalu coba lagi.',
            'file.mimes' => 'File harus berformat PDF.',
            'file.max' => 'Ukuran file tidak boleh lebih dari 20MB.',
        ]);

        $file = $request->file('file');

        if (! $file || ! $file->isValid()) {
            return response()->json([
                'success' => false,
                'message' => 'File gagal diupload oleh server. Kemungkinan file melebihi batas upload server ('.round($maxUpload / 1024 / 1024).' MB). Periksa ukuran file lalu coba lagi.',
            ], 422);
        }

        $path = $file->store('task-proposals', 'public');

        if (! $path || ! Storage::disk('public')->exists($path)) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan file ke server. Coba lagi atau hubungi administrator.',
            ], 422);
        }

        $latestVersion = TaskProposal::where('task_id', $task->id)->max('version') ?? 0;

        $proposal = TaskProposal::create([
            'task_id' => $task->id,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'version' => $latestVersion + 1,
            'notes' => $request->input('notes'),
            'uploaded_by' => Auth::id(),
        ]);

        $proposal->load('uploader');

        return response()->json([
            'success' => true,
            'message' => 'Proposal berhasil diupload.',
            'proposal' => [
                'id' => $proposal->id,
                'version' => $proposal->version,
                'original_name' => $proposal->original_name,
                'notes' => $proposal->notes,
                'file_url' => route('task-planner.proposal-view', ['id' => $id, 'proposal' => $proposal->id], false),
                'file_size' => $proposal->file_size_formatted,
                'uploader_name' => $proposal->uploader?->display_name ?? '—',
                'created_at' => $proposal->created_at->toIso8601String(),
                'time' => $proposal->created_at->diffForHumans(),
            ],
        ]);
    }
}
