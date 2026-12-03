<?php

namespace Tests\Feature;

use App\Models\AccountCompany;
use App\Models\AccountContact;
use App\Models\Currency;
use App\Models\Division;
use App\Models\MasterProduct;
use App\Models\Module;
use App\Models\Opportunity;
use App\Models\QuoteConfiguration;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use App\Models\UserAccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnviroConfigurationApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Division $enviro;

    private Division $other;

    private User $creator;

    private User $enviroColleague;

    private User $otherUser;

    private TaskCategory $quoteCategory;

    private AccountCompany $company;

    private AccountContact $contact;

    private Opportunity $opportunity;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enviro = Division::create([
            'division_name' => 'Enviro',
            'description' => 'Enviro Management',
            'type' => 'Internal',
            'status' => 'Active',
        ]);

        $this->other = Division::create([
            'division_name' => 'Water',
            'description' => 'Water Management',
            'type' => 'Internal',
            'status' => 'Active',
        ]);

        $this->creator = User::create([
            'username' => 'maidin',
            'email' => 'maidin@has.com',
            'password' => bcrypt('secret'),
            'division_id' => $this->enviro->id,
            'role' => 'User',
        ]);

        $this->enviroColleague = User::create([
            'username' => 'riki',
            'email' => 'riki@has.com',
            'password' => bcrypt('secret'),
            'division_id' => $this->enviro->id,
            'role' => 'User',
        ]);

        $this->otherUser = User::create([
            'username' => 'zuri',
            'email' => 'zuri@has.com',
            'password' => bcrypt('secret'),
            'division_id' => $this->other->id,
            'role' => 'User',
        ]);

        $this->sales = User::create([
            'username' => 'tania',
            'email' => 'tania@has.com',
            'password' => bcrypt('secret'),
            'division_id' => $this->other->id,
            'role' => 'User',
        ]);

        $this->quoteCategory = TaskCategory::create([
            'name' => 'Quote',
            'use_division_handler' => true,
        ]);

        $this->company = AccountCompany::create([
            'account_name' => 'Kawasan Industri Gresik',
            'address_billing_street' => 'Jl. Raya Manyar',
            'address_billing_city' => 'Gresik',
            'address_billing_province' => 'Jawa Timur',
            'status' => 'Active',
        ]);

        $this->contact = AccountContact::create([
            'account_companies_id' => $this->company->id,
            'full_name' => 'Risqul',
            'email' => 'risqul@kig.com',
            'mobile' => '081234567890',
        ]);

        $this->opportunity = Opportunity::create([
            'opportunity_name' => 'Enviro Treatment Tuban',
            'account_companies_id' => $this->company->id,
            'account_contacts_id' => $this->contact->id,
            'owner_id' => $this->sales->id,
            'probability' => 70,
        ]);

        $module = Module::create([
            'module_code' => 'MOD_ENVIRO_CONFIGURATION',
            'module_name' => 'Enviro Configuration',
            'route_name' => 'enviro-configuration',
            'group' => 'Quotation',
        ]);

        foreach ([$this->creator, $this->enviroColleague, $this->otherUser] as $user) {
            UserAccessControl::create([
                'user_id' => $user->id,
                'module_id' => $module->id,
                'can_create' => true,
                'can_read' => true,
                'can_update' => true,
                'can_delete' => true,
                'can_approve' => true,
            ]);
        }
    }

    private function createQuoteTask(): Task
    {
        return Task::create([
            'creator_id' => $this->sales->id,
            'category_id' => $this->quoteCategory->id,
            'opportunity_id' => $this->opportunity->id,
            'title' => 'Quote Enviro Treatment',
            'due_date' => '2026-08-20',
            'status' => 'in_progress',
            'alert_type' => 'none',
            'alert_target' => 'personal',
        ]);
    }

    private function createQuotation(User $asUser): QuoteConfiguration
    {
        $task = $this->createQuoteTask();

        $response = $this->actingAs($asUser)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'date' => '2026-08-20',
            'parameter_note' => 'pH, Ammonia, COD, TSS dan Debit',
            'items' => [
                [
                    '_key' => 'new-1',
                    'category' => 'pH',
                    'part_number' => 'E-514-4-075',
                    'description' => 'pH::lyser pro, incl. 7,5 m fixed cable',
                    'qty' => 1,
                ],
            ],
        ]);
        $response->assertOk();

        return QuoteConfiguration::latest('id')->firstOrFail();
    }

    public function test_create_links_to_task_and_opportunity(): void
    {
        $task = $this->createQuoteTask();
        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'pH, Ammonia, COD, TSS dan Debit',
            'items' => [['_key' => 'new-1', 'parent_key' => null, 'item_no' => '', 'description' => 'ammo::lyser pro', 'qty' => 1]],
        ])->assertOk();

        $quotation = QuoteConfiguration::latest('id')->firstOrFail();

        $this->assertSame($task->id, $quotation->task_id);
        $this->assertSame($this->opportunity->id, $quotation->opportunity_id);
        $this->assertSame('draft', $quotation->status);
        $this->assertSame($this->creator->id, $quotation->created_by);
        $this->assertSame($task->due_date->format('Y-m-d'), $quotation->date->format('Y-m-d'));
        $this->assertSame($quotation->id, $quotation->group_id);
        $this->assertSame(1, $quotation->version);
        $this->assertTrue($quotation->is_current);
        $this->assertSame('ammo::lyser pro', $quotation->items()->first()->description);
        $this->assertSame($this->creator->division_id, $quotation->division_id);
        $this->assertSame('Enviro', $quotation->division?->division_name);
    }

    public function test_create_sanitizes_item_description(): void
    {
        $task = $this->createQuoteTask();

        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'pH',
            'items' => [['_key' => 'new-1', 'description' => '<b>pH::lyser</b><script>alert(1)</script>', 'qty' => 1]],
        ])->assertOk();

        $quotation = QuoteConfiguration::latest('id')->firstOrFail();
        $this->assertSame('<b>pH::lyser</b>', $quotation->items()->first()->description);
    }

    public function test_derived_customer_data_from_task(): void
    {
        $quotation = $this->createQuotation($this->creator);

        // location = company name
        $this->assertSame('Kawasan Industri Gresik', $quotation->location);
        // to_name / pic = account contact
        $this->assertSame('Risqul', $quotation->to_name);
        $this->assertSame('Risqul', $quotation->pic_name);
        $this->assertSame('081234567890', $quotation->pic_phone);
        $this->assertSame('risqul@kig.com', $quotation->pic_email);
        // address = company billing address
        $this->assertSame('Jl. Raya Manyar, Gresik, Jawa Timur', $quotation->address);
        // sales = task creator
        $this->assertSame('tania', $quotation->sales_name);
    }

    public function test_fetch_task_returns_derived_data(): void
    {
        $task = $this->createQuoteTask();

        $response = $this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.fetch-task').'?task_id='.$task->id)
            ->assertOk();

        $this->assertSame('Kawasan Industri Gresik', $response->json('data.location'));
        $this->assertSame('Risqul', $response->json('data.pic_name'));
        $this->assertSame('tania', $response->json('data.sales_name'));
        $this->assertSame($this->opportunity->id, $response->json('data.opportunity_id'));
    }

    public function test_creator_from_enviro_division_cannot_approve_own_quotation(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        // Aturan: pembuat tidak bisa approve dokumennya sendiri
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertForbidden();

        $this->assertSame('waiting_approval', $quotation->fresh()->status);
    }

    public function test_other_user_from_same_division_can_approve(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertOk();

        $fresh = $quotation->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame($this->enviroColleague->id, $fresh->final_checked_by);
        $this->assertNotNull($fresh->approved_at);
    }

    public function test_user_from_other_division_cannot_approve(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        $this->actingAs($this->otherUser)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertForbidden();

        $this->assertSame('waiting_approval', $quotation->fresh()->status);
    }

    public function test_admin_can_approve_any_quotation(): void
    {
        $admin = User::create([
            'username' => 'admin',
            'email' => 'admin@has.com',
            'password' => bcrypt('secret'),
            'division_id' => $this->other->id,
            'role' => 'Admin',
        ]);

        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        $this->actingAs($admin)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertOk();

        $this->assertSame('approved', $quotation->fresh()->status);
    }

    public function test_reject_requires_reason_and_same_division_approver(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        // Reject tanpa alasan => error validasi
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.reject', $quotation->id), [])
            ->assertUnprocessable();

        // Reject oleh user divisi lain => forbidden
        $this->actingAs($this->otherUser)
            ->postJson(route('enviro-configuration.reject', $quotation->id), ['approval_note' => 'Harga terlalu tinggi'])
            ->assertForbidden();

        // Reject oleh user satu divisi dengan alasan => sukses
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.reject', $quotation->id), ['approval_note' => 'Harga terlalu tinggi'])
            ->assertOk();

        $fresh = $quotation->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame('Harga terlalu tinggi', $fresh->approval_note);
    }

    public function test_rejected_quotation_can_be_revised_and_resubmitted(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.reject', $quotation->id), ['approval_note' => 'Harga terlalu tinggi'])
            ->assertOk();

        $this->assertSame('rejected', $quotation->fresh()->status);

        // Rejected tidak bisa diedit langsung (harus lewat revisi)
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.edit', $quotation->id))
            ->assertRedirect(route('enviro-configuration.index'));

        // Buat revisi => versi baru (Draft)
        $revisionResponse = $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.revise', $quotation->id))
            ->assertOk();
        $revisionId = $revisionResponse->json('id');
        $revision = QuoteConfiguration::findOrFail($revisionId);

        $this->assertSame($quotation->group_id, $revision->group_id);
        $this->assertSame($quotation->id, $revision->parent_id);
        $this->assertSame(2, $revision->version);
        $this->assertSame('draft', $revision->status);
        $this->assertFalse($revision->is_current);
        $this->assertCount(1, $revision->items);
        $this->assertSame($quotation->items()->first()->description, $revision->items()->first()->description);

        // Versi lama (rejected) tetap sebagai riwayat
        $this->assertSame('rejected', $quotation->fresh()->status);

        // Edit versi revisi, update, lalu submit ulang
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.edit', $revision->id))
            ->assertOk();

        $task = $this->createQuoteTask();
        $this->actingAs($this->creator)
            ->putJson(route('enviro-configuration.update', $revision->id), [
                'task_id' => $task->id,
                'parameter_note' => 'pH, Ammonia',
                'items' => [
                    ['_key' => 'new-1', 'category' => 'pH', 'part_number' => 'E-514-4-075', 'description' => 'pH::lyser pro', 'qty' => 2],
                ],
            ])
            ->assertOk();

        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $revision->id))
            ->assertOk();

        $this->assertSame('waiting_approval', $revision->fresh()->status);
    }

    public function test_approved_quotation_cannot_be_edited_or_deleted(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertOk();

        $this->actingAs($this->creator)
            ->putJson(route('enviro-configuration.update', $quotation->id), [
                'task_id' => $this->createQuoteTask()->id,
                'items' => [['_key' => 'new-1', 'description' => 'x', 'qty' => 1]],
            ])
            ->assertStatus(422);

        $this->actingAs($this->creator)
            ->deleteJson(route('enviro-configuration.destroy', $quotation->id))
            ->assertStatus(422);
    }

    public function test_approved_is_locked_unlocked_and_revised(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.approve', $quotation->id))
            ->assertOk();

        $fresh = $quotation->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertTrue($fresh->is_current);
        $this->assertTrue($fresh->isLocked());

        // Approved terkunci => belum bisa direvisi
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.revise', $quotation->id))
            ->assertStatus(422);

        // Bukan approver tidak bisa buka kunci
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.unlock', $quotation->id))
            ->assertForbidden();

        // Approver buka kunci
        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.unlock', $quotation->id))
            ->assertOk();

        $unlocked = $quotation->fresh();
        $this->assertNotNull($unlocked->unlocked_at);
        $this->assertFalse($unlocked->isLocked());

        // Pembuat buat revisi => versi 2 Draft, items tersalin
        $revisionResponse = $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.revise', $quotation->id))
            ->assertOk();
        $revision = QuoteConfiguration::findOrFail($revisionResponse->json('id'));

        $this->assertSame($quotation->group_id, $revision->group_id);
        $this->assertSame($quotation->id, $revision->parent_id);
        $this->assertSame(2, $revision->version);
        $this->assertSame('draft', $revision->status);
        $this->assertFalse($revision->is_current);
        $this->assertCount(1, $revision->items);
        $this->assertSame($this->creator->division_id, $revision->division_id);

        // Sumber approved menjadi Archived setelah revisi dibuat
        $this->assertSame('archived', $quotation->fresh()->status);
        $this->assertFalse($quotation->fresh()->is_current);
    }

    public function test_revision_approval_makes_new_current_and_old_stays_history(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)->postJson(route('enviro-configuration.submit', $quotation->id))->assertOk();
        $this->actingAs($this->enviroColleague)->postJson(route('enviro-configuration.approve', $quotation->id))->assertOk();
        $this->actingAs($this->enviroColleague)->postJson(route('enviro-configuration.unlock', $quotation->id))->assertOk();

        $rev = $this->actingAs($this->creator)->postJson(route('enviro-configuration.revise', $quotation->id))->json('id');
        $revision = QuoteConfiguration::findOrFail($rev);

        $this->actingAs($this->creator)->postJson(route('enviro-configuration.submit', $revision->id))->assertOk();
        $this->actingAs($this->enviroColleague)->postJson(route('enviro-configuration.approve', $revision->id))->assertOk();

        $revision->refresh();
        $quotation->refresh();

        $this->assertSame('approved', $revision->status);
        $this->assertTrue($revision->is_current);
        $this->assertFalse($quotation->is_current);

        // Versi lama (approved) diarsipkan sebagai riwayat, bukan Approved lagi
        $this->assertSame('archived', $quotation->status);

        // Endpoint versions mengembalikan kedua versi
        $versions = $this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.versions', $revision->id))
            ->assertOk()
            ->json('versions');

        $this->assertCount(2, $versions);
        $this->assertSame(2, $versions[0]['version']);
        $this->assertSame(1, $versions[1]['version']);
        $this->assertTrue($versions[0]['is_current']);
    }

    public function test_reject_allowed_with_can_approve_without_can_create(): void
    {
        UserAccessControl::where('user_id', $this->enviroColleague->id)
            ->first()
            ->update(['can_create' => false]);

        $quotation = $this->createQuotation($this->creator);
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.submit', $quotation->id))
            ->assertOk();

        $this->actingAs($this->enviroColleague)
            ->postJson(route('enviro-configuration.reject', $quotation->id), ['approval_note' => 'Data tidak lengkap'])
            ->assertOk();

        $this->assertSame('rejected', $quotation->fresh()->status);
    }

    public function test_creator_can_view_show_and_print_pages(): void
    {
        $quotation = $this->createQuotation($this->creator);

        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.show', $quotation->id))
            ->assertOk()
            ->assertSee('Configuration '.$quotation->opportunity->opportunity_name)
            ->assertSee('Quote Enviro Treatment');

        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.pdf', $quotation->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=Quote-Configuration-'.$quotation->id.'.pdf');
    }

    public function test_show_honors_back_to_task_parameter(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $taskId = $quotation->task_id;

        // Dengan ?back=task-{id} => tombol "Kembali ke Task" menuju task-planner.show
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.show', ['enviro_configuration' => $quotation->id, 'back' => 'task-'.$taskId]))
            ->assertOk()
            ->assertSee('Back to Task')
            ->assertSee(route('task-planner.show', $taskId));

        // Tanpa back => tombol "Kembali" ke daftar configuration
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.show', $quotation->id))
            ->assertOk()
            ->assertSee('Back')
            ->assertDontSee('Back to Task');
    }

    public function test_create_page_renders_form(): void
    {
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.create'))
            ->assertOk()
            ->assertSee('New Enviro Configuration')
            ->assertSee('Select Quote Task')
            ->assertSee('Product (Part Number)')
            ->assertSee('Select Instrument Parts');
    }

    public function test_create_page_only_lists_incomplete_tasks(): void
    {
        Task::create([
            'creator_id' => $this->sales->id,
            'category_id' => $this->quoteCategory->id,
            'opportunity_id' => $this->opportunity->id,
            'title' => 'Task Done',
            'due_date' => '2026-08-20',
            'status' => 'done',
            'alert_type' => 'none',
            'alert_target' => 'personal',
        ]);

        $this->createQuoteTask();

        $response = $this->actingAs($this->creator)
            ->get(route('enviro-configuration.create'))
            ->assertOk();

        $this->assertStringNotContainsString('Task Done', $response->getContent());
        $this->assertStringContainsString('Enviro Treatment Tuban', $response->getContent());
    }

    public function test_search_products_returns_only_enviro_division_active_products(): void
    {
        MasterProduct::create([
            'name' => 'pH::lyser pro',
            'code' => 'E-514-4-075',
            'brand' => 's::can',
            'category' => 'pH',
            'description' => 'parameter spectro sensor pH',
            'division_id' => $this->enviro->id,
            'selling_price' => 12500000, 'purchase_price' => 6250000,
            'status' => 'Active',
        ]);
        // Produk nama mirip tapi divisi Water (non-Enviro) => tidak boleh tampil
        MasterProduct::create([
            'name' => 'pH::lyser ims',
            'code' => 'E-999-Water',
            'brand' => 's::can',
            'category' => 'pH',
            'division_id' => $this->other->id,
            'selling_price' => 1000, 'purchase_price' => 500,
            'status' => 'Active',
        ]);
        // Produk nonaktif walau divisi Enviro => tidak boleh tampil
        MasterProduct::create([
            'name' => 'Produk Nonaktif',
            'code' => 'X-001',
            'brand' => 'x',
            'division_id' => $this->enviro->id,
            'selling_price' => 1000, 'purchase_price' => 500,
            'status' => 'Inactive',
        ]);

        $response = $this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.search-products', ['draw' => 1, 'search[value]' => 'pH', 'length' => 100]))
            ->assertOk();

        $this->assertSame(1, $response->json('recordsTotal'));
        $this->assertSame(1, $response->json('recordsFiltered'));
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('E-514-4-075', $response->json('data.0.code'));
        $this->assertSame('pH', $response->json('data.0.category'));
        $this->assertSame('parameter spectro sensor pH', $response->json('data.0.description'));

        // Pencarian berdasarkan deskripsi juga harus cocok
        $this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.search-products', ['draw' => 2, 'search[value]' => 'spectro', 'length' => 100]))
            ->assertOk()
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.code', 'E-514-4-075');
    }

    public function test_pd_division_products_can_be_searched_and_stored(): void
    {
        // Selain produk divisi sendiri, produk divisi PD juga boleh dipilih.
        $pd = Division::create(['division_name' => 'PD', 'description' => 'PD Management', 'type' => 'Internal', 'status' => 'Active']);
        $own = MasterProduct::create(['name' => 'Own Sensor', 'code' => 'OWN-001', 'brand' => 'x', 'category' => 'Probe', 'division_id' => $this->enviro->id, 'selling_price' => 1000, 'purchase_price' => 500, 'status' => 'Active']);
        $pdProduct = MasterProduct::create(['name' => 'PD Probe', 'code' => 'PD-001', 'brand' => 'x', 'category' => 'Probe', 'division_id' => $pd->id, 'selling_price' => 2500, 'purchase_price' => 1250, 'status' => 'Active']);
        $water = MasterProduct::create(['name' => 'Water Probe', 'code' => 'WT-001', 'brand' => 'x', 'category' => 'Probe', 'division_id' => $this->other->id, 'selling_price' => 3000, 'purchase_price' => 1500, 'status' => 'Active']);

        $codes = collect($this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.search-products', ['draw' => 1, 'search[value]' => 'Probe', 'length' => 100]))
            ->assertOk()
            ->json('data'))->pluck('code')->sort()->values()->all();
        $this->assertSame(['OWN-001', 'PD-001'], $codes);

        $task = $this->createQuoteTask();
        $item = fn ($key, $product) => ['_key' => $key, 'product_id' => $product->id, 'part_number' => $product->code, 'description' => $product->name, 'qty' => 1];

        // Produk divisi lain (Water) tetap ditolak saat simpan.
        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id, 'parameter_note' => 'Probe', 'items' => [$item('new-1', $water)],
        ])->assertStatus(422);

        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id, 'parameter_note' => 'Probe', 'items' => [$item('new-1', $own), $item('new-2', $pdProduct)],
        ])->assertOk();

        $items = QuoteConfiguration::latest('id')->firstOrFail()->items()->orderBy('sort_order')->get();
        $this->assertSame([$own->id, $pdProduct->id], $items->pluck('product_id')->all());
        $this->assertEquals(2500, $items[1]->selling_price);
    }

    public function test_store_links_items_to_master_products(): void
    {
        $product = MasterProduct::create([
            'name' => 'ammo::lyser pro',
            'code' => 'E-532-pro-075',
            'brand' => 's::can',
            'category' => 'Ammonia',
            'division_id' => $this->enviro->id,
            'selling_price' => 15000000, 'purchase_price' => 7500000,
            'status' => 'Active',
        ]);

        $task = $this->createQuoteTask();

        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'Ammonia',
            'items' => [
                [
                    '_key' => 'new-1',
                    'product_id' => $product->id,
                    'category' => 'Ammonia',
                    'part_number' => 'E-532-pro-075',
                    'description' => 'ammo::lyser pro',
                    'qty' => 1,
                ],
            ],
        ])->assertOk();

        $quotation = QuoteConfiguration::latest('id')->firstOrFail();

        $this->assertSame($product->id, $quotation->items()->first()->product_id);
        $this->assertSame('ammo::lyser pro', $quotation->items()->first()->product->name);
        // Price diambil dari database (master_products) via product_id.
        $this->assertEquals(15000000, $quotation->items()->first()->selling_price);
        // Tanpa master currency -> dianggap base: selling_price_currency = price, currency IDR.
        $this->assertEquals(15000000, $quotation->items()->first()->selling_price_currency);
        $this->assertSame('IDR', $quotation->items()->first()->currency);
    }

    public function test_store_sets_price_from_product_when_qty_positive_else_zero(): void
    {
        $product = MasterProduct::create([
            'name' => 'pH::lyser pro',
            'code' => 'E-514-pro-075',
            'brand' => 'S::CAN',
            'category' => 'pH',
            'division_id' => $this->enviro->id,
            'description' => 'pH sensor',
            'selling_price' => 5000000, 'purchase_price' => 2500000,
            'status' => 'Active',
        ]);

        $task = $this->createQuoteTask();

        // Harga diambil dari DATABASE (master_products) via product_id, bukan dari input user.
        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'pH',
            'items' => [
                ['_key' => 'new-1', 'product_id' => $product->id, 'category' => 'pH', 'description' => 'sensor', 'qty' => 1, 'selling_price' => 12345],
                ['_key' => 'new-2', 'product_id' => $product->id, 'category' => 'pH', 'description' => 'sensor 0', 'qty' => 0, 'selling_price' => 999],
                ['_key' => 'new-3', 'product_id' => null, 'category' => 'pH', 'description' => 'manual', 'qty' => 1],
            ],
        ])->assertOk();

        $quotation = QuoteConfiguration::latest('id')->firstOrFail();
        $rows = $quotation->items()->orderBy('sort_order')->get();

        // qty >= 1 dengan product_id → price dari DB (5000000), abaikan input user 12345.
        $this->assertEquals(5000000, $rows[0]->selling_price);
        // qty 0 → price 0 meski ada product_id.
        $this->assertEquals(0, $rows[1]->selling_price);
        // tanpa product_id → price 0.
        $this->assertEquals(0, $rows[2]->selling_price);
    }

    public function test_store_price_follows_currency_rate(): void
    {
        $base = Currency::create([
            'name' => 'IDR', 'symbol' => 'Rp', 'rate' => 1, 'is_base' => true, 'status' => 'Active',
        ]);
        $usd = Currency::create([
            'name' => 'USD', 'symbol' => '$', 'rate' => 20000, 'is_base' => false, 'status' => 'Active',
        ]);

        $idrProduct = MasterProduct::create([
            'name' => 'Produk IDR',
            'code' => 'WTR-IDR-001',
            'brand' => 's::can',
            'category' => 'pH',
            'division_id' => $this->enviro->id,
            'description' => 'harga dalam base',
            'selling_price' => 5000000, 'purchase_price' => 2500000,
            'currency_id' => $base->id,
            'status' => 'Active',
        ]);

        $usdProduct = MasterProduct::create([
            'name' => 'Produk USD',
            'code' => 'WTR-USD-001',
            'brand' => 's::can',
            'category' => 'pH',
            'division_id' => $this->enviro->id,
            'description' => 'harga dalam USD',
            'selling_price' => 100, 'purchase_price' => 43,
            'currency_id' => $usd->id,
            'status' => 'Active',
        ]);

        $task = $this->createQuoteTask();

        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'pH',
            'items' => [
                ['_key' => 'new-1', 'product_id' => $idrProduct->id, 'description' => 'base', 'qty' => 1],
                ['_key' => 'new-2', 'product_id' => $usdProduct->id, 'description' => 'usd', 'qty' => 2],
                ['_key' => 'new-3', 'product_id' => null, 'description' => 'manual', 'qty' => 1],
            ],
        ])->assertOk();

        $quotation = QuoteConfiguration::latest('id')->firstOrFail();
        $rows = $quotation->items()->orderBy('sort_order')->get();

        // Produk base (IDR) → price = selling_price_currency = 5.000.000, currency IDR.
        $this->assertEquals(5000000, $rows[0]->selling_price);
        $this->assertEquals(5000000, $rows[0]->selling_price_currency);
        $this->assertSame('IDR', $rows[0]->currency);
        // Produk USD (harga beli 43) → harga jual valas 43 / 0.43 = 100 USD, Rupiah = 100 × 20.000 = 2.000.000.
        $this->assertEquals(2000000, $rows[1]->selling_price);
        $this->assertEquals(100, $rows[1]->selling_price_currency);
        $this->assertSame('USD', $rows[1]->currency);
        // Tanpa product_id → harga 0, tanpa mata uang.
        $this->assertEquals(0, $rows[2]->selling_price);
        $this->assertEquals(0, $rows[2]->selling_price_currency);
        $this->assertNull($rows[2]->currency);
    }

    /**
     * Jumlah query simpan item harus tetap berapa pun jumlah item (tidak N+1),
     * termasuk pemasangan parent_id anak.
     */
    public function test_foreign_currency_price_is_not_converted_twice(): void
    {
        // Regresi: master selling_price sudah Rupiah; dulu dikali kurs lagi -> triliunan
        // dan produk bernilai besar gagal disimpan (Numeric value out of range).
        Currency::create(['name' => 'IDR', 'symbol' => 'Rp', 'rate' => 1, 'is_base' => true, 'status' => 'Active']);
        $eur = Currency::create(['name' => 'EUR', 'symbol' => '€', 'rate' => 22000, 'is_base' => false, 'status' => 'Active']);
        $sensor = MasterProduct::create(['name' => 'pH Sensor', 'code' => 'E-514-4-075', 'division_id' => $this->enviro->id, 'currency_id' => $eur->id,
            'purchase_price' => 1013.25, 'selling_price' => 52000000, 'status' => 'Active']);
        $analyzer = MasterProduct::create(['name' => 'Big Analyzer', 'code' => 'BIG-1', 'division_id' => $this->enviro->id, 'currency_id' => $eur->id,
            'purchase_price' => 35550, 'selling_price' => 1819000000, 'status' => 'Active']);

        $task = $this->createQuoteTask();
        $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
            'task_id' => $task->id,
            'parameter_note' => 'pH',
            'items' => [
                ['_key' => 'new-1', 'product_id' => $sensor->id, 'description' => 'sensor', 'qty' => 1],
                ['_key' => 'new-2', 'product_id' => $analyzer->id, 'description' => 'analyzer', 'qty' => 1],
            ],
        ])->assertOk();

        $rows = QuoteConfiguration::latest('id')->firstOrFail()->items()->orderBy('sort_order')->get();
        // 1013.25 / 0.43 = 2,356.40 EUR × 22,000 = 51.8 jt -> dibulatkan 52,000,000.
        $this->assertEquals(52000000, $rows[0]->selling_price);
        $this->assertEquals(2356.40, (float) $rows[0]->selling_price_currency);
        $this->assertSame('EUR', $rows[0]->currency);
        $this->assertEquals(1013.25, (float) $rows[0]->purchase_price_currency);
        // 35,550 / 0.43 × 22,000 ≈ 1.82 M -> tersimpan (dulu × kurs lagi = di luar kolom).
        $this->assertEquals(1819000000, $rows[1]->selling_price);
    }

    public function test_store_items_query_count_does_not_grow_with_item_count(): void
    {
        $product = MasterProduct::create([
            'name' => 'pH::lyser pro',
            'code' => 'E-514-4-075',
            'brand' => 's::can',
            'category' => 'pH',
            'division_id' => $this->enviro->id,
            'selling_price' => 1000, 'purchase_price' => 500,
            'status' => 'Active',
        ]);

        $buildItems = function (int $parents) use ($product) {
            $items = [];
            for ($p = 1; $p <= $parents; $p++) {
                $items[] = ['_key' => "p{$p}", 'category' => 'pH', 'description' => "Parent {$p}", 'qty' => 1];
                $items[] = ['_key' => "p{$p}a", 'parent_key' => "p{$p}", 'product_id' => $product->id, 'description' => "Child {$p}a", 'qty' => 1];
                $items[] = ['_key' => "p{$p}b", 'parent_key' => "p{$p}", 'product_id' => $product->id, 'description' => "Child {$p}b", 'qty' => 2];
            }

            return $items;
        };

        $countQueries = function (array $items) {
            $task = $this->createQuoteTask();
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->actingAs($this->creator)->postJson(route('enviro-configuration.store'), [
                'task_id' => $task->id,
                'parameter_note' => 'pH',
                'items' => $items,
            ])->assertOk();
            $count = count(\DB::getQueryLog());
            \DB::disableQueryLog();

            return $count;
        };

        $small = $countQueries($buildItems(1));   // 3 item
        $large = $countQueries($buildItems(10));  // 30 item

        $this->assertSame($small, $large, "Query simpan bertambah dari {$small} menjadi {$large} saat item bertambah.");

        $config = QuoteConfiguration::latest('id')->firstOrFail();
        $this->assertSame(30, $config->items()->count());
        $this->assertSame(20, $config->items()->whereNotNull('parent_id')->count());
        $this->assertEquals(1000, $config->items()->whereNotNull('parent_id')->first()->selling_price);
    }

    public function test_fetch_template_returns_parent_and_children(): void
    {
        $templateId = $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.template-store'), [
                'name' => 'Template pH',
                'items' => [
                    ['_key' => 'new-1', 'description' => 'Parent pH', 'qty' => 1],
                    ['_key' => 'new-2', 'parent_key' => 'new-1', 'description' => 'Child sensor A', 'qty' => 1],
                    ['_key' => 'new-3', 'parent_key' => 'new-1', 'description' => 'Child sensor B', 'qty' => 1],
                    ['_key' => 'new-4', 'description' => 'Parent NH3', 'qty' => 1],
                ],
            ])->assertOk()
            ->json('id');

        $response = $this->actingAs($this->creator)
            ->getJson(route('enviro-configuration.fetch-template', $templateId))
            ->assertOk()
            ->assertJson(['success' => true]);

        $items = $response->json('items');

        // 4 item (2 parent + 2 children) dikembalikan.
        $this->assertCount(4, $items);

        // Urutan DFS: parent sebelum children-nya.
        $this->assertSame('Parent pH', $items[0]['description']);
        $this->assertSame('Child sensor A', $items[1]['description']);
        $this->assertSame('Child sensor B', $items[2]['description']);
        $this->assertSame('Parent NH3', $items[3]['description']);

        // Root punya parent_key null; children menunjuk parent.
        $this->assertNull($items[0]['parent_key']);
        $this->assertSame($items[0]['_key'], $items[1]['parent_key']);
        $this->assertSame($items[0]['_key'], $items[2]['parent_key']);
        $this->assertNull($items[3]['parent_key']);
    }

    public function test_duplicate_config_same_task_same_division_blocked(): void
    {
        $quotation = $this->createQuotation($this->creator);
        $task = Task::find($quotation->task_id);

        // Task yang sudah punya config divisi ini tidak muncul di dropdown create
        $this->actingAs($this->creator)
            ->get(route('enviro-configuration.create'))
            ->assertOk()
            ->assertDontSee($task->title);

        // Store untuk task yang sama => 422 (tidak dobel)
        $this->actingAs($this->creator)
            ->postJson(route('enviro-configuration.store'), [
                'task_id' => $task->id,
                'parameter_note' => 'pH',
                'items' => [['_key' => 'new-1', 'description' => 'pH::lyser pro', 'qty' => 1]],
            ])
            ->assertStatus(422);

        $this->assertSame(1, QuoteConfiguration::where('task_id', $task->id)->count());
    }
}
