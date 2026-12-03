<?php

use App\Models\Currency;
use App\Support\ProductPricing;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perbaikan data: item Configuration / template bermata uang asing yang harga jualnya
 * terkena konversi kurs dua kali (master selling_price sudah Rupiah, lalu dikali kurs
 * lagi -> nilai triliunan). Ciri pasti: "harga valas" > 100x harga beli valas, padahal
 * rumus normal (ProductPricing) hanya ~2.3x. Harga dihitung ulang dari harga beli yang
 * tersimpan di item, dengan kurs saat ini — sama dengan Quotation. Hanya nilai yang
 * diubah; skema tidak berubah. Baris lama dengan rumus lain tidak disentuh.
 */
return new class extends Migration
{
    private const TABLES = ['quote_configuration_items', 'configuration_template_items'];

    public function up(): void
    {
        if (! Schema::hasTable('currencies')) {
            return;
        }

        $base = Currency::baseName();
        $currencies = Currency::all()->keyBy(fn (Currency $c) => strtoupper($c->name));

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $rows = DB::table($table)
                ->whereNotNull('currency')
                ->where('currency', '!=', $base)
                ->where('purchase_price_currency', '>', 0)
                ->whereRaw('selling_price_currency > purchase_price_currency * 100')
                ->get(['id', 'currency', 'qty', 'purchase_price_currency']);

            foreach ($rows as $row) {
                $currency = $currencies[strtoupper((string) $row->currency)] ?? null;
                $pricing = (int) $row->qty > 0
                    ? ProductPricing::price($currency, $row->purchase_price_currency)
                    : ['price_currency' => 0.0, 'price_idr' => 0.0];

                DB::table($table)->where('id', $row->id)->update([
                    'selling_price_currency' => round((float) $pricing['price_currency'], 2),
                    'selling_price' => round((float) $pricing['price_idr'], 2),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Nilai lama (hasil kurs ganda) memang salah; tidak dikembalikan.
    }
};
