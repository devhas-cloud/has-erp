@extends('layouts.app')

@section('title', 'Visit Target')
@section('page-title', 'Visit Target')

@php
    $statusLabels = ['done' => 'Target met', 'on_track' => 'On track', 'behind' => 'Behind', 'not_started' => 'Not started', 'no_target' => 'No target'];
    $colors = [
        'done' => ['#047857', '#dcfce7', '#065f46'],
        'on_track' => ['#16a34a', '#ecfdf5', '#166534'],
        'behind' => ['#dc2626', '#fee2e2', '#b42318'],
        'not_started' => ['#94a3b8', '#f1f5f9', '#475569'],
        'no_target' => ['#cbd5e1', '#f3f4f6', '#6b7280'],
    ];
    $fmt = fn ($v) => number_format((float) $v, 0, '.', ',');
    $badge = fn ($s) => '<span class="vt-badge" style="--bg:'.$colors[$s][1].';--fg:'.$colors[$s][2].'">'.e($statusLabels[$s]).'</span>';
    $paceMark = $pace !== null && $pace < 1 ? round($pace * 100, 1) : null;
    $allPeople = $divisions->flatMap(fn ($d) => $d['rows']);
    $statusCounts = $allPeople->countBy('status');
    $showDivisionGrid = $divisions->count() > 1;
    $url = fn (array $over) => route('dashboard-visit-target.index', array_merge(['year' => $year, 'period' => $period, 'division' => $division ?? 'all'], $over));
@endphp

