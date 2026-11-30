<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rencana target satu tahun (form biasa: dibuat/diubah/dihapus oleh user yang
 * punya akses modul Sales Target). Baris target ada di SalesTargetLine.
 */
class SalesTargetPlan extends Model
{
    protected $fillable = ['year', 'note', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['year' => 'integer'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesTargetLine::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Total target per metrik: [metric => total]. */
    public function totals(): array
    {
        $sums = $this->lines->groupBy('metric')->map(fn ($lines) => (float) $lines->sum('total'));

        return collect(array_keys(SalesTargetLine::METRIC_LABELS))->mapWithKeys(fn ($m) => [$m => (float) ($sums[$m] ?? 0)])->all();
    }
}
