<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris target per kuartal untuk satu subjek (salesperson atau divisi).
 * total = q1 + q2 + q3 + q4.
 */
class SalesTargetLine extends Model
{
    public const METRIC_VISIT = 'visit';

    public const METRIC_DIVISION = 'division_achievement';

    public const METRIC_SALES = 'sales_achievement';

    public const METRIC_LABELS = [
        self::METRIC_VISIT => 'Visits',
        self::METRIC_DIVISION => 'Division Achievement',
        self::METRIC_SALES => 'Sales Achievement',
    ];

    public const SUBJECT_USER = 'user';

    public const SUBJECT_DIVISION = 'division';

    /** Divisi asal salesperson yang diberi target achievement personal. */
    public const SALES_DIVISION = 'Sales';

    protected $fillable = ['sales_target_plan_id', 'metric', 'subject_type', 'subject_id', 'q1', 'q2', 'q3', 'q4', 'total', 'note'];

    protected function casts(): array
    {
        return ['q1' => 'float', 'q2' => 'float', 'q3' => 'float', 'q4' => 'float', 'total' => 'float', 'subject_id' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SalesTargetPlan::class, 'sales_target_plan_id');
    }

    public static function subjectTypeOf(string $metric): string
    {
        return $metric === self::METRIC_DIVISION ? self::SUBJECT_DIVISION : self::SUBJECT_USER;
    }

    public static function isMoney(string $metric): bool
    {
        return $metric !== self::METRIC_VISIT;
    }
}
