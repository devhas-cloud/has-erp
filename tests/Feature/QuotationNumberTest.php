<?php

namespace Tests\Feature;

use App\Models\AccountCompany;
use App\Models\AccountContact;
use App\Models\Division;
use App\Models\Opportunity;
use App\Models\Quotation;
use App\Models\QuoteConfiguration;
use App\Models\QuoteConfigurationItem;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Our Ref (nomor quotation): form menampilkan nomor terkini, user bebas
 * mengubahnya, tetapi nomor yang sudah dipakai quotation lain ditolak.
 */
class QuotationNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private QuoteConfiguration $config;

    protected function setUp(): void
    {
        parent::setUp();

        $division = Division::create(['division_name' => 'Water', 'description' => 'Water', 'type' => 'Internal', 'status' => 'Active']);
        $this->admin = User::create(['username' => 'superadmin', 'email' => 'a@has.com', 'password' => bcrypt('x'), 'division_id' => $division->id, 'role' => 'Admin']);
        $sales = User::create(['username' => 'zuri', 'email' => 'z@has.com', 'password' => bcrypt('x'), 'division_id' => $division->id, 'role' => 'User']);
        $category = TaskCategory::create(['name' => 'Quote', 'use_division_handler' => true]);
        $company = AccountCompany::create(['account_name' => 'PT Customer', 'status' => 'Active']);
        $contact = AccountContact::create(['account_companies_id' => $company->id, 'full_name' => 'Pak Budi']);
        $opportunity = Opportunity::create(['opportunity_name' => 'SPARING', 'account_companies_id' => $company->id, 'account_contacts_id' => $contact->id, 'owner_id' => $sales->id, 'probability' => 70]);
        $task = Task::create(['creator_id' => $sales->id, 'category_id' => $category->id, 'opportunity_id' => $opportunity->id, 'title' => 'Quote', 'due_date' => '2026-11-29', 'status' => 'in_progress', 'alert_type' => 'none', 'alert_target' => 'personal']);

        $this->config = QuoteConfiguration::create([
            'division_id' => $division->id, 'group_id' => 1, 'version' => 1, 'is_current' => true,
            'opportunity_id' => $opportunity->id, 'task_id' => $task->id, 'date' => '2026-11-29',
            'status' => QuoteConfiguration::STATUS_APPROVED, 'created_by' => $sales->id, 'final_checked_by' => $this->admin->id, 'approved_at' => now(),
        ]);
        $this->config->update(['group_id' => $this->config->id]);
        QuoteConfigurationItem::create(['quote_configuration_id' => $this->config->id, 'category' => 'SPARING', 'description' => 'Sensor', 'qty' => 1, 'selling_price' => 1000000, 'unit' => 'Unit', 'sort_order' => 1]);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'task_id' => $this->config->task_id,
            'quote_configuration_ids' => [$this->config->id],
            'items' => [[
                '_key' => 'row-1', 'parent_key' => null, 'item_no' => '1', 'quote_configuration_id' => $this->config->id,
                'category' => 'SPARING', 'description' => 'Item A', 'qty' => 1, 'selling_price' => 1000000, 'unit' => 'Unit',
            ]],
        ], $extra);
    }

    public function test_next_number_follows_date_and_sales_initials(): void
    {
        $this->actingAs($this->admin)->getJson(route('quotation.next-number', ['date' => '2026-11-29', 'from_name' => 'Zainal Mustofa']))
            ->assertOk()->assertJsonPath('number', '001/HAS/QT-ZM/XI/2026');
    }

    public function test_duplicate_number_is_rejected_but_own_number_can_be_saved_again(): void
    {
        $this->actingAs($this->admin)->postJson(route('quotation.store'), $this->payload(['quotation_number' => 'MANUAL/001']))->assertOk();
        $first = Quotation::latest('id')->firstOrFail();
        $first->update(['task_id' => null]); // task boleh dipakai quotation berikutnya

        // Nomor kembar (spasi diabaikan) ditolak dengan pesan di field Our Ref.
        $this->actingAs($this->admin)->postJson(route('quotation.store'), $this->payload(['quotation_number' => ' MANUAL/001 ']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('quotation_number')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'sudah dipakai'));
        $this->assertSame(1, Quotation::where('quotation_number', 'MANUAL/001')->count());

        // Nomor lain boleh; mengedit quotation sendiri dengan nomornya tetap boleh.
        $this->actingAs($this->admin)->postJson(route('quotation.store'), $this->payload(['quotation_number' => 'MANUAL/002']))->assertOk();
        $second = Quotation::latest('id')->firstOrFail();
        $this->actingAs($this->admin)->putJson(route('quotation.update', $second->id), $this->payload(['quotation_number' => 'MANUAL/002']))->assertOk();

        // Mengganti ke nomor milik quotation lain ditolak.
        $this->actingAs($this->admin)->putJson(route('quotation.update', $second->id), $this->payload(['quotation_number' => 'MANUAL/001']))
            ->assertStatus(422)->assertJsonValidationErrors('quotation_number');
        $this->assertSame('MANUAL/002', $second->fresh()->quotation_number);
    }
}
