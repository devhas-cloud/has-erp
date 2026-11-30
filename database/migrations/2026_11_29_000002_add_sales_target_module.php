<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul "Sales Target" (target visit & achievement). Akses awal disalin dari
 * Dashboard Achievement. Instalasi baru diisi ModulesTableSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modules') || DB::table('modules')->where('module_code', 'MOD_SALES_TARGET')->exists()) {
            return;
        }

        $source = DB::table('modules')->where('module_code', 'MOD_DASHBOARD_ACHIEVEMENT')->first();
        if (! $source) {
            return;
        }

        $now = now();
        $moduleId = DB::table('modules')->insertGetId([
            'module_code' => 'MOD_SALES_TARGET',
            'module_name' => 'Sales Target',
            'description' => 'Target tahunan per kuartal: visit per salesperson, achievement per divisi pilihan, achievement per salesperson divisi Sales',
            'route_name' => 'sales-target',
            'icon' => 'fa fa-bullseye',
            'group' => 'CRM',
            // Di grup CRM, setelah Opportunity Management.
            'sort_order' => (int) (DB::table('modules')->where('module_code', 'MOD_OPPORTUNITY_MANAGEMENT')->value('sort_order') ?? 70) + 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (DB::table('user_access_controls')->where('module_id', $source->id)->get() as $row) {
            DB::table('user_access_controls')->insert([
                'user_id' => $row->user_id,
                'module_id' => $moduleId,
                'can_create' => $row->can_create,
                'can_read' => $row->can_read,
                'can_update' => $row->can_update,
                'can_delete' => $row->can_delete,
                'can_approve' => $row->can_approve,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $id = DB::table('modules')->where('module_code', 'MOD_SALES_TARGET')->value('id');
        if ($id) {
            DB::table('user_access_controls')->where('module_id', $id)->delete();
            DB::table('modules')->where('id', $id)->delete();
        }
    }
};
