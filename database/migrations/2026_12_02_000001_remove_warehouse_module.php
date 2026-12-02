<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master gudang pindah ke tab "Warehouse" di Configuration (hak akses ikut
 * MOD_CONFIGURATION). Menu lama MOD_WAREHOUSE dihapus beserta hak aksesnya.
 * Hanya data modul/akses yang dihapus; tabel warehouses tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modules')) {
            return;
        }

        $id = DB::table('modules')->where('module_code', 'MOD_WAREHOUSE')->value('id');
        if (! $id) {
            return;
        }

        DB::table('user_access_controls')->where('module_id', $id)->delete();
        if (Schema::hasTable('logs') && Schema::hasColumn('logs', 'module_id')) {
            DB::table('logs')->where('module_id', $id)->update(['module_id' => null]);
        }
        DB::table('modules')->where('id', $id)->delete();
    }

    public function down(): void
    {
        // Mengembalikan menu saja; hak akses lama tidak dipulihkan.
        if (! Schema::hasTable('modules') || DB::table('modules')->where('module_code', 'MOD_WAREHOUSE')->exists()) {
            return;
        }

        $now = now();
        DB::table('modules')->insert([
            'module_code' => 'MOD_WAREHOUSE',
            'module_name' => 'Warehouses',
            'description' => 'Master data of warehouses / stock storage locations',
            'route_name' => 'warehouse',
            'icon' => 'fa fa-warehouse',
            'group' => 'Master Data',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
