<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\GoodsRequest;
use App\Models\GoodsRequestItem;
use App\Models\Module;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserAccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Notifikasi Purchase Request (GoodsRequest): submit -> can_approve PR satu
 * divisi (tanpa pembuat); approve -> pembuat PR + semua can_create Purchase
 * Order (digabung bila orangnya sama), pelaku tidak menerima.
 */
class PurchaseRequestNotifierTest extends TestCase
{
    use RefreshDatabase;

    private Division $water;

    private User $riki;      // pembuat PR (Water), juga approver & pembuat PO

    private User $maidin;    // approver PR Water

    private User $wisnu;     // approver PR Enviro (divisi lain)

    private User $iin;       // pembuat PO (bukan approver)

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
        $enviro = Division::create(['division_name' => 'Enviro', 'type' => 'Internal', 'status' => 'Active']);
        $admin = Division::create(['division_name' => 'Admin', 'type' => 'Internal', 'status' => 'Active']);

        $pr = Module::create(['module_code' => 'MOD_GOODS_REQUEST', 'module_name' => 'Purchase Request', 'route_name' => 'goods-request', 'icon' => 'x', 'group' => 'Purchasing']);
        $po = Module::create(['module_code' => 'MOD_PURCHASE_ORDER', 'module_name' => 'Purchase Order', 'route_name' => 'purchase-order', 'icon' => 'x', 'group' => 'Purchasing']);

        $this->riki = $this->user('riki', 'Riki', $this->water, '081100000001');
        $this->maidin = $this->user('maidin', 'Maidin', $this->water, '081100000002');
        $this->wisnu = $this->user('wisnu', 'Wisnu', $enviro, '081100000003');
        $this->iin = $this->user('iin', 'Iin', $admin, '081100000004');

        $this->access($this->riki, $pr, ['can_create' => true, 'can_update' => true, 'can_approve' => true]);
        $this->access($this->maidin, $pr, ['can_approve' => true]);
        $this->access($this->wisnu, $pr, ['can_approve' => true]);
        $this->access($this->iin, $pr, []);
        $this->access($this->riki, $po, ['can_create' => true]);
        $this->access($this->iin, $po, ['can_create' => true]);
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
        UserAccessControl::create($flags + ['user_id' => $user->id, 'module_id' => $module->id, 'can_read' => true, 'can_create' => false, 'can_update' => false, 'can_delete' => false, 'can_approve' => false]);
    }

    private function draftRequest(): GoodsRequest
    {
        $gr = GoodsRequest::create([
            'request_number' => GoodsRequest::generateNumber(),
            'purpose' => GoodsRequest::PURPOSE_INTERNAL,
            'division_id' => $this->water->id,
            'status' => GoodsRequest::STATUS_DRAFT,
            'created_by' => $this->riki->id,
        ]);
        GoodsRequestItem::create(['goods_request_id' => $gr->id, 'part_number' => 'PMP-01', 'qty' => 2, 'sort_order' => 1]);

        return $gr;
    }

    private function sent()
    {
        return Http::recorded()->map(fn ($pair) => ['to' => $pair[0]['to'], 'message' => $pair[0]['message']])->values();
    }

    public function test_submit_notifies_same_division_approvers_except_creator(): void
    {
        $gr = $this->draftRequest();

        $this->actingAs($this->riki)->postJson(route('goods-request.submit', $gr->id))->assertOk()
            ->assertJsonPath('message', 'Permintaan barang dikirim untuk approval. 1 approver diberi notifikasi.');

        // Maidin (Water) -> ya; Wisnu (Enviro) & Riki (pembuat) -> tidak.
        $this->assertSame(['6281100000002'], $this->sent()->pluck('to')->all());
        $this->assertStringStartsWith('PURCHASE REQUEST MENUNGGU APPROVAL', $this->sent()[0]['message']);
        $this->assertStringContainsString(route('goods-request.show', $gr->id), $this->sent()[0]['message']);
        $this->assertSame(1, Notification::where('user_id', $this->maidin->id)->where('type', 'goods_request_approval_required')->count());
        $this->assertSame(0, Notification::where('user_id', $this->wisnu->id)->count());
    }

    public function test_submit_without_other_approver_says_so(): void
    {
        UserAccessControl::where('user_id', $this->maidin->id)->update(['can_approve' => false]);
        $gr = $this->draftRequest();

        $this->actingAs($this->riki)->postJson(route('goods-request.submit', $gr->id))->assertOk()
            ->assertJsonPath('message', 'Permintaan barang dikirim untuk approval. Belum ada approver lain di divisi ini yang menerima notifikasi.');
        Http::assertNothingSent();
    }

    public function test_approve_notifies_creator_and_purchase_order_makers(): void
    {
        $gr = $this->draftRequest();
        $gr->update(['status' => GoodsRequest::STATUS_WAITING_APPROVAL]);

        $this->actingAs($this->maidin)->postJson(route('goods-request.approve', $gr->id))->assertOk()->assertJsonPath('approved', true);

        $sent = $this->sent();
        // Riki (pembuat, juga pembuat PO) 1 pesan gabungan; Iin (pembuat PO) pesan siap PO; Maidin pelaku tidak.
        $this->assertEqualsCanonicalizing(['6281100000001', '6281100000004'], $sent->pluck('to')->all());
        $creatorMsg = $sent->firstWhere('to', '6281100000001')['message'];
        $this->assertStringStartsWith('PURCHASE REQUEST DISETUJUI', $creatorMsg);
        $this->assertStringContainsString('disetujui oleh Maidin', $creatorMsg);
        $this->assertStringContainsString('sudah bisa dibuatkan Purchase Order', $creatorMsg);
        $poMsg = $sent->firstWhere('to', '6281100000004')['message'];
        $this->assertStringStartsWith('PURCHASE REQUEST SIAP DIBUATKAN PO', $poMsg);
        $this->assertStringContainsString(route('purchase-order.create'), $poMsg);
        $this->assertSame(0, Notification::where('user_id', $this->maidin->id)->count());
    }

    public function test_creator_self_approve_only_notifies_purchase_order_makers(): void
    {
        $own = $this->draftRequest();
        $own->update(['status' => GoodsRequest::STATUS_WAITING_APPROVAL]);

        $this->actingAs($this->riki)->postJson(route('goods-request.approve', $own->id))->assertOk()->assertJsonPath('approved', true);

        // Riki pelaku (pembuat) tidak menerima; Iin (pembuat PO) tetap menerima.
        $this->assertSame(['6281100000004'], $this->sent()->pluck('to')->all());
    }
}
