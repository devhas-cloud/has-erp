<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\Module;
use App\Models\SalesTargetPlan;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use App\Models\UserAccessControl;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dashboard Visit Target: target visit (Sales Target) vs visit Done per divisi
 * & personal, filter Q1–Q4 / All, status on track / behind, rincian per orang.
 */
class DashboardVisitTargetTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $anisah;

    private User $budi;

    private User $wira;

    private TaskCategory $visit;

    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 09:00:00'); // Q4, ±50% kuartal sudah lewat

        $sales = Division::create(['division_name' => 'Sales', 'type' => 'Internal', 'status' => 'Active']);
        $water = Division::create(['division_name' => 'Water', 'type' => 'Internal', 'status' => 'Active']);
        $this->viewer = User::create(['username' => 'viewer', 'email' => 'v@has.com', 'password' => bcrypt('x'), 'role' => 'User']);
        $this->anisah = User::create(['username' => 'anisah', 'full_name' => 'Anisah', 'email' => 'an@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $sales->id, 'salesperson' => true]);
        $this->budi = User::create(['username' => 'budi', 'full_name' => 'Budi', 'email' => 'b@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $sales->id, 'salesperson' => true]);
        $this->wira = User::create(['username' => 'wira', 'full_name' => 'Wira', 'email' => 'w@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $water->id, 'salesperson' => true]);

        $module = Module::create(['module_code' => 'MOD_DASHBOARD_VISIT_TARGET', 'module_name' => 'Visit Target', 'route_name' => 'dashboard-visit-target', 'icon' => 'fa fa-person-walking', 'group' => 'Dashboard']);
        // Viewer = pemegang hak approve (melihat semua divisi).
        UserAccessControl::create(['user_id' => $this->viewer->id, 'module_id' => $module->id, 'can_create' => false, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => true]);
        $this->module = $module;

        $this->visit = TaskCategory::create(['name' => 'Survey', 'visit' => true]);

        $plan = SalesTargetPlan::create(['year' => 2026]);
        foreach ([[$this->anisah, [5, 5, 5, 10]], [$this->budi, [5, 5, 5, 4]]] as [$user, $q]) {
            $plan->lines()->create(['metric' => 'visit', 'subject_type' => 'user', 'subject_id' => $user->id, 'q1' => $q[0], 'q2' => $q[1], 'q3' => $q[2], 'q4' => $q[3], 'total' => array_sum($q)]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doneVisit(User $user, string $date, string $status = 'done'): void
    {
        $task = Task::create(['creator_id' => $this->viewer->id, 'category_id' => $this->visit->id, 'title' => 'Visit '.$date, 'due_date' => $date, 'status' => $status, 'alert_type' => 'none', 'alert_target' => 'personal']);
        $task->assignees()->sync([$user->id]);
    }

    public function test_quarter_cards_show_target_actual_remaining_and_pace_status(): void
    {
        // Anisah Q4: 2 Done (target 10, ekspektasi ±5) -> behind. Budi Q4: 4 Done (target 4) -> met.
        $this->doneVisit($this->anisah, '2026-10-05');
        $this->doneVisit($this->anisah, '2026-11-02');
        $this->doneVisit($this->anisah, '2026-11-03', 'todo'); // belum Done: tidak dihitung
        foreach (['2026-10-01', '2026-10-08', '2026-10-15', '2026-11-01'] as $d) {
            $this->doneVisit($this->budi, $d);
        }
        $this->doneVisit($this->wira, '2026-10-20'); // tanpa target
        $this->doneVisit($this->anisah, '2026-03-10'); // Q1

        $res = $this->actingAs($this->viewer)->get(route('dashboard-visit-target.index'))->assertOk();
        $this->assertSame('q4', $res->viewData('period'));
        $divisions = $res->viewData('divisions')->keyBy('name');

        $sales = $divisions['Sales'];
        $this->assertSame([14.0, 6.0, 8.0], [$sales['target'], $sales['actual'], $sales['remaining']]);
        $rows = collect($sales['rows'])->keyBy('name');
        $this->assertSame([10.0, 2.0, 8.0, 'behind'], [$rows['Anisah']['target'], $rows['Anisah']['actual'], $rows['Anisah']['remaining'], $rows['Anisah']['status']]);
        $this->assertSame(['done', 100], [$rows['Budi']['status'], $rows['Budi']['pct']]);
        // Wira (Water) tanpa target: tidak ditampilkan, hanya dihitung.
        $this->assertFalse($divisions->has('Water'));
        $this->assertSame(1, $res->viewData('withoutTarget'));

        $overall = $res->viewData('overall');
        $this->assertSame([14.0, 6.0], [$overall['target'], $overall['actual']]);

        // Q1 sudah lewat: Anisah 1 dari 5 -> behind; setahun (All) target = total.
        $q1 = collect($this->actingAs($this->viewer)->get(route('dashboard-visit-target.index', ['year' => 2026, 'period' => 'q1']))->viewData('divisions')->firstWhere('name', 'Sales')['rows'])->keyBy('name');
        $this->assertSame([5.0, 1.0, 'behind'], [$q1['Anisah']['target'], $q1['Anisah']['actual'], $q1['Anisah']['status']]);
        $all = collect($this->actingAs($this->viewer)->get(route('dashboard-visit-target.index', ['year' => 2026, 'period' => 'all']))->viewData('divisions')->firstWhere('name', 'Sales')['rows'])->keyBy('name');
        $this->assertSame([25.0, 3.0], [$all['Anisah']['target'], $all['Anisah']['actual']]);

        // Kuartal yang belum mulai.
        $future = $this->actingAs($this->viewer)->get(route('dashboard-visit-target.index', ['year' => 2027, 'period' => 'q1']))->assertOk();
        $this->assertFalse($future->viewData('hasPlan'));
    }

    public function test_division_filter_and_non_approvers_only_see_their_division(): void
    {
        $this->doneVisit($this->anisah, '2026-10-05');
        $this->doneVisit($this->wira, '2026-10-06');
        $salesId = $this->anisah->division_id;

        // Approver: semua divisi, bisa difilter satu divisi.
        $all = $this->actingAs($this->viewer)->get(route('dashboard-visit-target.index'))->assertOk();
        $this->assertSame(['Sales'], $all->viewData('divisions')->pluck('name')->all());
        $this->assertSame(['Sales'], $all->viewData('divisionOptions')->pluck('name')->all());
        $this->assertTrue($all->viewData('canSeeAll'));
        $one = $this->actingAs($this->viewer)->get(route('dashboard-visit-target.index', ['division' => $salesId]))->assertOk();
        $this->assertSame(['Sales'], $one->viewData('divisions')->pluck('name')->all());
        $this->assertSame(1.0, $one->viewData('overall')['actual']);

        // Tanpa approve: dipaksa ke divisinya sendiri, filter diabaikan.
        $member = User::create(['username' => 'staf', 'email' => 's@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'division_id' => $salesId]);
        UserAccessControl::create(['user_id' => $member->id, 'module_id' => $this->module->id, 'can_create' => false, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => false]);
        $own = $this->actingAs($member)->get(route('dashboard-visit-target.index', ['division' => $this->wira->division_id]))->assertOk();
        $this->assertFalse($own->viewData('canSeeAll'));
        $this->assertSame(['Sales'], $own->viewData('divisions')->pluck('name')->all());
        $this->actingAs($member)->getJson(route('dashboard-visit-target.detail', ['user_id' => $this->anisah->id, 'year' => 2026, 'period' => 'q4']))->assertOk();
        $this->actingAs($member)->getJson(route('dashboard-visit-target.detail', ['user_id' => $this->wira->id, 'year' => 2026, 'period' => 'q4']))->assertForbidden();
    }

    public function test_person_card_detail_lists_done_visits_of_the_period(): void
    {
        $this->doneVisit($this->anisah, '2026-10-05');
        $this->doneVisit($this->anisah, '2026-03-10');

        $this->actingAs($this->viewer)->getJson(route('dashboard-visit-target.detail', ['user_id' => $this->anisah->id, 'year' => 2026, 'period' => 'q4']))
            ->assertOk()
            ->assertJsonPath('name', 'Anisah')
            ->assertJsonPath('division', 'Sales')
            ->assertJsonPath('summary.done', 1)
            ->assertJsonCount(1, 'visits')
            ->assertJsonPath('visits.0.title', 'Visit 2026-10-05');
    }
}
