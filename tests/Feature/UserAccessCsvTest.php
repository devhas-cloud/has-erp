<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Division;
use App\Models\Module;
use App\Models\User;
use App\Models\UserAccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Export / import user + hak akses CSV: satu baris per user, satu kolom per modul (huruf CRUDA).
 */
class UserAccessCsvTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Module $users;

    private Module $quotation;

    private Module $purchase;

    private Division $water;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create(['username' => 'superadmin', 'full_name' => 'Super Admin', 'email' => 'admin@has.com', 'password' => 'secret', 'role' => 'Admin']);
        $this->water = Division::create(['division_name' => 'Water', 'type' => 'Internal', 'status' => 'Active']);
        Branch::create(['code' => 'JKT', 'name' => 'Jakarta', 'status' => 'Active']);

        $make = fn ($code, $name, $route, $order) => Module::create(['module_code' => $code, 'module_name' => $name, 'route_name' => $route, 'icon' => 'fa fa-box', 'group' => 'Admin', 'sort_order' => $order]);
        $this->users = $make('MOD_USER_MANAGEMENT', 'User Management', 'user-management', 1);
        $this->quotation = $make('MOD_QUOTATION', 'Quotation', 'quotation', 2);
        $this->purchase = $make('MOD_GOODS_REQUEST', 'Purchase Request', 'goods-request', 3);
    }

    private function upload(string $csv, ?User $as = null)
    {
        $file = UploadedFile::fake()->createWithContent('users.csv', $csv);

        return $this->actingAs($as ?? $this->admin)
            ->postJson(route('user-management.import'), ['file' => $file]);
    }

    private function access(User $user, Module $module): ?UserAccessControl
    {
        return UserAccessControl::where('user_id', $user->id)->where('module_id', $module->id)->first();
    }

    public function test_export_writes_one_row_per_user_with_module_letters(): void
    {
        $budi = User::create(['username' => 'budi', 'full_name' => 'Budi', 'email' => 'budi@has.com', 'password' => 'secret', 'role' => 'User', 'division_id' => $this->water->id]);
        UserAccessControl::create(['user_id' => $budi->id, 'module_id' => $this->quotation->id, 'can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => false, 'can_approve' => false]);
        UserAccessControl::create(['user_id' => $budi->id, 'module_id' => $this->purchase->id, 'can_create' => false, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => true]);

        $response = $this->actingAs($this->admin)->get(route('user-management.export'));
        $response->assertOk();
        $lines = array_map('str_getcsv', explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $response->streamedContent()))));

        $this->assertSame(['username', 'full_name', 'email', 'password', 'division', 'role', 'branch', 'User Management', 'Quotation', 'Purchase Request'], $lines[0]);
        $row = collect($lines)->first(fn ($l) => $l[0] === 'budi');
        $this->assertSame(['budi', 'Budi', 'budi@has.com', '', 'Water', 'User', '', '', 'CRU', 'RA'], $row);
    }

    public function test_import_creates_new_user_with_access_semicolon_and_module_code(): void
    {
        $csv = "username;full_name;email;password;division;role;branch;MOD_QUOTATION;Purchase Request\n"
            ."sari;Sari Dewi;sari@has.com;rahasia1;water;user;Jakarta;c r u;RA\n";

        $this->upload($csv)->assertOk()->assertJsonPath('result.created', 1);

        $sari = User::where('username', 'sari')->firstOrFail();
        $this->assertSame($this->water->id, $sari->division_id);
        $this->assertSame('User', $sari->role);
        $this->assertNotNull($sari->branch_id);
        $this->assertTrue(Hash::check('rahasia1', $sari->password));
        $q = $this->access($sari, $this->quotation);
        $this->assertTrue($q->can_create && $q->can_read && $q->can_update);
        $this->assertFalse($q->can_delete || $q->can_approve);
        $this->assertTrue($this->access($sari, $this->purchase)->can_approve);
    }

    public function test_import_updates_existing_user_and_replaces_only_listed_modules(): void
    {
        $budi = User::create(['username' => 'budi', 'full_name' => 'Budi', 'email' => 'budi@has.com', 'password' => 'lama123', 'role' => 'User', 'division_id' => $this->water->id]);
        UserAccessControl::create(['user_id' => $budi->id, 'module_id' => $this->quotation->id, 'can_create' => true, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => false]);
        UserAccessControl::create(['user_id' => $budi->id, 'module_id' => $this->purchase->id, 'can_create' => false, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => false]);

        // Kolom Quotation dikosongkan (akses dicabut); Purchase Request tidak ada kolomnya (tetap).
        $csv = "username,full_name,email,password,division,Quotation\n"
            ."budi,Budi Baru,,,,\n";

        $this->upload($csv)->assertOk()->assertJsonPath('result.updated', 1);

        $budi->refresh();
        $this->assertSame('Budi Baru', $budi->full_name);
        $this->assertSame('budi@has.com', $budi->email);
        $this->assertNull($budi->division_id);
        $this->assertTrue(Hash::check('lama123', $budi->password));
        $this->assertNull($this->access($budi, $this->quotation));
        $this->assertTrue($this->access($budi, $this->purchase)->can_read);
    }

    public function test_any_error_rolls_back_whole_file(): void
    {
        $csv = "username,full_name,email,password,division,Quotation\n"
            ."ok1,Valid User,ok1@has.com,rahasia1,Water,R\n"
            ."bad,Bad User,bad@has.com,123,Watr,RX\n"
            ."ok1,Duplicate,dup@has.com,rahasia1,,\n";

        $response = $this->upload($csv)->assertStatus(422);
        $errors = implode(' | ', $response->json('errors'));

        $this->assertStringContainsString('Row 3: password must be at least 6 characters.', $errors);
        $this->assertStringContainsString('Row 3: division "Watr" was not found.', $errors);
        $this->assertStringContainsString('column Quotation is not valid', $errors);
        $this->assertStringContainsString('Row 4: username "ok1" also appears on row 2.', $errors);
        $this->assertDatabaseMissing('users', ['username' => 'ok1']);
    }

    public function test_unknown_header_is_rejected(): void
    {
        $this->upload("username,full_name,Quotationn\nx,X,R\n")
            ->assertStatus(422)
            ->assertJsonFragment(['Header: column "Quotationn" is not a known column or module.']);
    }

    public function test_non_admin_limits_modules_admin_role_and_admin_users(): void
    {
        $staff = User::create(['username' => 'staff', 'full_name' => 'Staff', 'email' => 'staff@has.com', 'password' => 'secret', 'role' => 'User']);
        foreach ([$this->users, $this->quotation] as $module) {
            UserAccessControl::create(['user_id' => $staff->id, 'module_id' => $module->id, 'can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => false, 'can_approve' => false]);
        }

        // Modul di luar akses staff (Purchase Request) -> ditolak di header.
        $this->upload("username,Purchase Request\nbudi,R\n", $staff)
            ->assertStatus(422)
            ->assertJsonFragment(['Header: you do not have access to module "Purchase Request", so you cannot set it.']);

        // Role Admin dan mengubah user Admin -> ditolak.
        $csv = "username,full_name,email,password,role,Quotation\n"
            ."newadmin,New,new@has.com,rahasia1,Admin,R\n"
            ."superadmin,,,,,R\n";
        $errors = implode(' | ', $this->upload($csv, $staff)->assertStatus(422)->json('errors'));
        $this->assertStringContainsString('only an Admin may assign the Admin role', $errors);
        $this->assertStringContainsString('user "superadmin" is an Admin', $errors);

        // Export staff hanya memuat kolom modul yang bisa ia akses.
        $header = str_getcsv(strtok(preg_replace('/^\xEF\xBB\xBF/', '', $this->actingAs($staff)->get(route('user-management.export'))->streamedContent()), "\n"));
        $this->assertSame(['username', 'full_name', 'email', 'password', 'division', 'role', 'branch', 'User Management', 'Quotation'], $header);
    }

    public function test_updating_existing_user_needs_update_permission(): void
    {
        $staff = User::create(['username' => 'staff', 'full_name' => 'Staff', 'email' => 'staff@has.com', 'password' => 'secret', 'role' => 'User']);
        UserAccessControl::create(['user_id' => $staff->id, 'module_id' => $this->users->id, 'can_create' => true, 'can_read' => true, 'can_update' => false, 'can_delete' => false, 'can_approve' => false]);
        User::create(['username' => 'budi', 'full_name' => 'Budi', 'email' => 'budi@has.com', 'password' => 'secret', 'role' => 'User']);

        $this->upload("username,full_name\nbudi,Budi Ganti\n", $staff)
            ->assertStatus(422)
            ->assertJsonFragment(['Row 2: user "budi" already exists and you do not have permission to update users.']);
    }
}
