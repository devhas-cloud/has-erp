<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DirectPurchaseItem extends Model
{
    /** Barang: ikut Goods Receipt & stok. */
    public const TYPE_ITEM = 'item';

    /** Biaya lain (ongkos kirim, admin, dsb.): ikut total & PPN, tidak diterima gudang. */
    public const TYPE_CHARGE = 'charge';

    protected $fillable = [
        'direct_purchase_id',
        'line_type',
        'master_product_id',
        'part_number',
        'description',
        'qty',
        'unit',
        'currency',
        'price',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'price' => 'float',
        ];
    }

    public function directPurchase(): BelongsTo
    {
        return $this->belongsTo(DirectPurchase::class);
    }

    public function masterProduct(): BelongsTo
    {
        return $this->belongsTo(MasterProduct::class);
    }

    public function goodsReceiptItems(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class);
    }

    public function isCharge(): bool
    {
        return $this->line_type === self::TYPE_CHARGE;
    }

    public function amount(): float
    {
        return (float) ($this->qty ?? 0) * (float) ($this->price ?? 0);
    }

    /**
     * Qty yang sudah diterima (hanya receipt berstatus posted yang dihitung).
     */
    public function receivedQty(): int
    {
        $items = $this->relationLoaded('goodsReceiptItems')
            ? $this->goodsReceiptItems
            : $this->goodsReceiptItems()->with('goodsReceipt')->get();

        return (int) $items->filter(fn (GoodsReceiptItem $item) => $item->goodsReceipt?->status === GoodsReceipt::STATUS_POSTED)->sum('qty');
    }

    /**
     * Sisa qty yang belum diterima (boleh diterima bertahap).
     */
    public function remainingReceiptQty(): int
    {
        // Baris biaya tidak pernah diterima gudang.
        if ($this->isCharge()) {
            return 0;
        }

        return max(0, (int) ($this->qty ?? 0) - $this->receivedQty());
    }
}
