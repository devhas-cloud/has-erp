<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul "Visit Target" (dashboard pencapaian target visit). Akses awal disalin dari
 * Dashboard Task Planner. Instalasi baru diisi ModulesTableSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modules') || DB::table('modules')->where('module_code', 'MOD_DASHBOARD_VISIT_TARGET')->exists()) {
            return;
        }

        $source = DB::table('modules')->where('module_code', 'MOD_DASHBOARD_VISIT_PLANNER')->first();
        if (! $source) {
            return;
        }

        $now = now();
        $moduleId = DB::table('modules')->insertGetId([
            'module_code' => 'MOD_DASHBOARD_VISIT_TARGET',
            'module_name' => 'Visit Target',
            'description' => 'Pencapaian target visit salesperson per divisi & personal: target, aktual, sisa per kuartal',
            'route_name' => 'dashboard-visit-target',
            'icon' => 'fa fa-person-walking',
            'group' => 'Dashboard',
            'sort_order' => (int) $source->sort_order + 1,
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
        $id = DB::table('modules')->where('module_code', 'MOD_DASHBOARD_VISIT_TARGET')->value('id');
        if ($id) {
            DB::table('user_access_controls')->where('module_id', $id)->delete();
            DB::table('modules')->where('id', $id)->delete();
        }
    }
};
