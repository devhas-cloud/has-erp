<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\Module;
use App\Models\Notification;
use App\Models\Quotation;
use App\Models\QuoteConfiguration;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use App\Models\UserAccessControl;
use App\Services\QuoteWorkflowNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Notifikasi dokumen Config & Quotation: penerima approval = peserta task yang
 * punya can_approve (config: satu divisi dengan pembuat), tanpa pembuat; semua
 * config Approved -> peserta task ber-can_create MOD_QUOTATION; tanpa approver
 * -> pembuat diberi tahu; quotation tanpa task -> semua approver MOD_QUOTATION.
 * WA selalu personal (tidak ke grup task).
 */
class QuoteWorkflowNotifierTest extends TestCase
{
    use RefreshDatabase;

    private Division $water;

    private User $sales;      // pembuat task

    private User $riki;       // engineer Water, pembuat config

    private User $maidin;     // engineer Water, approver config

    private User $outsider;   // approver config Water, bukan peserta task

    private User $maya;       // admin, approver quotation

    private User $nisa;       // admin, pembuat quotation (can_create)

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.wabaileys.url' => 'https://wa.test',
            'services.wabaileys.api_key' => 'key',
            'services.wabaileys.sender_phone' => '628111',
        ]);
        Http::fake();

        $this->water = Division::create(['division_name' => 'Water', 'type' => 'Internal', 'status' => 'Active']);
        $admin = Division::create(['division_name' => 'Admin', 'type' => 'Internal', 'status' => 'Active']);
        $salesDiv = Division::create(['division_name' => 'Sales', 'type' => 'Internal', 'status' => 'Active']);

        $this->sales = $this->user('zuri', 'Zuri', $salesDiv, '081100000001');
        $this->riki = $this->user('riki', 'Riki', $this->water, '081100000002');
        $this->maidin = $this->user('maidin', 'Maidin', $this->water, '081100000003');
        $this->outsider = $this->user('isandi', 'Isandi', $this->water, '081100000004');
        $this->maya = $this->user('maya', 'Maya', $admin, '081100000005');
        $this->nisa = $this->user('nisa', 'Nisa', $admin, '081100000006');

        $waterModule = Module::create(['module_code' => 'MOD_Water_CONFIGURATION', 'module_name' => 'Water', 'route_name' => 'water-configuration', 'icon' => 'x', 'group' => 'Quote']);
        $quotationModule = Module::create(['module_code' => 'MOD_QUOTATION', 'module_name' => 'Quotation', 'route_name' => 'quotation', 'icon' => 'x', 'group' => 'Quote']);
        foreach ([$this->riki, $this->maidin, $this->outsider] as $u) {
            $this->access($u, $waterModule, ['can_create' => true, 'can_approve' => $u->id !== $this->riki->id]);
        }
        $this->access($this->maya, $quotationModule, ['can_create' => true, 'can_approve' => true]);
        $this->access($this->nisa, $quotationModule, ['can_create' => true, 'can_approve' => false]);

        $category = TaskCategory::create(['name' => 'Quote']);
        $this->task = Task::create([
            'creator_id' => $this->sales->id, 'category_id' => $category->id, 'title' => 'Penawaran WTP',
            'due_date' => '2026-12-10', 'status' => 'in_progress', 'alert_type' => 'none', 'alert_target' => 'personal',
        ]);
        $this->task->assignees()->sync([$this->riki->id, $this->maidin->id, $this->maya->id, $this->nisa->id]);
    }

    private function user(string $username, string $name, Division $division, string $phone): User
    {
        return User::create([
            'username' => $username, 'full_name' => $name, 'email' => $username.'@has.com', 'password' => bcrypt('x'),
            'role' => 'User', 'division_id' => $division->id, 'phone_number' => $phone,
        ]);
    }

    private function access(User $user, Module $module, array $flags): void
    {
        UserAccessControl::create($flags + ['user_id' => $user->id, 'module_id' => $module->id, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_create' => false, 'can_approve' => false]);
    }

    private function config(array $attrs = []): QuoteConfiguration
    {
        return QuoteConfiguration::create($attrs + [
            'division_id' => $this->water->id, 'task_id' => $this->task->id, 'status' => QuoteConfiguration::STATUS_WAITING_APPROVAL,
            'created_by' => $this->riki->id, 'is_current' => true, 'version' => 1,
        ]);
    }

    private function quotation(array $attrs = []): Quotation
    {
        return Quotation::create($attrs + [
            'quotation_number' => 'Q-2611-001', 'task_id' => $this->task->id, 'status' => Quotation::STATUS_WAITING_APPROVAL,
            'created_by' => $this->nisa->id, 'is_current' => true, 'version' => 1,
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, array{to: ?string, group: ?string, message: string}> */
    private function sent()
    {
        return Http::recorded()->map(fn ($pair) => [
            'to' => $pair[0]['to'] ?? null,
            'group' => $pair[0]['groupJid'] ?? null,
            'message' => $pair[0]['message'],
        ])->values();
    }

    public function test_config_submit_goes_to_same_division_approvers_within_the_task_only(): void
    {
        $config = $this->config();

        $this->actingAs($this->riki);
        app(QuoteWorkflowNotifier::class)->configSubmitted($config, 'MOD_Water_CONFIGURATION', 'water-configuration');

        // Maidin (peserta, satu divisi, approver) -> ya; Isandi (approver, bukan peserta) -> tidak; Riki pembuat -> tidak.
        $this->assertSame(['6281100000003'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('QUOTE CONFIGURATION MENUNGGU APPROVAL', $this->sent()[0]['message']);
        $this->assertStringContainsString('Quote Configuration Water v1 dari Riki', $this->sent()[0]['message']);
        $this->assertStringContainsString(route('water-configuration.show', $config->id), $this->sent()[0]['message']);
        $this->assertSame(1, Notification::where('user_id', $this->maidin->id)->where('type', 'quotation_approval_required')->count());
        $this->assertNull($this->sent()->firstWhere('group', '!=', null));
    }

    public function test_no_approver_in_task_notifies_creator(): void
    {
        $this->task->assignees()->sync([$this->riki->id]);
        $config = $this->config();

        $this->actingAs($this->riki);
        app(QuoteWorkflowNotifier::class)->configSubmitted($config, 'MOD_Water_CONFIGURATION', 'water-configuration');

        $this->assertSame(['6281100000002'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('TIDAK ADA APPROVER', $this->sent()[0]['message']);
        $this->assertSame(1, Notification::where('user_id', $this->riki->id)->where('type', 'quotation_no_approver')->count());
    }

    public function test_config_approved_notifies_creator_and_quotation_makers_when_all_configs_approved(): void
    {
        $config = $this->config(['status' => QuoteConfiguration::STATUS_APPROVED]);
        // Masih ada config divisi lain yang belum Approved -> belum "siap".
        $other = $this->config(['division_id' => Division::create(['division_name' => 'IMS', 'type' => 'Internal', 'status' => 'Active'])->id, 'status' => QuoteConfiguration::STATUS_WAITING_APPROVAL]);

        $this->actingAs($this->maidin);
        app(QuoteWorkflowNotifier::class)->configApproved($config, 'water-configuration');
        $this->assertSame(['6281100000002'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('QUOTE CONFIGURATION DISETUJUI', $this->sent()[0]['message']);

        // Semua Approved -> Riki (pembuat) + Maya & Nisa (can_create MOD_QUOTATION); bukan Zuri pembuat task.
        // Maju 2 menit: pesan identik ke Riki dalam 60 dtk dianggap dobel oleh outbox.
        $this->travel(2)->minutes();
        Http::fake();
        $other->update(['status' => QuoteConfiguration::STATUS_APPROVED]);
        app(QuoteWorkflowNotifier::class)->configApproved($config, 'water-configuration');

        $sent = $this->sent();
        $this->assertEqualsCanonicalizing(['6281100000002', '6281100000005', '6281100000006'], $sent->pluck('to')->all());
        $this->assertStringStartsWith('QUOTATION SIAP DIBUAT', $sent->firstWhere('to', '6281100000006')['message']);
        $this->assertStringContainsString(route('task-planner.show', $this->task->id), $sent->firstWhere('to', '6281100000006')['message']);
        $this->assertNull($sent->firstWhere('to', '6281100000001'));

        // Pembuat task tidak dihitung walau punya can_create MOD_QUOTATION.
        $this->travel(2)->minutes();
        Http::fake();
        $this->access($this->sales, Module::where('module_code', 'MOD_QUOTATION')->first(), ['can_create' => true]);
        app(QuoteWorkflowNotifier::class)->configApproved($config->fresh(), 'water-configuration');
        $this->assertNull($this->sent()->firstWhere('to', '6281100000001'));
        $this->assertNotNull($this->sent()->firstWhere('to', '6281100000006'));
    }

    public function test_config_reject_and_unlock_go_to_creator_with_reason(): void
    {
        $config = $this->config();

        $this->actingAs($this->maidin);
        app(QuoteWorkflowNotifier::class)->configRejected($config, 'water-configuration', 'Debit pompa kurang');
        app(QuoteWorkflowNotifier::class)->configUnlocked($config, 'water-configuration');

        $sent = $this->sent();
        $this->assertSame(['6281100000002', '6281100000002'], $sent->pluck('to')->all());
        $this->assertStringStartsWith('QUOTE CONFIGURATION DITOLAK', $sent[0]['message']);
        $this->assertStringContainsString('Alasan: Debit pompa kurang', $sent[0]['message']);
        $this->assertStringStartsWith('QUOTE CONFIGURATION DIBUKA KUNCI', $sent[1]['message']);
    }

    public function test_quotation_submit_goes_to_approvers_within_the_task_and_skips_approver_creator(): void
    {
        $quotation = $this->quotation();

        $this->actingAs($this->nisa);
        app(QuoteWorkflowNotifier::class)->quotationSubmitted($quotation);
        $this->assertSame(['6281100000005'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('QUOTATION MENUNGGU APPROVAL', $this->sent()[0]['message']);

        // Maya (approver) membuat sendiri -> tidak ada approver lain -> Maya diberi tahu.
        Http::fake();
        $own = $this->quotation(['quotation_number' => 'Q-2611-002', 'created_by' => $this->maya->id]);
        $this->actingAs($this->maya);
        app(QuoteWorkflowNotifier::class)->quotationSubmitted($own);
        $this->assertSame(['6281100000005'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('TIDAK ADA APPROVER', $this->sent()[0]['message']);
    }

    public function test_quotation_without_task_goes_to_all_quotation_approvers(): void
    {
        $quotation = $this->quotation(['task_id' => null]);
        $this->task->assignees()->sync([]); // tidak relevan untuk quotation tanpa task

        $this->actingAs($this->nisa);
        app(QuoteWorkflowNotifier::class)->quotationSubmitted($quotation);

        $this->assertSame(['6281100000005'], $this->sent()->pluck('to')->all());
    }

    public function test_quotation_approved_notifies_creator_and_task_creator_and_reject_has_reason(): void
    {
        $quotation = $this->quotation();

        $this->actingAs($this->maya)->postJson(route('quotation.approve', $quotation->id))->assertOk();

        $sent = $this->sent();
        $this->assertEqualsCanonicalizing(['6281100000006', '6281100000001'], $sent->pluck('to')->all());
        $this->assertStringStartsWith('QUOTATION DISETUJUI', $sent[0]['message']);
        $this->assertStringContainsString('Task Quote "Penawaran WTP" sudah bisa diselesaikan', $sent[0]['message']);

        Http::fake();
        $rejected = $this->quotation(['quotation_number' => 'Q-2611-003']);
        $this->actingAs($this->maya)->postJson(route('quotation.reject', $rejected->id), ['approval_note' => 'Harga belum final'])->assertOk();
        $sent = $this->sent();
        $this->assertSame(['6281100000006'], $sent->pluck('to')->all());
        $this->assertStringContainsString('Alasan: Harga belum final', $sent[0]['message']);
    }
}
