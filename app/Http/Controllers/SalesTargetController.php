<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Log;
use App\Models\SalesTargetLine;
use App\Models\SalesTargetPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sales Target (CRM) — form biasa untuk menyusun target satu tahun per kuartal:
 * visit per salesperson, achievement per divisi (dipilih user), achievement per
 * salesperson divisi Sales. Tanpa status / approval; hak lewat akses modul
 * (create / update / delete). Target tahun lalu tampil sebagai acuan.
 */
class SalesTargetController extends Controller
{
    public const MODULE_CODE = 'MOD_SALES_TARGET';

    public function index()
    {
        $plans = SalesTargetPlan::with(['lines', 'updater', 'creator'])->orderByDesc('year')->get();

        return view('sales-target.index', ['plans' => $plans]);
    }

    public function create(Request $request)
    {
        $used = SalesTargetPlan::pluck('year')->all();
        $year = (int) $request->input('year') ?: ($used ? max(max($used) + 1, (int) now()->year) : (int) now()->year);
        if (in_array($year, $used, true)) {
            return redirect()->route('sales-target.edit', SalesTargetPlan::where('year', $year)->value('id'));
        }

        return view('sales-target.form', $this->formData(null, $year));
    }

    public function edit($id)
    {
        $plan = SalesTargetPlan::with('lines')->findOrFail($id);

        return view('sales-target.form', $this->formData($plan, $plan->year));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->persist($request, null);
    }

    public function update(Request $request, $id): JsonResponse
    {
        return $this->persist($request, SalesTargetPlan::findOrFail($id));
    }

    public function destroy($id): JsonResponse
    {
        $plan = SalesTargetPlan::findOrFail($id);
        $plan->delete();
        Log::record('delete_sales_target', 'Target tahun '.$plan->year.' dihapus oleh '.Auth::user()->display_name, self::MODULE_CODE);

        return response()->json(['success' => true, 'message' => 'Targets for '.$plan->year.' deleted.']);
    }

    private function persist(Request $request, ?SalesTargetPlan $plan): JsonResponse
    {
        $rules = [
            'year' => ['required', 'integer', 'min:2000', 'max:2100', Rule::unique('sales_target_plans', 'year')->ignore($plan?->id)],
            'note' => 'nullable|string|max:500',
            'lines' => 'present|array',
        ];
        foreach (array_keys(SalesTargetLine::METRIC_LABELS) as $metric) {
            $rules["lines.{$metric}"] = 'nullable|array';
            $rules["lines.{$metric}.*.id"] = 'required|integer';
            foreach (['q1', 'q2', 'q3', 'q4'] as $q) {
                $rules["lines.{$metric}.*.{$q}"] = 'nullable|numeric|min:0';
            }
            $rules["lines.{$metric}.*.note"] = 'nullable|string|max:255';
        }
        $validated = $request->validate($rules, [
            'year.unique' => 'Targets for this year already exist. Open that year to edit it.',
            'lines.*.*.*.min' => 'Targets cannot be negative.',
        ]);

        $allowed = $this->allowedSubjects($plan);
        $lines = [];
        foreach (array_keys(SalesTargetLine::METRIC_LABELS) as $metric) {
            $seen = [];
            foreach ($validated['lines'][$metric] ?? [] as $row) {
                $subjectId = (int) $row['id'];
                if (isset($seen[$subjectId]) || ! in_array($subjectId, $allowed[$metric], true)) {
                    continue;
                }
                $seen[$subjectId] = true;
                $money = SalesTargetLine::isMoney($metric);
                $q = array_map(fn ($k) => $money ? round((float) ($row[$k] ?? 0), 2) : (float) round((float) ($row[$k] ?? 0)), ['q1', 'q2', 'q3', 'q4']);
                $note = trim((string) ($row['note'] ?? '')) ?: null;
                // Baris divisi dipilih user: tetap disimpan walau masih 0. Baris user kosong dilewati.
                if ($metric !== SalesTargetLine::METRIC_DIVISION && array_sum($q) <= 0 && $note === null) {
                    continue;
                }
                $lines[] = [
                    'metric' => $metric,
                    'subject_type' => SalesTargetLine::subjectTypeOf($metric),
                    'subject_id' => $subjectId,
                    'q1' => $q[0], 'q2' => $q[1], 'q3' => $q[2], 'q4' => $q[3],
                    'total' => array_sum($q),
                    'note' => $note,
                ];
            }
        }

        $plan = DB::transaction(function () use ($plan, $validated, $lines) {
            $plan ??= new SalesTargetPlan(['created_by' => Auth::id()]);
            $plan->fill(['year' => (int) $validated['year'], 'note' => $validated['note'] ?? null, 'updated_by' => Auth::id()])->save();
            $plan->lines()->delete();
            $plan->lines()->createMany($lines);

            return $plan;
        });

        Log::record('save_sales_target', 'Target tahun '.$plan->year.' disimpan oleh '.Auth::user()->display_name.' ('.count($lines).' baris)', self::MODULE_CODE);

        return response()->json(['success' => true, 'message' => 'Targets for '.$plan->year.' saved.', 'id' => $plan->id]);
    }

