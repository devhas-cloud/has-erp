<?php

namespace App\Services;

use App\Models\ItemLoanItem;
use App\Models\MasterProduct;
use App\Models\PackingListItem;
use App\Models\Stock;
use App\Models\StockLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Satu-satunya tempat yang mengubah qty/posisi baris stok. Setiap perubahan
 * mencatat stock_logs. Panggil di dalam DB::transaction; baris yang akan
 * dikurangi/dipindah harus dikunci lebih dulu lewat lock().
 *
 * Parameter $log: ['date' => 'Y-m-d', 'ref_type' => ?, 'ref_id' => ?,
 * 'note' => ?, 'goods_request_item_id' => ?].
 *
 * Material (is_material) = SATU baris saldo permanen per produk + gudang +
 * kepemilikan (stok bebas / project). Semua barang masuk menambah saldo itu
 * dengan harga rata-rata tertimbang; tanpa lacak lot. Riwayat masuk/keluar
 * per dokumen ada di stock_logs (harga saat itu ikut dicatat).
 * Barang ber-SN = 1 baris per unit.
 *
 * Reservasi: qty yang dipesan Packing List Siap Kirim tidak bisa diambil,
 * dipindah, atau dikurangi opname. Posting DO melepas PKL-nya (status
 * Terkirim) lebih dulu, baru mengambil stoknya.
 *
 * Pinjaman (Item Loan): unit ber-SN yang sedang dipinjam tetap tercatat di stok
 * (qty tidak berubah) tetapi ditahan — tidak bisa diambil, dipindah, atau
 * dikurangi opname sampai pengembaliannya dicatat.
 */
class StockService
{
    /** Batas unit barang ber-SN per baris dokumen (pengaman salah set is_material). */
    public const MAX_SERIAL_UNITS = 1000;

    public static function round(float $value): float
    {
        return round($value, 4);
    }

    /**
     * Kunci baris stok (urut id agar tidak deadlock) dan kembalikan keyBy id.
     *
     * @return Collection<int, Stock>
     */
    public function lock(iterable $ids): Collection
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values();

        return Stock::with('masterProduct')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Normalisasi daftar SN dari input (array atau teks per baris/koma).
     *
     * @return array<int, string>
     */
    public static function parseSerials(array|string|null $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/[\r\n,;]+/', $input) ?: [];
        }

