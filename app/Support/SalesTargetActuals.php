<?php

namespace App\Support;

use App\Http\Controllers\DashboardVisitPlannerController;
use App\Models\Project;
use App\Models\ProjectAchievement;
use App\Models\SalesAchievement;
use Illuminate\Http\Request;

/**
 * Realisasi per tahun untuk dibandingkan dengan target:
 *  - visit                : visit Done + baseline SF per salesperson (sama dengan Report Visit)
 *  - division_achievement : project_achievements.amount per divisi
 *  - sales_achievement    : sales_achievements.amount_achieved per salesperson
 * Achievement mengikuti tanggal PO customer project; project Cancelled tidak dihitung.
 *
 * @return array<int, float> subject id => nilai
 */
class SalesTargetActuals
{
    public static function visits(int $year): array
    {
        $data = app(DashboardVisitPlannerController::class)->visitDone(new Request([
            'done_period' => 'custom',
            'done_start' => $year.'-01-01',
            'done_end' => $year.'-12-31',
        ]));

        return $data['people']->mapWithKeys(fn ($p) => [(int) $p['user']->id => (float) $p['done']])->all();
    }

    public static function divisionAchievement(int $year): array
    {
        return ProjectAchievement::query()
            ->join('projects', 'projects.id', '=', 'project_achievements.project_id')
            ->where('projects.status', '!=', Project::STATUS_CANCELLED)
            ->whereYear('projects.po_date', $year)
            ->groupBy('project_achievements.division_id')
            ->selectRaw('project_achievements.division_id AS subject_id, SUM(project_achievements.amount) AS total')
            ->pluck('total', 'subject_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    public static function salesAchievement(int $year): array
    {
        return SalesAchievement::query()
            ->join('projects', 'projects.id', '=', 'sales_achievements.project_id')
            ->where('projects.status', '!=', Project::STATUS_CANCELLED)
            ->whereYear('projects.po_date', $year)
            ->groupBy('sales_achievements.sales_person_id')
            ->selectRaw('sales_achievements.sales_person_id AS subject_id, SUM(sales_achievements.amount_achieved) AS total')
            ->pluck('total', 'subject_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }
}
