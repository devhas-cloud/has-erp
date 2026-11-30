<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\Module;
use App\Models\SalesTargetLine;
use App\Models\SalesTargetPlan;
use App\Models\User;
use App\Models\UserAccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sales Target (CRM): form biasa per tahun — visit per salesperson, achievement
 * per divisi pilihan user, achievement per salesperson divisi Sales.
 */
class SalesTargetTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    private User $anisah;

    private User $nisa;

    private User $waterSales;

    private Division $water;

    private Division $enviro;

    protected function setUp(): void
    {
        parent::setUp();

        $sales = Division::create(['division_name' => 'Sales', 'type' => 'Internal', 'status' => 'Active']);
        $this->water = Division::create(['division_name' => 'Water', 'type' => 'Internal', 'status' => 'Active']);
        $this->enviro = Division::create(['division_name' => 'Enviro', 'type' => 'Internal', 'status' => 'Active']);
        Division::create(['division_name' => 'Vendor X', 'type' => 'External', 'status' => 'Active']);

        $this->planner = User::create(['username' => 'planner', 'email' => 'p@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $sales->id]);
        $this->anisah = User::create(['username' => 'anisah', 'full_name' => 'Anisah', 'email' => 'an@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $sales->id, 'salesperson' => true]);
        $this->nisa = User::create(['username' => 'nisa', 'full_name' => 'Nisa', 'email' => 'ni@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $sales->id, 'salesperson' => true]);
        $this->waterSales = User::create(['username' => 'wira', 'full_name' => 'Wira Water', 'email' => 'w@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $this->water->id, 'salesperson' => true]);

        $module = Module::create(['module_code' => 'MOD_SALES_TARGET', 'module_name' => 'Sales Target', 'route_name' => 'sales-target', 'icon' => 'fa fa-bullseye', 'group' => 'CRM']);
        UserAccessControl::create(['user_id' => $this->planner->id, 'module_id' => $module->id, 'can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => true, 'can_approve' => false]);
    }

    private function payload(int $year, array $lines, ?string $note = null): array
    {
        return ['year' => $year, 'note' => $note, 'lines' => array_merge(['visit' => [], 'division_achievement' => [], 'sales_achievement' => []], $lines)];
    }

    public function test_add_target_with_quarters_and_user_chosen_divisions(): void
    {
        $form = $this->actingAs($this->planner)->get(route('sales-target.create', ['year' => 2027]))->assertOk();
        $tabs = $form->viewData('tabs');
        $this->assertSame(['Anisah', 'Nisa', 'Wira Water'], array_column($tabs['visit']['rows'], 'name'));
        $this->assertSame(['Anisah', 'Nisa'], array_column($tabs['sales_achievement']['rows'], 'name'));
        // Divisi dipilih user: awalnya kosong, pilihan = divisi Internal.
        $this->assertSame([], $tabs['division_achievement']['rows']);
        $this->assertSame(['Enviro', 'Sales', 'Water'], array_column($form->viewData('divisionOptions'), 'name'));

        $id = $this->actingAs($this->planner)->postJson(route('sales-target.store'), $this->payload(2027, [
            'visit' => [['id' => $this->waterSales->id, 'q1' => 30, 'q2' => 30, 'q3' => 30, 'q4' => 40], ['id' => $this->anisah->id]],
            'division_achievement' => [['id' => $this->water->id, 'q1' => 1000, 'q2' => 1000, 'q3' => 1000, 'q4' => 1000], ['id' => $this->enviro->id]],
            'sales_achievement' => [
                ['id' => $this->anisah->id, 'q1' => 7500000000, 'q2' => 7500000000, 'q3' => 7500000000, 'q4' => 7500000000, 'note' => '30 M'],
                ['id' => $this->nisa->id, 'q1' => 10000000000, 'q2' => 10000000000, 'q3' => 10000000000, 'q4' => 10000000000],
            ],
        ], 'Target 2027'))->assertOk()->json('id');

        $plan = SalesTargetPlan::with('lines')->findOrFail($id);
        $this->assertSame(2027, $plan->year);
        $totals = $plan->totals();
        $this->assertSame([130.0, 4000.0, 70000000000.0], [$totals['visit'], $totals['division_achievement'], $totals['sales_achievement']]);
        // Salesperson kosong dilewati; divisi yang dipilih tetap tersimpan walau 0.
        $this->assertSame(1, $plan->lines->where('metric', 'visit')->count());
        $this->assertSame(2, $plan->lines->where('metric', 'division_achievement')->count());

        $this->actingAs($this->planner)->get(route('sales-target.index'))->assertOk()->assertSee('2027')->assertSee('Target 2027');
        $edit = $this->actingAs($this->planner)->get(route('sales-target.edit', $id))->assertOk();
        $this->assertSame(['Enviro', 'Water'], array_column($edit->viewData('tabs')['division_achievement']['rows'], 'name'));
    }

    public function test_one_plan_per_year_edit_and_delete(): void
    {
        $id = $this->actingAs($this->planner)->postJson(route('sales-target.store'), $this->payload(2027, [
            'division_achievement' => [['id' => $this->water->id, 'q1' => 100]],
        ]))->assertOk()->json('id');

        // Tahun yang sama tidak boleh dobel; halaman Add mengarah ke Edit.
        $this->actingAs($this->planner)->postJson(route('sales-target.store'), $this->payload(2027, []))->assertStatus(422)->assertJsonValidationErrors('year');
        $this->actingAs($this->planner)->get(route('sales-target.create', ['year' => 2027]))->assertRedirect(route('sales-target.edit', $id));

        // Edit: hapus divisi Water, ganti Enviro.
        $this->actingAs($this->planner)->putJson(route('sales-target.update', $id), $this->payload(2027, [
            'division_achievement' => [['id' => $this->enviro->id, 'q1' => 50, 'q2' => 50]],
        ]))->assertOk();
        $lines = SalesTargetLine::where('sales_target_plan_id', $id)->get();
        $this->assertSame([$this->enviro->id], $lines->pluck('subject_id')->all());
        $this->assertSame(100.0, $lines->first()->total);

        // Subjek tidak sah (divisi External, user bukan salesperson) diabaikan.
        $external = Division::where('type', 'External')->value('id');
        $this->actingAs($this->planner)->putJson(route('sales-target.update', $id), $this->payload(2027, [
            'division_achievement' => [['id' => $external, 'q1' => 5]],
            'visit' => [['id' => $this->planner->id, 'q1' => 5]],
        ]))->assertOk();
        $this->assertSame(0, SalesTargetLine::where('sales_target_plan_id', $id)->count());

        $this->actingAs($this->planner)->deleteJson(route('sales-target.destroy', $id))->assertOk();
        $this->assertSame(0, SalesTargetPlan::count());
    }

    public function test_last_year_target_is_reference_for_next_year(): void
    {
        $plan = SalesTargetPlan::create(['year' => 2026]);
        $plan->lines()->create(['metric' => 'sales_achievement', 'subject_type' => 'user', 'subject_id' => $this->anisah->id, 'q1' => 1, 'q2' => 1, 'q3' => 1, 'q4' => 1, 'total' => 25000000000]);
        $plan->lines()->create(['metric' => 'division_achievement', 'subject_type' => 'division', 'subject_id' => $this->water->id, 'total' => 9000]);

        $form = $this->actingAs($this->planner)->get(route('sales-target.create', ['year' => 2027]))->assertOk();
        $this->assertTrue($form->viewData('lastYearExists'));
        $anisah = collect($form->viewData('tabs')['sales_achievement']['rows'])->firstWhere('name', 'Anisah');
        $this->assertSame(25000000000.0, $anisah['last']);
        $this->assertSame([$this->water->id], $form->viewData('lastDivisionIds'));
        $water = collect($form->viewData('divisionOptions'))->firstWhere('name', 'Water');
        $this->assertSame(9000.0, $water['last']);
    }

    public function test_requires_module_access(): void
    {
        $outsider = User::create(['username' => 'x', 'email' => 'x@has.com', 'password' => bcrypt('x'), 'role' => 'User']);
        $this->actingAs($outsider)->postJson(route('sales-target.store'), $this->payload(2027, []))->assertForbidden();
    }
}
