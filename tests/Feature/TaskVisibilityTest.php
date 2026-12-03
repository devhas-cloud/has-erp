<?php

namespace Tests\Feature;

use App\Models\AccountCompany;
use App\Models\AccountContact;
use App\Models\BusinessEntity;
use App\Models\BusinessValue;
use App\Models\Division;
use App\Models\Segmentation;
use App\Models\Source;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\TaskRole;
use App\Models\TypesAccountsCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cakupan task: milik sendiri + bawahan satu divisi
 * (Manager -> Manager Division -> Wakil Manager -> Supervisor -> Staff);
 * global delegator melihat semua.
 */
class TaskVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private array $u = [];

    private array $t = [];

    protected function setUp(): void
    {
        parent::setUp();

        $roles = [
            'manager' => TaskRole::create(['role_name' => 'Manager', 'hierarchy_level' => 18, 'is_global_delegator' => true]),
            'md' => TaskRole::create(['role_name' => 'Manager Division', 'hierarchy_level' => 20, 'is_global_delegator' => false]),
            'wakil' => TaskRole::create(['role_name' => 'Wakil Manager', 'hierarchy_level' => 25, 'is_global_delegator' => false]),
            'spv' => TaskRole::create(['role_name' => 'Supervisor', 'hierarchy_level' => 30, 'is_global_delegator' => false]),
            'staff' => TaskRole::create(['role_name' => 'Staff', 'hierarchy_level' => 40, 'is_global_delegator' => false]),
        ];
        $sales = Division::create(['division_name' => 'Sales', 'type' => 'Internal', 'status' => 'Active']);
        $ims = Division::create(['division_name' => 'IMS', 'type' => 'Internal', 'status' => 'Active']);

        foreach ([
            'boss' => [null, 'manager'],
            'rima' => [$sales, 'md'],
            'rima2' => [$sales, 'md'],
            'wakil' => [$sales, 'wakil'],
            'spv' => [$sales, 'spv'],
            'devi' => [$sales, 'staff'],
            'nisa' => [$sales, 'staff'],
            'abdul' => [$ims, 'md'],
            'budi' => [$ims, 'staff'],
            'norole' => [$sales, null],
        ] as $name => [$division, $role]) {
            $this->u[$name] = User::create([
                'username' => $name, 'full_name' => ucfirst($name), 'email' => $name.'@has.com', 'password' => bcrypt('x'),
                'role' => 'User', 'division_id' => $division?->id, 'task_role_id' => $role ? $roles[$role]->id : null,
            ]);
        }

        $category = TaskCategory::create(['name' => 'General']);
        $make = function (string $key, string $creator, array $assignees = []) use ($category) {
            $task = Task::create(['creator_id' => $this->u[$creator]->id, 'category_id' => $category->id, 'title' => $key, 'status' => 'todo', 'due_date' => '2026-12-10']);
            $task->assignees()->sync(collect($assignees)->map(fn ($n) => $this->u[$n]->id)->all());
            $this->t[$key] = $task;
        };

        $make('devi_own', 'devi');                     // staff Sales sendiri
        $make('ims_to_nisa', 'budi', ['nisa']);        // dibuat IMS, di-assign ke staff Sales
        $make('ims_own', 'budi');                      // murni IMS
        $make('rima_to_devi', 'rima', ['devi']);
        $make('spv_own', 'spv');
        $make('wakil_own', 'wakil');
        $make('rima2_own', 'rima2');                   // Manager Division lain (setara)
    }

    private function visible(string $user): array
    {
        return Task::visibleTo($this->u[$user])->orderBy('id')->pluck('title')->all();
    }

    public function test_manager_division_sees_all_subordinates_in_own_division_only(): void
    {
        $this->assertEqualsCanonicalizing(
            ['devi_own', 'ims_to_nisa', 'rima_to_devi', 'spv_own', 'wakil_own'],
            $this->visible('rima'),
            'Rima: bawahan Sales (termasuk task IMS yang di-assign ke staf Sales), bukan task IMS murni, bukan Manager Division setara.'
        );
    }

    public function test_each_level_sees_levels_below_it(): void
    {
        $this->assertEqualsCanonicalizing(['devi_own', 'ims_to_nisa', 'rima_to_devi', 'spv_own', 'wakil_own'], $this->visible('wakil'));
        $this->assertEqualsCanonicalizing(['devi_own', 'ims_to_nisa', 'rima_to_devi', 'spv_own'], $this->visible('spv'));
        $this->assertEqualsCanonicalizing(['devi_own', 'rima_to_devi'], $this->visible('devi'));
        $this->assertEqualsCanonicalizing(['ims_to_nisa'], $this->visible('nisa'));
        $this->assertSame([], $this->visible('norole'));
    }

    public function test_other_division_manager_and_global_delegator(): void
    {
        $this->assertEqualsCanonicalizing(['ims_to_nisa', 'ims_own'], $this->visible('abdul'));
        $this->assertCount(count($this->t), $this->visible('boss'));
    }

    public function test_list_endpoint_uses_the_same_scope(): void
    {
        $ids = $this->actingAs($this->u['rima'])->getJson(route('task-planner.data', ['draw' => 1, 'length' => 50]))
            ->assertOk()->json('data.*.id');

        $this->assertEqualsCanonicalizing(
            collect(['devi_own', 'ims_to_nisa', 'rima_to_devi', 'spv_own', 'wakil_own'])->map(fn ($k) => $this->t[$k]->id)->all(),
            $ids
        );
    }

    public function test_detail_is_blocked_outside_scope_but_open_for_superior(): void
    {
        $this->actingAs($this->u['rima'])->get(route('task-planner.show', $this->t['devi_own']->id))->assertOk();
        $this->actingAs($this->u['rima'])->getJson(route('task-planner.activities', $this->t['devi_own']->id))->assertOk();

        $this->actingAs($this->u['devi'])->get(route('task-planner.show', $this->t['ims_own']->id))
            ->assertRedirect(route('task-planner.index'))->assertSessionHas('error');
        $this->actingAs($this->u['devi'])->getJson(route('task-planner.activities', $this->t['spv_own']->id))->assertForbidden();
        $this->actingAs($this->u['devi'])->postJson(route('task-planner.store-activity', $this->t['spv_own']->id), ['content' => 'x'])->assertForbidden();
        $this->actingAs($this->u['devi'])->getJson(route('task-planner.proposals', $this->t['spv_own']->id))->assertForbidden();
    }

    public function test_person_filter_lists_self_and_subordinates(): void
    {
        $names = fn (string $user) => Task::peopleVisibleTo($this->u[$user])->pluck('username')->all();

        // Diri sendiri dulu, lalu urut level: Wakil, Supervisor, Staff. Bukan Manager Division setara / divisi lain.
        $this->assertSame(['rima', 'wakil', 'spv'], array_slice($names('rima'), 0, 3));
        $this->assertEqualsCanonicalizing(['rima', 'wakil', 'spv', 'devi', 'nisa'], $names('rima'));
        $this->assertSame(['devi'], $names('devi'));
        $this->assertCount(count($this->u), $names('boss'));

        $this->actingAs($this->u['rima'])->get(route('task-planner.index'))->assertOk()->assertSee('id="filter-person"', false);
        $this->actingAs($this->u['devi'])->get(route('task-planner.index'))->assertOk()->assertDontSee('id="filter-person"', false);
    }

    public function test_person_filter_narrows_list_kanban_and_stays_within_scope(): void
    {
        $titles = fn (string $user, int $person) => collect($this->actingAs($this->u[$user])
            ->getJson(route('task-planner.data', ['draw' => 1, 'length' => 50, 'person_id' => $this->u[$person === 0 ? 'devi' : 'budi']->id]))
            ->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        // Devi: task yang ia buat + yang ditugaskan kepadanya.
        $this->assertSame(['devi_own', 'rima_to_devi'], $titles('rima', 0));
        // Budi (IMS) bukan bawahan Rima: hanya task Budi yang memang terlihat oleh Rima.
        $this->assertSame(['ims_to_nisa'], $titles('rima', 1));

        $this->actingAs($this->u['rima'])->getJson(route('task-planner.kanban', ['person_id' => $this->u['devi']->id]))->assertOk();
    }

    public function test_sales_manager_division_sees_all_contacts_staff_only_own(): void
    {
        $company = AccountCompany::create([
            'account_name' => 'PT Uji',
            'types_accounts_companies_id' => TypesAccountsCompany::create(['type_name' => 'Customer', 'status' => 'Active'])->id,
            'sources_id' => Source::create(['source_name' => 'Website', 'status' => 'Active'])->id,
            'segmentation_id' => Segmentation::create(['segmentation_name' => 'End User', 'status' => 'Active'])->id,
            'business_entities_id' => BusinessEntity::create(['entity_name' => 'HAS', 'status' => 'Active'])->id,
            'business_values_id' => BusinessValue::create(['value_name' => 'High', 'status' => 'Active'])->id,
            'status' => 'Active',
        ]);
        AccountContact::create(['account_companies_id' => $company->id, 'full_name' => 'Kontak Devi', 'email' => 'a@x.com', 'contact_owner_id' => $this->u['devi']->id, 'status' => 'Active']);
        AccountContact::create(['account_companies_id' => $company->id, 'full_name' => 'Kontak Nisa', 'email' => 'b@x.com', 'contact_owner_id' => $this->u['nisa']->id, 'status' => 'Active']);

        $names = fn (string $user) => collect($this->actingAs($this->u[$user])->getJson(route('task-planner.fetch-account-contacts'))->assertOk()->json('results'))
            ->map(fn ($r) => explode(' — ', $r['text'])[0])->sort()->values()->all();

        $this->assertSame(['Kontak Devi', 'Kontak Nisa'], $names('rima'));
        $this->assertSame(['Kontak Devi'], $names('devi'));
    }
}