        return array_values(array_filter(array_map(fn ($sn) => trim((string) $sn), $input ?? []), fn ($sn) => $sn !== ''));
    }

    /**
     * Barang masuk: material menambah baris saldo (lihat addToBalance); barang
     * ber-SN = 1 baris baru per unit, SN boleh sebagian/kosong.
     *
     * @param  array  $attrs  warehouse_id, project_id, received_date, expiry_date, batch_number,
     *                        supplier_id, warranty_until, unit, unit_cost, source_type, source_id, note
     * @return Collection<int, Stock>
     */
    public function receive(MasterProduct $product, float $qty, array $attrs, array $serials, array $log, string $type = StockLog::TYPE_IN): Collection
    {
        $qty = self::round($qty);
        if ($qty <= 0) {
            throw new StockException('Qty of '.$product->code.' must be greater than 0.');
        }

        $serials = self::parseSerials($serials);
        $rows = collect();
        $base = array_merge($attrs, [
            'master_product_id' => $product->id,
            'is_material' => $product->isMaterial(),
            'created_by' => Auth::id(),
        ]);

        if ($product->isMaterial()) {
            if ($serials) {
                throw new StockException($product->code.' is a material (quantity-based) and does not use serial numbers.');
            }
            $balance = $this->addToBalance($product, $qty, (int) $attrs['warehouse_id'], isset($attrs['project_id']) ? (int) $attrs['project_id'] : null, (float) ($attrs['unit_cost'] ?? 0), $attrs, $type, $log);

            return collect([$balance]);
        } else {
            $units = $this->assertWholeUnits($product, $qty);
            if (count($serials) > $units) {
                throw new StockException('Number of serial numbers for '.$product->code.' ('.count($serials).') exceeds the qty ('.$units.').');
            }
            $this->assertSerialsAvailable($product, $serials);
            for ($i = 0; $i < $units; $i++) {
                $rows->push(Stock::create($base + ['qty_in' => 1, 'qty' => 1, 'serial_number' => $serials[$i] ?? null]));
            }
        }

        foreach ($rows as $stock) {
            $this->writeLog($stock, $type, $stock->qty, $log);
        }

        return $rows;
    }

    /**
     * Kurangi baris stok (DO, pemakaian internal, retur supplier).
     * Material boleh sebagian; barang ber-SN selalu utuh dan wajib ber-SN bila $requireSerial.
     *
     * $unitCost (material saja): keluar dengan harga tertentu, bukan harga rata-rata
     * saldo — mis. retur ke supplier dengan harga penerimaan aslinya. Nilai yang keluar
     * = qty x $unitCost, harga rata-rata sisa saldo dihitung ulang dari nilai sisanya.
     */
    public function take(Stock $stock, float $qty, string $type, array $log, bool $requireSerial = true, ?float $unitCost = null): StockLog
    {
        $qty = $this->assertTakeable($stock, $qty);
        if ($requireSerial && ! $stock->canLeave()) {
            throw new StockException('Unit '.$this->label($stock).' has no serial number. Enter it on the Complete Stock Data page before issuing.');
        }

        $before = (float) $stock->qty;
        $stock->qty = $this->remaining($before - $qty);
        if ($unitCost !== null && ! $stock->isSerialized() && $stock->qty > Stock::EPSILON) {
            $remainingValue = $before * (float) $stock->unit_cost - $qty * $unitCost;
            $stock->unit_cost = round(max(0.0, $remainingValue) / $stock->qty, 4);
        }
        $stock->save();

        return $this->writeLog($stock, $type, -$qty, $log, null, $stock->isSerialized() ? null : $unitCost);
    }

    /**
     * Pindah gudang dan/atau kepemilikan project. Pindah utuh bila qty = sisa
     * (baris yang sama), selain itu baris dipecah (parent_id). Barang ber-SN
     * selalu pindah utuh dan boleh tanpa SN.
     *
     * @param  string  $kind  StockLog::TYPE_TRANSFER_OUT (transfer) atau StockLog::TYPE_ALLOCATE (alokasi project)
     */
    public function move(Stock $stock, float $qty, int $warehouseId, ?int $projectId, string $kind, array $log): Stock
    {
        $qty = $this->assertTakeable($stock, $qty);
        if ((int) $stock->warehouse_id === $warehouseId && (int) $stock->project_id === (int) $projectId) {
            throw new StockException('The target warehouse and project of '.$this->label($stock).' are the same as the source.');
        }

        [$outType, $inType] = $kind === StockLog::TYPE_ALLOCATE
            ? [StockLog::TYPE_ALLOCATE, StockLog::TYPE_ALLOCATE]
            : [StockLog::TYPE_TRANSFER_OUT, StockLog::TYPE_TRANSFER_IN];

        // Material: saldo asal berkurang, saldo tujuan bertambah (harga rata-rata di tujuan).
        if (! $stock->isSerialized()) {
            $cost = (float) $stock->unit_cost;
            $stock->qty = $this->remaining($stock->qty - $qty);
            $stock->save();
            $this->writeLog($stock, $outType, -$qty, $log);

            return $this->addToBalance($stock->masterProduct, $qty, $warehouseId, $projectId, $cost, $stock->only(['unit', 'supplier_id']), $inType, $log);
        }

        if (abs($qty - $stock->qty) < Stock::EPSILON) {
            $this->writeLog($stock, $outType, -$qty, $log, 0.0);
            $stock->update(['warehouse_id' => $warehouseId, 'project_id' => $projectId]);
            $this->writeLog($stock, $inType, $qty, $log);

            return $stock;
        }

        $stock->qty = $this->remaining($stock->qty - $qty);
        $stock->save();
        $this->writeLog($stock, $outType, -$qty, $log);

        $child = $this->split($stock, $qty, ['warehouse_id' => $warehouseId, 'project_id' => $projectId]);
        $this->writeLog($child, $inType, $qty, $log);

        return $child;
    }

    /**
     * Penyesuaian opname. Minus: kurangi (tidak boleh di bawah 0). Plus: naik
     * sampai qty_in; kelebihannya menjadi baris baru (dikembalikan).
     */
    public function adjust(Stock $stock, float $delta, array $log): ?Stock
    {
        $delta = self::round($delta);
        if (abs($delta) < Stock::EPSILON) {
            return null;
        }

        if ($delta < 0) {
            $this->assertNotOnLoan($stock);
            if ($stock->qty + $delta < -Stock::EPSILON) {
                throw new StockException('The adjustment of '.$this->label($stock).' would make stock negative (current balance '.self::round($stock->qty).', variance '.$delta.').');
            }
            $reserved = PackingListItem::reservedQty($stock->id);
            if ($stock->qty + $delta < $reserved - Stock::EPSILON) {
                throw new StockException($this->reservedMessage($stock, $reserved));
            }
            $stock->qty = $this->remaining($stock->qty + $delta);
            $stock->save();
            $this->writeLog($stock, StockLog::TYPE_ADJUST, $delta, $log);

            return null;
        }

        // Material: saldo naik langsung (total masuk ikut naik), tanpa baris baru.
        if (! $stock->isSerialized()) {
            $stock->qty_in = self::round($stock->qty_in + $delta);
            $stock->qty = self::round($stock->qty + $delta);
            $stock->save();
            $this->writeLog($stock, StockLog::TYPE_ADJUST, $delta, $log);

            return null;
        }

        $room = self::round($stock->qty_in - $stock->qty);
        $increase = min($delta, $room);
        if ($increase > Stock::EPSILON) {
            $stock->qty = self::round($stock->qty + $increase);
            $stock->save();
            $this->writeLog($stock, StockLog::TYPE_ADJUST, $increase, $log);
        }

        $rest = self::round($delta - max($increase, 0));
        if ($rest <= Stock::EPSILON) {
            return null;
        }
        if ($stock->isSerialized()) {
            throw new StockException('Unit '.$this->label($stock).' is a serialized item; its qty cannot exceed 1.');
        }

        $child = $this->split($stock, $rest, []);
        $this->writeLog($child, StockLog::TYPE_ADJUST, $rest, $log);

        return $child;
    }

    /**
     * Unit ber-SN yang sudah keluar (qty 0) kembali masuk, mis. retur dari
     * customer atau ditemukan saat opname. Riwayat SN tetap satu baris.
     */
    public function reactivate(Stock $stock, int $warehouseId, ?int $projectId, string $type, array $log): Stock
    {
        if ($stock->qty > Stock::EPSILON) {
            throw new StockException($this->label($stock).' is still in stock.');
        }

        $stock->update(['qty' => 1, 'warehouse_id' => $warehouseId, 'project_id' => $projectId]);
        $this->writeLog($stock, $type, 1, $log);

        return $stock;
    }

    /**
     * Barang tiba dari pengiriman antar branch. Barang ber-SN kembali ke baris
     * SN-nya sendiri (riwayat satu jalur); material menambah saldo gudang tujuan
     * dengan harga saat dikirim ($unitCost, default harga baris asal).
     */
    public function arrive(Stock $origin, float $qty, int $warehouseId, ?int $projectId, array $log, ?float $unitCost = null): Stock
    {
        $qty = self::round($qty);
        if ($qty <= 0) {
            throw new StockException('Qty of '.$this->label($origin).' must be greater than 0.');
        }

        if ($origin->isSerialized()) {
            return $this->reactivate($origin, $warehouseId, $projectId, StockLog::TYPE_SHIP_IN, $log);
        }

        return $this->addToBalance($origin->masterProduct, $qty, $warehouseId, $projectId, $unitCost ?? (float) $origin->unit_cost, $origin->only(['unit', 'supplier_id']), StockLog::TYPE_SHIP_IN, $log);
    }

    /**
     * Baris saldo material untuk produk + gudang + kepemilikan (null bila belum ada).
     * Saldo yang habis tetap baris yang sama dan terisi lagi saat barang masuk.
     */
    public static function balanceRow(int $productId, int $warehouseId, ?int $projectId, bool $lock = false): ?Stock
    {
        return Stock::pool($productId, $warehouseId, $projectId)
            ->whereNull('serial_number')
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /**
     * Tambah qty ke saldo material (buat baris saldo bila belum ada). Harga
     * saldo = rata-rata tertimbang; log 'in' mencatat harga barang yang masuk.
     * Produk dikunci lebih dulu agar dua transaksi bersamaan tidak membuat dua saldo.
     */
    private function addToBalance(MasterProduct $product, float $qty, int $warehouseId, ?int $projectId, float $unitCost, array $attrs, string $type, array $log): Stock
    {
        $qty = self::round($qty);
        MasterProduct::whereKey($product->id)->lockForUpdate()->value('id');
        $balance = self::balanceRow($product->id, $warehouseId, $projectId, true);

        if (! $balance) {
            $balance = Stock::create(array_merge(
                collect($attrs)->only(['received_date', 'expiry_date', 'batch_number', 'supplier_id', 'warranty_until', 'unit', 'source_type', 'source_id', 'note'])->all(),
                [
                    'master_product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'project_id' => $projectId,
                    'is_material' => true,
                    'serial_number' => null,
                    'qty_in' => $qty,
                    'qty' => $qty,
                    'unit_cost' => round($unitCost, 4),
                    'received_date' => $attrs['received_date'] ?? ($log['date'] ?? now()->toDateString()),
                    'created_by' => Auth::id(),
                ]
            ));
            $balance->setRelation('masterProduct', $product);
            $this->writeLog($balance, $type, $qty, $log, null, $unitCost);

            return $balance;
        }

        $current = max(0.0, (float) $balance->qty);
        $total = self::round($current + $qty);
        $balance->unit_cost = $total > Stock::EPSILON
            ? round(($current * (float) $balance->unit_cost + $qty * $unitCost) / $total, 4)
            : round($unitCost, 4);
        $balance->qty_in = self::round((float) $balance->qty_in + $qty);
        $balance->qty = $total;
        // Saldo tanpa lacak lot: kedaluwarsa = yang paling dekat, supplier & garansi = masuk terakhir.
        if (! empty($attrs['expiry_date']) && (! $balance->expiry_date || $balance->expiry_date->gt(\Illuminate\Support\Carbon::parse($attrs['expiry_date'])))) {
            $balance->expiry_date = $attrs['expiry_date'];
        }
        foreach (['supplier_id', 'warranty_until', 'unit'] as $key) {
            if (! empty($attrs[$key])) {
                $balance->{$key} = $attrs[$key];
            }
        }
        if (! empty($attrs['batch_number']) && $balance->batch_number !== $attrs['batch_number']) {
            $balance->batch_number = null;
        }
        $balance->save();
        $balance->setRelation('masterProduct', $product);
        $this->writeLog($balance, $type, $qty, $log, null, $unitCost);

        return $balance;
    }

    /**
     * Lengkapi/koreksi SN, batch, kedaluwarsa, garansi (hanya selama di stok).
     * Kembalikan null bila tidak ada perubahan.
     */
    public function updateDetails(Stock $stock, array $changes, array $log): ?StockLog
    {
        if (! $stock->is_open) {
            throw new StockException('Data '.$this->label($stock).' cannot be changed because the item has been issued.');
        }

        $labels = ['serial_number' => 'SN', 'batch_number' => 'Batch', 'expiry_date' => 'Expiry', 'warranty_until' => 'Warranty'];
        $diff = [];
        foreach (array_intersect_key($changes, $labels) as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            $value = $value === '' ? null : $value;
            $old = $stock->{$field} instanceof \DateTimeInterface ? $stock->{$field}->format('Y-m-d') : $stock->{$field};
            if ((string) $old === (string) $value) {
                continue;
            }
            if ($field === 'serial_number') {
                if (! $stock->isSerialized() && $value !== null) {
                    throw new StockException($stock->masterProduct?->code.' is a material and does not use serial numbers.');
                }
                if ($value !== null) {
                    $this->assertSerialsAvailable($stock->masterProduct, [$value], $stock->id);
                }
            }
            $diff[] = $labels[$field].': '.($old ?? '—').' → '.($value ?? '—');
            $stock->{$field} = $value;
        }

        if (! $diff) {
            return null;
        }

        $stock->save();

        return $this->writeLog($stock, StockLog::TYPE_DETAIL_UPDATE, 0, array_merge($log, ['note' => implode('; ', $diff)]));
    }

    /**
     * Pastikan baris stok berada di posisi yang diharapkan dokumen.
     * $projectId: null = harus stok bebas; false = project apa saja.
     */
    public function assertPosition(Stock $stock, ?int $warehouseId, int|false|null $projectId): void
    {
        if ($warehouseId !== null && (int) $stock->warehouse_id !== $warehouseId) {
            throw new StockException($this->label($stock).' is not in the selected warehouse.');
        }
        if ($projectId === false) {
            return;
        }
        if ((int) $stock->project_id !== (int) $projectId) {
            throw new StockException($this->label($stock).($projectId ? ' does not belong to the selected project.' : ' is not general stock (already project-owned).'));
        }
    }

    public function label(Stock $stock): string
    {
        return trim(($stock->masterProduct?->code ?? 'Item').' '.$stock->identity_label);
    }

    private function assertTakeable(Stock $stock, float $qty): float
    {
        $qty = self::round($qty);
        if ($qty <= 0) {
            throw new StockException('Qty of '.$this->label($stock).' must be greater than 0.');
        }
        if ($qty > $stock->qty + Stock::EPSILON) {
            throw new StockException('Only '.self::round($stock->qty).' of '.$this->label($stock).' remains (requested '.$qty.').');
        }
        $this->assertNotOnLoan($stock);
        $reserved = PackingListItem::reservedQty($stock->id);
        if ($reserved > Stock::EPSILON && $qty > $stock->qty - $reserved + Stock::EPSILON) {
            throw new StockException($this->reservedMessage($stock, $reserved));
        }
        if ($stock->isSerialized() && abs($qty - $stock->qty) >= Stock::EPSILON) {
            throw new StockException($this->label($stock).' is a serialized item and must be taken whole.');
        }

        return min($qty, $stock->qty);
    }

    /** Qty baris stok yang belum dipesan Packing List Siap Kirim dan tidak sedang dipinjam. */
    public static function available(Stock $stock, ?int $exceptPackingListId = null): float
    {
        return max(0.0, self::round($stock->qty
            - PackingListItem::reservedQty($stock->id, $exceptPackingListId)
            - ItemLoanItem::onLoanQty($stock->id)));
    }

    /**
     * Catat riwayat tanpa mengubah qty (mis. unit dipinjamkan / dikembalikan):
     * tampil di kartu stok, saldo & nilai tetap.
     */
    public function note(Stock $stock, string $type, array $log): StockLog
    {
        return $this->writeLog($stock, $type, 0.0, $log);
    }

    /** Unit yang sedang dipinjam tidak boleh diambil / dipindah / dikurangi. */
    public function assertNotOnLoan(Stock $stock): void
    {
        $loanItem = ItemLoanItem::activeFor($stock->id);
        if ($loanItem) {
            throw new StockException($this->label($stock).' is on loan ('.$loanItem->itemLoan->loan_number.' · '
                .$loanItem->itemLoan->borrowerLabel().'). Record its return in Item Loan first.');
        }
    }

    private function reservedMessage(Stock $stock, float $reserved): string
    {
        return $this->label($stock).': '.self::round($reserved).' of the remaining '.self::round($stock->qty).' is reserved by a Ready to Ship Packing List. Reopen that Packing List first to use it.';
    }

    private function assertWholeUnits(MasterProduct $product, float $qty): int
    {
        if (abs($qty - round($qty)) >= Stock::EPSILON) {
            throw new StockException('Qty of '.$product->code.' must be a whole number because it is a serialized item.');
        }
        $units = (int) round($qty);
        if ($units > self::MAX_SERIAL_UNITS) {
            throw new StockException($product->code.' is a serialized item (1 line per unit); qty '.$units.' is too large. If this item is quantity-based, change it to Material in the product master.');
        }

        return $units;
    }

    /**
     * @param  array<int, string>  $serials
     */
    private function assertSerialsAvailable(MasterProduct $product, array $serials, ?int $exceptStockId = null): void
    {
        if (! $serials) {
            return;
        }

        $dupes = array_keys(array_filter(array_count_values($serials), fn ($n) => $n > 1));
        if ($dupes) {
            throw new StockException('Serial numbers of '.$product->code.' entered more than once: '.implode(', ', $dupes).'.');
        }

        $taken = Stock::where('master_product_id', $product->id)
            ->whereIn('serial_number', $serials)
            ->when($exceptStockId, fn ($q) => $q->whereKeyNot($exceptStockId))
            ->pluck('serial_number')->all();
        if ($taken) {
            throw new StockException('Serial numbers of '.$product->code.' already registered: '.implode(', ', $taken).'.');
        }
    }

    private function split(Stock $stock, float $qty, array $position): Stock
    {
        return Stock::create(array_merge($stock->only([
            'master_product_id', 'warehouse_id', 'project_id', 'is_material', 'batch_number', 'received_date',
            'expiry_date', 'supplier_id', 'warranty_until', 'unit', 'unit_cost', 'source_type', 'source_id', 'note',
        ]), $position, [
            'serial_number' => null,
            'qty_in' => $qty,
            'qty' => $qty,
            'parent_id' => $stock->id,
            'created_by' => Auth::id(),
        ]));
    }

    private function remaining(float $qty): float
    {
        $qty = self::round($qty);

        return $qty < 0.0001 ? 0.0 : $qty;
    }

    private function writeLog(Stock $stock, string $type, float $qty, array $log, ?float $qtyAfter = null, ?float $unitCost = null): StockLog
    {
        return StockLog::create([
            'stock_id' => $stock->id,
            'master_product_id' => $stock->master_product_id,
            'warehouse_id' => $stock->warehouse_id,
            'project_id' => $stock->project_id,
            'is_material' => $stock->is_material,
            'log_date' => $log['date'] ?? now()->toDateString(),
            'type' => $type,
            'qty' => self::round($qty),
            'qty_after' => self::round($qtyAfter ?? $stock->qty),
            'unit_cost' => $unitCost !== null ? round($unitCost, 4) : $stock->unit_cost,
            'ref_type' => $log['ref_type'] ?? null,
            'ref_id' => $log['ref_id'] ?? null,
            'goods_request_item_id' => $log['goods_request_item_id'] ?? null,
            'note' => isset($log['note']) ? mb_substr((string) $log['note'], 0, 255) : null,
            'created_by' => Auth::id(),
        ]);
    }
}
