<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul "WhatsApp Outbox" (riwayat & kendali antrian WA). Tanpa akses awal:
 * Admin otomatis bisa membuka; user lain hanya bila diberi akses.
 * Instalasi baru diisi ModulesTableSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modules') || DB::table('modules')->where('module_code', 'MOD_WHATSAPP_OUTBOX')->exists()) {
            return;
        }

        // Diletakkan setelah Finance Notifications; tanpa modul itu (DB kosong /
        // instalasi baru) modul diisi ModulesTableSeeder.
        $after = DB::table('modules')->where('module_code', 'MOD_FINANCE_NOTIFICATION')->value('sort_order');
        if ($after === null) {
            return;
        }

        DB::table('modules')->insert([
            'module_code' => 'MOD_WHATSAPP_OUTBOX',
            'module_name' => 'WhatsApp Outbox',
            'description' => 'WhatsApp message queue: history, gateway status, retry / cancel, pause & resume sending',
            'route_name' => 'whatsapp-outbox',
            'icon' => 'fa fa-paper-plane',
            'group' => 'Master Data',
            'sort_order' => (int) $after + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('modules')->where('module_code', 'MOD_WHATSAPP_OUTBOX')->value('id');
        if ($id) {
            DB::table('user_access_controls')->where('module_id', $id)->delete();
            DB::table('modules')->where('id', $id)->delete();
        }
    }
};