@section('styles')
<style>
    .vt-filter { display: flex; align-items: flex-end; gap: 10px 18px; flex-wrap: wrap; }
    .vt-field { display: flex; flex-direction: column; gap: 4px; }
    .vt-field > label, .vt-field > .lbl { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .03em; margin: 0; }
    /* Gaya global .form-select menimpa background (panah dropdown hilang): pulihkan di sini. */
    .vt-filter select.form-select {
        height: 34px; padding: 4px 34px 4px 12px; line-height: 1.5; font-size: 13px; width: auto; min-width: 130px;
        border: 1px solid var(--card-border); cursor: pointer;
        background-color: var(--card);
        background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%2364748b' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
        background-repeat: no-repeat; background-position: right 12px center; background-size: 12px 10px;
        transition: border-color .12s ease, background-color .12s ease, box-shadow .12s ease;
    }
    .vt-filter select.form-select:hover { border-color: var(--accent); background-color: #f8fafc; }
    .vt-filter select.form-select:focus, .vt-filter select.form-select:active { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); outline: none; }
    .vt-chips a:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
    .vt-chips { display: inline-flex; border: 1px solid var(--card-border); border-radius: var(--radius-sm); overflow: hidden; }
    .vt-chips a { padding: 6px 16px; line-height: 20px; font-size: 12.5px; color: var(--text-secondary); text-decoration: none; border-right: 1px solid var(--card-border); transition: background-color .12s ease; }
    .vt-chips a:last-child { border-right: 0; }
    .vt-chips a:hover { background: #f1f5f9; }
    .vt-chips a.active { background: var(--accent); color: #fff; font-weight: 600; }
    .vt-range { font-size: 12px; color: var(--text-muted); margin-left: auto; padding-bottom: 8px; }
    .vt-fixed-div { display: inline-block; font-size: 13px; font-weight: 600; padding: 6px 12px; line-height: 20px; border: 1px solid var(--card-border); border-radius: var(--radius-sm); background: #f8fafc; }

    .vt-overall { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 16px; }
    .vt-stat { border: 1px solid var(--card-border); border-radius: var(--radius-sm); padding: 12px 16px; background: #fff; }
    .vt-stat .k { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .03em; }
    .vt-stat .v { font-size: 24px; font-weight: 700; color: var(--text-primary); font-variant-numeric: tabular-nums; line-height: 1.2; }
    .vt-stat .v small { font-size: 14px; font-weight: 600; color: var(--text-muted); }
    .vt-stat .h { font-size: 11.5px; color: var(--text-muted); margin-top: 2px; }
    .vt-counts { display: flex; flex-wrap: wrap; gap: 4px 6px; margin-top: 6px; }
    @media (max-width: 767.98px) { .vt-overall { grid-template-columns: 1fr; } }

    .vt-h { font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; margin: 4px 0 8px; }
    .vt-div-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; margin-bottom: 20px; }
    .vt-div { display: block; text-decoration: none; color: inherit; border: 1px solid var(--card-border); border-left: 4px solid var(--c); border-radius: var(--radius-sm); background: #fff; padding: 10px 14px; transition: border-color .12s ease, background-color .12s ease; }
    .vt-div:hover { background: #f8fafc; border-color: var(--accent); border-left-color: var(--c); color: inherit; }
    .vt-div .top { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
    .vt-div .name { font-size: 14px; font-weight: 700; color: var(--text-primary); }
    .vt-div .pct { font-size: 18px; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--c); }
    .vt-div .line { font-size: 12px; color: var(--text-secondary); margin: 2px 0 6px; font-variant-numeric: tabular-nums; }

    .vt-group { margin-bottom: 22px; }
    .vt-group-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 6px 0; border-bottom: 1px solid var(--card-border); margin-bottom: 10px; }
    .vt-group-head .name { font-size: 15px; font-weight: 700; color: var(--text-primary); }
    .vt-group-head .meta { font-size: 12.5px; color: var(--text-muted); font-variant-numeric: tabular-nums; }

    .vt-people { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; }
    .vt-card { display: block; text-align: left; border: 1px solid var(--card-border); border-left: 4px solid var(--c); border-radius: var(--radius-sm); background: #fff; padding: 11px 14px; cursor: pointer; transition: border-color .12s ease, background-color .12s ease; }
    .vt-card:hover { background: #f8fafc; border-color: var(--accent); border-left-color: var(--c); }
    .vt-card:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .vt-card .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; }
    .vt-card .n { font-size: 13.5px; font-weight: 600; color: var(--text-primary); line-height: 1.25; }
    .vt-card .mid { display: flex; justify-content: space-between; align-items: baseline; margin: 8px 0 6px; }
    .vt-card .vt-ratio { display: inline-flex; align-items: baseline; font-size: 22px; font-weight: 700; color: var(--text-primary); font-variant-numeric: tabular-nums; }
    .vt-card .vt-ratio .of { font-size: 13px; font-weight: 600; color: var(--text-muted); margin-left: 2px; }
    .vt-card .pct { font-size: 15px; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--c); }
    .vt-badge { display: inline-block; font-size: 10.5px; font-weight: 600; padding: 1px 8px; border-radius: 99px; white-space: nowrap; background: var(--bg); color: var(--fg); }
    .vt-bar { height: 7px; border-radius: 99px; background: #e5e7eb; overflow: hidden; position: relative; }
    .vt-bar span { display: block; height: 100%; background: var(--c); }
    .vt-bar i { position: absolute; top: -2px; bottom: -2px; width: 2px; background: #1f2937; opacity: .55; }
    .vt-foot { display: flex; justify-content: space-between; gap: 8px; font-size: 11.5px; color: var(--text-muted); margin-top: 5px; font-variant-numeric: tabular-nums; }
    .vt-foot .left { font-weight: 600; color: var(--text-secondary); }
    .vt-empty { text-align: center; color: var(--text-muted); padding: 30px 10px; }
    .vt-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; font-size: 11.5px; color: var(--text-muted); margin-top: 6px; }
    .vt-legend .mark { display: inline-block; width: 2px; height: 12px; background: #1f2937; opacity: .55; vertical-align: -2px; margin-right: 4px; }

    /* Modal rincian */
    .vd-section { font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .04em; margin: 4px 0 8px; }
    .vd-day { margin-bottom: 12px; }
    .vd-day-head { font-size: 12.5px; font-weight: 600; color: var(--text-primary); padding: 4px 0; border-bottom: 1px solid var(--card-border); margin-bottom: 6px; }
    .vd-day-head span { font-weight: 400; color: var(--text-muted); margin-left: 6px; }
    .vd-item { display: grid; grid-template-columns: 52px 1fr auto; gap: 4px 12px; padding: 8px 10px; }
    .vd-item + .vd-item { border-top: 1px dashed var(--card-border); }
    .vd-time { font-size: 12px; font-weight: 600; color: var(--text-secondary); font-variant-numeric: tabular-nums; }
    .vd-title { font-size: 13px; font-weight: 600; text-decoration: none; }
    .vd-meta { font-size: 11.5px; color: var(--text-muted); }
    .vd-cat { display: inline-block; font-size: 10.5px; font-weight: 600; padding: 0 7px; border-radius: 99px; background: #f1f5f9; color: var(--text-secondary); margin-right: 4px; }
    .vd-ci { justify-self: end; text-align: right; max-width: 240px; }
    .vd-badge { display: inline-block; font-size: 10.5px; font-weight: 600; padding: 1px 8px; border-radius: 99px; white-space: nowrap; }
    .vd-badge.ok { background: #dcfce7; color: #065f46; }
    .vd-badge.no { background: #f3f4f6; color: #6b7280; }
    .vd-ci .addr { font-size: 11px; color: var(--text-muted); margin-top: 2px; overflow-wrap: anywhere; }
    @media (max-width: 575.98px) { .vd-item { grid-template-columns: 44px 1fr; } .vd-ci { grid-column: 2; justify-self: start; text-align: left; } }
    .vd-note { font-size: 12px; color: #075985; background: #f0f9ff; border: 1px solid #bae6fd; border-radius: var(--radius-sm); padding: 8px 12px; }
    .vd-note table { width: 100%; margin-top: 6px; font-size: 12px; }
    .vd-empty { text-align: center; color: var(--text-muted); font-size: 13px; padding: 18px 0; }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Visit Target</h1>
        <p class="page-header-sub">Progress of each salesperson's visit target (set in Sales Target) — how many visits are done and how many are left. Click a salesperson to see their visits.</p>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-body-custom py-2">
        <form method="GET" action="{{ route('dashboard-visit-target.index') }}" class="vt-filter">
            <input type="hidden" name="period" value="{{ $period }}">
            <div class="vt-field"><label for="vt-year">Year</label>
                <select id="vt-year" name="year" class="form-select" onchange="this.form.submit()">
                    @foreach($years as $y)<option value="{{ $y }}" @selected($y === $year)>{{ $y }}</option>@endforeach
                </select>
            </div>
            <div class="vt-field"><span class="lbl">Period</span>
                <span class="vt-chips" role="group" aria-label="Period">
                    @foreach($periods as $key => $label)
                        <a href="{{ $url(['period' => $key]) }}" class="{{ $period === $key ? 'active' : '' }}" @if($period === $key) aria-current="true" @endif>{{ $label }}</a>
                    @endforeach
                </span>
            </div>
            <div class="vt-field"><label for="vt-division">Division</label>
                @if($canSeeAll)
                    <select id="vt-division" name="division" class="form-select" onchange="this.form.submit()">
                        <option value="all">All divisions</option>
                        @foreach($divisionOptions as $opt)
                            <option value="{{ $opt['id'] }}" @selected($division === $opt['id'])>{{ $opt['name'] }} ({{ $opt['members'] }})</option>
                        @endforeach
                    </select>
                @else
                    <span class="vt-fixed-div" title="You can only see your own division">{{ $myDivisionName ?? 'No division' }}</span>
                @endif
            </div>
            <span class="vt-range">
                {{ $start->format('d M') }} – {{ $end->format('d M Y') }}
                @if($pace === null) · not started yet
                @elseif($pace < 1) · day {{ $start->diffInDays(now()->startOfDay()) + 1 }} of {{ $start->diffInDays($end) + 1 }} ({{ round($pace * 100) }}%)
                @else · period ended
                @endif
            </span>
        </form>
    </div>
</div>

@php $canOpenTargets = \App\Support\ModuleAccess::for(auth()->user())->module('MOD_SALES_TARGET')->canRead(); @endphp
@if(! $hasPlan || $allPeople->isEmpty())
    <div class="card-custom"><div class="vt-empty">
        No visit targets for {{ $periods[$period] }} {{ $year }}{{ $division !== null ? ' in this division' : '' }}.
        @if($canOpenTargets) Set them in <a href="{{ route('sales-target.index') }}" class="fw-semibold">Sales Target</a>.@endif
    </div></div>
@else

<div class="vt-overall">
    <div class="vt-stat"><div class="k">Actual / Target</div><div class="v">{{ $fmt($overall['actual']) }}<span class="of" style="font-size:14px;font-weight:600;color:var(--text-muted);margin-left:4px">/ {{ $fmt($overall['target']) }}</span></div><div class="h">visits · {{ $periods[$period] }} {{ $year }}</div></div>
    <div class="vt-stat"><div class="k">{{ $overall['over'] > 0 ? 'Over target' : 'Remaining' }}</div><div class="v">{{ $fmt($overall['over'] > 0 ? $overall['over'] : $overall['remaining']) }}</div><div class="h">{{ $overall['expected'] !== null && $pace < 1 ? 'expected by today: '.$fmt($overall['expected']) : 'visits' }}</div></div>
    <div class="vt-stat"><div class="k">Salespeople with target</div><div class="v">{{ $allPeople->count() }}</div>
        <div class="vt-counts">
            @foreach(['behind', 'on_track', 'done', 'not_started'] as $s)
                @if(($statusCounts[$s] ?? 0) > 0)<span class="vt-badge" style="--bg:{{ $colors[$s][1] }};--fg:{{ $colors[$s][2] }}">{{ $statusCounts[$s] }} {{ strtolower($statusLabels[$s]) }}</span>@endif
            @endforeach
        </div>
    </div>
</div>

@if($showDivisionGrid)
    <div class="vt-h">Divisions</div>
    <div class="vt-div-grid">
        @foreach($divisions as $div)
            <a href="{{ $url(['division' => $div['id']]) }}" class="vt-div" style="--c:{{ $colors[$div['status']][0] }}" title="Show only {{ $div['name'] }}">
                <div class="top"><span class="name">{{ $div['name'] }}</span><span class="pct">{{ $div['pct'] !== null ? $div['pct'].'%' : '—' }}</span></div>
                <div class="line">{{ $fmt($div['actual']) }} / {{ $fmt($div['target']) }} visits · {{ $div['members'] }} people</div>
                <div class="vt-bar" style="--c:{{ $colors[$div['status']][0] }}"><span style="width:{{ min(100, $div['pct'] ?? 0) }}%"></span>@if($paceMark !== null && $div['target'] > 0)<i style="left:{{ $paceMark }}%"></i>@endif</div>
                <div class="vt-foot"><span class="left">{{ $div['over'] > 0 ? $fmt($div['over']).' over' : $fmt($div['remaining']).' left' }}</span><span>{!! $badge($div['status']) !!}</span></div>
            </a>
        @endforeach
    </div>
@endif

<div class="vt-h">Salespeople <span style="text-transform:none;letter-spacing:0;font-weight:400">— lowest achievement first</span></div>
@foreach($divisions as $div)
    <section class="vt-group" aria-label="{{ $div['name'] }}">
        <div class="vt-group-head">
            <span class="name">{{ $div['name'] }}</span>
            <span class="meta">{{ $fmt($div['actual']) }} / {{ $fmt($div['target']) }} visits{{ $div['pct'] !== null ? ' · '.$div['pct'].'%' : '' }}</span>
            {!! $badge($div['status']) !!}
        </div>
        <div class="vt-people">
            @foreach($div['rows'] as $r)
                @php $c = $colors[$r['status']][0]; @endphp
                <div class="vt-card" role="button" tabindex="0" style="--c:{{ $c }}" data-user="{{ $r['id'] }}" data-name="{{ $r['name'] }}" title="See {{ $r['name'] }}'s visits">
                    <div class="top"><span class="n">{{ $r['name'] }}</span>{!! $badge($r['status']) !!}</div>
                    <div class="mid">
                        <span class="vt-ratio">{{ $fmt($r['actual']) }}<span class="of">/ {{ $fmt($r['target']) }}</span></span>
                        <span class="pct">{{ $r['pct'] !== null ? $r['pct'].'%' : '' }}</span>
                    </div>
                    <div class="vt-bar" style="--c:{{ $c }}"><span style="width:{{ min(100, $r['pct'] ?? 0) }}%"></span>@if($paceMark !== null)<i style="left:{{ $paceMark }}%"></i>@endif</div>
                    <div class="vt-foot">
                        <span class="left">{{ $r['over'] > 0 ? $fmt($r['over']).' over target' : $fmt($r['remaining']).' left' }}</span>
                        <span>{{ $r['expected'] !== null && $pace < 1 && $r['status'] !== 'done' ? 'expected '.$fmt($r['expected']) : '' }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endforeach

<div class="vt-legend">
    @foreach(['done', 'on_track', 'behind', 'not_started'] as $s){!! $badge($s) !!}@endforeach
    <span><span class="mark"></span>expected by today — <strong>On track</strong> means actual has reached this mark.</span>
    <span>SF baseline counts only when its whole date range is inside the period, so Q1–Q4 may differ slightly from All.</span>
    @if($withoutTarget > 0)
        <span>{{ $withoutTarget }} salesperson without a target for this period {{ $withoutTarget === 1 ? 'is' : 'are' }} not shown.@if($canOpenTargets) <a href="{{ route('sales-target.index') }}">Set targets</a>.@endif</span>
    @endif
</div>
@endif
@endsection

@push('modals')
<div class="modal fade" id="vt-modal" tabindex="-1" aria-labelledby="vt-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="vt-modal-title">Visits</h5>
                    <div style="font-size:12px;color:var(--text-muted)" id="vt-modal-sub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="vt-modal-body"></div>
            <div class="modal-footer">
                <span class="me-auto" style="font-size:11.5px;color:var(--text-muted)">Only visits with status Done are counted.</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
const vtDetailUrl = @json(route('dashboard-visit-target.detail'));
const vtParams = { year: {{ $year }}, period: @json($period) };

function vtEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }

function vtRender(res) {
    var html = '<div class="vd-section">' + res.visits.length + ' completed visit(s)</div>';
    if (!res.visits.length) {
        html += '<div class="vd-empty">No completed visits from the ERP in this period.</div>';
    } else {
        var days = [];
        res.visits.forEach(function(v) {
            var last = days[days.length - 1];
            if (!last || last.date !== v.date) days.push(last = { date: v.date, day: v.day, items: [] });
            last.items.push(v);
        });
        days.forEach(function(d) {
            html += '<div class="vd-day"><div class="vd-day-head">' + vtEsc(d.day) + ', ' + vtEsc(d.date) + '<span>' + d.items.length + ' visit(s)</span></div>';
            d.items.forEach(function(v) {
                var ci = v.check_in
                    ? '<span class="vd-badge ok">Check-in ' + vtEsc((v.check_in.at || '').split(' ')[1] || '') + '</span>'
                        + (v.check_in.address ? '<div class="addr">' + vtEsc(v.check_in.address) + '</div>' : '')
                        + (v.check_in.map ? '<a href="' + vtEsc(v.check_in.map) + '" target="_blank" rel="noopener" style="font-size:11px">Open map</a>' : '')
                    : '<span class="vd-badge no">No check-in</span>';
                html += '<div class="vd-item">'
                    + '<div class="vd-time">' + (v.time ? vtEsc(v.time) : '—') + '</div>'
                    + '<div><a href="' + vtEsc(v.url) + '" target="_blank" rel="noopener" class="vd-title">' + vtEsc(v.title) + '</a>'
                        + '<div class="vd-meta">' + (v.category ? '<span class="vd-cat">' + vtEsc(v.category) + '</span>' : '') + (v.target ? vtEsc(v.target) : 'No customer / project') + '</div></div>'
                    + '<div class="vd-ci">' + ci + '</div></div>';
            });
            html += '</div>';
        });
    }
    if (res.baselines.length) {
        html += '<div class="vd-note mt-2"><strong>SF baseline (' + res.summary.baseline + ' visits)</strong> — counts from SF that replace ERP data in their date range; no per-visit detail.<table>';
        res.baselines.forEach(function(b) { html += '<tr><td>' + vtEsc(b.period) + (b.note ? ' · ' + vtEsc(b.note) : '') + '</td><td class="text-end fw-semibold" style="white-space:nowrap">' + b.visits + ' visits</td></tr>'; });
        html += '</table></div>';
    }
    $('#vt-modal-body').html(html);
}

// Kartu bisa dibuka lewat keyboard (Enter / Spasi).
$(document).on('keydown', '.vt-card[data-user]', function(e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); $(this).trigger('click'); }
});
$(document).on('click', '.vt-card[data-user]', function() {
    $('#vt-modal-title').text($(this).data('name'));
    $('#vt-modal-sub').text('');
    $('#vt-modal-body').html('<div class="text-center py-4" style="color:var(--text-muted)"><span class="spinner-border spinner-border-sm me-1"></span>Loading…</div>');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('vt-modal')).show();
    $.get(vtDetailUrl, $.extend({ user_id: $(this).data('user') }, vtParams))
        .done(function(res) { $('#vt-modal-sub').text(res.division + ' · ' + res.period); vtRender(res); })
        .fail(function(xhr) { $('#vt-modal-body').html('<p class="text-danger mb-0">' + vtEsc(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to load visits.') + '</p>'); });
});
</script>
@endsection
