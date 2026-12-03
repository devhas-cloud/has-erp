<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Division;
use App\Models\TaskRole;
use App\Models\User;
use App\Models\UserAccessControl;
use App\Services\UserAccessCsvService;
use App\Support\SidebarMenu;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserManagementController extends Controller
{
    public function index()
    {
        return view('user-management.index');
    }

    public function data(Request $request): JsonResponse
    {
        $query = User::with(['division', 'hierarchyRole', 'branch']);

        $recordsTotal = User::count();

        $searchValue = $request->input('search.value');
        if ($searchValue) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('username', 'like', "%{$searchValue}%")
                    ->orWhere('full_name', 'like', "%{$searchValue}%")
                    ->orWhere('email', 'like', "%{$searchValue}%")
                    ->orWhere('role', 'like', "%{$searchValue}%")
                    ->orWhereHas('division', function ($q) use ($searchValue) {
                        $q->where('division_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('hierarchyRole', function ($q) use ($searchValue) {
                        $q->where('role_name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = $query->count();

        $orderColumnIndex = $request->input('order.0.column', 0);
        $orderDirection = $request->input('order.0.dir', 'asc');

        $columnOrderMap = [
            1 => 'full_name',
            2 => 'email',
            6 => 'created_at',
        ];

        if (isset($columnOrderMap[$orderColumnIndex])) {
            $query->orderBy($columnOrderMap[$orderColumnIndex], $orderDirection);
        }
        $query->orderBy('id', 'asc');

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);

        $users = $query->offset($start)->limit($length)->get();

        $data = [];
        foreach ($users as $i => $user) {
            $data[] = [
                'DT_RowIndex' => $start + $i + 1,
                'id' => $user->id,
                'username' => $user->username,
                'name_display' => $user->display_name,
                'initials' => strtoupper(substr($user->display_name, 0, 2)),
                'icon' => $user->avatar_url,
                'email' => $user->email,
                'division_name' => $user->division?->division_name,
                'branch_name' => $user->branch?->name,
                'role' => $user->role,
                'task_role_name' => $user->hierarchyRole?->role_name,
                'salesperson' => (bool) $user->salesperson,
                'intern' => (bool) $user->intern,
                'created_at' => $user->created_at->format('d M Y'),
                'created_at_raw' => $user->created_at->toISOString(),
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function create()
    {
        $divisions = Division::where('type', 'Internal')->where('status', 'Active')->get();
        $taskRoles = TaskRole::all();
        $modules = SidebarMenu::forUser(Auth::user());
        $branches = Branch::active()->orderBy('name')->get();

        return view('user-management.create', compact('divisions', 'taskRoles', 'modules', 'branches'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:50|unique:users',
            'full_name' => 'required|string|max:150',
            'email' => 'required|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'phone_number' => 'nullable|string|max:20',
            'division_id' => 'nullable|exists:divisions,id',
            'branch_id' => 'nullable|exists:branches,id',
            'role' => 'required|in:Admin,User',
            'task_role_id' => 'nullable|exists:task_roles,id',
            'salesperson' => 'nullable|boolean',
            'intern' => 'nullable|boolean',
        ]);
        $validated['salesperson'] = $request->boolean('salesperson');
        $validated['intern'] = $request->boolean('intern');
        $validated['branch_id'] = $validated['branch_id'] ?? null;

        $roleRecord = TaskRole::where('role_name', $validated['role'])->first();
        if ($roleRecord) {
            $validated['task_role_id'] = $roleRecord->id;
        }

        $user = User::create($validated);

        $modules = $request->input('modules', []);
        foreach ($modules as $moduleId => $perms) {
            UserAccessControl::create([
                'user_id' => $user->id,
                'module_id' => $moduleId,
                'can_create' => isset($perms['can_create']),
                'can_read' => isset($perms['can_read']),
                'can_update' => isset($perms['can_update']),
                'can_delete' => isset($perms['can_delete']),
                'can_approve' => isset($perms['can_approve']),
            ]);
        }

        return redirect()->route('user-management.index')
            ->with('success', 'User added.');
    }

    public function show($id)
    {
        $user = User::with(['division', 'branch', 'accessControls.module'])->findOrFail($id);

        return view('user-management.show', compact('user'));
    }

    public function edit($id)
    {
        $user = User::with('accessControls')->findOrFail($id);
        $divisions = Division::where('status', 'Active')->get();
        $taskRoles = TaskRole::all();
        $modules = SidebarMenu::forUser(Auth::user());
        // Branch nonaktif yang masih dipakai user tetap ditampilkan agar tidak hilang saat disimpan.
        $branches = Branch::where(fn ($q) => $q->where('status', Branch::STATUS_ACTIVE)->orWhere('id', $user->branch_id))->orderBy('name')->get();

        $userPermissions = $user->accessControls->keyBy('module_id');

        return view('user-management.edit', compact('user', 'divisions', 'taskRoles', 'modules', 'userPermissions', 'branches'));
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'username' => 'required|string|max:50|unique:users,username,'.$user->id,
            'full_name' => 'required|string|max:150',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'phone_number' => 'nullable|string|max:20',
            'division_id' => 'nullable|exists:divisions,id',
            'branch_id' => 'nullable|exists:branches,id',
            'role' => 'required|in:Admin,User',
            'task_role_id' => 'nullable|exists:task_roles,id',
            'salesperson' => 'nullable|boolean',
            'intern' => 'nullable|boolean',
        ]);
        $validated['salesperson'] = $request->boolean('salesperson');
        $validated['intern'] = $request->boolean('intern');
        $validated['branch_id'] = $validated['branch_id'] ?? null;

        if ($request->filled('password')) {
            $validated['password'] = $request->validate(['password' => 'string|min:6'])['password'];
        }

        $roleRecord = TaskRole::where('role_name', $validated['role'])->first();
        if ($roleRecord) {
            $validated['task_role_id'] = $roleRecord->id;
        }

        $user->update($validated);

        UserAccessControl::where('user_id', $user->id)->delete();

        $modules = $request->input('modules', []);
        foreach ($modules as $moduleId => $perms) {
            UserAccessControl::create([
                'user_id' => $user->id,
                'module_id' => $moduleId,
                'can_create' => isset($perms['can_create']),
                'can_read' => isset($perms['can_read']),
                'can_update' => isset($perms['can_update']),
                'can_delete' => isset($perms['can_delete']),
                'can_approve' => isset($perms['can_approve']),
            ]);
        }

        return redirect()->route('user-management.index')
            ->with('success', 'User updated.');
    }

    /** Export user + hak akses (satu kolom per modul, huruf C/R/U/D/A); password dikosongkan. */
    public function export(): StreamedResponse
    {
        $service = new UserAccessCsvService(Auth::user());

        return $this->csvDownload('users-access-'.now()->format('Ymd').'.csv', $service->headers(), $service->exportRows());
    }

    /** Template import: header saja (kolom modul sesuai akses pengunduh). */
    public function importTemplate(): StreamedResponse
    {
        $service = new UserAccessCsvService(Auth::user());

        return $this->csvDownload('users-access-template.csv', $service->headers(), []);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $result = (new UserAccessCsvService(Auth::user()))->import($request->file('file')->getRealPath());

        if ($result['errors']) {
            return response()->json([
                'success' => false,
                'message' => 'Nothing was imported. Fix the errors below and upload the file again.',
                'errors' => $result['errors'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Import finished: {$result['created']} new user(s), {$result['updated']} updated.",
            'result' => $result,
        ]);
    }

    private function csvDownload(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            // BOM agar Excel membaca UTF-8 dengan benar.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);
        $user->delete();

        return redirect()->route('user-management.index')
            ->with('success', 'User deleted.');
    }
}
