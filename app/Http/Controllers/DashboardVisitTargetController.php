<?php

namespace App\Http\Controllers;

use App\Models\SalesTargetLine;
use App\Models\SalesTargetPlan;
use App\Models\User;
use App\Support\ModuleAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Dashboard Visit Target: pencapaian target visit salesperson per divisi &
 * personal untuk Q1–Q4 / setahun. Target dari Sales Target (metric visit),
 * aktual = visit Done + baseline SF (sama dengan Report Visit,
 * DashboardVisitPlannerController::visitDone). Pemegang hak approve modul
 * melihat semua divisi (bisa difilter); selain itu hanya divisinya sendiri.
 */
class DashboardVisitTargetController extends Controller
{
    public const PERIODS = ['q1' => 'Q1', 'q2' => 'Q2', 'q3' => 'Q3', 'q4' => 'Q4', 'all' => 'All'];

    public const MODULE_CODE = 'MOD_DASHBOARD_VISIT_TARGET';

    /** Hak approve modul = boleh melihat semua divisi. */
    private function canSeeAll(): bool
    {
        return ModuleAccess::for(Auth::user())->module(self::MODULE_CODE)->canApprove();
    }

    /**
     * Divisi yang ditampilkan: null = semua (hanya pemegang approve), 0 = tanpa divisi,
     * selain itu id divisi. Non-approve dipaksa ke divisinya sendiri.
     */
    private function divisionFilter(Request $request): ?int
    {
        if (! $this->canSeeAll()) {
            return (int) (Auth::user()->division_id ?? -1);
        }
        $value = $request->input('division', 'all');

        return $value === 'all' || $value === null || $value === '' ? null : (int) $value;
    }

    public function index(Request $request)
    {
        [$year, $period] = $this->filters($request);
        [$start, $end] = $this->range($year, $period);
        $pace = $this->pace($start, $end);

        $targets = SalesTargetPlan::where('year', $year)->first()?->lines()
            ->where('metric', SalesTargetLine::METRIC_VISIT)->get()->keyBy('subject_id') ?? collect();

        $actual = $this->visitDone($start, $end);
        $people = $actual['people']->mapWithKeys(fn ($p) => [(int) $p['user']->id => $p]);

        // Salesperson dengan target tetapi bukan salesperson lagi tetap tampil (aktual 0).
        $extraIds = $targets->keys()->diff($people->keys())->all();
        $extra = $extraIds ? User::with('division:id,division_name')->whereIn('id', $extraIds)->get() : collect();

        $allRows = $people->map(fn ($p) => $this->row($p['user'], $this->divisionName($p['division']), (float) $p['done'], $targets->get($p['user']->id), $period, $pace))
            ->merge($extra->map(fn (User $u) => $this->row($u, $u->division?->division_name ?? 'No Division', 0.0, $targets->get($u->id), $period, $pace)))
            ->values();

        $canSeeAll = $this->canSeeAll();
        $division = $this->divisionFilter($request);
        $scoped = $division === null ? $allRows : $allRows->where('division_id', $division)->values();
        // Fokus pada target: hanya salesperson yang punya target visit pada periode ini.
        $rows = $scoped->where('has_target', true)->values();
        $withoutTarget = $scoped->where('has_target', false)->count();
        // Pilihan filter divisi (pemegang approve): divisi yang punya target visit.
        $divisionOptions = $allRows->where('has_target', true)->groupBy('division_id')
            ->map(fn ($items, $id) => ['id' => (int) $id, 'name' => $items->first()['division'], 'members' => $items->count()])
            ->sortBy(fn ($d) => [$d['id'] === 0 ? 1 : 0, mb_strtolower($d['name'])])->values();

        $divisions = $rows->groupBy('division_id')->map(function ($items, $id) use ($pace) {
            $target = (float) $items->sum('target');
            $actual = (float) $items->sum('actual');

            return $this->summary($target, $actual, $pace) + [
                'id' => (int) $id,
                'name' => $items->first()['division'],
                'members' => $items->count(),
                'rows' => $items->sortBy(fn ($r) => [$r['has_target'] ? 0 : 1, $r['pct'] ?? 0, mb_strtolower($r['name'])])->values(),
            ];
        })->sortBy(fn ($d) => [$d['name'] === 'No Division' ? 1 : 0, mb_strtolower($d['name'])])->values();

        return view('dashboard-visit-target.index', [
            'year' => $year,
            'period' => $period,
            'periods' => self::PERIODS,
            'start' => $start,
            'end' => $end,
            'pace' => $pace,
            'overall' => $this->summary((float) $rows->sum('target'), (float) $rows->sum('actual'), $pace),
            'divisions' => $divisions,
            'hasPlan' => $targets->isNotEmpty(),
            'canSeeAll' => $canSeeAll,
            'withoutTarget' => $withoutTarget,
            'division' => $division,
            'divisionOptions' => $divisionOptions,
            'myDivisionName' => Auth::user()->division?->division_name,
            'years' => collect(range(now()->year + 1, now()->year - 4))
                ->merge(SalesTargetPlan::pluck('year'))->unique()->sortDesc()->values(),
        ]);
    }

