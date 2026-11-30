<?php

namespace App\Http\Controllers;

use App\Models\AccountCompany;
use App\Models\AccountContact;
use App\Models\Activity;
use App\Models\ActivityAttachment;
use App\Models\Division;
use App\Models\Forecast;
use App\Models\HandlingGroup;
use App\Models\Lead;
use App\Models\Log;
use App\Models\LossReason;
use App\Models\Notification;
use App\Models\Opportunity;
use App\Models\Source;
use App\Models\Stage;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskCategory;
use App\Models\User;
use App\Services\MentionParser;
use App\Services\TaskWhatsAppNotifier;
use App\Support\ModuleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OpportunityManagementController extends Controller
{
    private const ACTIVITY_MIME_RULE = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/octet-stream';

    public function index()
    {
        $stages = Stage::where('status', 'Active')->get();
        $forecasts = Forecast::where('status', 'Active')->get();
        $lossReasons = LossReason::where('status', 'Active')->get();
        $divisions = Division::where('type', 'Internal')->where('status', 'Active')->get();
        $sources = Source::where('status', 'Active')->get();
        $users = User::all();
        $accountCompanies = AccountCompany::where('status', 'Active')->orderBy('account_name')->get();

        // Pilihan tahun untuk filter kuartal: dari close_date terlama s/d terbaru, selalu memuat tahun berjalan
        $currentYear = now()->year;
        $minYear = (int) substr((string) Opportunity::min('close_date'), 0, 4) ?: $currentYear;
        $maxYear = (int) substr((string) Opportunity::max('close_date'), 0, 4) ?: $currentYear;
        $closeDateYears = range(min($minYear, $currentYear), max($maxYear, $currentYear));

        $user = Auth::user();
        // Sales non-manager hanya melihat opportunity miliknya: filter Owner disembunyikan.
        $isSales = strtolower((string) $user->division?->division_name) === 'sales' && strtolower((string) $user->hierarchyRole?->role_name) !== 'manager';
        // Pilihan filter Owner: user yang memiliki opportunity.
        $owners = User::whereIn('id', Opportunity::query()->whereNotNull('owner_id')->distinct()->pluck('owner_id'))->orderBy('full_name')->get();

        return view('opportunity-management.index', compact(
            'stages', 'forecasts', 'lossReasons', 'divisions',
            'sources', 'users', 'accountCompanies', 'closeDateYears', 'isSales', 'owners'
        ));
    }

    public function data(Request $request): JsonResponse
    {
        $query = Opportunity::with(['accountCompany', 'stage', 'owner', 'division']);
        $user = Auth::user();
        $isSales = strtolower($user->division?->division_name) === 'sales' && !str_contains(strtolower($user->hierarchyRole?->role_name ?? ''), 'manager');

        // Sama seperti Leads: divisi Sales non-Manager hanya melihat opportunity miliknya sendiri
        if ($isSales) {
            $query->where('opportunities.owner_id', $user->id);
        }

        $recordsTotal = (clone $query)->count();

        $filters = $request->validate([
            'close_date_from' => 'nullable|date_format:Y-m-d',
            'close_date_to' => 'nullable|date_format:Y-m-d',
            'stage_ids' => 'nullable|array',
            'stage_ids.*' => 'integer',
            'division_id' => 'nullable|integer',
        ]);
        if (! empty($filters['close_date_from'])) {
            $query->whereDate('opportunities.close_date', '>=', $filters['close_date_from']);
        }
        if (! empty($filters['close_date_to'])) {
            $query->whereDate('opportunities.close_date', '<=', $filters['close_date_to']);
        }
        if (! empty($filters['stage_ids'])) {
            $query->whereIn('opportunities.stage_id', $filters['stage_ids']);
        }
        if (! empty($filters['division_id'])) {
            $query->where('opportunities.division_id', $filters['division_id']);
        }

        // Filter toolbar: stage tunggal, account, owner, aktivitas terakhir (dari activity opportunity).
        if ($request->filled('stage')) {
            $query->where('opportunities.stage_id', (int) $request->input('stage'));
        }
        if ($request->filled('account')) {
            $query->where('opportunities.account_companies_id', (int) $request->input('account'));
        }
        if ($request->filled('owner') && ! $isSales) {
            $request->input('owner') === 'none'
                ? $query->whereNull('opportunities.owner_id')
                : $query->where('opportunities.owner_id', (int) $request->input('owner'));
        }
        match ($request->input('activity')) {
            '7d' => $query->whereHas('activities', fn ($q) => $q->where('created_at', '>=', now()->subDays(7))),
            '30d' => $query->whereHas('activities', fn ($q) => $q->where('created_at', '>=', now()->subDays(30))),
            'stale' => $query->whereHas('activities')->whereDoesntHave('activities', fn ($q) => $q->where('created_at', '>=', now()->subDays(30))),
            'none' => $query->whereDoesntHave('activities'),
            default => null,
        };

        $searchValue = $request->input('search.value');
        if ($searchValue) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('opportunity_name', 'like', "%{$searchValue}%")
                    ->orWhereHas('accountCompany', function ($q) use ($searchValue) {
                        $q->where('account_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('division', function ($q) use ($searchValue) {
                        $q->where('division_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('stage', function ($q) use ($searchValue) {
                        $q->where('stage_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('owner', function ($q) use ($searchValue) {
                        $q->where('username', 'like', "%{$searchValue}%")
                            ->orWhere('full_name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = $query->count();

        $orderColumnIndex = (int) $request->input('order.0.column', 0);
        $orderDirection = $request->input('order.0.dir', 'desc');

        $columnOrderMap = [
            1 => 'opportunity_name',
            2 => 'account_companies.account_name',
            4 => 'divisions.division_name',
            5 => 'next_step',
            6 => 'close_date',
            7 => 'users.full_name',
        ];

        $sorted = false;
        if (isset($columnOrderMap[$orderColumnIndex])) {
            $sorted = true;
            $sortField = $columnOrderMap[$orderColumnIndex];
            if ($sortField === 'account_companies.account_name') {
                $query->leftJoin('account_companies', 'opportunities.account_companies_id', '=', 'account_companies.id')
                    ->select('opportunities.*')
                    ->orderBy('account_companies.account_name', $orderDirection);
            } elseif ($sortField === 'divisions.division_name') {
                $query->leftJoin('divisions', 'opportunities.division_id', '=', 'divisions.id')
                    ->select('opportunities.*')
                    ->orderBy('divisions.division_name', $orderDirection);
            } elseif ($sortField === 'users.full_name') {
                // Kolom Owner menampilkan display_name (full_name, fallback username)
                $query->leftJoin('users', 'opportunities.owner_id', '=', 'users.id')
                    ->select('opportunities.*')
                    ->orderBy('users.full_name', $orderDirection)
                    ->orderBy('users.username', $orderDirection);
            } else {
                $query->orderBy($sortField, $orderDirection);
            }
        }

        if (! $sorted) {
            // Default (tanpa sorting user) → data terbaru di atas.
            $query->orderBy('opportunities.created_at', 'desc');
        }
        $query->orderBy('opportunities.id', $orderDirection === 'desc' ? 'desc' : 'asc');

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);

        $opportunities = $query->offset($start)->limit($length)->get();

        $data = [];
        foreach ($opportunities as $i => $opp) {
            $data[] = [
                'DT_RowIndex' => $start + $i + 1,
                'id' => $opp->id,
                'opportunity_name' => $opp->opportunity_name ?? '—',
                'account_name' => $opp->accountCompany?->account_name ?? '—',
                'company_initials' => strtoupper(substr($opp->accountCompany?->account_name ?? '?', 0, 2)),
                'company_icon' => $opp->accountCompany?->icon_url,
                'stage_name' => $opp->stage?->stage_name ?? '—',
                'division_name' => $opp->division?->division_name ?? '—',
                'close_date' => $opp->close_date?->format('d M Y') ?? '—',
                'close_date_raw' => $opp->close_date?->format('Y-m-d'),
                'close_won_date' => $opp->close_won_date?->format('d M Y') ?? '—',
                'owner_name' => $opp->owner?->display_name ?? '—',
                'next_step' => $opp->next_step ?? '—',
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opportunity_name' => 'required|string|max:150',
            'account_companies_id' => 'required|exists:account_companies,id',
            'type' => 'nullable|in:Existing Business,New Business',
            'account_contacts_id' => 'nullable|exists:account_contacts,id',
            'stage_id' => 'nullable|exists:stages,id',
            'probability' => 'nullable|integer|min:0|max:100',
            'forecast_id' => 'nullable|exists:forecasts,id',
            'loss_reasons_id' => 'nullable|exists:loss_reasons,id',
            'quote_ready' => 'boolean',
            'division_id' => 'nullable|exists:divisions,id',
            'source_id' => 'nullable|exists:sources,id',
            'lead_id' => 'nullable|exists:leads,id',
            'next_step' => 'nullable|string',
            'close_date' => 'nullable|date',
            'end_user_id' => 'nullable|exists:account_companies,id',
            'budget' => 'boolean',
            'authorize' => 'boolean',
            'timeline' => 'boolean',
            'close_won_date' => 'nullable|date',
            'description' => 'nullable|string',
        ]);

        $validated['owner_id'] = Auth::id();

        // jika stage_id tidak di isi, maka set 1 = new
        if (empty($validated['stage_id'])) {
            $validated['stage_id'] = 1; // new
        }

        // Jika close_date tidak di isi, maka set close_date menjadi 3 bulan tanggal sekarang
        if (empty($validated['close_date'])) {
            $validated['close_date'] = now()->addMonths(3)->format('Y-m-d');
        }

        DB::beginTransaction();
        try {
            $opportunity = Opportunity::create($validated);

            Log::record('create_opportunity', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name}", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Opportunity successfully added.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to add opportunity: '.$e->getMessage(),
            ], 500);
        }
    }

    public function fetch($id): JsonResponse
    {
        $opportunity = Opportunity::with(['accountCompany', 'accountContact', 'stage', 'forecast', 'lossReason', 'lead', 'owner', 'endUser'])->findOrFail($id);

        return response()->json(['opportunity' => $opportunity]);
    }

    public function searchCompanies(Request $request): JsonResponse
    {
        $q = $request->get('q', '');
        $companies = AccountCompany::where('status', 'Active')
            ->where('account_name', 'like', "%{$q}%")
            ->limit(20)
            ->get();

        $data = $companies->map(fn ($c) => [
            'id' => $c->id,
            'text' => $c->account_name,
        ]);

        return response()->json(['results' => $data]);
    }

    public function searchContacts(Request $request): JsonResponse
    {
        $q = $request->get('q', '');
        $companyId = $request->get('company_id');

        $query = AccountContact::where('status', 'Active');

         // Jika divisi sales dan bukan manager, filter hanya kontak yang dimiliki oleh user saat ini
        if (strtolower(Auth::user()->division?->division_name) === 'sales' && strtolower(Auth::user()->taskRole?->role_name) !== 'manager') {
            $query->where(function ($q) {
                $q->where('assigned_to_id', Auth::id())
                    ->orWhere('contact_owner_id', Auth::id());
            });
        }

        $query->where(function ($qry) use ($q) {
            $qry->where('full_name', 'like', "%{$q}%");
        });

        if ($companyId) {
            $query->where('account_companies_id', $companyId);
        }

        $contacts = $query->limit(20)->get();

        $data = $contacts->map(fn ($c) => [
            'id' => $c->id,
            'text' => $c->full_name.($c->email ? " ({$c->email})" : ''),
        ]);

        return response()->json(['results' => $data]);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);
        $oldStageName = $opportunity->stage?->stage_name ?? '—';
        $validated = $request->validate([
            'opportunity_name' => 'required|string|max:150',
            'account_companies_id' => 'required|exists:account_companies,id',
            'type' => 'nullable|in:Existing Business,New Business',
            'account_contacts_id' => 'nullable|exists:account_contacts,id',
            'stage_id' => 'nullable|exists:stages,id',
            'probability' => 'nullable|integer|min:0|max:100',
            'forecast_id' => 'nullable|exists:forecasts,id',
            'loss_reasons_id' => 'nullable|exists:loss_reasons,id',
            'quote_ready' => 'boolean',
            'division_id' => 'nullable|exists:divisions,id',
            'source_id' => 'nullable|exists:sources,id',
            'lead_id' => 'nullable|exists:leads,id',
            'next_step' => 'nullable|string',
            'close_date' => 'nullable|date',
            'end_user_id' => 'nullable|exists:account_companies,id',
            'budget' => 'boolean',
            'authorize' => 'boolean',
            'timeline' => 'boolean',
            'close_won_date' => 'nullable|date',
            'description' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {

            $opportunity->update($validated);
            // jika update stage_id berubah, maka log perubahan stage_id
            if ($opportunity->wasChanged('stage_id')) {
                $newStage = Stage::find($opportunity->stage_id);
                Log::record('update_opportunity_stage', "Stage diubah dari {$oldStageName} ke {$newStage?->stage_name}", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);
            }

            //Log::record('update_opportunity', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name}", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Opportunity successfully updated.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update opportunity: '.$e->getMessage(),
            ], 500);
        }
    }

    public function updateNextStep(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $validated = $request->validate([
            'next_step' => 'nullable|string|max:1000',
        ]);

        $opportunity->update([
            'next_step' => ! empty(trim((string) ($validated['next_step'] ?? ''))) ? trim($validated['next_step']) : null,
        ]);

        Log::record('update_next_step', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} memperbarui Next Step", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        return response()->json([
            'success' => true,
            'message' => 'Next Step updated.',
        ]);
    }

    public function moveToInReview(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        if ((int) $opportunity->stage_id !== 2) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya opportunity di stage Proposal & Quote yang bisa pindah ke In Review.',
            ], 422);
        }

        $validated = $request->validate(['budget' => 'required|boolean']);

        if (! (bool) $validated['budget']) {
            return response()->json([
                'success' => false,
                'message' => 'Budget must be checked to move to In Review.',
            ], 422);
        }

        $opportunity->update(['stage_id' => 3, 'budget' => true]);

        Log::record('stage_to_in_review', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} pindah ke stage In Review", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        return response()->json([
            'success' => true,
            'message' => 'Opportunity pindah ke stage In Review.',
        ]);
    }

    public function requestNegotiation(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        if ((int) $opportunity->stage_id !== 3) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya opportunity di stage In Review yang bisa request Negotiation.',
            ], 422);
        }

        $validated = $request->validate([
            'authorize' => 'required|boolean',
            'timeline' => 'required|boolean',
        ]);

        if (! (bool) $validated['authorize'] || ! (bool) $validated['timeline']) {
            return response()->json([
                'success' => false,
                'message' => 'Authorize and Timeline must be checked to request Negotiation.',
            ], 422);
        }

        $isNewRequest = $opportunity->negotiation_status !== 'pending';

        $opportunity->update([
            'authorize' => true,
            'timeline' => true,
            'negotiation_status' => 'pending',
            'negotiation_requested_at' => now(),
        ]);

        Log::record('request_negotiation', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} diminta Negotiation", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        if ($isNewRequest) {
            $this->notifyTransitionApprovers($opportunity, 'negotiation');
        }

        return response()->json([
            'success' => true,
            'message' => $isNewRequest ? 'Permintaan Negotiation dikirim untuk approval.' : 'Permintaan Negotiation diperbarui.',
        ]);
    }

    public function approveNegotiation($id): JsonResponse
    {
        $opportunity = Opportunity::with('owner')->findOrFail($id);

        if ($opportunity->negotiation_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'There is no Negotiation request awaiting approval.',
            ], 422);
        }

        $opportunity->update([
            'stage_id' => 4,
            'negotiation_status' => 'approved',
            'negotiation_approved_by' => Auth::id(),
            'negotiation_approved_at' => now(),
        ]);

        Log::record('approve_negotiation', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} Negotiation disetujui oleh ".Auth::user()->display_name, 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        if ($opportunity->owner && $opportunity->owner_id !== Auth::id()) {
            Notification::create([
                'user_id' => $opportunity->owner_id,
                'type' => 'negotiation_approved',
                'title' => 'Negotiation Disetujui',
                'body' => "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} telah disetujui Negotiation.",
                'notifiable_type' => Opportunity::class,
                'notifiable_id' => $opportunity->id,
                'data' => ['opportunity_id' => $opportunity->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Negotiation disetujui. Opportunity pindah ke stage Negotiation.',
        ]);
    }

    public function requestCloseLoss(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $validated = $request->validate([
            'loss_reasons_id' => 'required|exists:loss_reasons,id',
            'close_loss_note' => 'required|string|max:1000',
        ]);

        $isNewRequest = $opportunity->close_loss_status !== 'pending';

        $opportunity->update([
            'loss_reasons_id' => $validated['loss_reasons_id'],
            'close_loss_note' => $validated['close_loss_note'],
            'close_loss_status' => 'pending',
            'close_loss_requested_at' => now(),
        ]);

        Log::record('request_close_loss', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} diminta Close Loss ({$opportunity->lossReason?->reason_name})", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        if ($isNewRequest) {
            $this->notifyTransitionApprovers($opportunity, 'close_loss');
        }

        return response()->json([
            'success' => true,
            'message' => $isNewRequest ? 'Permintaan Close Loss dikirim untuk approval.' : 'Permintaan Close Loss diperbarui.',
        ]);
    }

    public function approveCloseLoss($id): JsonResponse
    {
        $opportunity = Opportunity::with('owner')->findOrFail($id);

        if ($opportunity->close_loss_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'There is no Close Loss request awaiting approval.',
            ], 422);
        }

        $opportunity->update([
            'stage_id' => 6,
            'close_loss_status' => 'approved',
            'close_loss_approved_by' => Auth::id(),
            'close_loss_approved_at' => now(),
        ]);

        Log::record('approve_close_loss', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} Close Loss disetujui oleh ".Auth::user()->display_name, 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

        if ($opportunity->owner && $opportunity->owner_id !== Auth::id()) {
            Notification::create([
                'user_id' => $opportunity->owner_id,
                'type' => 'close_loss_approved',
                'title' => 'Close Loss Disetujui',
                'body' => "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} telah disetujui Close Loss.",
                'notifiable_type' => Opportunity::class,
                'notifiable_id' => $opportunity->id,
                'data' => ['opportunity_id' => $opportunity->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Close Loss disetujui. Opportunity pindah ke stage Closed Lost.',
        ]);
    }

    private function notifyTransitionApprovers(Opportunity $opportunity, string $type): void
    {
        $titles = [
            'negotiation' => 'Approval Negotiation Diperlukan',
            'close_loss' => 'Approval Close Loss Diperlukan',
        ];

        $title = $titles[$type] ?? 'Approval Diperlukan';

        $approverIds = ModuleAccess::approverUserIds('MOD_OPPORTUNITY_MANAGEMENT', Auth::id());

        $adminIds = User::where('role', 'Admin')->where('id', '!=', Auth::id())->pluck('id');

        $userIds = collect($approverIds)->merge($adminIds)->unique();

        foreach (User::whereIn('id', $userIds)->get() as $approver) {
            Notification::create([
                'user_id' => $approver->id,
                'type' => $type.'_approval_required',
                'title' => $title,
                'body' => "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} menunggu approval.",
                'notifiable_type' => Opportunity::class,
                'notifiable_id' => $opportunity->id,
                'data' => ['opportunity_id' => $opportunity->id],
            ]);
        }
    }

    public function show($id)
    {
        $opportunity = Opportunity::with([
            'accountCompany.segmentation',
            'accountCompany.accountType',
            'accountCompany.businessEntity',
            'accountCompany.businessValue',
            'accountCompany.interactionLevel',
            'accountCompany.typesAccountsCompany',
            'accountContact.jobTitle',
            'accountContact.division',
            'accountContact.contactMethod',
            'accountContact.roleInProject',
            'stage',
            'forecast',
            'lossReason',
            'lead.accountCompany',
            'lead.accountContact',
            'owner',
            'division',
            'source',
            'endUser',
        ])->findOrFail($id);

        $stages = Stage::where('status', 'Active')->get();
        $forecasts = Forecast::where('status', 'Active')->get();
        $lossReasons = LossReason::where('status', 'Active')->get();
        $divisions = Division::where('status', 'Active')->get();
        $handlingGroups = HandlingGroup::whereHas('division', fn ($d) => $d->where('type', 'Internal'))
            ->orderBy('name')->get();
        $sources = Source::where('status', 'Active')->get();
        $users = User::all();
        $accountCompanies = AccountCompany::where('status', 'Active')->orderBy('account_name')->get();
        $accountContacts = AccountContact::where('status', 'Active')->orderBy('full_name')->get();
        $categories = TaskCategory::where('division_id', NULL)->get();
        $categoryHandlerMap = TaskCategory::pluck('use_division_handler', 'id')
            ->map(fn ($v) => (bool) $v);

        return view('opportunity-management.show', compact(
            'opportunity', 'stages', 'forecasts', 'lossReasons', 'divisions',
            'sources', 'users', 'accountCompanies', 'accountContacts', 'categories', 'categoryHandlerMap',
            'handlingGroups'
        ));
    }

    public function destroy($id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        DB::beginTransaction();
        try {
            Log::record('delete_opportunity', "Opportunity #{$opportunity->id}: {$opportunity->opportunity_name} dihapus", 'MOD_OPPORTUNITY_MANAGEMENT', $opportunity);

            $opportunity->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Opportunity successfully deleted.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete opportunity.',
            ], 500);
        }
    }

    public function fetchActivities($id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $activities = $opportunity->activities()
            ->whereNull('reply_to_id')
            ->with([
                'user',
                'attachments',
                'replies.user',
                'replies.attachments',
                'task.proposals',
                'task.quoteConfigurations.division',
                'task.quotations',
                'task.category',
            ])
            ->orderBy('created_at', 'asc')
            ->paginate(20);

        // Sertakan avatar user (icon) di payload aktivitas + balasan.
        foreach ($activities->items() as $activity) {
            $activity->user?->append('avatar_url');
            foreach ($activity->replies as $reply) {
                $reply->user?->append('avatar_url');
            }
        }

        // Aktivitas task (post + lampiran/pdf) tampil sebagai children dari parent
        // opportunity activity yang terhubung ke task tersebut (Activity.task_id).
        $taskIds = collect($activities->items())
            ->pluck('task_id')
            ->filter()
            ->unique()
            ->values();

        if ($taskIds->isNotEmpty()) {
            $grouped = TaskActivity::with(['user', 'attachments'])
                ->whereIn('task_id', $taskIds)
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('task_id');

            foreach ($activities->items() as $activity) {
                if (! $activity->task_id) {
                    continue;
                }

                // Children: TaskActivity (post + lampiran) dari task terkait.
                if (isset($grouped[$activity->task_id])) {
                    $children = $grouped[$activity->task_id]->map(fn ($ta) => [
                        'id' => 'ta-'.$ta->id,
                        'user' => $ta->user
                            ? ['id' => $ta->user->id, 'display_name' => $ta->user->display_name, 'avatar_url' => $ta->user->avatar_url]
                            : ['id' => null, 'display_name' => '—', 'avatar_url' => null],
                        'created_at' => $ta->created_at?->toIso8601String(),
                        'content' => $ta->content ?? '',
                        'attachments' => $ta->attachments->map(fn ($att) => [
                            'attachment_url' => $att->attachment_url,
                            'attachment_name' => $att->attachment_name,
                            'attachment_type' => $att->attachment_type,
                        ])->all(),
                        'from_task' => true,
                        'task_id' => $activity->task_id,
                    ])->all();

                    $activity->setRelation('replies', $activity->replies->concat($children));
                }

                // Badge terkait: proposal ATAU quote, tergantung hasil task.
                $activity->related = $this->relatedDocumentForTask($activity->task);
            }
        }

        return response()->json($activities);
    }

    /**
     * Dokumen terkait sebuah task, dipakai sebagai badge sejajar tag
     * "Created task". Saat task selesai (done), tampilkan PDF final sesuai
     * kategori: quote -> quotation.pdf, proposal -> proposal terakhir di-upload.
     * Sebelum selesai: proposal -> quote configuration -> quotation.
     *
     * @return array{type: string, label: string, url: string}|null
     */
    private function relatedDocumentForTask(?Task $task): ?array
    {
        if (! $task) {
            return null;
        }

        $category = $task->category?->name;
        $isQuote = $category !== null && mb_strtolower($category) === 'quote';
        $isProposal = $category !== null && mb_strtolower($category) === 'proposal';

        // Task selesai: PDF final sesuai hasil yang dibuat task.
        if ($task->status === 'done') {
            if ($isQuote && $task->quotations->isNotEmpty()) {
                $quotation = $task->quotations->sortByDesc('id')->first();

                return [
                    'type' => 'quote_pdf',
                    'label' => 'Quote Penawaran (PDF)',
                    'url' => route('quotation.pdf', $quotation->id),
                ];
            }

            if ($isProposal && $task->proposals->isNotEmpty()) {
                $proposal = $task->proposals->sortByDesc('id')->first();

                return [
                    'type' => 'proposal_pdf',
                    'label' => 'Proposal (PDF) v'.($proposal->version ?? 1),
                    'url' => route('task-planner.proposal-view', [$task->id, $proposal->id]),
                ];
            }
        }

        if ($task->proposals->isNotEmpty()) {
            $proposal = $task->proposals->sortByDesc('version')->first();

            return [
                'type' => 'proposal',
                'label' => 'Proposal v'.$proposal->version,
                'url' => route('task-planner.proposal-view', [$task->id, $proposal->id]),
            ];
        }

        if ($task->quoteConfigurations->isNotEmpty()) {
            $config = $task->quoteConfigurations->sortByDesc('id')->first();
            $division = $config->division?->division_name;
            $routeKey = [
                'Water' => 'water-configuration',
                'Enviro' => 'enviro-configuration',
                'IH' => 'ih-configuration',
                'Gas' => 'gas-configuration',
                'IMS' => 'ims-configuration',
            ][$division] ?? null;

            if ($routeKey) {
                return [
                    'type' => 'quote',
                    'label' => "Quote {$division} #{$config->id}",
                    'url' => route($routeKey.'.show', $config->id),
                ];
            }
        }

        if ($task->quotations->isNotEmpty()) {
            $quotation = $task->quotations->sortByDesc('id')->first();

            return [
                'type' => 'quotation',
                'label' => 'Quotation #'.$quotation->id,
                'url' => route('quotation.show', $quotation->id),
            ];
        }

        return null;
    }

    public function storeActivity(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $mimeRule = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/octet-stream';
        $validated = $request->validate([
            'content' => 'nullable|string|max:5000',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240|mimetypes:'.$mimeRule,
            'reply_to_id' => 'nullable|exists:activities,id',
        ]);

        $hasContent = ! empty($validated['content'] ?? null);
        $hasFiles = $request->hasFile('attachments');

        if (! $hasContent && ! $hasFiles) {
            return response()->json(['message' => 'Content or file attachment required.'], 422);
        }

        $activity = Activity::create([
            'opportunity_id' => $opportunity->id,
            'user_id' => Auth::id(),
            'content' => $validated['content'] ?? '',
            'reply_to_id' => $validated['reply_to_id'] ?? null,
        ]);

        if ($hasFiles) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store('activity-attachments', 'public');
                $mime = $file->getMimeType();
                $activity->attachments()->create([
                    'attachment_path' => $path,
                    'attachment_type' => str_starts_with($mime, 'image/') ? 'image' : 'file',
                    'attachment_name' => $file->getClientOriginalName(),
                ]);
            }
        }

        $activity->load(['user', 'attachments']);

        $mentionedIds = MentionParser::extractMentionedIds($activity->content);
        foreach ($mentionedIds as $uid) {
            if ((int) $uid !== Auth::id()) {
                Notification::create([
                    'user_id' => $uid,
                    'type' => 'mention',
                    'title' => 'You were mentioned by '.Auth::user()->display_name,
                    'body' => Str::limit($activity->content, 120),
                    'notifiable_type' => Activity::class,
                    'notifiable_id' => $activity->id,
                    'data' => ['activity_id' => $activity->id, 'opportunity_id' => $activity->opportunity_id, 'mentioned_by' => Auth::id()],
                ]);
            }
        }

        // Notify parent activity author on reply
        if ($activity->reply_to_id) {
            $parent = Activity::find($activity->reply_to_id);
            if ($parent && $parent->user_id !== Auth::id()) {
                Notification::create([
                    'user_id' => $parent->user_id,
                    'type' => 'mention',
                    'title' => 'Balasan pada aktivitas Anda',
                    'body' => Auth::user()->display_name.' membalas: '.Str::limit($activity->content, 80),
                    'notifiable_type' => Activity::class,
                    'notifiable_id' => $parent->id,
                    'data' => ['activity_id' => $activity->id, 'opportunity_id' => $activity->opportunity_id, 'mentioned_by' => Auth::id()],
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Activity posted.',
            'activity' => $activity,
        ]);
    }

    public function uploadActivityAttachment(Request $request, Activity $activity): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:10240']);

        $file = $request->file('file');
        $path = $file->store('activity-attachments', 'public');

        $attachment = ActivityAttachment::create([
            'activity_id' => $activity->id,
            'attachment_path' => $path,
            'attachment_type' => str_starts_with($file->getMimeType(), 'image/') ? 'image' : 'file',
            'attachment_name' => $file->getClientOriginalName(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'File uploaded.',
            'attachment' => $attachment->append('attachment_url'),
        ]);
    }

    public function destroyActivity(Activity $activity): JsonResponse
    {
        if ($activity->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $activity->attachments()->delete();
        $activity->replies()->delete();
        $activity->delete();

        return response()->json(['success' => true, 'message' => 'Activity deleted.']);
    }

    public function fetchTasks($id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $tasks = Task::where('opportunity_id', $opportunity->id)
            ->with(['creator', 'assignees', 'category'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($tasks);
    }

    public function storeTask(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);

        $validated = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'category_id' => 'required|exists:task_categories,id',
            'handling_group_id' => 'nullable|exists:handling_groups,id',
            'whatsapp_group_id' => 'nullable|exists:whatsapp_groups,id',
            'due_date' => 'required|date',
            'time' => 'nullable|date_format:H:i',
            'assignees' => 'nullable|array',
            'assignees.*' => 'exists:users,id',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240|mimetypes:'.self::ACTIVITY_MIME_RULE,
            'alert_type' => 'nullable|in:none,email,whatsapp,both',
            'alert_target' => 'required|in:personal,group,both',
        ]);

        $category = TaskCategory::findOrFail($validated['category_id']);
        $isLog = str_contains(mb_strtolower($category->name), 'log');

        $validated['creator_id'] = Auth::id();
        $validated['status'] = $isLog ? 'done' : 'todo';
        $validated['opportunity_id'] = $opportunity->id;

        if ($isLog) {
            $validated['due_date'] = now()->toDateString();
            $validated['time'] = null;
            $validated['handling_group_id'] = null;
        }

        $assigneeIds = $isLog ? [] : $request->input('assignees', []);
        $handlingGroupId = $isLog ? null : $request->input('handling_group_id');
        if ($handlingGroupId) {
            $group = HandlingGroup::with('users')->find($handlingGroupId);
            if ($group) {
                $roster = $group->users->pluck('id')->all();
                $assigneeIds = array_values(array_unique(array_merge($assigneeIds, $roster)));
            }
        }

        if (empty($assigneeIds)) {
            $assigneeIds = [Auth::id()];
        }

        $otherAssignees = array_values(array_diff($assigneeIds, [Auth::id()]));
        $validated['requires_approval'] = ! empty($otherAssignees);

        DB::beginTransaction();
        $notifiedAssignees = [];
        try {
            $task = Task::create($validated);
            $task->assignees()->sync($assigneeIds);

            $task->load(['creator', 'category']);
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

            Activity::create([
                'opportunity_id' => $opportunity->id,
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'content' => "📋 Created task: {$task->title}",
            ]);

            // Kategori log: description + file menjadi activity task (child),
            // bukan lampiran parent Activity.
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
                        'attachment_type' => str_starts_with($file->getMimeType(), 'image/') ? 'image' : 'file',
                        'attachment_name' => $file->getClientOriginalName(),
                    ]);
                }
            }

            DB::commit();

            // Kirim WhatsApp SETELAH commit (bukan di dalam transaksi) — panggilan
            // HTTP ke gateway WA lambat & tidak boleh membuat task creation yang
            // sudah berhasil ikut ter-rollback kalau pengiriman gagal.
            app(TaskWhatsAppNotifier::class)->notifyNewTask($task, $notifiedAssignees);

            $task->load(['creator', 'assignees']);

            return response()->json([
                'success' => true,
                'message' => 'Task created.',
                'task' => $task,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to create task: '.$e->getMessage(),
            ], 500);
        }
    }

    public function searchUsers(Request $request): JsonResponse
    {
        $q = $request->get('q', '');
        $users = User::where('username', 'like', "%{$q}%")
            ->orWhere('full_name', 'like', "%{$q}%")
            ->orWhere('email', 'like', "%{$q}%")
            ->limit(10)
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'username' => $u->username,
                'display_name' => $u->display_name,
                'initials' => strtoupper(substr($u->display_name, 0, 2)),
                'avatar_url' => $u->avatar_url,
            ]);

        return response()->json(['results' => $users->toArray()]);
    }

    public function searchLeads(Request $request): JsonResponse
    {
        $q = $request->get('q', '');
        $leads = Lead::with('accountCompany', 'accountContact')
            ->where('lead_title', 'like', "%{$q}%")
            ->limit(10)
            ->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'text' => $l->lead_title.' ('.($l->accountCompany?->account_name ?? 'N/A').')',
            ]);

        return response()->json(['results' => $leads->toArray()]);
    }
}
