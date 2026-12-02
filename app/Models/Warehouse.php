<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gudang milik satu branch. Tidak ada lagi gudang "transit": barang milik
 * project cukup ditandai project_id di baris stok, dan barang antar branch
 * tercatat "dalam pengiriman" di dokumen Branch Transfer.
 */
class Warehouse extends Model
{
    public const STATUS_ACTIVE = 'Active';

    public const STATUS_INACTIVE = 'Inactive';

    protected $fillable = [
        'branch_id',
        'code',
        'name',
        'status',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeOfBranch($query, ?int $branchId)
    {
        return $branchId ? $query->where('branch_id', $branchId) : $query;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Nama branch pemilik (untuk label form & laporan).
     */
    public function getBranchLabelAttribute(): string
    {
        return $this->branch?->name ?? 'Tanpa branch';
    }

    public function getFullLabelAttribute(): string
    {
        return $this->code.' — '.$this->name.' ('.$this->branch_label.')';
    }

    /**
     * Tabel yang merujuk gudang => label pemakaian (untuk pesan tolak hapus).
     */
    private const USAGE_REFERENCES = [
        'stocks' => ['warehouse_id' => 'still has stock'],
        'stock_logs' => ['warehouse_id' => 'has stock history'],
        'goods_receipts' => ['warehouse_id' => 'is used in Goods Receipts'],
        'stock_entries' => ['warehouse_id' => 'is used in Stock Entries'],
        'stock_transfers' => ['from_warehouse_id' => 'is used in Stock Transfers', 'to_warehouse_id' => 'is used in Stock Transfers'],
        'branch_transfers' => ['from_warehouse_id' => 'is used in Branch Transfers', 'to_warehouse_id' => 'is used in Branch Transfers'],
        'stock_opnames' => ['warehouse_id' => 'is used in Stock Counts'],
        'packing_lists' => ['warehouse_id' => 'is used in Packing Lists'],
        'delivery_orders' => ['warehouse_id' => 'is used in Delivery Orders'],
        'supplier_returns' => ['warehouse_id' => 'is used in Supplier Returns'],
        'item_loans' => ['warehouse_id' => 'is used in Item Loans'],
        'productions' => ['output_warehouse_id' => 'is used in Production Orders'],
        'material_return_items' => ['warehouse_id' => 'is used in Production Material Returns'],
    ];

    /**
     * Alasan gudang tidak boleh dihapus (masih dipakai dokumen/stok), atau null.
     * Tabel/kolom yang belum ada dilewati.
     */
    public function usageBlocker(): ?string
    {
        foreach (self::USAGE_REFERENCES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column => $reason) {
                if (Schema::hasColumn($table, $column) && DB::table($table)->where($column, $this->id)->exists()) {
                    return $reason;
                }
            }
        }

        return null;
    }
}
