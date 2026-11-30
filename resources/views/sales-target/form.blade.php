@extends('layouts.app')

@section('title', $plan ? 'Edit Sales Target '.$year : 'Add Sales Target')
@section('page-title', $plan ? 'Edit Sales Target' : 'Add Sales Target')

@section('styles')
<style>
    .st-head { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
    .st-head .year input { width: 110px; font-size: 16px; font-weight: 700; text-align: center; }
    .st-head .note { flex: 1 1 320px; }
    .st-summary { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 14px; }
    .st-stat { border: 1px solid var(--card-border); border-radius: var(--radius-sm); padding: 10px 12px; }
    .st-stat .k { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .03em; }
    .st-stat .v { font-size: 18px; font-weight: 700; font-variant-numeric: tabular-nums; }
    @media (max-width: 767.98px) { .st-summary { grid-template-columns: 1fr; } }
    .st-tabs { display: flex; gap: 4px; flex-wrap: wrap; border-bottom: 1px solid var(--card-border); margin-bottom: 10px; }
    .st-tabs button { border: 0; background: none; padding: 8px 14px; font-size: 13px; font-weight: 500; color: var(--text-muted); border-bottom: 2px solid transparent; margin-bottom: -1px; }
    .st-tabs button.active { color: var(--accent); border-bottom-color: var(--accent); }
    .st-tabs button .n { font-size: 11px; color: var(--text-muted); margin-left: 4px; }
    .st-tools { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 2px 2px 10px; font-size: 12.5px; }
    .st-tools input.pct { width: 64px; height: 30px; font-size: 12.5px; text-align: right; }
    .st-tools select { height: 40px; font-size: 12.5px; max-width: 240px; }
    .st-table th { font-size: 11px; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); white-space: nowrap; vertical-align: bottom; }
    .st-table td { vertical-align: middle; font-size: 12.5px; }
    .st-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .st-table input.q, .st-table input.total { width: 100%; min-width: 150px; text-align: right; font-variant-numeric: tabular-nums; height: 30px; font-size: 12.5px; }
    .st-table input.total { font-weight: 600; background: #f8fafc; }
    .st-table input.note { min-width: 160px; height: 30px; font-size: 12.5px; }
    .st-sub { font-size: 11.5px; color: var(--text-muted); }
    .st-table tfoot td { font-weight: 700; background: #f8fafc; }
    .st-empty { text-align: center; color: var(--text-muted); padding: 22px 10px !important; }
    .st-actionbar { position: sticky; bottom: 0; z-index: 20; margin-top: 14px; background: var(--card, #fff); border: 1px solid var(--card-border); border-radius: 10px; box-shadow: 0 -6px 18px rgba(15, 23, 42, .08); padding: 10px 14px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .st-actionbar .meta { flex: 1; font-size: 12px; color: var(--text-muted); }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $plan ? 'Edit Sales Target '.$year : 'Add Sales Target' }}</h1>
        <p class="page-header-sub">Fill in each quarter, or type the yearly total to split it evenly across Q1–Q4. Last year's target is shown for reference.</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ route('sales-target.index') }}" class="btn btn-secondary btn-sm">Back</a>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-body-custom">
        <div class="st-head">
            <div class="year">
                <label class="form-label" for="st-year">Year <span class="text-danger">*</span></label>
                <input type="number" id="st-year" class="form-control" min="2000" max="2100" value="{{ $year }}" @if($plan) readonly title="The year of a saved target cannot be changed" @endif>
            </div>
            <div class="note">
                <label class="form-label" for="st-note">Note</label>
                <input type="text" id="st-note" class="form-control" maxlength="500" value="{{ $plan?->note }}" placeholder="Optional, e.g. basis of this year's targets">
            </div>
        </div>
        <div class="st-summary">
            <div class="st-stat"><div class="k">Visits</div><div class="v" id="st-sum-visit">0</div></div>
            <div class="st-stat"><div class="k">Division Achievement</div><div class="v" id="st-sum-division_achievement">Rp 0</div></div>
            <div class="st-stat"><div class="k">Sales Achievement</div><div class="v" id="st-sum-sales_achievement">Rp 0</div></div>
        </div>
    </div>
</div>

<div class="card-custom fade-in">
    <div class="card-body-custom">
        <nav class="st-tabs" role="tablist">
            @foreach($tabs as $metric => $tab)
                <button type="button" role="tab" data-tab="{{ $metric }}" class="{{ $loop->first ? 'active' : '' }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $tab['label'] }}<span class="n" data-count="{{ $metric }}"></span></button>
            @endforeach
        </nav>

        @foreach($tabs as $metric => $tab)
        <div class="st-panel" data-panel="{{ $metric }}" data-money="{{ $tab['money'] ? 1 : 0 }}" style="{{ $loop->first ? '' : 'display:none' }}">
            <div class="st-tools">
                @if($metric === 'division_achievement')
                    <select class="form-select st-div-select" aria-label="Division to add">
                        <option value="">— Add division —</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-outline-secondary st-div-add">Add</button>
                    <span class="mx-2" style="color:var(--card-border)">|</span>
                @endif
                @if($lastYearExists)
                    <span>Copy {{ $year - 1 }} target +</span>
                    <input type="text" inputmode="decimal" class="form-control pct" value="0" aria-label="Increase percentage">
                    <span>%</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary st-copy">Copy from {{ $year - 1 }}</button>
                @else
                    <span class="st-sub">No targets for {{ $year - 1 }} to copy from.</span>
                @endif
            </div>
            <div class="table-responsive">
                <table class="table table-sm st-table mb-0">
                    <thead>
                        <tr>
                            <th>{{ $metric === 'division_achievement' ? 'Division' : 'Salesperson' }}</th>
                            <th class="st-num">{{ $year - 1 }} Target</th>
                            <th class="st-num" style="min-width:150px">Q1</th>
                            <th class="st-num" style="min-width:150px">Q2</th>
                            <th class="st-num" style="min-width:150px">Q3</th>
                            <th class="st-num" style="min-width:150px">Q4</th>
                            <th class="st-num" style="min-width:170px">Total</th>
                            <th>Note</th>
                            @if($metric === 'division_achievement')<th style="width:40px"></th>@endif
                        </tr>
                    </thead>
                    <tbody></tbody>
                    <tfoot>
                        <tr>
                            <td>Total</td>
                            <td class="st-num st-t-last"></td>
                            <td class="st-num st-t-q1"></td>
                            <td class="st-num st-t-q2"></td>
                            <td class="st-num st-t-q3"></td>
                            <td class="st-num st-t-q4"></td>
                            <td class="st-num st-t-total"></td>
                            <td></td>
                            @if($metric === 'division_achievement')<td></td>@endif
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
        @endforeach
    </div>
</div>

<div class="st-actionbar">
    <div class="meta">{{ $plan ? 'Last saved by '.($plan->updater?->display_name ?? $plan->creator?->display_name ?? '—').' · '.$plan->updated_at?->format('d/m/Y H:i') : 'Not saved yet.' }}</div>
    <a href="{{ route('sales-target.index') }}" class="btn btn-outline-secondary btn-sm">Cancel</a>
    <button type="button" class="btn btn-primary btn-sm" id="st-save" title="Ctrl+S">Save Targets</button>
</div>
@endsection

@section('scripts')
<script>
const stTabs = @json($tabs);
const stDivisionOptions = @json($divisionOptions);
const stLastDivisionIds = @json($lastDivisionIds);
const stUsedYears = @json($usedYears);
const stIsEdit = {{ $plan ? 'true' : 'false' }};
const stSaveUrl = '{{ $plan ? route("sales-target.update", $plan->id) : route("sales-target.store") }}';
const stEditUrl = '{{ route("sales-target.edit", "__ID__") }}';
const stCreateUrl = '{{ route("sales-target.create") }}';
const stLastYear = {{ $year - 1 }};
let stDirty = false;
let stSaving = false;

function stEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }
function stMoney(metric) { return !!stTabs[metric].money; }
function stFmt(metric, v) { return stMoney(metric) ? 'Rp ' + Num.money(v) : Num.format(Math.round(v), 0); }
function stFmtInput(metric, v) { return v > 0 ? (stMoney(metric) ? Num.money(v) : Num.format(Math.round(v), 0)) : ''; }

function stRowHtml(metric, r) {
    var removable = metric === 'division_achievement';
    var last = r.last != null ? stFmt(metric, Number(r.last)) : '—';
    var html = '<tr data-id="' + r.id + '" data-last="' + (r.last != null ? Number(r.last) : 0) + '">'
        + '<td><span class="fw-semibold">' + stEsc(r.name) + '</span>' + (r.sub ? '<div class="st-sub">' + stEsc(r.sub) + '</div>' : '') + '</td>'
        + '<td class="st-num">' + last + '</td>';
    ['q1', 'q2', 'q3', 'q4'].forEach(function(q) {
        html += '<td><input type="text" inputmode="decimal" class="form-control q" data-number="' + (stMoney(metric) ? 'money' : 'qty') + '" data-q="' + q + '" value="' + stFmtInput(metric, Number(r[q] || 0)) + '" aria-label="' + q.toUpperCase() + ' ' + stEsc(r.name) + '"></td>';
    });
    html += '<td><input type="text" inputmode="decimal" class="form-control total" data-number="' + (stMoney(metric) ? 'money' : 'qty') + '" aria-label="Total ' + stEsc(r.name) + '"></td>'
        + '<td><input type="text" class="form-control note" maxlength="255" value="' + stEsc(r.note || '') + '" aria-label="Note ' + stEsc(r.name) + '"></td>'
        + (removable ? '<td class="text-center"><button type="button" class="btn-icon danger st-remove" title="Remove division" aria-label="Remove ' + stEsc(r.name) + '"><i class="fa fa-xmark"></i></button></td>' : '')
        + '</tr>';
    return html;
}

function stRender(metric) {
    var $body = $('.st-panel[data-panel="' + metric + '"] tbody');
    var rows = stTabs[metric].rows;
    if (!rows.length) {
        var msg = metric === 'division_achievement' ? 'No division yet — pick one from “Add division”.'
            : (metric === 'sales_achievement' ? 'No salesperson in the Sales division. Mark users as Salesperson in User Management.' : 'No salesperson yet. Mark users as Salesperson in User Management.');
        $body.html('<tr><td colspan="9" class="st-empty">' + msg + '</td></tr>');
    } else {
        $body.html(rows.map(function(r) { return stRowHtml(metric, r); }).join(''));
    }
    stRefreshDivisionSelect();
    stRecalc(metric);
}

// Ambil nilai input kembali ke data (sebelum render ulang / simpan).
function stCollect(metric) {
    $('.st-panel[data-panel="' + metric + '"] tbody tr[data-id]').each(function() {
        var id = Number($(this).data('id'));
        var row = stTabs[metric].rows.find(function(r) { return r.id === id; });
        if (!row) return;
        $(this).find('input.q').each(function() { row[$(this).data('q')] = Num.parse($(this).val()) || 0; });
        row.note = $(this).find('input.note').val().trim() || null;
    });
}

function stRecalc(metric) {
    var $panel = $('.st-panel[data-panel="' + metric + '"]');
    var t = { q1: 0, q2: 0, q3: 0, q4: 0, total: 0, last: 0 };
    $panel.find('tbody tr[data-id]').each(function() {
        var rowTotal = 0;
        $(this).find('input.q').each(function() { var v = Num.parse($(this).val()) || 0; t[$(this).data('q')] += v; rowTotal += v; });
        var $total = $(this).find('input.total');
        if (!$total.is(':focus')) $total.val(stFmtInput(metric, rowTotal));
        t.total += rowTotal;
        t.last += Number($(this).data('last')) || 0;
    });
    ['q1', 'q2', 'q3', 'q4', 'total'].forEach(function(k) { $panel.find('.st-t-' + k).text(t[k] > 0 ? stFmt(metric, t[k]) : '—'); });
    $panel.find('.st-t-last').text(t.last > 0 ? stFmt(metric, t.last) : '—');
    $('#st-sum-' + metric).text(stFmt(metric, t.total));
    var n = $panel.find('tbody tr[data-id]').filter(function() { return Number($(this).find('input.total').val() ? 1 : 0); }).length;
    $('[data-count="' + metric + '"]').text(n ? '(' + n + ')' : '');
}

// Total diketik -> dibagi rata ke 4 kuartal (sisa pembulatan masuk Q4).
function stSplit($tr, metric, total) {
    total = stMoney(metric) ? Math.round(total) : Math.round(total);
    var base = Math.floor(total / 4);
    var parts = [base, base, base, total - base * 3];
    $tr.find('input.q').each(function(i) { $(this).val(stFmtInput(metric, parts[i])); });
}

function stRefreshDivisionSelect() {
    var used = stTabs.division_achievement.rows.map(function(r) { return r.id; });
    var $sel = $('.st-div-select');
    $sel.find('option:not(:first)').remove();
    stDivisionOptions.forEach(function(d) { if (used.indexOf(d.id) === -1) $sel.append($('<option>').val(d.id).text(d.name)); });
}

function stAddDivision(id) {
    var opt = stDivisionOptions.find(function(d) { return d.id === Number(id); });
    if (!opt || stTabs.division_achievement.rows.some(function(r) { return r.id === opt.id; })) return false;
    stTabs.division_achievement.rows.push({ id: opt.id, name: opt.name, sub: null, last: opt.last, q1: 0, q2: 0, q3: 0, q4: 0, note: null });
    return true;
}

function stMarkDirty() { stDirty = true; }

function stSave() {
    if (stSaving) return;
    var year = Number($('#st-year').val());
    if (!year || year < 2000 || year > 2100) { $('#st-year').addClass('is-invalid').trigger('focus'); toastr.error('Enter a valid year.'); return; }
    if (!stIsEdit && stUsedYears.indexOf(year) !== -1) { $('#st-year').addClass('is-invalid').trigger('focus'); toastr.error('Targets for ' + year + ' already exist. Open that year to edit it.'); return; }
    var lines = {};
    Object.keys(stTabs).forEach(function(metric) {
        stCollect(metric);
        lines[metric] = stTabs[metric].rows.map(function(r) { return { id: r.id, q1: r.q1 || 0, q2: r.q2 || 0, q3: r.q3 || 0, q4: r.q4 || 0, note: r.note || null }; });
    });
    stSaving = true;
    $('#st-save').prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Saving...');
    $.ajax({
        url: stSaveUrl, method: stIsEdit ? 'PUT' : 'POST', contentType: 'application/json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        data: JSON.stringify({ year: year, note: $('#st-note').val().trim() || null, lines: lines })
    }).done(function(res) {
        stDirty = false;
        toastr.success(res.message || 'Saved.');
        setTimeout(function() { window.location.href = stEditUrl.replace('__ID__', res.id); }, 600);
    }).fail(function(xhr) {
        var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to save targets.';
        if (xhr.responseJSON && xhr.responseJSON.errors) {
            msg = xhr.responseJSON.errors[Object.keys(xhr.responseJSON.errors)[0]][0];
            if (xhr.responseJSON.errors.year) $('#st-year').addClass('is-invalid').trigger('focus');
        }
        toastr.error(msg);
        stSaving = false;
        $('#st-save').prop('disabled', false).text('Save Targets');
    });
}

$(document).ready(function() {
    Object.keys(stTabs).forEach(stRender);

    $('.st-tabs button').on('click', function() {
        $('.st-tabs button').removeClass('active').attr('aria-selected', 'false');
        $(this).addClass('active').attr('aria-selected', 'true');
        $('.st-panel').hide().filter('[data-panel="' + $(this).data('tab') + '"]').show();
    });

    $(document).on('input', '.st-panel input.q', function() { stMarkDirty(); stRecalc($(this).closest('.st-panel').data('panel')); });
    $(document).on('input', '.st-panel input.note, #st-note', stMarkDirty);
    $(document).on('change', '.st-panel input.total', function() {
        var metric = $(this).closest('.st-panel').data('panel');
        stSplit($(this).closest('tr'), metric, Num.parse($(this).val()) || 0);
        stMarkDirty(); stRecalc(metric);
    });
    $(document).on('blur', '.st-panel input.q', function() {
        var metric = $(this).closest('.st-panel').data('panel');
        var v = Num.parse($(this).val()) || 0;
        $(this).val(stFmtInput(metric, v));
    });

    $('.st-div-add').on('click', function() {
        var id = $('.st-div-select').val();
        if (!id) { toastr.info('Pick a division first.'); return; }
        stCollect('division_achievement');
        if (stAddDivision(id)) { stMarkDirty(); stRender('division_achievement'); }
    });
    $(document).on('click', '.st-remove', function() {
        var id = Number($(this).closest('tr').data('id'));
        stCollect('division_achievement');
        stTabs.division_achievement.rows = stTabs.division_achievement.rows.filter(function(r) { return r.id !== id; });
        stMarkDirty(); stRender('division_achievement');
    });

    $('.st-copy').on('click', function() {
        var $panel = $(this).closest('.st-panel');
        var metric = $panel.data('panel');
        var pct = Num.parse($panel.find('input.pct').val()) || 0;
        stCollect(metric);
        if (metric === 'division_achievement') stLastDivisionIds.forEach(function(id) { stAddDivision(id); });
        var copied = 0;
        stTabs[metric].rows.forEach(function(r) {
            var last = Number(r.last) || 0;
            if (last <= 0) return;
            var total = Math.round(last * (1 + pct / 100));
            var base = Math.floor(total / 4);
            r.q1 = base; r.q2 = base; r.q3 = base; r.q4 = total - base * 3;
            copied++;
        });
        stRender(metric);
        if (!copied) { toastr.info('No targets from ' + stLastYear + ' to copy.'); return; }
        stMarkDirty();
        toastr.success(copied + ' target(s) copied from ' + stLastYear + (pct ? ' (+' + pct + '%)' : '') + '. Review, then save.');
    });

    // Tahun diganti saat menambah: muat ulang agar acuan tahun lalu sesuai.
    $('#st-year').on('change', function() {
        $(this).removeClass('is-invalid');
        if (stIsEdit) return;
        var y = Number($(this).val());
        if (y >= 2000 && y <= 2100 && (!stDirty || confirm('Changing the year reloads the form and clears unsaved entries. Continue?'))) {
            stDirty = false;
            window.location.href = stCreateUrl + '?year=' + y;
        }
    });

    $('#st-save').on('click', stSave);
    $(document).on('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && String(e.key).toLowerCase() === 's') { e.preventDefault(); stSave(); }
    });
    window.addEventListener('beforeunload', function(e) { if (stDirty && !stSaving) { e.preventDefault(); e.returnValue = ''; } });
});
</script>
@endsection
