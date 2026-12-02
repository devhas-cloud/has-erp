<?php

namespace App\Http\Controllers;

use App\Models\AccountType;
use App\Models\Branch;
use App\Models\BusinessEntity;
use App\Models\BusinessValue;
use App\Models\ContactMethod;
use App\Models\Division;
use App\Models\Forecast;
use App\Models\HandlingGroup;
use App\Models\InteractionLevel;
use App\Models\JobTitle;
use App\Models\LossReason;
use App\Models\RoleInProject;
use App\Models\Segmentation;
use App\Models\Source;
use App\Models\Stage;
use App\Models\TaskCategory;
use App\Models\TaskRole;
use App\Models\TypesAccountsCompany;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WhatsAppGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfigurationController extends Controller
{
    private array $config;

    public function __construct()
    {
        $this->config = [
            'branches' => [
                'model' => Branch::class,
                'label' => 'Branch',
                'slug' => 'branches',
                // Kolom pertama = isian utama form; kode lewat extra field.
                'columns' => ['name', 'code', 'status'],
                'column_labels' => [
                    'name' => 'Branch Name',
                    'code' => 'Code',
                    'status' => 'Status',
                ],
                // {id} diganti id record saat update (aturan unik).
                'rules' => [
                    'code' => 'required|string|max:20|unique:branches,code,{id}',
                    'name' => 'required|string|max:150',
                    'status' => 'required|in:Active,Inactive',
                ],
                'extra_fields' => [
                    'code' => [
                        'label' => 'Code',
                        'type' => 'text',
                    ],
                ],
            ],
            'warehouses' => [
                'model' => Warehouse::class,
                'label' => 'Warehouse',
                'slug' => 'warehouses',
                'columns' => ['name', 'code', 'branch_name', 'status'],
                'column_labels' => [
                    'name' => 'Warehouse Name',
                    'code' => 'Code',
                    'branch_name' => 'Branch',
                    'status' => 'Status',
                ],
                // Kolom tampilan dari relasi; branch_id tetap utuh untuk form edit
                // (beda dengan display_map yang menimpa nilai kolom aslinya).
                'virtual_columns' => [
                    'branch_name' => 'branch.name',
                ],
                'rules' => [
                    'code' => 'required|string|max:50|unique:warehouses,code,{id}',
                    'name' => 'required|string|max:150',
                    'branch_id' => 'required|integer|exists:branches,id',
                    'status' => 'required|in:Active,Inactive',
                ],
                'extra_fields' => [
                    'code' => [
                        'label' => 'Code',
                        'type' => 'text',
                    ],
                    'branch_id' => [
                        'label' => 'Branch',
                        'type' => 'select_fk',
                        'source' => 'branches',
                        'source_key' => 'name',
                        'filter' => ['status' => 'Active'],
                    ],
                ],
            ],
            'divisions' => [
                'model' => Division::class,
                'label' => 'Division',
                'slug' => 'divisions',
                'columns' => ['division_name', 'description', 'type', 'status'],
                'rules' => [
                    'division_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'type' => 'required|in:Internal,External',
                    'status' => 'required|in:Active,Inactive',
                ],
                'extra_fields' => [
                    'type' => [
                        'label' => 'Type',
                        'type' => 'select',
                        'options' => ['Internal', 'External'],
                        'default' => 'Internal',
                    ],
                ],
            ],
            'users' => [
                'model' => User::class,
                'label' => 'User',
                'slug' => 'users',
                'columns' => ['display_name'],
                'hidden' => true,
            ],
            'handling-groups' => [
                'model' => HandlingGroup::class,
                'label' => 'Handling Group',
                'slug' => 'handling-groups',
                'columns' => ['name', 'division_name', 'members', 'whatsapp_group_id'],
                'column_labels' => [
                    'name' => 'Name',
                    'division_name' => 'Division',
                    'members' => 'Members',
                    'whatsapp_group_id' => 'WhatsApp Group ID',
                ],
                'rules' => [
                    'name' => 'required|string|max:100',
                    'division_id' => 'nullable|exists:divisions,id',
                    'whatsapp_group_id' => 'nullable|string|max:100',
                    'user_ids' => 'nullable|array',
                    'user_ids.*' => 'exists:users,id',
                ],
                'extra_fields' => [
                    'division_id' => [
                        'label' => 'Division',
                        'type' => 'select_fk',
                        'source' => 'divisions',
                        'source_key' => 'division_name',
                        'default' => 'Internal',
                        'filter' => ['type' => 'Internal'],
                    ],
                    'whatsapp_group_id' => [
                        'label' => 'WhatsApp Group ID',
                        'type' => 'text',
                    ],
                    'user_ids' => [
                        'label' => 'Members',
                        'type' => 'multi_select',
                        'source' => 'users',
                        'source_key' => 'display_name',
                    ],
                ],
            ],
            'whatsapp-groups' => [
                'model' => WhatsAppGroup::class,
                'label' => 'WhatsApp Group',
                'slug' => 'whatsapp-groups',
                'columns' => ['group_name', 'group_id', 'division_id', 'description', 'status'],
                'rules' => [
                    'group_name' => 'required|string|max:100',
                    'group_id' => 'nullable|string|max:100',
                    'division_id' => 'required|exists:divisions,id',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
                'display_map' => [
                    'division_id' => 'division.division_name',
                ],
                'extra_fields' => [
                    'group_id' => [
                        'label' => 'Group ID',
                        'type' => 'text',
                    ],
                    'division_id' => [
                        'label' => 'Division',
                        'type' => 'select_fk',
                        'source' => 'divisions',
                        'source_key' => 'division_name',
                        'filter' => ['type' => 'Internal'],
                    ],
                ],
            ],
            'job-titles' => [
                'model' => JobTitle::class,
                'label' => 'Job Title',
                'slug' => 'job-titles',
                'columns' => ['title_name', 'description', 'status'],
                'rules' => [
                    'title_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'sources' => [
                'model' => Source::class,
                'label' => 'Source',
                'slug' => 'sources',
                'columns' => ['source_name', 'description', 'status'],
                'rules' => [
                    'source_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'contact-methods' => [
                'model' => ContactMethod::class,
                'label' => 'Contact Method',
                'slug' => 'contact-methods',
                'columns' => ['method_name', 'description', 'status'],
                'rules' => [
                    'method_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'segmentations' => [
                'model' => Segmentation::class,
                'label' => 'Segmentation',
                'slug' => 'segmentations',
                'columns' => ['segmentation_name', 'description', 'status'],
                'rules' => [
                    'segmentation_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'business-entities' => [
                'model' => BusinessEntity::class,
                'label' => 'Business Entity',
                'slug' => 'business-entities',
                'columns' => ['entity_name', 'description', 'status'],
                'rules' => [
                    'entity_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'business-values' => [
                'model' => BusinessValue::class,
                'label' => 'Business Value',
                'slug' => 'business-values',
                'columns' => ['value_name', 'description', 'status'],
                'rules' => [
                    'value_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'role-in-projects' => [
                'model' => RoleInProject::class,
                'label' => 'Role In Project',
                'slug' => 'role-in-projects',
                'columns' => ['role_name', 'description', 'status'],
                'rules' => [
                    'role_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'interaction-levels' => [
                'model' => InteractionLevel::class,
                'label' => 'Interaction Level',
                'slug' => 'interaction-levels',
                'columns' => ['level_name', 'description', 'status'],
                'rules' => [
                    'level_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'types-accounts' => [
                'model' => TypesAccountsCompany::class,
                'label' => 'Types Accounts Company',
                'slug' => 'types-accounts',
                'columns' => ['type_name', 'description', 'status'],
                'rules' => [
                    'type_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'account-types' => [
                'model' => AccountType::class,
                'label' => 'Account Type',
                'slug' => 'account-types',
                'columns' => ['type_name', 'description', 'status'],
                'rules' => [
                    'type_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'task-roles' => [
                'model' => TaskRole::class,
                'label' => 'Task Role',
                'slug' => 'task-roles',
                'columns' => ['role_name', 'hierarchy_level', 'is_global_delegator'],
                'rules' => [
                    'role_name' => 'required|string|max:50',
                    'hierarchy_level' => 'required|integer|min:1',
                    'is_global_delegator' => 'required|in:Yes,No',
                ],
                'extra_fields' => [
                    'hierarchy_level' => [
                        'label' => 'Hierarchy Level',
                        'type' => 'number',
                        'min' => 1,
                        'default' => 40,
                    ],
                    'is_global_delegator' => [
                        'label' => 'Global Delegator',
                        'type' => 'select',
                        'options' => ['No', 'Yes'],
                        'default' => 'No',
                    ],
                ],
            ],
            'task-categories' => [
                'model' => TaskCategory::class,
                'label' => 'Task Category',
                'slug' => 'task-categories',
                'columns' => ['name', 'description', 'division_id', 'use_division_handler', 'visit'],
                'rules' => [
                    'name' => 'required|string|max:50',
                    'description' => 'nullable|string',
                    'division_id' => 'nullable|exists:divisions,id',
                    'use_division_handler' => 'required|in:Yes,No',
                    'visit' => 'required|in:Yes,No',
                ],
                'display_map' => [
                    'division_id' => 'division.division_name',
                ],
                'extra_fields' => [
                    'division_id' => [
                        'label' => 'Division',
                        'type' => 'select_fk',
                        'source' => 'divisions',
                        'source_key' => 'division_name',
                        'filter' => ['type' => 'Internal'],
                    ],
                    'use_division_handler' => [
                        'label' => 'Division Handling',
                        'type' => 'select',
                        'options' => ['No', 'Yes'],
                        'default' => 'No',
                    ],
                    'visit' => [
                        'label' => 'Visit Count',
                        'type' => 'select',
                        'options' => ['No', 'Yes'],
                        'default' => 'No',
                    ],
                ],
            ],
            'forecasts' => [
                'model' => Forecast::class,
                'label' => 'Forecast',
                'slug' => 'forecasts',
                'columns' => ['forecast_name', 'description', 'status'],
                'rules' => [
                    'forecast_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'loss-reasons' => [
                'model' => LossReason::class,
                'label' => 'Loss Reason',
                'slug' => 'loss-reasons',
                'columns' => ['reason_name', 'description', 'status'],
                'rules' => [
                    'reason_name' => 'required|string|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
            ],
            'stages' => [
                'model' => Stage::class,
                'label' => 'Stage',
                'slug' => 'stages',
                'columns' => ['stage_name', 'probability', 'description', 'status'],
                'rules' => [
                    'stage_name' => 'required|string|max:100',
                    'probability' => 'required|integer|min:0|max:100',
                    'description' => 'nullable|string',
                    'status' => 'required|in:Active,Inactive',
                ],
                'extra_fields' => [
                    'probability' => [
                        'label' => 'Probability',
                        'type' => 'number',
                        'min' => 0,
                        'max' => 100,
                        'default' => 0,
                    ],
                ],
            ],
        ];
    }

    public function index()
    {
        return view('configuration.index', [
            'config' => $this->config,
        ]);
    }

    public function list(Request $request, string $table): JsonResponse
    {
        $cfg = $this->getConfig($table);
        if (! $cfg) {
            return response()->json(['error' => 'Invalid table'], 404);
        }

        if ($table === 'handling-groups') {
            return $this->listHandlingGroups($request);
        }

        $search = $request->get('search', '');
        $query = $cfg['model']::query();

        $displayMap = $cfg['display_map'] ?? [];
        $virtualColumns = $cfg['virtual_columns'] ?? [];

        if ($search) {
            $query->where(function ($q) use ($cfg, $search, $displayMap, $virtualColumns) {
                foreach ($cfg['columns'] as $col) {
                    if (isset($virtualColumns[$col])) {
                        [$relation, $relCol] = explode('.', $virtualColumns[$col], 2);
                        $q->orWhereHas($relation, fn ($rel) => $rel->where($relCol, 'like', "%{$search}%"));

                        continue;
                    }

                    $q->orWhere($col, 'like', "%{$search}%");

                    if (isset($displayMap[$col])) {
                        $segments = explode('.', $displayMap[$col]);
                        $relation = $segments[0];
                        $relCol = $segments[1] ?? null;
                        if ($relCol) {
                            $q->orWhereHas($relation, fn ($rel) => $rel->where($relCol, 'like', "%{$search}%"));
                        }
                    }
                }
            });
        }
        $relations = [];
        foreach (array_merge($displayMap, $virtualColumns) as $col => $path) {
            $relation = explode('.', $path)[0];
            if (! in_array($relation, $relations)) {
                $relations[] = $relation;
            }
        }
        if (! empty($relations)) {
            $query->with($relations);
        }

        $records = $query->orderBy('id', 'desc')->paginate((int) $request->get('per_page', 15));

        $data = $records->items();

        foreach ($virtualColumns as $col => $path) {
            [$relation, $relCol] = explode('.', $path, 2);
            foreach ($data as $record) {
                $record->setAttribute($col, $record->{$relation}?->{$relCol});
                $record->unsetRelation($relation);
            }
        }

        if (! empty($displayMap)) {
            foreach ($data as $record) {
                foreach ($displayMap as $col => $path) {
                    $segments = explode('.', $path);
                    $value = $record;
                    foreach ($segments as $seg) {
                        if ($value === null) {
                            break;
                        }
                        $value = $value->{$seg} ?? null;
                    }
                    $record->{$col} = $value ?? $record->{$col};
                }
            }
        }

        return response()->json([
            'data' => $data,
            'pagination' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'from' => $records->firstItem(),
                'to' => $records->lastItem(),
            ],
            'columns' => $cfg['columns'],
            'label' => $cfg['label'],
            'display_map' => $cfg['display_map'] ?? null,
        ]);
    }

    public function store(Request $request, string $table): JsonResponse
    {
        $cfg = $this->getConfig($table);
        if (! $cfg) {
            return response()->json(['error' => 'Invalid table'], 404);
        }

        if ($table === 'handling-groups') {
            $validated = $request->validate($cfg['rules']);
            $group = HandlingGroup::create([
                'name' => $validated['name'],
                'division_id' => $validated['division_id'] ?? null,
                'whatsapp_group_id' => $validated['whatsapp_group_id'] ?? null,
            ]);
            $group->users()->sync($validated['user_ids'] ?? []);

            return response()->json([
                'success' => true,
                'message' => "Penanganan {$group->name} berhasil ditambahkan.",
                'data' => $group,
            ]);
        }

        $validated = $request->validate($this->rulesFor($cfg, null));

        $record = $cfg['model']::create($validated);

        return response()->json([
            'success' => true,
            'message' => $cfg['label'].' added.',
            'data' => $record,
        ]);
    }

    public function update(Request $request, string $table, int $id): JsonResponse
    {
        $cfg = $this->getConfig($table);
        if (! $cfg) {
            return response()->json(['error' => 'Invalid table'], 404);
        }

        if ($table === 'handling-groups') {
            $validated = $request->validate($cfg['rules']);
            $group = HandlingGroup::findOrFail($id);
            $group->update([
                'name' => $validated['name'],
                'division_id' => $validated['division_id'] ?? null,
                'whatsapp_group_id' => $validated['whatsapp_group_id'] ?? null,
            ]);
            $group->users()->sync($validated['user_ids'] ?? []);

            return response()->json([
                'success' => true,
                'message' => "Penanganan {$group->name} berhasil diperbarui.",
                'data' => $group,
            ]);
        }

        $record = $cfg['model']::findOrFail($id);

        $validated = $request->validate($this->rulesFor($cfg, $id));

        $record->update($validated);

        return response()->json([
            'success' => true,
            'message' => $cfg['label'].' updated.',
            'data' => $record,
        ]);
    }

    public function destroy(Request $request, string $table, int $id): JsonResponse
    {
        $cfg = $this->getConfig($table);
        if (! $cfg) {
            return response()->json(['error' => 'Invalid table'], 404);
        }

        if ($table === 'handling-groups') {
            $group = HandlingGroup::findOrFail($id);
            $group->users()->sync([]);
            $group->delete();

            return response()->json([
                'success' => true,
                'message' => "Penanganan {$group->name} berhasil dihapus.",
            ]);
        }

        $record = $cfg['model']::findOrFail($id);

        if (($record instanceof Branch || $record instanceof Warehouse) && ($blocker = $record->usageBlocker())) {
            return response()->json([
                'success' => false,
                'message' => $cfg['label'].' '.$record->name.' cannot be deleted because it '.$blocker.'. Deactivate it instead.',
            ], 422);
        }

        $record->delete();

        return response()->json([
            'success' => true,
            'message' => $cfg['label'].' deleted.',
        ]);
    }

    private function listHandlingGroups(Request $request): JsonResponse
    {
        $search = $request->get('search', '');

        $query = HandlingGroup::with(['users', 'division'])
            ->whereHas('division', fn ($d) => $d->where('type', 'Internal'));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereHas('division', fn ($d) => $d->where('division_name', 'like', "%{$search}%"))
                    ->orWhereHas('users', fn ($u) => $u->where('username', 'like', "%{$search}%")
                    ->orWhere('full_name', 'like', "%{$search}%"));
            });
        }

        $records = $query->orderBy('id', 'desc')->paginate((int) $request->get('per_page', 15));

        $data = collect($records->items())->map(function (HandlingGroup $group) {
            $group->members = $group->users->pluck('display_name')->join(', ');
            $group->division_name = $group->division?->division_name;
            $group->user_ids = $group->users->pluck('id')->all();

            return $group;
        })->all();

        return response()->json([
            'data' => $data,
            'pagination' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'from' => $records->firstItem(),
                'to' => $records->lastItem(),
            ],
            'columns' => ['name', 'division_name', 'members'],
            'label' => 'Handling Group',
            'display_map' => null,
        ]);
    }

    /**
     * Aturan validasi; placeholder {id} pada aturan unik diganti id record (update)
     * atau dihapus (create).
     */
    private function rulesFor(array $cfg, ?int $id): array
    {
        return array_map(
            fn ($rule) => is_string($rule) ? str_replace(',{id}', $id ? ','.$id : '', $rule) : $rule,
            $cfg['rules']
        );
    }

    private function getConfig(string $table): ?array
    {
        return $this->config[$table] ?? null;
    }
}
