<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Baris Direct Purchase dibedakan: 'item' (barang, ikut Goods Receipt) dan 'charge'
 * (biaya lain: ongkos kirim, admin, dsb. — ikut total & PPN, tidak diterima gudang,
 * dibebankan, tidak menambah nilai stok). Data lama otomatis 'item'.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('direct_purchase_items', 'line_type')) {
            Schema::table('direct_purchase_items', function (Blueprint $table) {
                $table->string('line_type', 20)->default('item')->after('direct_purchase_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('direct_purchase_items', 'line_type')) {
            Schema::table('direct_purchase_items', function (Blueprint $table) {
                $table->dropColumn('line_type');
            });
        }
    }
};