    /** Rincian visit selesai satu salesperson pada periode terpilih (modal). */
    public function detail(Request $request): JsonResponse
    {
        [$year, $period] = $this->filters($request);
        [$start, $end] = $this->range($year, $period);
        $userId = $request->integer('user_id');
        $subject = User::find($userId);
        abort_unless($subject, 404, 'Salesperson not found.');
        // Tanpa hak approve hanya boleh melihat salesperson divisinya sendiri.
        abort_unless($this->canSeeAll() || ((int) $subject->division_id === (int) Auth::user()->division_id && Auth::user()->division_id), 403, 'You can only see salespeople of your own division.');

        $data = $this->visitDone($start, $end, $userId);
        $person = $data['people']->first(fn ($p) => (int) $p['user']->id === $userId);

        return response()->json([
            'name' => $person['user']->display_name ?? User::find($userId)?->display_name,
            'division' => isset($person['division']) ? $this->divisionName($person['division']) : '—',
            'period' => self::PERIODS[$period].' '.$year.' · '.$start->format('d M Y').' – '.$end->format('d M Y'),
            'summary' => [
                'done' => $person['done'] ?? 0,
                'erp' => $person['erp'] ?? 0,
                'baseline' => $person['baseline'] ?? 0,
            ],
            'visits' => $data['detail']['visits'],
            'baselines' => $data['detail']['baselines'],
        ]);
    }

    /** Report Visit memakai label Indonesia untuk user tanpa divisi. */
    private function divisionName(?string $name): string
    {
        return $name === null || $name === '' || $name === 'Tanpa Divisi' ? 'No Division' : $name;
    }

    private function filters(Request $request): array
    {
        $year = (int) $request->input('year', now()->year);
        $year = $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
        $period = array_key_exists($request->input('period'), self::PERIODS)
            ? $request->input('period')
            : ($year === (int) now()->year ? 'q'.now()->quarter : 'all');

        return [$year, $period];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(int $year, string $period): array
    {
        if ($period === 'all') {
            return [Carbon::create($year, 1, 1)->startOfDay(), Carbon::create($year, 12, 31)->startOfDay()];
        }
        $q = (int) substr($period, 1);
        $start = Carbon::create($year, ($q - 1) * 3 + 1, 1)->startOfDay();

        return [$start, $start->copy()->addMonthsNoOverflow(3)->subDay()];
    }

    /**
     * Porsi periode yang sudah lewat (0–1) untuk penanda on track / behind.
     * null = periode belum dimulai.
     */
    private function pace(Carbon $start, Carbon $end): ?float
    {
        $today = now()->startOfDay();
        if ($today->lt($start)) {
            return null;
        }
        if ($today->gt($end)) {
            return 1.0;
        }

        return ($start->diffInDays($today) + 1) / ($start->diffInDays($end) + 1);
    }

    private function visitDone(Carbon $start, Carbon $end, ?int $userId = null): array
    {
        return app(DashboardVisitPlannerController::class)->visitDone(new Request([
            'done_period' => 'custom',
            'done_start' => $start->toDateString(),
            'done_end' => $end->toDateString(),
        ]), $userId);
    }

    private function row(User $user, string $division, float $actual, ?SalesTargetLine $line, string $period, ?float $pace): array
    {
        $target = $line ? (float) ($period === 'all' ? $line->total : $line->{$period}) : 0.0;

        return $this->summary($target, $actual, $pace) + [
            'id' => (int) $user->id,
            'name' => $user->display_name,
            'division' => $division,
            'division_id' => (int) ($user->division_id ?? 0),
            'has_target' => $target > 0,
        ];
    }

    /**
     * Target · aktual · sisa / lebih · % · status.
     * status: done (≥ target) · on_track · behind · not_started · no_target.
     */
    private function summary(float $target, float $actual, ?float $pace): array
    {
        $pct = $target > 0 ? (int) round($actual / $target * 100) : null;
        $expected = $target > 0 && $pace !== null ? round($target * $pace, 1) : null;
        $status = match (true) {
            $target <= 0 => 'no_target',
            $actual >= $target => 'done',
            $pace === null => 'not_started',
            $pace >= 1.0 => 'behind',
            $actual >= $expected => 'on_track',
            default => 'behind',
        };

        return [
            'target' => $target,
            'actual' => $actual,
            'remaining' => max(0.0, $target - $actual),
            'over' => $target > 0 ? max(0.0, $actual - $target) : 0.0,
            'pct' => $pct,
            'expected' => $expected,
            'status' => $status,
        ];
    }
}
