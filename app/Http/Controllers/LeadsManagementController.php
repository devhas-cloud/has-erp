<?php

namespace App\Http\Controllers;

use App\Models\AccountCompany;
use App\Models\AccountContact;
use App\Models\AccountType;
use App\Models\Activity;
use App\Models\ActivityAttachment;
use App\Models\BusinessEntity;
use App\Models\BusinessValue;
use App\Models\ContactMethod;
use App\Models\Division;
use App\Models\Forecast;
use App\Models\InteractionLevel;
use App\Models\JobTitle;
use App\Models\Lead;
use App\Models\Log;
use App\Models\Notification;
use App\Models\Opportunity;
use App\Models\RoleInProject;
use App\Models\Segmentation;
use App\Models\Source;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskCategory;
use App\Models\TypesAccountsCompany;
use App\Models\User;
use App\Services\LeadImportService;
use App\Services\MentionParser;
use App\Services\TaskWhatsAppNotifier;
use App\Services\XlsxTemplateGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LeadsManagementController extends Controller
{
    private const ACTIVITY_MIME_RULE = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/octet-stream';

    public function index()
    {
        $jobTitles = JobTitle::where('status', 'Active')->get();
        $divisions = Division::where('status', 'Active')->where('type', 'External')->get();
        $sources = Source::where('status', 'Active')->get();
        $contactMethods = ContactMethod::where('status', 'Active')->get();
        $roleInProjects = RoleInProject::where('status', 'Active')->get();
        $segmentations = Segmentation::where('status', 'Active')->get();
        $accountTypes = AccountType::where('status', 'Active')->get();
        $businessEntities = BusinessEntity::where('status', 'Active')->get();
        $businessValues = BusinessValue::where('status', 'Active')->get();
        $interactionLevels = InteractionLevel::where('status', 'Active')->get();
        $users = User::where('division_id','6' )->get(); // Filter users by division_id = 6 (Sales Division)
        $accountCompanies = AccountCompany::where('status', 'Active')->orderBy('account_name')->get();
        $typesAccountsCompanies = TypesAccountsCompany::where('status', 'Active')->get();
        $user = Auth::user();
        $isSales = strtolower($user->division?->division_name) === 'sales' && strtolower($user->hierarchyRole?->role_name) !== 'manager';

        // Saran autocomplete alamat: gabungan unik nilai billing + shipping
        // dari akun yang sudah dimuat (tanpa query tambahan).
        $suggest = function (string $billing, string $shipping) use ($accountCompanies) {
            return $accountCompanies->pluck($billing)
                ->merge($accountCompanies->pluck($shipping))
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->unique()
                ->sort()
                ->values();
        };
        $accountCities = $suggest('address_billing_city', 'address_shipping_city');
        $accountProvinces = $suggest('address_billing_province', 'address_shipping_province');
        $accountCountries = $suggest('address_billing_country', 'address_shipping_country');

        return view('leads-management.index', compact(
            'jobTitles', 'divisions', 'sources', 'contactMethods',
            'roleInProjects', 'segmentations', 'accountTypes', 'businessEntities',
            'businessValues', 'interactionLevels', 'users', 'accountCompanies',
            'typesAccountsCompanies','isSales',
            'accountCities', 'accountProvinces', 'accountCountries'
        ));
    }

    public function data(Request $request): JsonResponse
    {
        $query = Lead::with(['accountContact', 'accountCompany', 'leadOwner', 'assignedTo']);

        $user = Auth::user();
        $isSales = strtolower($user->division?->division_name) === 'sales' && !str_contains(strtolower($user->hierarchyRole?->role_name ?? ''), 'manager');
        if ($isSales) {
            // Aturan akses lead khusus divisi Sales:
            // - Status != Unqualified → lihat jika lead_owner_id ATAU assigned_to = user login
            // - Status == Unqualified  → lihat HANYA jika lead_owner_id = user login
            $query->where(function ($q) use ($user) {
                $q->where(function ($sub) use ($user) {
                    $sub->where('lead_status', '!=', 'Unqualified')
                        ->where(function ($sub2) use ($user) {
                            $sub2->where('lead_owner_id', $user->id)
                                ->orWhere('assigned_to', $user->id);
                        });
                })
                    ->orWhere(function ($sub) use ($user) {
                        $sub->where('lead_status', 'Unqualified')
                            ->where('lead_owner_id', $user->id);
                    });
            });
        }

        $recordsTotal = (clone $query)->count();

        $filters = $request->validate([
            'created_from' => 'nullable|date_format:Y-m-d',
            'created_to' => 'nullable|date_format:Y-m-d',
            'lead_status' => 'nullable|string|max:50',
        ]);
        if (! empty($filters['created_from'])) {
            $query->whereDate('created_at', '>=', $filters['created_from']);
        }
        if (! empty($filters['created_to'])) {
            $query->whereDate('created_at', '<=', $filters['created_to']);
        }
        if (! empty($filters['lead_status'])) {
            $query->where('lead_status', $filters['lead_status']);
        }

        // Filter toolbar: account, assignee, aktivitas terakhir (dari activity lead).
        if ($request->filled('account')) {
            $query->where('account_companies_id', (int) $request->input('account'));
        }
        if ($request->filled('assigned') && ! $isSales) {
            $request->input('assigned') === 'none'
                ? $query->whereNull('assigned_to')
                : $query->where('assigned_to', (int) $request->input('assigned'));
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
                $q->where('lead_title', 'like', "%{$searchValue}%")
                    ->orWhere('lead_status', 'like', "%{$searchValue}%")
                    ->orWhereHas('accountContact', function ($q) use ($searchValue) {
                        $q->where('full_name', 'like', "%{$searchValue}%")
                            ->orWhere('phone', 'like', "%{$searchValue}%")
                            ->orWhere('mobile', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('accountCompany', function ($q) use ($searchValue) {
                        $q->where('account_name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('leadOwner', function ($q) use ($searchValue) {
                        $q->where('username', 'like', "%{$searchValue}%")
                            ->orWhere('full_name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = $query->count();

        $orderColumnIndex = $request->input('order.0.column', 1);
        $orderDirection = $request->input('order.0.dir', 'desc');

        $columnOrderMap = [
            2 => 'lead_title',
            6 => 'lead_status',
            9 => 'created_at',
        ];

        if (isset($columnOrderMap[$orderColumnIndex])) {
            $query->orderBy($columnOrderMap[$orderColumnIndex], $orderDirection);
        }
        $query->orderBy('created_at', $orderDirection === 'desc' ? 'desc' : 'asc');

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);

        $leads = $query->offset($start)->limit($length)->get();

        $data = [];
        foreach ($leads as $i => $lead) {
            $data[] = [
                'DT_RowIndex' => $start + $i + 1,
                'id' => $lead->id,
                'full_name' => $lead->accountContact?->full_name ?? '—',
                'initials' => strtoupper(substr($lead->accountContact?->full_name ?? '?', 0, 2)),
                'icon' => $lead->accountContact?->icon_url,
                'name_display' => $lead->accountContact?->full_name ?? '—',
                'lead_title' => $lead->lead_title ?? '—',
                'account_name' => $lead->accountCompany?->account_name ?? '—',
                'company_initials' => strtoupper(substr($lead->accountCompany?->account_name ?? '?', 0, 2)),
                'company_icon' => $lead->accountCompany?->icon_url,
                'company_name_display' => $lead->accountCompany?->account_name ?? '—',
                'phone' => $lead->accountContact?->phone ?? '—',
                'mobile' => $lead->accountContact?->mobile ?? '—',
                'status_badge' => $this->renderStatusBadge($lead->lead_status),
                'lead_status' => $lead->lead_status,
                'owner_name' => $lead->leadOwner?->display_name ?? '—',
                'assigned_to_name' => $lead->assignedTo?->display_name ?? '—',
                'created_at' => $lead->created_at?->format('d M Y') ?? '—',
                'created_at_raw' => $lead->created_at?->format('Y-m-d'),
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    private function renderStatusBadge(string $status): string
    {
        $badgeClass = match ($status) {
            'New' => 'status-pending',
            'Approach' => 'status-active',
            'Qualified' => 'status-active',
            'Unqualified' => 'status-inactive',
            'Converted' => 'status-active',

            default => '',
        };

        $style = $status === 'Contacted' ? 'background:var(--info-soft);color:#1e40af;' : '';
        $icon = '';

        return sprintf(
            '<span class="status-badge %s" style="%s">%s%s</span>',
            $badgeClass,
            $style,
            $icon,
            $status
        );
    }

    public function searchCompanies(Request $request): JsonResponse
    {
        $q = $request->get('q', '');
        $companies = AccountCompany::where('account_name', 'like', "%{$q}%")
            ->limit(20)
            ->get();

        $data = $companies->map(fn ($c) => [
            'id' => $c->id,
            'text' => $c->account_name,
            'segmentation_id' => $c->segmentation_id,
            'account_types_id' => $c->account_types_id,
            'types_accounts_companies_id' => $c->types_accounts_companies_id,
            'business_entities_id' => $c->business_entities_id,
            'business_values_id' => $c->business_values_id,
            'interaction_levels_id' => $c->interaction_levels_id,
            'address_billing_street' => $c->address_billing_street,
            'address_billing_city' => $c->address_billing_city,
            'address_billing_province' => $c->address_billing_province,
            'address_billing_postal_code' => $c->address_billing_postal_code,
            'address_billing_country' => $c->address_billing_country,
        ]);

        return response()->json(['results' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $referralId = (int) Source::where('source_name', 'Referral')->value('id');

        $validated = $request->validate([
            'lead_status' => 'required|in:New,Approach,Qualified,Unqualified',
            'salutation' => 'required|in:Ibu,Bapak',
            'full_name' => 'required|string|max:150',
            'email' => 'nullable|email|max:100|unique:account_contacts,email',
            'mobile' => 'nullable|string|max:30|unique:account_contacts,mobile',
            'phone' => 'nullable|string|max:30',
            'job_titles_id' => 'required|exists:job_titles,id',
            'divisions_id' => 'required|exists:divisions,id',
            'source_id' => 'required|exists:sources,id',
            'name_referral' => ['nullable', 'string', 'max:150', Rule::requiredIf((int) $request->source_id === $referralId)],
            'contact_methods_id' => 'nullable|exists:contact_methods,id',
            'role_in_projects_id' => 'nullable|exists:role_in_projects,id',
            'unqualified_reason' => 'nullable|string',
            'closed_date' => 'nullable|date',
            'all_filed_completed' => 'boolean',
            'lead_title' => 'required|string|max:500',
            'company' => 'nullable|string|max:150',
            'segmentation_id' => 'nullable|exists:segmentations,id',
            'account_types_id' => 'nullable|exists:account_types,id',
            'business_entities_id' => 'nullable|exists:business_entities,id',
            'business_values_id' => 'nullable|exists:business_values,id',
            'interaction_levels_id' => 'nullable|exists:interaction_levels,id',
            'address_street' => 'nullable|string',
            'address_city' => 'nullable|string|max:100',
            'address_province' => 'nullable|string|max:100',
            'address_zip' => 'nullable|string|max:10',
            'address_country' => 'nullable|string|max:100',
            'end_user' => 'nullable|integer',
            'types_accounts_companies_id' => 'nullable|exists:types_accounts_companies,id',
            'account_companies_id' => 'nullable|exists:account_companies,id',
            'lead_can_be_contacted' => 'boolean',
            'lead_follow_up_date' => 'required|date',
            'lead_appoinment' => 'boolean',
            'identification' => 'boolean',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        if (! $request->filled('email') && ! $request->filled('mobile')) {
            return response()->json([
                'success' => false,
                'errors' => ['contact' => ['Minimal isi salah satu: Email atau Mobile.']],
            ], 422);
        }

        DB::beginTransaction();
        try {
            if ($request->filled('account_companies_id')) {
                $company = AccountCompany::findOrFail($request->account_companies_id);
            } else {

                if ($request->company) {
                    $company = AccountCompany::create([
                        'account_name' => $request->company ?: ($request->full_name.' - Company'),
                        'segmentation_id' => $request->segmentation_id,
                        'account_types_id' => $request->account_types_id,
                        'types_accounts_companies_id' => $request->types_accounts_companies_id,
                        'business_entities_id' => $request->business_entities_id,
                        'business_values_id' => $request->business_values_id,
                        'interaction_levels_id' => $request->interaction_levels_id,
                        'address_billing_street' => $request->address_street,
                        'address_billing_city' => $request->address_city,
                        'address_billing_province' => $request->address_province,
                        'address_billing_postal_code' => $request->address_zip,
                        'address_billing_country' => $request->address_country,
                        'end_user' => $request->end_user,
                        'phone' => $request->phone,
                        'account_owner_id' => Auth::id(),
                        'status' => 'Inactive',
                    ]);
                } else {
                    $company = null;
                }
            }

            $contact = AccountContact::create([
                'account_companies_id' => $company ? $company->id : null,
                'full_name' => $request->full_name,
                'salutation' => $request->salutation,
                'email' => trim((string) $request->email) ?: null,
                'phone' => $request->phone,
                'mobile' => trim((string) $request->mobile) ?: null,
                'job_titles_id' => $request->job_titles_id,
                'divisions_id' => $request->divisions_id,
                'contact_methods_id' => $request->contact_methods_id,
                'role_in_projects_id' => $request->role_in_projects_id,
                'contact_owner_id' => Auth::id(),
                'lead_status' => $request->lead_status,
                'status' => 'Inactive',
            ]);

            $lead = Lead::create([
                'lead_status' => $request->lead_status,
                'lead_title' => $request->lead_title,
                'account_companies_id' => $company ? $company->id : null,
                'account_contacts_id' => $contact->id,
                'source_id' => $request->source_id,
                'name_referral' => (int) $request->source_id === $referralId ? (trim((string) $request->name_referral) ?: null) : null,
                'unqualified_reason' => $request->unqualified_reason,
                'closed_date' => $request->closed_date,
                'all_filed_completed' => $request->input('all_filed_completed') === '1',
                'lead_owner_id' => Auth::id(),
                'assigned_to' => $request->assigned_to,
                'lead_can_be_contacted' => $request->input('lead_can_be_contacted') === '1',
                'lead_follow_up_date' => $request->lead_follow_up_date,
                'lead_appoinment' => $request->input('lead_appoinment') === '1',
                'identification' => $request->input('identification') === '1',

            ]);

            Log::record('create_lead', "Lead #{$lead->id}: {$lead->lead_title}", 'MOD_LEADS_MANAGEMENT', $lead);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Lead successfully added.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to add lead: '.$e->getMessage(),
            ], 500);
        }
    }

    public function edit($id)
    {
        $lead = Lead::with(['accountContact', 'accountCompany'])->findOrFail($id);

        $jobTitles = JobTitle::where('status', 'Active')->get();
        $divisions = Division::where('status', 'Active')->get();
        $sources = Source::where('status', 'Active')->get();
        $contactMethods = ContactMethod::where('status', 'Active')->get();
        $roleInProjects = RoleInProject::where('status', 'Active')->get();
        $segmentations = Segmentation::where('status', 'Active')->get();
        $accountTypes = AccountType::where('status', 'Active')->get();
        $businessEntities = BusinessEntity::where('status', 'Active')->get();
        $businessValues = BusinessValue::where('status', 'Active')->get();
        $interactionLevels = InteractionLevel::where('status', 'Active')->get();
        $users = User::all();

        return view('leads-management.edit', compact(
            'lead', 'jobTitles', 'divisions', 'sources', 'contactMethods',
            'roleInProjects', 'segmentations', 'accountTypes', 'businessEntities',
            'businessValues', 'interactionLevels', 'users'
        ));
    }

    public function fetch($id): JsonResponse
    {
        $lead = Lead::with(['accountContact', 'accountCompany'])->findOrFail($id);

        return response()->json([
            'lead' => $lead,
            'contact' => $lead->accountContact,
            'company' => $lead->accountCompany,
        ]);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $lead = Lead::findOrFail($id);

        $referralId = (int) Source::where('source_name', 'Referral')->value('id');

        $oldStatus = $lead->lead_status;

        $validated = $request->validate([
            'lead_status' => 'required|in:New,Approach,Qualified,Unqualified',
            'salutation' => 'required|in:Ibu,Bapak',
            'full_name' => 'required|string|max:150',
            'email' => 'nullable|email|max:100|unique:account_contacts,email,'.$lead->account_contacts_id,
            'mobile' => 'nullable|string|max:30|unique:account_contacts,mobile,'.$lead->account_contacts_id,
            'job_titles_id' => 'required|exists:job_titles,id',
            'divisions_id' => 'required|exists:divisions,id',
            'source_id' => 'nullable|exists:sources,id',
            'name_referral' => ['nullable', 'string', 'max:150', Rule::requiredIf((int) $request->source_id === $referralId)],
            'contact_methods_id' => 'nullable|exists:contact_methods,id',
            'role_in_projects_id' => 'nullable|exists:role_in_projects,id',
            'unqualified_reason' => 'nullable|string',
            'closed_date' => 'nullable|date',
            'all_filed_completed' => 'boolean',
            'lead_title' => 'required|string|max:500',
            'company' => 'nullable|string|max:150',
            'segmentation_id' => 'nullable|exists:segmentations,id',
            'account_types_id' => 'nullable|exists:account_types,id',
            'business_entities_id' => 'nullable|exists:business_entities,id',
            'business_values_id' => 'nullable|exists:business_values,id',
            'interaction_levels_id' => 'nullable|exists:interaction_levels,id',
            'address_street' => 'nullable|string',
            'address_city' => 'nullable|string|max:100',
            'address_province' => 'nullable|string|max:100',
            'address_zip' => 'nullable|string|max:10',
            'address_country' => 'nullable|string|max:100',
            'end_user' => 'nullable|integer',
            'account_companies_id' => 'nullable|exists:account_companies,id',
            'lead_can_be_contacted' => 'boolean',
            'lead_follow_up_date' => 'required|date',
            'lead_appoinment' => 'boolean',
            'identification' => 'boolean',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        if (! $request->filled('email') && ! $request->filled('mobile')) {
            return response()->json([
                'success' => false,
                'errors' => ['contact' => ['Minimal isi salah satu: Email atau Mobile.']],
            ], 422);
        }

        DB::beginTransaction();
        try {
            if ($request->filled('account_companies_id')) {
                $company = AccountCompany::findOrFail($request->account_companies_id);
                $lead->accountCompany()->associate($company);
                $lead->save();
            } elseif ($lead->accountCompany) {
                // Lead sudah punya company — perbarui di tempat.
                $company = $lead->accountCompany;
                $company->update([
                    'account_name' => $request->company ?: $company->account_name,
                    'segmentation_id' => $request->segmentation_id,
                    'account_types_id' => $request->account_types_id,
                    'types_accounts_companies_id' => $request->types_accounts_companies_id,
                    'business_entities_id' => $request->business_entities_id,
                    'business_values_id' => $request->business_values_id,
                    'interaction_levels_id' => $request->interaction_levels_id,
                    'address_billing_street' => $request->address_street,
                    'address_billing_city' => $request->address_city,
                    'address_billing_province' => $request->address_province,
                    'address_billing_postal_code' => $request->address_zip,
                    'address_billing_country' => $request->address_country,
                    'end_user' => $request->end_user,
                    'phone' => $request->phone,
                ]);
            } elseif ($request->company) {
                // Lead belum punya company sama sekali, tapi nama company baru diisi — buat baru.
                $company = AccountCompany::create([
                    'account_name' => $request->company,
                    'segmentation_id' => $request->segmentation_id,
                    'account_types_id' => $request->account_types_id,
                    'types_accounts_companies_id' => $request->types_accounts_companies_id,
                    'business_entities_id' => $request->business_entities_id,
                    'business_values_id' => $request->business_values_id,
                    'interaction_levels_id' => $request->interaction_levels_id,
                    'address_billing_street' => $request->address_street,
                    'address_billing_city' => $request->address_city,
                    'address_billing_province' => $request->address_province,
                    'address_billing_postal_code' => $request->address_zip,
                    'address_billing_country' => $request->address_country,
                    'end_user' => $request->end_user,
                    'phone' => $request->phone,
                    'account_owner_id' => Auth::id(),
                    'status' => 'Active',
                ]);
                $lead->accountCompany()->associate($company);
                $lead->save();
            } else {
                // Company memang boleh kosong (mengikuti store()).
                $company = null;
            }

            $lead->accountContact->update([
                'account_companies_id' => $company?->id,
                'full_name' => $request->full_name,
                'salutation' => $request->salutation,
                'email' => trim((string) $request->email) ?: null,
                'phone' => $request->phone,
                'mobile' => trim((string) $request->mobile) ?: null,
                'job_titles_id' => $request->job_titles_id,
                'divisions_id' => $request->divisions_id,
                'contact_methods_id' => $request->contact_methods_id,
                'role_in_projects_id' => $request->role_in_projects_id,
            ]);

            $lead->update([
                'lead_status' => $request->lead_status,
                'lead_title' => $request->lead_title,
                'source_id' => $request->source_id,
                'name_referral' => (int) $request->source_id === $referralId ? (trim((string) $request->name_referral) ?: null) : null,
                'unqualified_reason' => $request->unqualified_reason,
                'closed_date' => $request->closed_date,
                'all_filed_completed' => $request->input('all_filed_completed') === '1',
                'assigned_to' => $request->assigned_to,
                'lead_can_be_contacted' => $request->input('lead_can_be_contacted') === '1',
                'lead_follow_up_date' => $request->lead_follow_up_date,
                'lead_appoinment' => $request->input('lead_appoinment') === '1',
                'identification' => $request->input('identification') === '1',
            ]);

            DB::commit();

            // Log status changes
            $newStatus = $request->lead_status;
            if ($newStatus === 'Qualified' && $oldStatus !== 'Qualified') {
                Log::record('qualified_lead', "Lead #{$lead->id}: {$lead->lead_title} menjadi Qualified", 'MOD_LEADS_MANAGEMENT', $lead);
            } elseif ($newStatus === 'Unqualified' && $oldStatus !== 'Unqualified') {
                Log::record('unqualified_lead', "Lead #{$lead->id}: {$lead->lead_title} menjadi Unqualified", 'MOD_LEADS_MANAGEMENT', $lead);
            } else {
                Log::record('update_lead', "Lead #{$lead->id}: {$lead->lead_title} All fields updated", 'MOD_LEADS_MANAGEMENT', $lead);
            }

            return response()->json([
                'success' => true,
                'message' => 'Lead successfully updated.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update lead: '.$e->getMessage(),
            ], 500);
        }
    }

    public function show($id)
    {
        $lead = Lead::with([
            'accountContact.jobTitle',
            'accountContact.division',
            'accountContact.contactMethod',
            'accountContact.roleInProject',
            'accountCompany.segmentation',
            'accountCompany.accountType',
            'accountCompany.businessEntity',
            'accountCompany.businessValue',
            'accountCompany.interactionLevel',
            'accountCompany.typesAccountsCompany',
            'leadOwner',
            'assignedTo',
            'source',
        ])->findOrFail($id);

        $jobTitles = JobTitle::where('status', 'Active')->get();
        $divisions = Division::where('status', 'Active')->get();
        $sources = Source::where('status', 'Active')->get();
        $contactMethods = ContactMethod::where('status', 'Active')->get();
        $roleInProjects = RoleInProject::where('status', 'Active')->get();
        $segmentations = Segmentation::where('status', 'Active')->get();
        $accountTypes = AccountType::where('status', 'Active')->get();
        $businessEntities = BusinessEntity::where('status', 'Active')->get();
        $businessValues = BusinessValue::where('status', 'Active')->get();
        $interactionLevels = InteractionLevel::where('status', 'Active')->get();
        $users = User::all();
        $accountCompanies = AccountCompany::where('status', 'Active')->orderBy('account_name')->get();
        $typesAccountsCompanies = TypesAccountsCompany::where('status', 'Active')->get();
        $opportunityDivisions = Division::where('type', 'Internal')->where('status', 'Active')->get();
        $categories = TaskCategory::where('division_id', NULL)->get();

        // Saran autocomplete alamat: gabungan unik nilai billing + shipping.
        $suggest = function (string $billing, string $shipping) use ($accountCompanies) {
            return $accountCompanies->pluck($billing)
                ->merge($accountCompanies->pluck($shipping))
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->unique()
                ->sort()
                ->values();
        };
        $accountCities = $suggest('address_billing_city', 'address_shipping_city');
        $accountProvinces = $suggest('address_billing_province', 'address_shipping_province');
        $accountCountries = $suggest('address_billing_country', 'address_shipping_country');

        return view('leads-management.show', compact(
            'lead', 'jobTitles', 'divisions', 'opportunityDivisions', 'sources', 'contactMethods',
            'roleInProjects', 'segmentations', 'accountTypes', 'businessEntities',
            'businessValues', 'interactionLevels', 'users', 'accountCompanies',
            'typesAccountsCompanies', 'categories',
            'accountCities', 'accountProvinces', 'accountCountries'
        ));
    }

    public function markUnqualified(Request $request, $id): JsonResponse
    {
        $lead = Lead::findOrFail($id);

        $validated = $request->validate([
            'unqualified_reason' => 'required|string|max:1000',
        ]);

        $oldStatus = $lead->lead_status;
        $lead->update([
            'lead_status' => 'Unqualified',
            'unqualified_reason' => $validated['unqualified_reason'],
            'closed_date' => now(),
        ]);

        if ($oldStatus !== 'Unqualified') {
            Log::record('unqualified_lead', "Lead #{$lead->id}: {$lead->lead_title} menjadi Unqualified", 'MOD_LEADS_MANAGEMENT', $lead);
        }

        return response()->json([
            'success' => true,
            'message' => 'Lead status changed to Unqualified.',
        ]);
    }

    public function markQualified(Request $request, $id): JsonResponse
    {
        $lead = Lead::with('accountCompany')->findOrFail($id);

        $validated = $request->validate([
            'account_companies_id' => 'nullable|exists:account_companies,id',
            'company' => 'nullable|string|max:150',
            'segmentation_id' => 'required|exists:segmentations,id',
            'account_types_id' => 'nullable|exists:account_types,id',
            'types_accounts_companies_id' => 'required|exists:types_accounts_companies,id',
            'business_entities_id' => 'required|exists:business_entities,id',
            'business_values_id' => 'required|exists:business_values,id',
            'interaction_levels_id' => 'nullable|exists:interaction_levels,id',
            'address_street' => 'required|string',
            'address_city' => 'required|string|max:100',
            'address_province' => 'required|string|max:100',
            'address_zip' => 'required|string|max:10',
            'address_country' => 'required|string|max:100',
            'end_user' => 'nullable|exists:account_companies,id',
        ]);

        DB::beginTransaction();
        try {
            if ($request->filled('account_companies_id')) {
                $company = AccountCompany::findOrFail($request->account_companies_id);
                // No update needed, using existing company
            } else {
                $company = AccountCompany::create([
                    'account_name' => $request->company ?: $lead->lead_title,
                    'segmentation_id' => $request->segmentation_id,
                    'account_types_id' => $request->account_types_id,
                    'types_accounts_companies_id' => $request->types_accounts_companies_id,
                    'business_entities_id' => $request->business_entities_id,
                    'business_values_id' => $request->business_values_id,
                    'interaction_levels_id' => $request->interaction_levels_id,
                    'address_billing_street' => $request->address_street,
                    'address_billing_city' => $request->address_city,
                    'address_billing_province' => $request->address_province,
                    'address_billing_postal_code' => $request->address_zip,
                    'address_billing_country' => $request->address_country,
                    'end_user' => $request->end_user,
                    'account_owner_id' => Auth::id(),
                    'status' => 'Active',
                ]);

            }

            // update contact with the new company ID
            $lead->accountContact->account_companies_id = $company->id;
            $lead->accountContact->save();

            // update lead with the new company ID
            $lead->account_companies_id = $company->id;

            $lead->lead_status = 'Qualified';
            $lead->save();

            // ketika status Qualified maka AccountCompany dan Contact Person akan otomatis menjadi Active ( diakui oleh sistem )
            if ($company->status !== 'Active') {
                $company->status = 'Active';
                $company->save();
            }



            if ($lead->wasChanged('lead_status')) {
                Log::record('qualified_lead', "Lead #{$lead->id}: {$lead->lead_title} menjadi Qualified", 'MOD_LEADS_MANAGEMENT', $lead);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Lead status changed to Qualified.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to qualify lead: '.$e->getMessage(),
            ], 500);
        }
    }

    public function markConverted(Request $request, $id): JsonResponse
    {
        $lead = Lead::with('accountCompany')->findOrFail($id);

        DB::beginTransaction();
        try {
            // 1. Update atau buat AccountCompany jika ada data dikirim
                // if ($request->filled('address_street') || $request->filled('segmentation_id') || $request->filled('account_types_id')) {
                //     if ($lead->accountCompany) {
                //         $lead->accountCompany->update([
                //             'segmentation_id' => $request->segmentation_id,
                //             'account_types_id' => $request->account_types_id,
                //             'types_accounts_companies_id' => $request->types_accounts_companies_id,
                //             'business_entities_id' => $request->business_entities_id,
                //             'business_values_id' => $request->business_values_id,
                //             'interaction_levels_id' => $request->interaction_levels_id,
                //             'address_billing_street' => $request->address_street,
                //             'address_billing_city' => $request->address_city,
                //             'address_billing_province' => $request->address_province,
                //             'address_billing_postal_code' => $request->address_zip,
                //             'address_billing_country' => $request->address_country,
                //             'end_user' => $request->end_user,
                //         ]);
                //     } else {
                //         $company = AccountCompany::create([
                //             'account_name' => $lead->lead_title.' - Company',
                //             'segmentation_id' => $request->segmentation_id,
                //             'account_types_id' => $request->account_types_id,
                //             'types_accounts_companies_id' => $request->types_accounts_companies_id,
                //             'business_entities_id' => $request->business_entities_id,
                //             'business_values_id' => $request->business_values_id,
                //             'interaction_levels_id' => $request->interaction_levels_id,
                //             'address_billing_street' => $request->address_street,
                //             'address_billing_city' => $request->address_city,
                //             'address_billing_province' => $request->address_province,
                //             'address_billing_postal_code' => $request->address_zip,
                //             'address_billing_country' => $request->address_country,
                //             'end_user' => $request->end_user,
                //             'account_owner_id' => Auth::id(),
                //             'status' => 'Active',
                //         ]);
                //         $lead->account_companies_id = $company->id;
                //         $lead->save();
                //     }
                // }

            // 2. Update lead status
            $oldStatus = $lead->lead_status;
            $lead->lead_status = 'Converted';
            $lead->save();

            // 3. Buat Opportunity
            $opportunity = Opportunity::create([
                'lead_id' => $lead->id,
                'opportunity_name' => $request->filled('opportunity_title') ? ucwords($request->opportunity_title) : ucwords($lead->lead_title),
                'account_companies_id' => $lead->account_companies_id,
                'account_contacts_id' => $lead->account_contacts_id,
                'division_id' => $request->filled('division_id')
                    ? $request->integer('division_id')
                    : $lead->accountContact->divisions_id,
                'close_date' => now()->addMonths(3)->format('Y-m-d'),
                'source_id' => $lead->source_id,
                'budget' => $request->boolean('budget'),
                'authorize' => $request->boolean('authorize'),
                'timeline' => $request->boolean('timeline'),
                'probability' => $request->integer('probability'),
                'forecast_id' => $request->forecast_id,
                'owner_id' => Auth::id(),
                'stage_id' => 1, // Assuming stage_id 1 is the initial stage for new opportunities
            ]);

            // ketika status Qualified maka Contact Person akan otomatis menjadi Active ( diakui oleh sistem )
            if ($lead->accountContact->status !== 'Active') {
                $lead->accountContact->status = 'Active';
                $lead->accountContact->save();
            }

            // 4. Log
            if ($oldStatus !== 'Converted') {
                Log::record('converted_lead', "Lead #{$lead->id}: {$lead->lead_title} dikonversi menjadi Opportunity #{$opportunity->id}", 'MOD_LEADS_MANAGEMENT', $lead);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Lead successfully converted to Opportunity.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to convert lead: '.$e->getMessage(),
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        $lead = Lead::with('accountContact')->findOrFail($id);

        DB::beginTransaction();
        try {
            Log::record('delete_lead', "Lead #{$lead->id}: {$lead->lead_title} dihapus", 'MOD_LEADS_MANAGEMENT', $lead);

            $lead->accountContact?->delete();
            $lead->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Lead and contact successfully deleted.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete lead.',
            ], 500);
        }
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $path = $request->file('file')->storeAs('imports', 'leads_'.time().'.csv');

        try {
            $service = new LeadImportService;
            $result = $service->import(
                storage_path('app/private/'.$path),
                Auth::id()
            );

            return response()->json([
                'success' => true,
                'message' => "Import finished: {$result['success']} succeeded, {$result['failed']} failed out of ".($result['success'] + $result['failed']).' row(s).',
                'result' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import failed: '.$e->getMessage(),
            ], 500);
        } finally {
            Storage::delete($path);
        }
    }

    public function downloadTemplate()
    {
        $path = storage_path('app/private/templates/lead_import_template.xlsx');

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $references = LeadImportService::getReferenceData();

        $generator = new XlsxTemplateGenerator;
        $generator->generate($references, $path);

        return response()->download($path, 'Lead_Import_Template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function fetchActivities($id): JsonResponse
    {
        $lead = Lead::findOrFail($id);

        $activities = $lead->activities()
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
        // lead activity yang terhubung ke task tersebut (Activity.task_id).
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
        $lead = Lead::findOrFail($id);

        $mimeRule = self::ACTIVITY_MIME_RULE;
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
            'lead_id' => $lead->id,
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

        // Mention notifications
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
                    'data' => ['activity_id' => $activity->id, 'lead_id' => $activity->lead_id, 'mentioned_by' => Auth::id()],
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
                    'data' => ['activity_id' => $activity->id, 'lead_id' => $activity->lead_id, 'mentioned_by' => Auth::id()],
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
        $request->validate([
            'file' => 'required|file|max:10240',
        ]);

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

    public function fetchLeadTasks($id): JsonResponse
    {
        $lead = Lead::findOrFail($id);

        $tasks = $lead->tasks()
            ->with(['creator', 'assignees', 'category'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($tasks);
    }

    public function storeLeadTask(Request $request, $id): JsonResponse
    {
        $lead = Lead::findOrFail($id);

        $validated = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'category_id' => 'required|exists:task_categories,id',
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

        if ($isLog) {
            $validated['due_date'] = now()->toDateString();
            $validated['time'] = null;
        }

        $assigneeIds = $isLog ? [] : $request->input('assignees', []);

        if (empty($assigneeIds)) {
            $assigneeIds = [Auth::id()];
        }

        $otherAssignees = array_values(array_diff($assigneeIds, [Auth::id()]));
        $validated['requires_approval'] = ! empty($otherAssignees);

        DB::beginTransaction();
        $notifiedAssignees = [];
        try {
            $validated['lead_id'] = $lead->id;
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

            Activity::create([
                'lead_id' => $lead->id,
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'content' => "📋 Created task: {$task->title}",
            ]);

            // Kategori log: description + file menjadi activity task (TaskActivity),
            // bukan lampiran Activity lead. Parent Activity di atas tetap dipakai
            // sebagai jangkar agar activity task muncul di feed lead.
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
}