    private function formData(?SalesTargetPlan $plan, int $year): array
    {
        $current = $plan ? $plan->lines->groupBy('metric')->map(fn ($l) => $l->keyBy('subject_id')) : collect();
        $lastPlan = SalesTargetPlan::with('lines')->where('year', $year - 1)->first();
        $last = $lastPlan ? $lastPlan->lines->groupBy('metric')->map(fn ($l) => $l->keyBy('subject_id')) : collect();

        $row = function (string $metric, array $subject) use ($current, $last) {
            $line = $current->get($metric)?->get($subject['id']);

            return $subject + [
                'last' => $last->get($metric)?->get($subject['id'])?->total,
                'q1' => $line?->q1, 'q2' => $line?->q2, 'q3' => $line?->q3, 'q4' => $line?->q4,
                'note' => $line?->note,
            ];
        };

        $tabs = [];
        foreach (array_keys(SalesTargetLine::METRIC_LABELS) as $metric) {
            $ids = $current->get($metric)?->keys()->all() ?? [];
            $subjects = $metric === SalesTargetLine::METRIC_DIVISION
                ? $this->divisions()->whereIn('id', $ids)->values()
                : $this->users($metric, $ids);
            $tabs[$metric] = [
                'label' => SalesTargetLine::METRIC_LABELS[$metric],
                'money' => SalesTargetLine::isMoney($metric),
                'rows' => $subjects->map(fn ($s) => $row($metric, $s))->values()->all(),
            ];
        }

        // Divisi tahun lalu (untuk Copy from last year) & pilihan "Add division".
        $lastDivisionIds = $last->get(SalesTargetLine::METRIC_DIVISION)?->keys()->all() ?? [];

        return [
            'plan' => $plan,
            'year' => $year,
            'lastYearExists' => (bool) $lastPlan,
            'tabs' => $tabs,
            'divisionOptions' => $this->divisions()->map(fn ($d) => $d + ['last' => $last->get(SalesTargetLine::METRIC_DIVISION)?->get($d['id'])?->total])->values()->all(),
            'lastDivisionIds' => $lastDivisionIds,
            'usedYears' => SalesTargetPlan::when($plan, fn ($q) => $q->whereKeyNot($plan->id))->pluck('year')->all(),
        ];
    }

    /** Subjek yang boleh disimpan per metrik. */
    private function allowedSubjects(?SalesTargetPlan $plan): array
    {
        $existing = $plan ? $plan->lines()->get()->groupBy('metric')->map(fn ($l) => $l->pluck('subject_id')->all()) : collect();

        return [
            SalesTargetLine::METRIC_VISIT => $this->users(SalesTargetLine::METRIC_VISIT, $existing[SalesTargetLine::METRIC_VISIT] ?? [])->pluck('id')->all(),
            SalesTargetLine::METRIC_SALES => $this->users(SalesTargetLine::METRIC_SALES, $existing[SalesTargetLine::METRIC_SALES] ?? [])->pluck('id')->all(),
            SalesTargetLine::METRIC_DIVISION => $this->divisions()->pluck('id')->merge($existing[SalesTargetLine::METRIC_DIVISION] ?? [])->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /** Divisi Internal aktif (pilihan target achievement divisi). */
    private function divisions(): Collection
    {
        return Division::where('type', 'Internal')->where('status', 'Active')->orderBy('division_name')->get(['id', 'division_name'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => $d->division_name, 'sub' => null]);
    }

    /**
     * Salesperson untuk tab Visits (semua) / Sales Achievement (divisi Sales), ditambah
     * user yang sudah punya target agar tidak hilang bila pindah divisi.
     */
    private function users(string $metric, array $withIds): Collection
    {
        return User::with('division:id,division_name')
            ->where(function ($q) use ($metric, $withIds) {
                $q->where(function ($w) use ($metric) {
                    $w->where('salesperson', true);
                    if ($metric === SalesTargetLine::METRIC_SALES) {
                        $w->whereHas('division', fn ($d) => $d->where('division_name', SalesTargetLine::SALES_DIVISION));
                    }
                })->orWhereIn('id', $withIds ?: [0]);
            })
            ->get()
            ->sortBy(fn (User $u) => mb_strtolower(($u->division?->division_name ?? 'zzz').' '.$u->display_name))
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->display_name, 'sub' => $u->division?->division_name])
            ->values();
    }
}
