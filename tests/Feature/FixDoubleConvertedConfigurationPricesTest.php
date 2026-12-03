<?php

namespace Tests\Feature;

use App\Models\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migration perbaikan harga item Configuration yang terkena konversi kurs dua kali.
 */
class FixDoubleConvertedConfigurationPricesTest extends TestCase
{
    use RefreshDatabase;

    private int $configId;

    private function item(array $values): int
    {
        return DB::table('quote_configuration_items')->insertGetId(array_merge([
            'quote_configuration_id' => $this->configId, 'description' => 'item', 'qty' => 1, 'sort_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ], $values));
    }

    public function test_only_double_converted_rows_are_recomputed(): void
    {
        Currency::create(['name' => 'IDR', 'symbol' => 'Rp', 'rate' => 1, 'is_base' => true, 'status' => 'Active']);
        Currency::create(['name' => 'USD', 'symbol' => '$', 'rate' => 20000, 'is_base' => false, 'status' => 'Active']);

        $this->configId = DB::table('quote_configurations')->insertGetId(['status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        // Kurs ganda: "harga valas" 18 jt (sebenarnya Rupiah) × 20.000.
        $doubled = $this->item(['currency' => 'USD', 'purchase_price_currency' => 375, 'selling_price_currency' => 18000000, 'selling_price' => 360000000000]);
        // Qty 0 -> harga 0.
        $zeroQty = $this->item(['currency' => 'USD', 'qty' => 0, 'purchase_price_currency' => 375, 'selling_price_currency' => 18000000, 'selling_price' => 360000000000]);
        // Baris lama dengan rumus lain (bukan kurs ganda) dan baris Rupiah: tidak disentuh.
        $legacy = $this->item(['currency' => 'USD', 'purchase_price_currency' => 0, 'selling_price_currency' => 1278, 'selling_price' => 25560000]);
        $base = $this->item(['currency' => 'IDR', 'purchase_price_currency' => 1000, 'selling_price_currency' => 2000, 'selling_price' => 2000]);

        $migration = require database_path('migrations/2026_12_03_000001_fix_double_converted_configuration_prices.php');
        $migration->up();

        // 375 / 0.43 = 872.09 USD × 20.000 = 17.44 jt -> dibulatkan ke atas (kelipatan 1 jt) 18,000,000.
        $row = DB::table('quote_configuration_items')->find($doubled);
        $this->assertEquals(872.09, (float) $row->selling_price_currency);
        $this->assertEquals(18000000, (float) $row->selling_price);

        $this->assertEquals(0, (float) DB::table('quote_configuration_items')->find($zeroQty)->selling_price);
        $this->assertEquals(25560000, (float) DB::table('quote_configuration_items')->find($legacy)->selling_price);
        $this->assertEquals(2000, (float) DB::table('quote_configuration_items')->find($base)->selling_price);
    }
}
