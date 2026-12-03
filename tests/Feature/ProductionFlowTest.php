<?php

namespace Tests\Feature;

use App\Models\AccountCompany;
use App\Models\Branch;
use App\Models\DirectPurchase;
use App\Models\Division;
use App\Models\MasterProduct;
use App\Models\MaterialHandover;
use App\Models\MaterialRequest;
use App\Models\Module;
use App\Models\Production;
use App\Models\Project;
use App\Models\Stock;
use App\Models\StockLog;
use App\Models\User;
use App\Models\UserAccessControl;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Support\PayableReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithStock;
use Tests\TestCase;

/**
 * Produksi project: Material Request (1 approver, tanpa draft) -> Serah Terima
 * (stok langsung keluar, biaya project hanya dari stok bebas) -> Material di
 * Produksi per project + branch -> Produksi (material sebagian, SN per SN,
 * barang jadi tidak ber-SN di gudang branch yang sama) -> batal produksi.
 */
class ProductionFlowTest extends TestCase
{
    use InteractsWithStock;
    use RefreshDatabase;

    private Branch $jakarta;

    private Branch $bandung;

    private Warehouse $jktMain;

    private Warehouse $jktFg;

    private Warehouse $bdgWarehouse;

    private User $requester;

    private User $approver;

    private User $bandungUser;

    private Project $project;

    private Project $otherProject;

    private MasterProduct $panel;

    private MasterProduct $cable;

    private MasterProduct $lamp;

    private MasterProduct $cap;

    protected function setUp(): void
    {
        parent::setUp();

        $division = Division::create(['division_name' => 'Ops', 'description' => 'Ops', 'type' => 'Internal', 'status' => 'Active']);
        $this->jakarta = Branch::create(['code' => 'JKT', 'name' => 'HQ Jakarta', 'status' => 'Active']);
        $this->bandung = Branch::create(['code' => 'BDG', 'name' => 'Cabang Bandung', 'status' => 'Active']);
        $this->jktMain = Warehouse::create(['branch_id' => $this->jakarta->id, 'code' => 'J1', 'name' => 'Gudang Jakarta', 'status' => 'Active']);
        $this->jktFg = Warehouse::create(['branch_id' => $this->jakarta->id, 'code' => 'J2', 'name' => 'Gudang Barang Jadi', 'status' => 'Active']);
        $this->bdgWarehouse = Warehouse::create(['branch_id' => $this->bandung->id, 'code' => 'B1', 'name' => 'Gudang Bandung', 'status' => 'Active']);

        $make = fn (string $name, ?Branch $branch) => User::create(['username' => $name, 'email' => $name.'@has.com', 'password' => bcrypt('secret'), 'division_id' => $division->id, 'branch_id' => $branch?->id, 'role' => 'User']);
        $this->requester = $make('produksi', $this->jakarta);
        $this->approver = $make('manager', null);
        $this->bandungUser = $make('bdg', $this->bandung);

        $modules = [
            'material-request' => 'MOD_MATERIAL_REQUEST',
            'material-handover' => 'MOD_MATERIAL_HANDOVER',
            'production' => 'MOD_PRODUCTION',
            'material-return' => 'MOD_MATERIAL_RETURN',
            'direct-purchase' => 'MOD_DIRECT_PURCHASE',
        ];
        foreach ($modules as $route => $code) {
            $module = Module::create(['module_code' => $code, 'module_name' => $code, 'route_name' => $route, 'icon' => 'fa fa-box', 'group' => 'Produksi']);
            foreach ([$this->requester, $this->approver, $this->bandungUser] as $user) {
                UserAccessControl::create([
                    'user_id' => $user->id, 'module_id' => $module->id,
                    'can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => true,
                    'can_approve' => $user->is($this->approver),
                ]);
            }
        }

        $company = AccountCompany::create(['account_name' => 'PT Maju', 'status' => 'Active']);
        $makeProject = fn (string $number, string $status = Project::STATUS_ACTIVE) => Project::create([
            'project_number' => $number, 'project_name' => 'PLTS '.$number, 'company_id' => $company->id,
            'po_number_company' => 'PO-'.$number, 'po_date' => '2026-10-01', 'po_date_received' => '2026-10-02', 'po_due_date' => '2026-12-01',
            'total_sale_amount' => 1, 'net_sale_amount' => 1, 'status' => $status,
        ]);
        $this->project = $makeProject('26110001');
        $this->otherProject = $makeProject('26110002');

        $product = fn (string $code, string $name, bool $material, string $unit) => MasterProduct::create(['code' => $code, 'name' => $name, 'unit' => $unit, 'division_id' => $division->id, 'status' => 'Active', 'is_material' => $material]);
        $this->panel = $product('PNL-1', 'Panel Box', true, 'Unit');
        $this->cable = $product('CBL-1', 'Kabel NYY', true, 'Meter');
        $this->lamp = $product('LMP-1', 'Lampu LED', false, 'Unit');
        $this->cap = $product('CAP-1', 'Cap Lampu', true, 'Pcs');
    }

    private function createMr(array $items, array $extra = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->requester)->postJson(route('material-request.store'), array_merge([
            'project_id' => $this->project->id,
            'branch_id' => $this->jakarta->id,
            'request_date' => '2026-11-17',
            'items' => $items,
        ], $extra));
    }

    private function approvedMr(array $items): MaterialRequest
    {
        $id = $this->createMr($items)->assertOk()->json('id');
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $id))->assertOk();

        return MaterialRequest::with('items')->findOrFail($id);
    }

    private function itemId(MaterialRequest $mr, MasterProduct $product): int
    {
        return $mr->items->firstWhere('master_product_id', $product->id)->id;
    }

    private function handover(MaterialRequest $mr, array $items, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->requester)->postJson(route('material-handover.store'), [
            'material_request_id' => $mr->id,
            'handover_date' => '2026-11-17',
            'received_by_name' => 'Budi Produksi',
            'items' => $items,
        ]);
    }

    /** id baris Material di Produksi untuk satu baris stok asal / SN. */
    private function poolId(MasterProduct $product, ?string $serial = null): int
    {
        return \App\Models\MaterialHandoverItem::whereHas('stock', fn ($q) => $q->where('master_product_id', $product->id)
            ->when($serial, fn ($s) => $s->where('serial_number', $serial)))->value('id');
    }

    private function produce(array $items, array $extra = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->requester)->postJson(route('production.store'), array_merge([
            'project_id' => $this->project->id,
            'branch_id' => $this->jakarta->id,
            'production_date' => '2026-11-18',
            'output_qty' => 1,
            'output_warehouse_id' => $this->jktFg->id,
            'items' => $items,
        ], $extra));
    }

    private function returnMaterial(array $items, array $extra = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->requester)->postJson(route('material-return.store'), array_merge([
            'branch_id' => $this->jakarta->id,
            'return_date' => '2026-11-19',
            'items' => $items,
        ], $extra));
    }

    private function projectStockCost(): float
    {
        return (float) ((new PayableReport)->projectCosts($this->project->id)->first()['stock_allocated'] ?? 0);
    }

    private function stockAllocated(Project $project): float
    {
        return (float) ((new PayableReport)->projectCosts($project->id)->first()['stock_allocated'] ?? 0);
    }

    public function test_full_flow_request_handover_two_productions_and_cancel(): void
    {
        $cableRow = $this->seedStock($this->jktMain->id, $this->cable, 100, ['unit_cost' => 1000, 'unit' => 'Meter'])->first();
        $panelRow = $this->seedStock($this->jktMain->id, $this->panel, 1, ['unit_cost' => 2000000])->first();
        $lamps = $this->seedStock($this->jktMain->id, $this->lamp, 2, ['unit_cost' => 50000], ['SN-L1', 'SN-L2']);
        // Cap lampu sudah milik project (mis. dari PO project) -> tidak dihitung lagi.
        $capRow = $this->seedStock($this->jktMain->id, $this->cap, 1, ['unit_cost' => 10000, 'project_id' => $this->project->id, 'unit' => 'Pcs'])->first();

        // MR tanpa draft: langsung menunggu approval; satuan dari master.
        $response = $this->createMr([
            ['master_product_id' => $this->panel->id, 'qty' => 1],
            ['master_product_id' => $this->cable->id, 'qty' => 50],
            ['master_product_id' => $this->lamp->id, 'qty' => 2],
            ['master_product_id' => $this->cap->id, 'qty' => 1],
        ])->assertOk();
        $mr = MaterialRequest::with('items')->findOrFail($response->json('id'));
        $this->assertSame('MR-26110001', $mr->request_number);
        $this->assertSame(MaterialRequest::STATUS_WAITING_APPROVAL, $mr->status);
        $this->assertSame('Meter', $mr->items->firstWhere('master_product_id', $this->cable->id)->unit);

        // Belum disetujui -> belum bisa diserahkan; pembuat tanpa can_approve tidak bisa menyetujui.
        $this->handover($mr, [['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cableRow->id, 'qty' => 50]])->assertStatus(422);
        $this->actingAs($this->requester)->postJson(route('material-request.approve', $mr->id))->assertForbidden();
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $mr->id))->assertOk();
        $mr->refresh();
        $this->assertTrue($mr->isApproved());

        // Serah terima: sebagian dulu.
        $firstId = $this->handover($mr, [
            ['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cableRow->id, 'qty' => 50],
            ['material_request_item_id' => $this->itemId($mr, $this->panel), 'stock_id' => $panelRow->id, 'qty' => 1],
        ])->assertOk()->json('id');
        $this->assertSame(MaterialRequest::STATUS_APPROVED, $mr->fresh()->status);
        // Masih ada sisa -> detail menawarkan serah terima lanjutan & menampilkan sisanya.
        $this->actingAs($this->requester)->get(route('material-handover.show', $firstId))->assertOk()
            ->assertSee('Another Handover')->assertSee('Open Request Quantities')->assertSee('LMP-1');
        $this->assertEquals(50, $this->stockBalance($this->jktMain->id, $this->cable->id));
        $this->assertEquals(0, $this->stockBalance($this->jktMain->id, $this->cable->id, $this->project->id));
        $this->assertEquals(0, $this->stockBalance($this->jktMain->id, $this->panel->id));

        $id = $this->handover($mr, [
            ['material_request_item_id' => $this->itemId($mr, $this->lamp), 'stock_id' => $lamps[0]->id, 'qty' => 1],
            ['material_request_item_id' => $this->itemId($mr, $this->lamp), 'stock_id' => $lamps[1]->id, 'qty' => 1],
            ['material_request_item_id' => $this->itemId($mr, $this->cap), 'stock_id' => $capRow->id, 'qty' => 1],
        ])->assertOk()->json('id');
        $this->assertSame('MH-26110002', MaterialHandover::findOrFail($id)->handover_number);
        // Semua diserahkan -> Selesai otomatis.
        $this->assertSame(MaterialRequest::STATUS_COMPLETED, $mr->fresh()->status);

        // Biaya project: stok bebas yang diserahkan saja (cap sudah milik project).
        $this->assertEqualsWithDelta(50 * 1000 + 2000000 + 2 * 50000, $this->projectStockCost(), 0.01);
        $this->assertSame(0, StockLog::where('type', StockLog::TYPE_ALLOCATE)->where('stock_id', $capRow->id)->count());
        $this->assertSame(StockLog::REF_MATERIAL_HANDOVER_ITEM, StockLog::where('stock_id', $capRow->id)->where('type', StockLog::TYPE_OUT)->value('ref_type'));

        // Produksi 1: Panel + Lampu SN-L1 + Kabel 30 -> produk baru.
        $this->produce([
            ['material_handover_item_id' => $this->poolId($this->panel), 'qty' => 1],
            ['material_handover_item_id' => $this->poolId($this->lamp, 'SN-L1'), 'qty' => 1],
            ['material_handover_item_id' => $this->poolId($this->cable), 'qty' => 30],
        ], ['new_product' => ['code' => 'FG-PL', 'name' => 'Panel Lampu', 'unit' => 'Set']])->assertOk();

        $fg = MasterProduct::where('code', 'FG-PL')->firstOrFail();
        $this->assertTrue($fg->isMaterial());
        $first = Production::where('output_product_id', $fg->id)->firstOrFail();
        $this->assertSame('MO-26110001', $first->production_number);
        $fgStock = $first->outputStock;
        $this->assertSame($this->project->id, $fgStock->project_id);
        $this->assertSame($this->jktFg->id, $fgStock->warehouse_id);
        $this->assertSame('Set', $fgStock->unit);
        $this->assertEqualsWithDelta(2000000 + 50000 + 30000, $fgStock->unit_cost, 0.01);
        $this->assertSame(StockLog::REF_PRODUCTION, StockLog::where('stock_id', $fgStock->id)->value('ref_type'));

        // Produksi 2: Lampu SN-L2 + Cap + Kabel 20 -> produk master yang sudah ada.
        $complete = MasterProduct::create(['code' => 'FG-LL', 'name' => 'Lampu Lengkap', 'unit' => 'Unit', 'status' => 'Active', 'is_material' => true]);
        $this->produce([
            ['material_handover_item_id' => $this->poolId($this->lamp, 'SN-L2'), 'qty' => 1],
            ['material_handover_item_id' => $this->poolId($this->cap), 'qty' => 1],
            ['material_handover_item_id' => $this->poolId($this->cable), 'qty' => 20],
        ], ['output_product_id' => $complete->id, 'output_qty' => 2])->assertOk();
        $second = Production::where('output_product_id', $complete->id)->firstOrFail();
        $this->assertEqualsWithDelta((50000 + 10000 + 20000) / 2, $second->outputStock->unit_cost, 0.01);

        // Produksi tidak menambah biaya project.
        $this->assertEqualsWithDelta(50 * 1000 + 2000000 + 2 * 50000, $this->projectStockCost(), 0.01);

        // Material sudah habis.
        $this->produce([['material_handover_item_id' => $this->poolId($this->cable), 'qty' => 1]], ['output_product_id' => $complete->id])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);

        // Batal produksi: butuh can_approve; material kembali menjadi sisa.
        $this->actingAs($this->requester)->postJson(route('production.void', $second->id), ['reason' => 'salah rakit'])->assertForbidden();
        $this->actingAs($this->approver)->postJson(route('production.void', $second->id), ['reason' => 'salah rakit'])->assertOk();
        $second->refresh();
        $this->assertSame(Production::STATUS_CANCELLED, $second->status);
        $this->assertEquals(0, $this->stockBalance($this->jktFg->id, $complete->id, $this->project->id));
        $cablePool = \App\Models\MaterialHandoverItem::findOrFail($this->poolId($this->cable));
        $this->assertEqualsWithDelta(20, $cablePool->remainingQty(), 0.0001);

        // Barang jadi yang sudah dipakai tidak bisa dibatalkan.
        app(StockService::class)->take($fgStock->fresh(), 1, StockLog::TYPE_OUT, ['note' => 'DO test']);
        $this->actingAs($this->approver)->postJson(route('production.void', $first->id), ['reason' => 'x'])->assertStatus(422);

        // Halaman.
        foreach (['material-request', 'material-handover', 'production'] as $module) {
            $this->actingAs($this->requester)->get(route($module.'.index'))->assertOk();
            $this->actingAs($this->requester)->getJson(route($module.'.data'))->assertOk();
            $this->actingAs($this->requester)->get(route($module.'.create'))->assertOk();
        }
        $this->actingAs($this->requester)->get(route('material-request.show', $mr->id))->assertOk()->assertSee('MH-26110002');
        $this->actingAs($this->requester)->get(route('material-handover.show', $id))->assertOk()->assertSee('SN-L2')
            ->assertSee('Budi Produksi')->assertSee('Print Handover Slip');
        $this->actingAs($this->requester)->get(route('material-handover.pdf', $id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->requester)->get(route('production.show', $first->id))->assertOk()->assertSee('SN-L1');
        $this->actingAs($this->requester)->get(route('production.show', $second->id))->assertOk()->assertSee('salah rakit');
    }

    public function test_material_request_list_counts_status_orders_pending_first_and_shows_composition(): void
    {
        $approved = $this->approvedMr([['master_product_id' => $this->panel->id, 'qty' => 1]]);
        $pendingId = $this->createMr([
            ['master_product_id' => $this->cable->id, 'qty' => 10],
            ['master_product_id' => $this->cap->id, 'qty' => 2],
            ['master_product_id' => $this->lamp->id, 'qty' => 1],
        ])->assertOk()->json('id');

        // Yang menunggu approval tampil lebih dulu walau dibuat lebih dulu / belakangan.
        $res = $this->actingAs($this->approver)->getJson(route('material-request.data', ['draw' => 1]))->assertOk();
        $this->assertSame($pendingId, $res->json('data.0.id'));
        $this->assertSame($approved->id, $res->json('data.1.id'));
        $this->assertSame(1, $res->json('status_counts.waiting_approval'));
        $this->assertSame(1, $res->json('status_counts.approved'));
        $this->assertSame(2, $res->json('data.0.material_count'));
        $this->assertSame(1, $res->json('data.0.serial_count'));

        // Filter status: jumlah per status tetap utuh (dihitung sebelum filter status).
        $res = $this->actingAs($this->approver)->getJson(route('material-request.data', ['draw' => 2, 'status' => 'approved']))->assertOk();
        $this->assertSame(1, $res->json('recordsFiltered'));
        $this->assertSame($approved->id, $res->json('data.0.id'));
        $this->assertSame(1, $res->json('status_counts.waiting_approval'));

        // Detail: satu aksi utama per kondisi, aksi sekunder di menu More, tombol cetak PDF.
        $this->actingAs($this->approver)->get(route('material-request.show', $pendingId))->assertOk()
            ->assertSee('Approve')->assertSee('Waiting for your decision')->assertSee('Print PDF');
        $this->actingAs($this->requester)->get(route('material-request.show', $pendingId))->assertOk()
            ->assertSee('More')->assertDontSee('Waiting for your decision');

        // Cetak PDF: hanya MR yang terlihat oleh user (branch lain 404).
        $this->actingAs($this->requester)->get(route('material-request.pdf', $pendingId))->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->bandungUser)->get(route('material-request.pdf', $pendingId))->assertNotFound();
    }

    public function test_material_request_pdf_lists_requested_qty_and_approval_signatures(): void
    {
        $this->panel->update(['purchase_price' => 150000]);
        $mr = $this->approvedMr([
            ['master_product_id' => $this->panel->id, 'qty' => 2],
            ['master_product_id' => $this->cable->id, 'qty' => 10],
        ]);

        // Tangkap HTML view PDF (isi PDF terkompresi).
        $captured = [];
        $fake = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $fake->shouldReceive('setPaper')->andReturnSelf();
        $fake->shouldReceive('stream')->andReturn(response('pdf'));
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use (&$captured, $fake) {
            $captured[] = view($view, $data)->render();

            return $fake;
        });

        $this->actingAs($this->requester)->get(route('material-request.pdf', $mr->id))->assertOk();
        $html = $captured[0];

        // Kolom: No, Code, Product, Request (qty + satuan); tanpa harga beli.
        foreach (['<th style="width:6%">No</th>', '>Code</th>', '>Product</th>', '>Request</th>', 'PNL-1', 'CBL-1', '10 Meter'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['Purchase Price', 'Handed Over', 'Open Qty', '150,000'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }

        // Persetujuan: Diajukan (pembuat), Mengetahui (approver MR), 3 pejabat tetap.
        foreach (['Diajukan oleh,', 'Mengetahui,', 'Disetujui oleh,', 'Di periksa oleh,', 'Persetujuan akhir,',
            $this->requester->display_name, $this->approver->display_name, 'Suraya', 'Bambang Slamet Setiadi', 'Limaran Madu Ratri'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_material_request_notifications_route_to_approver_warehouse_purchasing_and_creator(): void
    {
        $notes = fn (User $user) => \App\Models\Notification::where('user_id', $user->id)->orderBy('id')->get();

        // 1 Diajukan -> approver (tanpa branch = semua branch); pembuat & user branch lain tidak.
        $id = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 50], ['master_product_id' => $this->cap->id, 'qty' => 2]])->assertOk()->json('id');
        $this->assertSame(['material_request_approval_required'], $notes($this->approver)->pluck('type')->all());
        $this->assertCount(0, $notes($this->requester));
        $this->assertCount(0, $notes($this->bandungUser));

        // 3 Ditolak -> pembuat, link perbaiki.
        $this->actingAs($this->approver)->postJson(route('material-request.reject', $id), ['reason' => 'qty kurang jelas'])->assertOk();
        $rejected = $notes($this->requester)->last();
        $this->assertSame('material_request_rejected', $rejected->type);
        $this->assertStringContainsString('qty kurang jelas', $rejected->body);
        $this->assertSame(route('material-request.edit', $id), $rejected->data['url']);

        // Diajukan ulang -> approver lagi.
        $this->actingAs($this->requester)->putJson(route('material-request.update', $id), [
            'project_id' => $this->project->id, 'branch_id' => $this->jakarta->id, 'request_date' => '2026-11-17',
            'items' => [['master_product_id' => $this->cable->id, 'qty' => 50], ['master_product_id' => $this->cap->id, 'qty' => 2]],
        ])->assertOk();
        $this->assertSame('Material Request Diajukan Ulang', $notes($this->approver)->last()->title);

        // Stok kabel cukup, cap kurang -> pembelian diberi tahu hanya untuk cap.
        $this->seedStock($this->jktMain->id, $this->cable, 60);
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $id))->assertOk();

        // 2a Gudang branch MR (pembuat juga pemegang handover -> 1 pesan gabungan, link handover).
        $toCreator = $notes($this->requester)->last();
        $this->assertSame('material_request_ready_for_handover', $toCreator->type);
        $this->assertSame(1, $notes($this->requester)->whereIn('type', ['material_request_ready_for_handover', 'material_request_needs_purchase', 'material_request_approved'])->count());
        $this->assertStringContainsString('perlu dibeli', $toCreator->body);
        // 2b Pembelian (user branch lain tetap dapat; Direct Purchase lintas branch) -> link PDF MR via modul DP.
        $toPurchasing = $notes($this->bandungUser)->last();
        $this->assertSame('material_request_needs_purchase', $toPurchasing->type);
        $this->assertSame(route('direct-purchase.material-request-pdf', $id), $toPurchasing->data['url']);
        $this->assertStringContainsString('1 material', $toPurchasing->body);
        // Approver (pelaku) tidak menerima notif persetujuannya sendiri.
        $this->assertNotContains('material_request_ready_for_handover', $notes($this->approver)->pluck('type')->all());

        $shortages = app(\App\Services\MaterialRequestNotifier::class)->shortages(MaterialRequest::findOrFail($id));
        $this->assertSame(['CAP-1'], $shortages->pluck('code')->all());

        // PDF lewat modul Direct Purchase bisa dibuka user branch lain; lewat modul MR tidak.
        $this->actingAs($this->bandungUser)->get(route('direct-purchase.material-request-pdf', $id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->bandungUser)->get(route('material-request.pdf', $id))->assertNotFound();

        // Stok cukup semua -> pembelian TIDAK diberi tahu.
        $this->seedStock($this->jktMain->id, $this->lamp, 5, [], ['SN-A', 'SN-B', 'SN-C', 'SN-D', 'SN-E']);
        $before = $notes($this->bandungUser)->count();
        $this->approvedMr([['master_product_id' => $this->lamp->id, 'qty' => 2]]);
        $this->assertSame($before, $notes($this->bandungUser)->count());
    }

    public function test_handover_cost_is_frozen_when_material_balance_cost_changes(): void
    {
        $cableRow = $this->seedStock($this->jktMain->id, $this->cable, 10, ['unit_cost' => 5000, 'unit' => 'Meter'])->first();
        $mr = $this->approvedMr([['master_product_id' => $this->cable->id, 'qty' => 4]]);
        $this->handover($mr, [['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cableRow->id, 'qty' => 4]])->assertOk();

        // Barang masuk dengan harga lain mengubah harga rata-rata saldo bebas & saldo project.
        $this->seedStock($this->jktMain->id, $this->cable, 10, ['unit_cost' => 11000])->first();
        $this->seedStock($this->jktMain->id, $this->cable, 2, ['unit_cost' => 20000, 'project_id' => $this->project->id]);
        $this->assertEquals(round((6 * 5000 + 10 * 11000) / 16, 4), $cableRow->fresh()->unit_cost);

        // Harga material di produksi tetap harga saat diserahkan.
        $item = \App\Models\MaterialHandoverItem::firstOrFail();
        $this->assertEquals(5000, $item->unitCost());
        $this->assertEquals(20000, $item->value());
    }

    public function test_material_request_rules_reject_resubmit_close_and_branch_visibility(): void
    {
        // Project tidak aktif & qty pecahan untuk barang ber-SN ditolak.
        $inactive = Project::create(array_merge($this->project->only(['company_id', 'po_date', 'po_date_received', 'po_due_date', 'total_sale_amount', 'net_sale_amount']), [
            'project_number' => '26110009', 'project_name' => 'Selesai', 'po_number_company' => 'PO-9', 'status' => Project::STATUS_COMPLETED,
        ]));
        $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 5]], ['project_id' => $inactive->id])->assertStatus(422);
        $this->createMr([['master_product_id' => $this->lamp->id, 'qty' => 1.5]])->assertStatus(422);
        // User ber-branch tidak bisa membuat MR untuk branch lain.
        $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 5]], ['branch_id' => $this->bandung->id])->assertStatus(422);

        $id = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 5]])->assertOk()->json('id');

        // Branch lain tidak melihat MR ini.
        $this->actingAs($this->bandungUser)->get(route('material-request.show', $id))->assertNotFound();

        // Ditolak -> diperbaiki -> otomatis diajukan ulang.
        $this->actingAs($this->approver)->postJson(route('material-request.reject', $id), [])->assertStatus(422);
        $this->actingAs($this->approver)->postJson(route('material-request.reject', $id), ['reason' => 'qty kurang'])->assertOk();
        $this->assertSame(MaterialRequest::STATUS_REJECTED, MaterialRequest::find($id)->status);
        $this->actingAs($this->requester)->putJson(route('material-request.update', $id), [
            'project_id' => $this->project->id, 'branch_id' => $this->jakarta->id, 'request_date' => '2026-11-17',
            'items' => [['master_product_id' => $this->cable->id, 'qty' => 10]],
        ])->assertOk();
        $mr = MaterialRequest::with('items')->find($id);
        $this->assertSame(MaterialRequest::STATUS_WAITING_APPROVAL, $mr->status);
        $this->assertNull($mr->reject_reason);
        $this->assertEquals(10, $mr->items->first()->qty);

        // Disetujui -> tidak bisa diubah / dihapus; bisa ditutup.
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $id))->assertOk();
        $this->actingAs($this->requester)->deleteJson(route('material-request.destroy', $id))->assertStatus(422);
        $this->actingAs($this->requester)->patchJson(route('material-request.close', $id))->assertOk();
        $this->assertSame(MaterialRequest::STATUS_COMPLETED, MaterialRequest::find($id)->status);

        // Menunggu approval boleh dihapus pembuat.
        $other = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 1]])->json('id');
        $this->actingAs($this->requester)->deleteJson(route('material-request.destroy', $other))->assertOk();
        $this->assertNull(MaterialRequest::find($other));
    }

    public function test_handover_rules(): void
    {
        $mr = $this->approvedMr([
            ['master_product_id' => $this->cable->id, 'qty' => 10],
            ['master_product_id' => $this->lamp->id, 'qty' => 1],
        ]);
        $cableItem = $this->itemId($mr, $this->cable);
        $lampItem = $this->itemId($mr, $this->lamp);

        $bdgCable = $this->seedStock($this->bdgWarehouse->id, $this->cable, 50)->first();
        $otherProjectCable = $this->seedStock($this->jktMain->id, $this->cable, 50, ['project_id' => $this->otherProject->id])->first();
        $freeCable = $this->seedStock($this->jktMain->id, $this->cable, 50)->first();
        $noSnLamp = $this->seedStock($this->jktMain->id, $this->lamp, 1)->first();

        // Gudang branch lain, stok project lain, unit tanpa SN, qty melebihi sisa, produk lain.
        $this->handover($mr, [['material_request_item_id' => $cableItem, 'stock_id' => $bdgCable->id, 'qty' => 5]])->assertStatus(422);
        $this->handover($mr, [['material_request_item_id' => $cableItem, 'stock_id' => $otherProjectCable->id, 'qty' => 5]])->assertStatus(422);
        $this->handover($mr, [['material_request_item_id' => $lampItem, 'stock_id' => $noSnLamp->id, 'qty' => 1]])->assertStatus(422);
        $this->handover($mr, [['material_request_item_id' => $cableItem, 'stock_id' => $freeCable->id, 'qty' => 11]])->assertStatus(422);
        $this->handover($mr, [['material_request_item_id' => $lampItem, 'stock_id' => $freeCable->id, 'qty' => 1]])->assertStatus(422);
        // User branch lain tidak bisa menyerahkan.
        $this->handover($mr, [['material_request_item_id' => $cableItem, 'stock_id' => $freeCable->id, 'qty' => 5]], $this->bandungUser)->assertNotFound();

        $this->assertSame(0, MaterialHandover::count());
        $this->assertEquals(50, $this->stockBalance($this->jktMain->id, $this->cable->id));

        // Penerima wajib diisi.
        $this->actingAs($this->requester)->postJson(route('material-handover.store'), [
            'material_request_id' => $mr->id, 'handover_date' => '2026-11-17',
            'items' => [['material_request_item_id' => $cableItem, 'stock_id' => $freeCable->id, 'qty' => 5]],
        ])->assertStatus(422)->assertJsonValidationErrors('received_by_name');

        // Form: kebutuhan per item + stok yang bisa diserahkan (hanya stok bebas / milik
        // project MR di gudang branch MR; unit tanpa SN tidak ikut, dihitung terpisah).
        $lines = $this->actingAs($this->requester)->get(route('material-handover.create', ['material_request_id' => $mr->id]))
            ->assertOk()->assertSee('Fill all with open qty')->viewData('lines')->keyBy('id');
        $this->assertSame([$freeCable->id], collect($lines[$cableItem]['stocks'])->pluck('id')->all());
        $this->assertEquals(10, $lines[$cableItem]['remaining']);
        $this->assertSame([], collect($lines[$lampItem]['stocks'])->all());
        $this->assertSame(1, $lines[$lampItem]['missing_sn']);
    }

    public function test_production_rules(): void
    {
        $cable = $this->seedStock($this->jktMain->id, $this->cable, 10, ['unit_cost' => 1000])->first();
        $mr = $this->approvedMr([['master_product_id' => $this->cable->id, 'qty' => 10]]);
        $this->handover($mr, [['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cable->id, 'qty' => 10]])->assertOk();
        $pool = $this->poolId($this->cable);

        $snProduct = MasterProduct::create(['code' => 'FG-SN', 'name' => 'Inverter Rakitan', 'status' => 'Active', 'is_material' => false]);
        $fg = MasterProduct::create(['code' => 'FG-1', 'name' => 'Rakitan', 'status' => 'Active', 'is_material' => true]);

        // Produk barang jadi ber-SN ditolak.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['output_product_id' => $snProduct->id])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);
        // Gudang hasil di branch lain ditolak.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['output_product_id' => $fg->id, 'output_warehouse_id' => $this->bdgWarehouse->id])->assertStatus(422);
        // Material project ini tidak bisa dipakai di branch lain.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['output_product_id' => $fg->id, 'branch_id' => $this->bandung->id, 'output_warehouse_id' => $this->bdgWarehouse->id], $this->approver)->assertStatus(422);
        // Kode produk baru yang sudah ada ditolak.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['new_product' => ['code' => 'FG-1', 'name' => 'Lain']])->assertStatus(422);
        // Melebihi sisa.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 11]], ['output_product_id' => $fg->id])->assertStatus(422);
        $this->assertSame(0, Production::count());

        // Sebagian boleh; sisanya tetap di pool.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 4]], ['output_product_id' => $fg->id])->assertOk();
        $this->assertEqualsWithDelta(6, \App\Models\MaterialHandoverItem::find($pool)->remainingQty(), 0.0001);
        $data = $this->actingAs($this->requester)->getJson(route('production.pool', ['project_id' => $this->project->id, 'branch_id' => $this->jakarta->id]))->assertOk();
        $this->assertEquals(6, $data->json('data.0.remaining'));
        $this->assertSame([$this->jktMain->id, $this->jktFg->id], collect($data->json('warehouses'))->pluck('id')->sort()->values()->all());
        $this->actingAs($this->bandungUser)->getJson(route('production.pool', ['project_id' => $this->project->id, 'branch_id' => $this->jakarta->id]))->assertForbidden();

        // Barang jadi yang dipindah tidak bisa dibatalkan.
        $production = Production::firstOrFail();
        app(StockService::class)->move($production->outputStock, 1, $this->jktMain->id, $this->project->id, StockLog::TYPE_TRANSFER_OUT, ['note' => 'pindah']);
        $this->actingAs($this->approver)->postJson(route('production.void', $production->id), ['reason' => 'x'])->assertStatus(422);
        $this->assertTrue(Production::first()->isPosted());
    }

    public function test_material_return_restores_free_stock_and_releases_allocation(): void
    {
        $cable = $this->seedStock($this->jktMain->id, $this->cable, 10, ['unit_cost' => 1000, 'unit' => 'Meter'])->first();
        $capRow = $this->seedStock($this->jktMain->id, $this->cap, 1, ['unit_cost' => 10000, 'project_id' => $this->project->id, 'unit' => 'Pcs'])->first();
        $lamp = $this->seedStock($this->jktMain->id, $this->lamp, 1, ['unit_cost' => 50000], ['SN-R1'])->first();

        $mr = $this->approvedMr([
            ['master_product_id' => $this->cable->id, 'qty' => 10],
            ['master_product_id' => $this->cap->id, 'qty' => 1],
            ['master_product_id' => $this->lamp->id, 'qty' => 1],
        ]);
        $this->handover($mr, [
            ['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cable->id, 'qty' => 10],
            ['material_request_item_id' => $this->itemId($mr, $this->cap), 'stock_id' => $capRow->id, 'qty' => 1],
            ['material_request_item_id' => $this->itemId($mr, $this->lamp), 'stock_id' => $lamp->id, 'qty' => 1],
        ])->assertOk();

        // Biaya project: kabel + lampu bebas dialokasikan (cap sudah milik project).
        $this->assertEqualsWithDelta(60000, $this->stockAllocated($this->project), 0.01);

        $cablePool = $this->poolId($this->cable);
        $capPool = $this->poolId($this->cap);
        $lampPool = $this->poolId($this->lamp, 'SN-R1');

        // Retur melebihi sisa & retur sebagian barang ber-SN ditolak.
        $this->returnMaterial([['material_handover_item_id' => $cablePool, 'qty' => 11]])->assertStatus(422);
        $this->returnMaterial([['material_handover_item_id' => $lampPool, 'qty' => 0.5]])->assertStatus(422);
        $this->assertSame(0, \App\Models\MaterialReturn::count());

        // Retur sebagian kabel bebas: disimpan = menunggu approval, stok belum bergerak.
        $cableReturn = $this->returnMaterial([['material_handover_item_id' => $cablePool, 'qty' => 4]])->assertOk()->json('id');
        $this->assertSame(\App\Models\MaterialReturn::STATUS_WAITING_APPROVAL, \App\Models\MaterialReturn::find($cableReturn)->status);
        $this->assertEquals(0, $this->stockBalance($this->jktMain->id, $this->cable->id));
        $this->assertEqualsWithDelta(60000, $this->stockAllocated($this->project), 0.01);
        $this->assertEqualsWithDelta(10, \App\Models\MaterialHandoverItem::find($cablePool)->remainingQty(), 0.0001);

        // Non-approver tidak bisa menyetujui; approver menyetujui -> stok bebas kembali, alokasi dilepas sebagian.
        $this->actingAs($this->requester)->postJson(route('material-return.approve', $cableReturn))->assertForbidden();
        $this->actingAs($this->approver)->postJson(route('material-return.approve', $cableReturn))->assertOk();
        $this->assertEquals(4, $this->stockBalance($this->jktMain->id, $this->cable->id));
        $this->assertEqualsWithDelta(56000, $this->stockAllocated($this->project), 0.01);
        $this->assertEqualsWithDelta(6, \App\Models\MaterialHandoverItem::find($cablePool)->remainingQty(), 0.0001);

        // Retur bisa ditolak: stok tidak bergerak, sisa tidak berkurang.
        $rejectReturn = $this->returnMaterial([['material_handover_item_id' => $cablePool, 'qty' => 2]])->assertOk()->json('id');
        $this->actingAs($this->requester)->postJson(route('material-return.reject', $rejectReturn), ['reason' => 'salah qty'])->assertForbidden();
        $this->actingAs($this->approver)->postJson(route('material-return.reject', $rejectReturn), ['reason' => 'salah qty'])->assertOk();
        $this->assertSame(\App\Models\MaterialReturn::STATUS_REJECTED, \App\Models\MaterialReturn::find($rejectReturn)->status);
        $this->assertEquals(4, $this->stockBalance($this->jktMain->id, $this->cable->id));
        $this->assertEqualsWithDelta(6, \App\Models\MaterialHandoverItem::find($cablePool)->remainingQty(), 0.0001);

        // Retur barang ber-SN utuh: baris SN kembali aktif sebagai stok bebas, alokasi dilepas.
        $lampReturn = $this->returnMaterial([['material_handover_item_id' => $lampPool, 'qty' => 1]])->assertOk()->json('id');
        $this->actingAs($this->approver)->postJson(route('material-return.approve', $lampReturn))->assertOk();
        $this->assertEquals(1, $this->stockBalance($this->jktMain->id, $this->lamp->id));
        $this->assertEquals(0, $this->stockBalance($this->jktMain->id, $this->lamp->id, $this->project->id));
        $this->assertEqualsWithDelta(6000, $this->stockAllocated($this->project), 0.01);

        // Retur material milik project (cap): kembali jadi stok bebas, alokasi tidak dilepas (tidak ada allocate).
        $capReturn = $this->returnMaterial([['material_handover_item_id' => $capPool, 'qty' => 1]])->assertOk()->json('id');
        $this->actingAs($this->approver)->postJson(route('material-return.approve', $capReturn))->assertOk();
        $this->assertEquals(1, $this->stockBalance($this->jktMain->id, $this->cap->id));
        $this->assertEquals(0, $this->stockBalance($this->jktMain->id, $this->cap->id, $this->project->id));
        $this->assertEqualsWithDelta(6000, $this->stockAllocated($this->project), 0.01);

        // Log lepas alokasi: kabel (bebas) + lampu (bebas), bukan cap (milik project).
        $release = StockLog::where('type', StockLog::TYPE_ALLOCATE)->where('ref_type', StockLog::REF_MATERIAL_RETURN_ITEM)->get();
        $this->assertCount(2, $release);
        $this->assertEqualsWithDelta(-5, $release->sum('qty'), 0.0001);

        // Material yang sudah diretur tidak bisa dipakai produksi lagi (sisa = qty − used − retur).
        $fg = MasterProduct::create(['code' => 'FG-R', 'name' => 'Rakitan R', 'status' => 'Active', 'is_material' => true]);
        $this->produce([['material_handover_item_id' => $cablePool, 'qty' => 6]], ['output_product_id' => $fg->id])->assertOk();
        $this->produce([['material_handover_item_id' => $cablePool, 'qty' => 1]], ['output_product_id' => $fg->id])->assertStatus(422);

        // Halaman.
        $return = \App\Models\MaterialReturn::findOrFail($cableReturn);
        $this->assertSame('RMP-26110001', $return->return_number);
        $this->actingAs($this->requester)->get(route('material-return.index'))->assertOk();
        $this->actingAs($this->requester)->getJson(route('material-return.data'))->assertOk();
        $this->actingAs($this->requester)->get(route('material-return.create'))->assertOk();
        $this->actingAs($this->requester)->get(route('material-return.show', $return->id))->assertOk()->assertSee('CBL-1');
        $this->actingAs($this->bandungUser)->get(route('material-return.show', $return->id))->assertNotFound();
    }

    public function test_cross_project_production_moves_material_cost(): void
    {
        $cable = $this->seedStock($this->jktMain->id, $this->cable, 10, ['unit_cost' => 1000])->first();
        $mr = $this->approvedMr([['master_product_id' => $this->cable->id, 'qty' => 10]]);
        $this->handover($mr, [['material_request_item_id' => $this->itemId($mr, $this->cable), 'stock_id' => $cable->id, 'qty' => 10]])->assertOk();
        $pool = $this->poolId($this->cable);
        $fg = MasterProduct::create(['code' => 'FG-X', 'name' => 'Rakitan X', 'status' => 'Active', 'is_material' => true]);

        // Biaya 10 unit dibebankan ke project A saat serah terima.
        $this->assertEqualsWithDelta(10000, $this->stockAllocated($this->project), 0.01);

        // Project tujuan harus project yang mengajukan Material Request di branch ini.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['output_product_id' => $fg->id, 'project_id' => $this->otherProject->id])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);
        $otherMr = $this->createMr([['master_product_id' => $this->cap->id, 'qty' => 1]], ['project_id' => $this->otherProject->id])->assertOk()->json('id');
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $otherMr))->assertOk();
        $projects = $this->actingAs($this->requester)->getJson(route('production.pool', ['branch_id' => $this->jakarta->id]))->json('projects');
        $this->assertEqualsCanonicalizing([$this->project->id, $this->otherProject->id], array_column($projects, 'id'));

        // Material project A dipakai untuk project prioritas B.
        $this->produce([['material_handover_item_id' => $pool, 'qty' => 5]], ['output_product_id' => $fg->id, 'project_id' => $this->otherProject->id])->assertOk();

        $production = Production::firstOrFail();
        $this->assertSame($this->otherProject->id, $production->project_id);
        $this->assertSame($this->otherProject->id, $production->outputStock->project_id);

        // Biaya 5 unit pindah dari A ke B.
        $this->assertEqualsWithDelta(5000, $this->stockAllocated($this->project), 0.01);
        $this->assertEqualsWithDelta(5000, $this->stockAllocated($this->otherProject), 0.01);

        $transfers = StockLog::where('ref_type', StockLog::REF_PRODUCTION)->where('ref_id', $production->id)->where('type', StockLog::TYPE_ALLOCATE)->get();
        $this->assertCount(2, $transfers);
        $this->assertEqualsWithDelta(0, $transfers->sum(fn (StockLog $l) => $l->qty * $l->unit_cost), 0.01);

        // Batal produksi -> biaya kembali ke project A.
        $this->actingAs($this->approver)->postJson(route('production.void', $production->id), ['reason' => 'salah project'])->assertOk();
        $this->assertEqualsWithDelta(10000, $this->stockAllocated($this->project), 0.01);
        $this->assertEqualsWithDelta(0, $this->stockAllocated($this->otherProject), 0.01);
    }

    public function test_finance_form_traces_projects_and_approver_from_material_requests(): void
    {
        $opsDivision = $this->requester->division_id;
        $otherDivision = Division::create(['division_name' => 'Gudang', 'description' => 'Gudang', 'type' => 'Internal', 'status' => 'Active']);
        $otherUser = User::create(['username' => 'gdg', 'email' => 'gdg@has.com', 'password' => bcrypt('x'), 'division_id' => $otherDivision->id, 'branch_id' => $this->jakarta->id]);
        $otherApprover = User::create(['username' => 'gdg-boss', 'email' => 'gdgboss@has.com', 'password' => bcrypt('x'), 'division_id' => $otherDivision->id]);

        // Divisi Ops: 2 MR (project berbeda) butuh kabel & cap.
        $first = $this->approvedMr([['master_product_id' => $this->cable->id, 'qty' => 50], ['master_product_id' => $this->cap->id, 'qty' => 4]]);
        $secondId = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 10]], ['project_id' => $this->otherProject->id])->json('id');
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $secondId))->assertOk();
        // Divisi lain juga butuh kabel (hanya 1 produk cocok) -> kalah dari divisi Ops (2 produk).
        $third = Project::create(array_merge($this->project->only(['company_id', 'po_date', 'po_date_received', 'po_due_date', 'total_sale_amount', 'net_sale_amount']), [
            'project_number' => '26110003', 'project_name' => 'Gudang Project', 'po_number_company' => 'PO-3', 'status' => Project::STATUS_ACTIVE,
        ]));
        $otherMr = MaterialRequest::create(['request_number' => 'MR-OTHER', 'project_id' => $third->id, 'branch_id' => $this->jakarta->id, 'request_date' => '2026-11-17',
            'status' => MaterialRequest::STATUS_APPROVED, 'created_by' => $otherUser->id, 'approved_by' => $otherApprover->id, 'approved_at' => now()->subMinute()]);
        $otherMr->items()->create(['master_product_id' => $this->cable->id, 'qty' => 5, 'unit' => 'Meter']);

        // Popup "Add from Material Request": dibatasi satu divisi peminta.
        $res = $this->actingAs($this->requester)->getJson(route('direct-purchase.material-requests'))->assertOk();
        $this->assertSame($opsDivision, $res->json('division_id'));
        $this->assertCount(2, $res->json('divisions'));
        $this->assertEquals(60, collect($res->json('data'))->firstWhere('code', 'CBL-1')['need']);
        $res = $this->actingAs($this->requester)->getJson(route('direct-purchase.material-requests', ['division_id' => $otherDivision->id]))->assertOk();
        $this->assertSame(['CBL-1'], collect($res->json('data'))->pluck('code')->all());
        $this->assertEquals(5, $res->json('data.0.need'));

        $dp = DirectPurchase::create(['supplier_name' => 'Toko Kabel', 'purpose' => DirectPurchase::PURPOSE_STOCK, 'status' => DirectPurchase::STATUS_DRAFT,
            'date' => '2026-11-18', 'notes' => 'Online shop', 'created_by' => $this->requester->id]);
        $dp->items()->create(['master_product_id' => $this->cable->id, 'description' => 'Kabel NYY', 'qty' => 60, 'unit' => 'Meter', 'price' => 10000, 'sort_order' => 1]);
        $dp->items()->create(['master_product_id' => $this->cap->id, 'description' => 'Cap Lampu', 'qty' => 4, 'unit' => 'Pcs', 'price' => 2500, 'sort_order' => 2]);

        // MR yang disetujui SETELAH DP dibuat tidak dihitung sebagai asal.
        $late = MaterialRequest::create(['request_number' => 'MR-LATE', 'project_id' => $third->id, 'branch_id' => $this->jakarta->id, 'request_date' => '2026-11-19',
            'status' => MaterialRequest::STATUS_APPROVED, 'created_by' => $this->requester->id, 'approved_by' => $otherApprover->id, 'approved_at' => now()->addDay()]);
        $late->items()->create(['master_product_id' => $this->cap->id, 'qty' => 1, 'unit' => 'Pcs']);

        $sources = \App\Support\DirectPurchaseSources::for($dp->fresh('items'));
        $this->assertEqualsCanonicalizing([$first->id, $secondId], $sources['requests']->pluck('id')->all());
        $this->assertEqualsCanonicalizing(['26110001', '26110002'], $sources['projects']->pluck('project_number')->all());
        $this->assertSame([$this->approver->id], $sources['approvers']->pluck('id')->all());

        // Detail DP menampilkan project asal, MR asal, dan approver MR (sama dengan formulir).
        $this->actingAs($this->requester)->get(route('direct-purchase.show', $dp->id))->assertOk()
            ->assertSee('Project Source')->assertSee('26110001')->assertSee('26110002')->assertDontSee('26110003')
            ->assertSee('Acknowledged By')->assertSee($this->approver->display_name);

        // Form Pengajuan Uang: bisa dicetak sebelum approve; isi dari DP + MR asal.
        $captured = [];
        $fake = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $fake->shouldReceive('setPaper')->andReturnSelf();
        $fake->shouldReceive('stream')->andReturn(response('pdf'));
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use (&$captured, $fake) {
            $captured[] = view($view, $data)->render();

            return $fake;
        });
        $this->actingAs($this->requester)->get(route('direct-purchase.finance-form', $dp->id))->assertOk();
        $html = $captured[0];
        foreach (['FORM PENGAJUAN UANG', 'FM-HAS-KEU-01-01', '26110001', '26110002', 'Kabel NYY @ Rp. 10,000 x 60', '610,000',
            'Enam ratus sepuluh ribu rupiah', 'Toko Kabel', 'Online shop', $this->approver->display_name, 'Limaran Madu Ratri'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('26110003', $html);
    }

    public function test_direct_purchase_reference_merges_material_requests_per_branch(): void
    {
        // JKT: 2 MR (project berbeda) butuh kabel; BDG: 1 MR.
        $this->approvedMr([
            ['master_product_id' => $this->cable->id, 'qty' => 50],
            ['master_product_id' => $this->lamp->id, 'qty' => 2],
        ]);
        $id = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 30.5]], ['project_id' => $this->otherProject->id])->json('id');
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $id))->assertOk();
        $bdg = $this->createMr([['master_product_id' => $this->cable->id, 'qty' => 10]], ['branch_id' => $this->bandung->id], $this->approver)->json('id');
        $this->actingAs($this->approver)->postJson(route('material-request.approve', $bdg))->assertOk();
        // MR yang belum disetujui tidak ikut.
        $this->createMr([['master_product_id' => $this->cap->id, 'qty' => 5]])->assertOk();

        // Stok: bebas 20 + milik project MR 5 dihitung; milik project lain & branch lain tidak.
        $this->seedStock($this->jktMain->id, $this->cable, 20);
        $this->seedStock($this->jktFg->id, $this->cable, 5, ['project_id' => $this->otherProject->id]);
        $third = Project::create(array_merge($this->project->only(['company_id', 'po_date', 'po_date_received', 'po_due_date', 'total_sale_amount', 'net_sale_amount']), [
            'project_number' => '26110003', 'project_name' => 'Lain', 'po_number_company' => 'PO-3', 'status' => Project::STATUS_ACTIVE,
        ]));
        $this->seedStock($this->jktMain->id, $this->cable, 100, ['project_id' => $third->id]);
        $this->seedStock($this->bdgWarehouse->id, $this->cable, 20);

        // Dalam pembelian: DP Stok belum diterima; DP ditolak / bertujuan project tidak dihitung.
        $dp = fn (string $status, string $purpose, int $qty) => DirectPurchase::create([
            'supplier_name' => 'PT Kabel', 'purpose' => $purpose, 'status' => $status, 'date' => '2026-11-17',
            'project_id' => $purpose === DirectPurchase::PURPOSE_PROJECT ? $this->project->id : null,
        ])->items()->create(['master_product_id' => $this->cable->id, 'qty' => $qty, 'unit' => 'Meter', 'price' => 1000, 'sort_order' => 1]);
        $dp(DirectPurchase::STATUS_APPROVED, DirectPurchase::PURPOSE_STOCK, 40);
        $dp(DirectPurchase::STATUS_REJECTED, DirectPurchase::PURPOSE_STOCK, 100);
        $dp(DirectPurchase::STATUS_APPROVED, DirectPurchase::PURPOSE_PROJECT, 100);

        // Default branch user (JKT); produk sama digabung.
        $res = $this->actingAs($this->requester)->getJson(route('direct-purchase.material-requests'))->assertOk();
        $this->assertSame($this->jakarta->id, $res->json('branch_id'));
        $rows = collect($res->json('data'))->keyBy('code');
        $this->assertSame(['CBL-1', 'LMP-1'], $rows->keys()->all());
        $cable = $rows['CBL-1'];
        $this->assertEquals(80.5, $cable['need']);
        $this->assertEquals(25, $cable['available']);
        $this->assertEquals(40, $cable['on_order']);
        $this->assertSame(16, $cable['suggested']);
        $this->assertCount(2, $cable['requests']);
        $this->assertSame(2, $rows['LMP-1']['suggested']);

        // Branch lain: stok cukup -> saran 0. User ber-branch hanya melihat branch-nya.
        $bdgRows = $this->actingAs($this->approver)->getJson(route('direct-purchase.material-requests', ['branch_id' => $this->bandung->id]))->json('data');
        $this->assertSame(0, $bdgRows[0]['suggested']);
        $this->assertCount(2, $this->actingAs($this->approver)->getJson(route('direct-purchase.material-requests'))->json('branches'));
        $this->assertCount(1, $this->actingAs($this->requester)->getJson(route('direct-purchase.material-requests'))->json('branches'));

        // Form DP menampilkan tombol acuan Material Request.
        $this->actingAs($this->requester)->get(route('direct-purchase.create'))->assertOk()
            ->assertSee('Add from Material Request')->assertSee(route('direct-purchase.material-requests'), false)
            ->assertSee(route('direct-purchase.material-requests.pdf'), false);

        // PDF acuan pembelian: data sama dengan pop-up (branch default user).
        $this->actingAs($this->requester)->get(route('direct-purchase.material-requests.pdf'))->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $html = view('direct-purchase.material-request-pdf', [
            'branch' => $this->jakarta, 'rows' => collect($res->json('data')), 'requestNumbers' => collect(['MR-26110001']), 'printedBy' => 'tester',
        ])->render();
        $this->assertStringContainsString('CBL-1', $html);
        $this->assertStringContainsString('80.5', $html);
        $this->assertStringContainsString('HQ Jakarta', $html);
    }
}
