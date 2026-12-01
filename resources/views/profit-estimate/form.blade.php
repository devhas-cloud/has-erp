@extends('layouts.app')

@php
    $isEdit = (bool) $estimate;
    $q = $quotation;
@endphp

@section('title', ($isEdit ? 'Edit' : 'New').' Profit Estimate')
@section('page-title', ($isEdit ? 'Edit' : 'New').' Profit Estimate')

@section('styles')
<style>
    .pl-card { margin-bottom: 18px; }
    .pl-card .card-body-custom { padding: 14px 16px; }
    .pl-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
    .pl-label { font-size: 12px; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; display: block; }
    .pl-value { font-size: 14px; font-weight: 700; color: var(--text-primary); text-align: right; padding: 6px 10px; background: var(--bg); border-radius: 6px; border: 1px solid var(--card-border); }
    .pl-value.accent { background: var(--accent-soft); color: var(--accent); }
    table.pl-lines th { font-size: 12px; white-space: nowrap; }
    table.pl-lines td { padding: 4px 6px; vertical-align: middle; }
    table.pl-lines input, table.pl-lines select { font-size: 13px; }
    table.pl-lines .idr-cell { text-align: right; font-weight: 600; white-space: nowrap; min-width: 140px; }
    .pl-summary td { padding: 6px 10px; font-size: 13px; }
    .pl-summary td.k { color: var(--text-muted); font-weight: 600; width: 260px; }
    .pl-summary td.v { text-align: right; font-weight: 700; white-space: nowrap; }
    .pl-summary td.pct { width: 130px; }
    .pl-summary tr.total td { background: var(--accent-soft); color: var(--accent); }
    .pl-src { font-size: 12px; color: var(--text-muted); }
    tr.pl-missing-vendor td { background: #fef3c7; }
    tr.pl-manual td.pl-hpp-vendor::after { content: 'manual'; margin-left: 6px; font-size: 10px; padding: 1px 6px; border-radius: 999px; background: #fef3c7; color: #92400e; }
    .pl-derived { font-size: 12px; color: var(--text-muted); white-space: nowrap; }
    tr.pl-by-percent .pl-amount { background: #f8fafc; }
    .pl-up { font-size: 11px; padding: 2px 8px; white-space: nowrap; }
    .pl-up.active { background: #fef3c7; border-color: #f59e0b; color: #92400e; }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $isEdit ? 'Edit' : 'New' }} Profit Estimate</h1>
        <p class="page-header-sub">
            Quotation <strong>{{ $q->quotation_number ?? '#'.$q->id }}</strong>
            &middot; {{ $q->to_name ?? ($q->opportunity?->accountCompany?->account_name ?? '—') }}
            &middot; Grand Total {{ \App\Models\Quotation::formatMoney($q->grand_total) }}
        </p>
    </div>
    <div class="page-header-actions">
        <a href="{{ $isEdit ? route('profit-estimate.show', $estimate->id) : route('profit-estimate.index') }}" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Cancel
        </a>
        <button type="button" class="btn-accent" id="pl-save-btn">
            <i class="fa fa-save me-1"></i> <span>Save</span>
        </button>
    </div>
</div>

@if(!empty($syncing))
<div class="alert alert-warning" style="font-size:13px">
    <i class="fa fa-rotate me-1"></i>
    <strong>Sync mode.</strong> The project value and item list are refilled from the quotation. Check each item's vendor and amount, then <strong>Save</strong> to clear the outdated flag.
</div>
@endif

@if($previous)
<div class="alert alert-info" style="font-size:13px">
    <i class="fa fa-circle-info me-1"></i>
    Manual inputs (item vendor/amount, COGS corrections, costs, percentages, exchange rates, signatures) were copied from Profit Estimate #{{ $previous->id }}
    of the previous quotation version. The project value and item list come from this quotation version.
</div>
@endif

{{-- Header --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-circle-info me-2" style="color:var(--accent)"></i>Information</span></div>
    <div class="card-body-custom">
        <div class="pl-grid">
            <div>
                <label class="pl-label">Date</label>
                <input type="date" id="pl-date" class="form-control form-control-sm" value="{{ $data['date'] }}">
            </div>
            <div style="grid-column: span 2">
                <label class="pl-label">Project / Company</label>
                <input type="text" id="pl-project" class="form-control form-control-sm" value="{{ $data['project_name'] }}" maxlength="255">
            </div>
            @foreach($currencyCodes as $code)
                @continue($code === 'IDR')
                <div>
                    <label class="pl-label">Exchange Rate {{ $code }} (1 {{ $code }} = Rp)</label>
                    <input type="text" inputmode="decimal" autocomplete="off" data-number="rate" class="form-control form-control-sm text-end pl-rate" data-code="{{ $code }}" id="pl-rate-{{ $code }}" value="{{ $data['rates'][$code] ?? 0 }}">
                </div>
            @endforeach
        </div>
    </div>
</div>

{{-- Nilai project --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-coins me-2" style="color:var(--accent)"></i>Project Value</span>
        <span class="pl-src">Initial Value = quotation Grand Total. Order: VAT (PPN) first, then Discount, then Referral.</span>
    </div>
    <div class="card-body-custom">
        <div class="row g-3">
            <div class="col-lg-6">
                <table class="w-100 pl-summary">
                    <tr><td class="k">Initial Value</td><td class="v"><input type="text" inputmode="decimal" autocomplete="off" data-number="money" id="pl-nilai-awal" class="form-control form-control-sm text-end pl-num" value="{{ $data['nilai_awal'] }}"></td></tr>
                    <tr><td class="k">PPN</td><td class="v"><input type="text" inputmode="decimal" autocomplete="off" data-number="money" id="pl-ppn" class="form-control form-control-sm text-end pl-num" value="{{ $data['ppn_amount'] }}"></td></tr>
                    <tr><td class="k">Sub Total I</td><td class="v" id="pl-subtotal1">0.00</td></tr>
                    <tr><td class="k">Discount</td><td class="v"><input type="text" inputmode="decimal" autocomplete="off" data-number="money" id="pl-discount" class="form-control form-control-sm text-end pl-num" value="{{ $data['discount_amount'] }}"></td></tr>
                    <tr><td class="k">Sub Total II</td><td class="v" id="pl-subtotal2">0.00</td></tr>
                    <tr><td class="k">Referral <input type="text" inputmode="decimal" autocomplete="off" data-number="percent" id="pl-referral-pct" class="form-control form-control-sm d-inline-block text-end pl-num" style="width:90px" value="{{ $data['referral_percent'] }}"> %</td><td class="v" id="pl-referral">0.00</td></tr>
                    <tr class="total"><td class="k">Real Project Value</td><td class="v" id="pl-real">0.00</td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Daftar item --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-list me-2" style="color:var(--accent)"></i>Item &amp; Vendor List</span>
        <span class="pl-src">Amount = line total (not unit price). Vendor is required.</span>
        <span class="d-flex gap-2">
            {{-- <button type="button" class="btn btn-sm btn-primary" onclick="plAddFromConfig()"><i class="fa fa-cart-plus me-1"></i> Tambah dari Configuration</button> --}}
            <button type="button" class="btn btn-sm btn-soft" onclick="plAddLine('product')"><i class="fa fa-plus me-1"></i> Add Manually</button>
        </span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0 pl-lines" id="pl-lines-product">
                <thead><tr><th>Item</th><th style="width:80px">Qty</th><th style="width:90px">Unit</th><th style="width:190px">Vendor</th><th style="width:100px">Currency</th><th style="width:160px">Amount</th><th class="text-end" style="width:150px">Rp</th><th style="width:76px"></th></tr></thead>
                <tbody></tbody>
                <tfoot><tr><td colspan="6" class="text-end" style="font-weight:600">Total Item</td><td class="idr-cell" id="pl-total-product">0.00</td><td></td></tr></tfoot>
            </table>
        </div>
    </div>
</div>

{{-- HPP --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-box me-2" style="color:var(--accent)"></i>Cost of Goods (FOB, TT) per Vendor</span>
        <span class="pl-src">Automatic from the Item List: Σ amount per vendor &amp; currency. Amounts may be corrected manually.</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0 pl-lines" id="pl-lines-hpp">
                <thead><tr><th>Vendor</th><th style="width:110px">Currency</th><th style="width:200px">Amount</th><th class="pl-derived-col" style="width:150px">Automatic</th><th class="text-end" style="width:160px">Rp</th><th style="width:40px"></th></tr></thead>
                <tbody></tbody>
                <tfoot><tr><td colspan="4" class="text-end" style="font-weight:600">Sub Total HPP</td><td class="idr-cell" id="pl-total-hpp">0.00</td><td></td></tr></tfoot>
            </table>
        </div>
    </div>
</div>

{{-- Operasional --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-truck me-2" style="color:var(--accent)"></i>Operating Costs &mdash; 1. Already Incurred</span>
        <span class="pl-src">Enter a % to calculate from the total non-IDR vendor COGS (HPP) (<span id="pl-foreign-hpp">0.00</span> Rp). Typing an amount manually ignores the % (the percentage is cleared).</span>
        <button type="button" class="btn btn-sm btn-soft" onclick="plAddLine('cost_spent')"><i class="fa fa-plus me-1"></i> Add</button>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0 pl-lines" id="pl-lines-cost_spent">
                <thead><tr><th>Description</th><th style="width:150px" title="Percentage of the total COGS (Rp) of non-IDR vendors">% non-IDR COGS</th><th style="width:110px">Currency</th><th style="width:180px">Amount</th><th class="text-end" style="width:160px">Rp</th><th style="width:40px"></th></tr></thead>
                <tbody></tbody>
                <tfoot><tr><td colspan="4" class="text-end" style="font-weight:600">Sub Total</td><td class="idr-cell" id="pl-total-cost_spent">0.00</td><td></td></tr></tfoot>
            </table>
        </div>
    </div>
</div>

<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-screwdriver-wrench me-2" style="color:var(--accent)"></i>Operating Costs &mdash; 2. To Be Incurred</span>
        <button type="button" class="btn btn-sm btn-soft" onclick="plAddLine('cost_planned')"><i class="fa fa-plus me-1"></i> Add</button>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0 pl-lines" id="pl-lines-cost_planned">
                <thead><tr><th>Description</th><th style="width:110px">Currency</th><th style="width:180px">Amount</th><th class="text-end" style="width:160px">Rp</th><th style="width:40px"></th></tr></thead>
                <tbody></tbody>
                <tfoot><tr><td colspan="3" class="text-end" style="font-weight:600">Sub Total</td><td class="idr-cell" id="pl-total-cost_planned">0.00</td><td></td></tr></tfoot>
            </table>
        </div>
    </div>
</div>

{{-- Ringkasan --}}
<div class="card-custom pl-card fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-calculator me-2" style="color:var(--accent)"></i>Profit Summary</span></div>
    <div class="card-body-custom">
        <div class="row g-3">
            <div class="col-lg-7">
                <table class="w-100 pl-summary">
                    <tr><td class="k">Company Investment &amp; Development <input type="text" inputmode="decimal" autocomplete="off" data-number="percent" id="pl-investment-pct" class="form-control form-control-sm d-inline-block text-end pl-num" style="width:90px" value="{{ $data['investment_percent'] }}"> %</td><td class="v" id="pl-investment">0.00</td><td class="pct"></td></tr>
                    <tr class="total"><td class="k">Total Costs Incurred</td><td class="v" id="pl-total-cost">0.00</td><td class="pct"></td></tr>
                    <tr><td class="k">Real Project Value</td><td class="v" id="pl-real-2">0.00</td><td class="pct"></td></tr>
                    <tr><td class="k">Estimated Profit</td><td class="v" id="pl-profit">0.00</td><td class="pct v" id="pl-profit-pct">0.00 %</td></tr>
                    <tr><td class="k">Fee Marketing <input type="text" inputmode="decimal" autocomplete="off" data-number="percent" id="pl-marketing-pct" class="form-control form-control-sm d-inline-block text-end pl-num" style="width:90px" value="{{ $data['marketing_fee_percent'] }}"> %</td><td class="v" id="pl-marketing">0.00</td><td class="pct"></td></tr>
                    <tr><td class="k">Fee PM <input type="text" inputmode="decimal" autocomplete="off" data-number="percent" id="pl-pm-pct" class="form-control form-control-sm d-inline-block text-end pl-num" style="width:90px" value="{{ $data['pm_fee_percent'] }}"> %</td><td class="v" id="pl-pm">0.00</td><td class="pct"></td></tr>
                    <tr class="total"><td class="k">Real Profit</td><td class="v" id="pl-real-profit">0.00</td><td class="pct v" id="pl-real-profit-pct">0.00 %</td></tr>
                </table>
            </div>
            <div class="col-lg-5">
                <label class="pl-label">Sales Person</label>
                <input type="text" id="pl-sales" class="form-control form-control-sm mb-2" value="{{ $data['sales_person_name'] }}" maxlength="150">
                <label class="pl-label">Finance Dept</label>
                <input type="text" id="pl-finance" class="form-control form-control-sm mb-2" value="{{ $data['finance_name'] }}" maxlength="150">
                <label class="pl-label">Accounting</label>
                <input type="text" id="pl-accounting" class="form-control form-control-sm mb-2" value="{{ $data['accounting_name'] }}" maxlength="150">
                <label class="pl-label">Note</label>
                <textarea id="pl-notes" class="form-control form-control-sm" rows="3">{{ $data['notes'] }}</textarea>
            </div>
        </div>
    </div>
</div>

<div class="d-flex justify-content-end mb-4">
    <button type="button" class="btn-accent" onclick="$('#pl-save-btn').click()">
        <i class="fa fa-save me-1"></i> <span>Save</span>
    </button>
</div>
@endsection

@push('modals')
<div class="modal fade" id="plConfigPickerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title"><i class="fa-solid fa-cart-plus me-2" style="color:var(--accent)"></i>Pick Items from the Configuration List
                    <small style="font-size:11px;color:var(--text-muted);font-weight:400">tick one or more; their total purchase price (COGS) goes into the line Amount</small></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-custom align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:40px" class="text-center"><input type="checkbox" class="form-check-input" id="pl-picker-check-all" title="Select all"></th>
                                <th style="width:150px">Part Number</th>
                                <th>Description</th>
                                <th style="width:90px" class="text-center">Qty</th>
                                <th style="width:170px" class="text-end">Purchase Price</th>
                                <th style="width:140px" class="text-end">Rp (HPP)</th>
                                <th style="width:150px" class="text-end">Amount</th>
                            </tr>
                        </thead>
                        <tbody id="pl-config-picker-body"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <span id="pl-picker-summary" class="me-auto" style="font-size:13px;font-weight:600"></span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" onclick="plApplyConfigPicker()"><i class="fa fa-check me-1"></i> Put into Amount</button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
const PL = {
    lines: @json($data['lines']),
    currencies: @json($currencyCodes),
    saveUrl: '{{ $isEdit ? route('profit-estimate.update', $estimate->id) : route('profit-estimate.store') }}',
    method: '{{ $isEdit ? 'PUT' : 'POST' }}',
    quotationId: {{ $q->id }},
    showUrl: '{{ route('profit-estimate.show', '__ID__') }}',
    configItems: @json($configItems ?? []),
    symbols: @json($currencySymbols ?? []),
    // Kenaikan nominal HPP untuk mata uang asing (biaya TT), dalam mata uang baris.
    // Nilainya dari server (ProfitEstimate::HPP_UP_AMOUNT) — satu sumber angka.
    hppUp: {{ \App\Models\ProfitEstimate::HPP_UP_AMOUNT }}
};

// Format angka satu standar (gaya US) — lihat partials/number-input.
function plFmt(n) { return Num.money(n); }
function plNum(sel) { return Num.parse($(sel).val()); }
// Nilai input untuk dikirim ke server: angka mentah, kosong tetap kosong.
function plRaw(v) { return String(v == null ? '' : v).trim() === '' ? '' : Num.parse(v); }
function plEsc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
}
function plCurrencySelect(selected) {
    var html = '<select class="form-select form-select-sm pl-currency">';
    PL.currencies.forEach(function(c) {
        html += '<option value="' + c + '"' + ((selected || 'IDR') === c ? ' selected' : '') + '>' + c + '</option>';
    });
    return html + '</select>';
}

function plRowHtml(section, line) {
    line = line || {};
    var del = '<td class="text-center"><button type="button" class="btn-icon text-danger" title="Delete" onclick="plRemoveLine(this)"><i class="fa fa-trash"></i></button></td>';
    if (section === 'product') {
        return '<tr data-section="product">'
            + '<td><input type="text" class="form-control form-control-sm pl-label-in" value="' + plEsc(line.label) + '" maxlength="255" placeholder="Item name"></td>'
            + '<td><input type="text" inputmode="decimal" autocomplete="off" data-number="decimal" class="form-control form-control-sm text-end pl-qty" value="' + plEsc(Num.format(line.qty == null ? 1 : line.qty, 2)) + '"></td>'
            + '<td><input type="text" class="form-control form-control-sm pl-unit" value="' + plEsc(line.unit || 'Each') + '" maxlength="50"></td>'
            + '<td><input type="text" class="form-control form-control-sm pl-vendor" value="' + plEsc(line.vendor) + '" maxlength="150" list="pl-vendor-list" placeholder="Required"></td>'
            + '<td>' + plCurrencySelect(line.currency) + '</td>'
            + '<td><input type="text" inputmode="decimal" autocomplete="off" data-number="decimal" class="form-control form-control-sm text-end pl-amount pl-num" value="' + plEsc(Num.format(line.amount == null ? 0 : line.amount, 4)) + '"></td>'
            + '<td class="idr-cell pl-idr">0.00</td>'
            + '<td class="text-center" style="white-space:nowrap">'
            + '<button type="button" class="btn-icon" title="Pick items from the Configuration List" onclick="plOpenConfigPicker(this)"><i class="fa fa-cart-plus"></i></button>'
            + '<button type="button" class="btn-icon text-danger" title="Delete" onclick="plRemoveLine(this)"><i class="fa fa-trash"></i></button>'
            + '</td></tr>';
    }
    var pctCell = section === 'cost_spent'
        ? '<td><div class="input-group input-group-sm"><input type="text" inputmode="decimal" autocomplete="off" data-number="percent" class="form-control text-end pl-percent pl-num" value="' + plEsc(line.percent == null || line.percent === '' ? '' : Num.percent(line.percent)) + '" placeholder="manual"><span class="input-group-text">%</span></div></td>'
        : '';
    return '<tr data-section="' + section + '">'
        + '<td><input type="text" class="form-control form-control-sm pl-label-in" value="' + plEsc(line.label) + '" maxlength="255" placeholder="Cost description"></td>'
        + pctCell
        + '<td>' + plCurrencySelect(line.currency) + '</td>'
        + '<td><input type="text" inputmode="decimal" autocomplete="off" data-number="decimal" class="form-control form-control-sm text-end pl-amount pl-num" value="' + plEsc(Num.format(line.amount == null ? 0 : line.amount, 4)) + '"></td>'
        + '<td class="idr-cell pl-idr">0.00</td>'
        + del + '</tr>';
}

function plHppRowHtml(g) {
    return '<tr data-section="hpp" data-key="' + plEsc(g.key) + '" data-manual="0">'
        + '<td class="pl-hpp-vendor"></td>'
        + '<td class="pl-hpp-cur"></td>'
        + '<td><div class="d-flex align-items-center gap-1">'
        + '<input type="text" inputmode="decimal" autocomplete="off" data-number="decimal" class="form-control form-control-sm text-end pl-amount pl-hpp-amount" value="0">'
        + '<button type="button" class="btn btn-sm btn-soft pl-up" title="Increase the amount by +' + PL.hppUp + ' (TT charge); click again to undo" onclick="plToggleHppUp(this)" style="display:none">+' + PL.hppUp + '</button>'
        + '</div></td>'
        + '<td class="pl-derived pl-derived-col">0.00</td>'
        + '<td class="idr-cell pl-idr">0.00</td>'
        + '<td class="text-center"><button type="button" class="btn-icon pl-reset" title="Reset to the automatic value" onclick="plResetHpp(this)" style="display:none"><i class="fa fa-rotate-left"></i></button></td>'
        + '</tr>';
}

function plAddLine(section, line) {
    $('#pl-lines-' + section + ' tbody').append(plRowHtml(section, line));
    plRecalc();
}
function plRemoveLine(btn) {
    $(btn).closest('tr').remove();
    plRecalc();
}
function plHppKey(vendor, currency) {
    return String(vendor || '').trim().toLowerCase() + '|' + (currency || 'IDR');
}
function plResetHpp(btn) {
    $(btn).closest('tr').attr('data-manual', '0').attr('data-up', '0');
    plRecalc();
}

// Status baris HPP:
//   data-up=1, data-manual=0 : nominal = otomatis + PL.hppUp (mengikuti perubahan item)
//   data-manual=1            : nominal custom ketikan user
//   keduanya 0               : nominal = otomatis
// Toggle +40 hanya untuk mata uang non-IDR; default aktif untuk baris baru.
function plToggleHppUp(btn) {
    var $row = $(btn).closest('tr');
    $row.attr('data-up', $row.attr('data-up') === '1' ? '0' : '1').attr('data-manual', '0');
    plRecalc();
}

// ── Pilih item dari snapshot List Configuration quotation ──
let plPickerModal = null;
let plPickerTargetRow = null;
let plRowSeq = 0;

function plSymbol(code) {
    return PL.symbols[code] || (code === 'IDR' ? 'Rp' : code);
}

function plAddFromConfig() {
    plAddLine('product');
    plOpenConfigPicker($('#pl-lines-product tbody tr').last().find('.btn-icon').get(0));
}

function plOpenConfigPicker(btn) {
    plPickerTargetRow = $(btn).closest('tr');
    var $body = $('#pl-config-picker-body').empty();
    var items = PL.configItems || [];
    if (!items.length) {
        $body.html('<tr><td colspan="7" class="text-center" style="color:var(--text-muted);padding:16px">This quotation has no items in the Configuration List tab yet.</td></tr>');
    } else {
        var lastCat = null;
        items.forEach(function(it, idx) {
            if (it.category !== lastCat) {
                lastCat = it.category;
                $body.append('<tr style="background:#f1f5f9;font-weight:700;font-size:12px;color:var(--accent)"><td colspan="7"><i class="fa fa-tag me-1"></i>' + plEsc(it.category) + '</td></tr>');
            }
            var amountIdr = (it.qty || 0) * (it.purchase_price || 0);
            $body.append('<tr class="pl-picker-row" style="cursor:pointer" data-idx="' + idx + '">'
                + '<td class="text-center"><input type="checkbox" class="form-check-input pl-picker-check" data-idx="' + idx + '"></td>'
                + '<td><code>' + plEsc(it.part_number || '-') + '</code></td>'
                + '<td>' + plEsc(it.description) + '</td>'
                + '<td class="text-center">' + plEsc(it.qty) + ' ' + plEsc(it.unit || '') + '</td>'
                + '<td class="text-end" style="white-space:nowrap"><span style="font-size:11px;color:var(--text-muted)">' + plEsc(it.currency) + '</span> ' + plEsc(plSymbol(it.currency)) + ' ' + plFmt(it.purchase_price_currency) + '</td>'
                + '<td class="text-end" style="white-space:nowrap">Rp ' + plFmt(it.purchase_price) + '</td>'
                + '<td class="text-end" style="white-space:nowrap">Rp ' + plFmt(amountIdr) + '</td>'
                + '</tr>');
        });
    }
    $('#pl-picker-check-all').prop('checked', false);
    plUpdatePickerSummary();
    if (!plPickerModal) plPickerModal = new bootstrap.Modal(document.getElementById('plConfigPickerModal'));
    plPickerModal.show();
}

// Hitung total pilihan (harga beli/HPP): satu mata uang -> Σ qty x harga beli sebelum kurs
// dalam mata uang itu; campuran -> Σ qty x harga beli sesudah kurs dalam IDR.
function plPickerSelection() {
    var sel = [];
    $('.pl-picker-check:checked').each(function() { var it = PL.configItems[$(this).data('idx')]; if (it) sel.push(it); });
    if (!sel.length) return { items: [], currency: 'IDR', amount: 0 };
    var currencies = {};
    sel.forEach(function(it) { currencies[it.currency] = true; });
    var codes = Object.keys(currencies);
    var single = codes.length === 1 && PL.currencies.indexOf(codes[0]) !== -1;
    var amount = 0;
    sel.forEach(function(it) { amount += (it.qty || 0) * (single ? (it.purchase_price_currency || 0) : (it.purchase_price || 0)); });
    return { items: sel, currency: single ? codes[0] : 'IDR', amount: Math.round(amount * 10000) / 10000 };
}

function plUpdatePickerSummary() {
    var r = plPickerSelection();
    $('#pl-picker-summary').text(r.items.length
        ? r.items.length + ' item(s) selected → Amount ' + plSymbol(r.currency) + ' ' + plFmt(r.amount) + ' (' + r.currency + ')'
        : 'No items selected yet.');
}

$(document).on('change', '.pl-picker-check', plUpdatePickerSummary);
$(document).on('change', '#pl-picker-check-all', function() {
    $('.pl-picker-check').prop('checked', $(this).is(':checked'));
    plUpdatePickerSummary();
});
$(document).on('click', '.pl-picker-row', function(e) {
    if ($(e.target).is('input')) return;
    var $cb = $(this).find('.pl-picker-check');
    $cb.prop('checked', !$cb.prop('checked')).trigger('change');
});

function plApplyConfigPicker() {
    var r = plPickerSelection();
    if (!r.items.length) { toastr.error('Select at least 1 item.'); return; }
    if (!plPickerTargetRow || !plPickerTargetRow.length) return;
    var $row = plPickerTargetRow;
    if (!($row.find('.pl-label-in').val() || '').trim()) {
        $row.find('.pl-label-in').val(r.items.map(function(it) { return it.description; }).join(' + '));
    }
    $row.find('.pl-qty').val(1);
    $row.find('.pl-currency').val(r.currency);
    $row.find('.pl-amount').val(Num.format(r.amount, 4));
    plRecalc();
    if (plPickerModal) plPickerModal.hide();
    toastr.success(r.items.length + ' configuration item(s) put into the line Amount.');
}

function plRates() {
    var rates = {};
    $('.pl-rate').each(function() {
        rates[$(this).data('code')] = Num.parse($(this).val());
    });
    return rates;
}
function plToIdr(amount, currency, rates) {
    if (!currency || currency === 'IDR') return Math.round(amount * 100) / 100;
    return Math.round(amount * (rates[currency] || 0) * 100) / 100;
}

/**
 * Kelompokkan baris item per vendor + mata uang (Σ amount), sekaligus isi
 * kolom Rp tiap item. Item tanpa vendor ditandai (ditolak saat simpan).
 */
function plDerivedGroups(rates) {
    var groups = {}, order = [], productTotal = 0;
    $('#pl-lines-product tbody tr').each(function() {
        var $r = $(this);
        var vendor = ($r.find('.pl-vendor').val() || '').trim();
        var cur = $r.find('.pl-currency').val() || 'IDR';
        var amount = Num.parse($r.find('.pl-amount').val());
        var idr = plToIdr(amount, cur, rates);
        $r.find('.pl-idr').text(plFmt(idr));
        $r.toggleClass('pl-missing-vendor', !vendor);
        productTotal += idr;
        var key = plHppKey(vendor, cur);
        if (!groups[key]) {
            groups[key] = { key: key, vendor: vendor, currency: cur, amount: 0 };
            order.push(key);
        }
        groups[key].amount += amount;
    });
    $('#pl-total-product').text(plFmt(productTotal));
    return order.map(function(k) { groups[k].amount = Math.round(groups[k].amount * 10000) / 10000; return groups[k]; });
}

/**
 * Bangun ulang tabel HPP dari kelompok item. Baris yang dikoreksi manual
 * (data-manual=1) mempertahankan nominalnya; baris lain mengikuti nilai otomatis.
 */
function plRebuildHpp(rates) {
    var $tb = $('#pl-lines-hpp tbody');
    var groups = plDerivedGroups(rates);
    var keys = groups.map(function(g) { return g.key; });
    $tb.find('tr').each(function() {
        if (keys.indexOf($(this).attr('data-key')) === -1) $(this).remove();
    });
    var $prev = null;
    groups.forEach(function(g) {
        var foreign = g.currency !== 'IDR';
        var $row = $tb.find('tr').filter(function() { return $(this).attr('data-key') === g.key; });
        if (!$row.length) {
            $row = $(plHppRowHtml(g));
            // Baris benar-benar baru (belum pernah tersimpan) bermata uang asing:
            // +40 aktif secara default. Baris yang sudah tersimpan (ada di
            // PL.savedHpp) memakai status tersimpannya, diterapkan setelah render awal.
            if (foreign && !(PL.savedHpp && PL.savedHpp[g.key])) $row.attr('data-up', '1');
        }
        // Sisipkan hanya bila posisinya belum sesuai urutan item, agar baris yang
        // sedang diketik tidak dipindah (fokus input hilang).
        var atPlace = $prev ? ($row.prev().get(0) === $prev.get(0)) : ($row.index() === 0 && $row.parent().length);
        if (!atPlace) { if ($prev) $row.insertAfter($prev); else $tb.prepend($row); }
        $prev = $row;

        if (!foreign) $row.attr('data-up', '0');
        var manual = $row.attr('data-manual') === '1';
        var up = $row.attr('data-up') === '1';
        $row.find('.pl-hpp-vendor').text(g.vendor || '(no vendor)');
        $row.find('.pl-hpp-cur').text(g.currency);
        $row.find('.pl-derived').text(plFmt(g.amount)).attr('data-derived', g.amount);
        $row.toggleClass('pl-missing-vendor', !g.vendor).toggleClass('pl-manual', manual);
        var $amt = $row.find('.pl-hpp-amount');
        if (!manual && !$amt.is(':focus')) {
            $amt.val(Num.format(Math.round((g.amount + (up ? PL.hppUp : 0)) * 10000) / 10000, 4));
        }
        $row.find('.pl-reset').toggle(manual);
        $row.find('.pl-up').toggle(foreign).toggleClass('active', up);
    });
}

function plRecalc() {
    var rates = plRates();
    var nilaiAwal = plNum('#pl-nilai-awal');
    var ppn = plNum('#pl-ppn');
    var discount = plNum('#pl-discount');
    var referralPct = plNum('#pl-referral-pct');
    var investPct = plNum('#pl-investment-pct');
    var mktPct = plNum('#pl-marketing-pct');
    var pmPct = plNum('#pl-pm-pct');

    var sub1 = Math.round((nilaiAwal - ppn) * 100) / 100;
    var sub2 = Math.round((sub1 - discount) * 100) / 100;
    var referral = Math.round(sub2 * referralPct) / 100;
    var real = Math.round((sub2 - referral) * 100) / 100;

    plRebuildHpp(rates);

    var linesTotal = 0;
    var foreignHpp = 0;
    ['hpp', 'cost_spent', 'cost_planned'].forEach(function(section) {
        var sub = 0;
        $('#pl-lines-' + section + ' tbody tr').each(function() {
            var $r = $(this);
            var cur = section === 'hpp' ? $r.find('.pl-hpp-cur').text() : $r.find('.pl-currency').val();
            var $pct = $r.find('.pl-percent');
            var pct = $pct.length && $pct.val() !== '' ? Num.parse($pct.val()) : NaN;
            var idr;
            if ($pct.length && !isNaN(pct) && $pct.val() !== '') {
                // Berpersentase: nominal = pct% x total HPP non-IDR (IDR). Nominal tetap bisa
                // diketik; begitu diketik, persen dikosongkan (lihat handler input .pl-amount).
                idr = Math.round(foreignHpp * pct) / 100;
                $r.find('.pl-currency').val('IDR').prop('disabled', true);
                var $amt = $r.find('.pl-amount');
                if (!$amt.is(':focus')) $amt.val(Num.format(idr, 4));
                $r.addClass('pl-by-percent');
            } else {
                $r.find('.pl-currency').prop('disabled', false);
                $r.removeClass('pl-by-percent');
                var amount = Num.parse($r.find('.pl-amount').val());
                idr = plToIdr(amount, cur, rates);
            }
            $r.find('.pl-idr').text(plFmt(idr));
            sub += idr;
            if (section === 'hpp' && cur !== 'IDR') foreignHpp += idr;
        });
        $('#pl-total-' + section).text(plFmt(sub));
        linesTotal += sub;
        if (section === 'hpp') $('#pl-foreign-hpp').text(plFmt(foreignHpp));
    });

    var investment = Math.round(real * investPct) / 100;
    var totalCost = Math.round((linesTotal + investment) * 100) / 100;
    var profit = Math.round((real - totalCost) * 100) / 100;
    var mkt = Math.round(real * mktPct) / 100;
    var pm = Math.round(real * pmPct) / 100;
    var realProfit = Math.round((profit - mkt - pm) * 100) / 100;
    var pct = function(v) { return real > 0 ? (Math.round(v / real * 10000) / 100).toFixed(2) + ' %' : '0.00 %'; };

    $('#pl-subtotal1').text(plFmt(sub1));
    $('#pl-subtotal2').text(plFmt(sub2));
    $('#pl-referral').text(plFmt(referral));
    $('#pl-real').text(plFmt(real));
    $('#pl-real-2').text(plFmt(real));
    $('#pl-investment').text(plFmt(investment));
    $('#pl-total-cost').text(plFmt(totalCost));
    $('#pl-profit').text(plFmt(profit));
    $('#pl-profit-pct').text(pct(profit));
    $('#pl-marketing').text(plFmt(mkt));
    $('#pl-pm').text(plFmt(pm));
    $('#pl-real-profit').text(plFmt(realProfit));
    $('#pl-real-profit-pct').text(pct(realProfit));

    // Datalist vendor untuk autocomplete.
    var vendors = {};
    $('.pl-vendor').each(function() { var v = $(this).val().trim(); if (v) vendors[v] = true; });
    var dl = $('#pl-vendor-list');
    if (!dl.length) dl = $('<datalist id="pl-vendor-list"></datalist>').appendTo('body');
    dl.html(Object.keys(vendors).map(function(v) { return '<option value="' + plEsc(v) + '">'; }).join(''));
}

function plCollectLines() {
    var lines = [];
    $('#pl-lines-product tbody tr').each(function() {
        var $r = $(this);
        lines.push({
            section: 'product',
            label: $r.find('.pl-label-in').val() || '',
            qty: plRaw($r.find('.pl-qty').val()),
            unit: $r.find('.pl-unit').val() || '',
            vendor: $r.find('.pl-vendor').val() || '',
            currency: $r.find('.pl-currency').val() || '',
            amount: plRaw($r.find('.pl-amount').val())
        });
    });
    $('#pl-lines-hpp tbody tr').each(function() {
        var $r = $(this);
        lines.push({
            section: 'hpp',
            vendor: $r.find('.pl-hpp-vendor').text() === '(no vendor)' ? '' : $r.find('.pl-hpp-vendor').text(),
            currency: $r.find('.pl-hpp-cur').text() || '',
            amount: plRaw($r.find('.pl-hpp-amount').val()),
            is_manual: $r.attr('data-manual') === '1' ? 1 : 0,
            is_up: $r.attr('data-up') === '1' ? 1 : 0
        });
    });
    ['cost_spent', 'cost_planned'].forEach(function(section) {
        $('#pl-lines-' + section + ' tbody tr').each(function() {
            var $r = $(this);
            var $pct = $r.find('.pl-percent');
            var byPercent = $pct.length && $pct.val() !== '';
            lines.push({
                section: section,
                label: $r.find('.pl-label-in').val() || '',
                currency: $r.find('.pl-currency').val() || '',
                // Nominal dikirim kosong bila berpersentase: server menghitung dari persen.
                amount: byPercent ? '' : plRaw($r.find('.pl-amount').val()),
                percent: byPercent ? plRaw($pct.val()) : ''
            });
        });
    });
    return lines;
}

$(document).on('input change', '.pl-hpp-amount', function() {
    var $row = $(this).closest('tr');
    var derived = parseFloat($row.find('.pl-derived').attr('data-derived')) || 0;
    var val = Num.parse($(this).val());
    var isAuto = Math.abs(val - derived) < 0.00005;
    var isUp = $row.find('.pl-up').is(':visible') && Math.abs(val - (derived + PL.hppUp)) < 0.00005;
    $row.attr('data-up', isUp ? '1' : '0');
    $row.attr('data-manual', (isAuto || isUp) ? '0' : '1');
});
// Nominal diketik manual pada baris berpersentase -> persen dikosongkan (nominal menang).
$(document).on('input', '#pl-lines-cost_spent .pl-amount', function() {
    var $pct = $(this).closest('tr').find('.pl-percent');
    if ($pct.length && $pct.val() !== '') $pct.val('');
});
$(document).on('input change', '.pl-num, .pl-rate, .pl-currency, .pl-amount, .pl-vendor, .pl-qty', plRecalc);

$('#pl-save-btn').on('click', function() {
    var missing = [];
    $('#pl-lines-product tbody tr').each(function() {
        if (!($(this).find('.pl-vendor').val() || '').trim()) missing.push($(this).find('.pl-label-in').val() || '(tanpa nama)');
    });
    if (missing.length) {
        toastr.error('Every item must have a vendor. Items without a vendor: ' + missing.join(', '));
        return;
    }
    var $btn = $(this).prop('disabled', true);
    $.ajax({
        url: PL.saveUrl,
        method: PL.method,
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        data: {
            quotation_id: PL.quotationId,
            date: $('#pl-date').val(),
            project_name: $('#pl-project').val(),
            rates: plRates(),
            nilai_awal: plRaw($('#pl-nilai-awal').val()),
            ppn_amount: plRaw($('#pl-ppn').val()),
            discount_amount: plRaw($('#pl-discount').val()),
            referral_percent: plRaw($('#pl-referral-pct').val()),
            investment_percent: plRaw($('#pl-investment-pct').val()),
            marketing_fee_percent: plRaw($('#pl-marketing-pct').val()),
            pm_fee_percent: plRaw($('#pl-pm-pct').val()),
            notes: $('#pl-notes').val(),
            sales_person_name: $('#pl-sales').val(),
            finance_name: $('#pl-finance').val(),
            accounting_name: $('#pl-accounting').val(),
            lines: plCollectLines()
        }
    }).done(function(res) {
        toastr.success(res.message || 'Saved.');
        setTimeout(function() { window.location.href = PL.showUrl.replace('__ID__', res.id); }, 600);
    }).fail(function(xhr) {
        var msg = 'Failed to save.';
        if (xhr.responseJSON) {
            if (xhr.responseJSON.errors) {
                msg = Object.values(xhr.responseJSON.errors).map(function(e) { return e.join(' '); }).join('<br>');
            } else if (xhr.responseJSON.message) {
                msg = xhr.responseJSON.message;
            }
        }
        toastr.error(msg);
        $btn.prop('disabled', false);
    });
});

$(document).ready(function() {
    // Baris HPP tersimpan (kunci vendor|currency -> line), dipakai untuk
    // menerapkan status is_up/is_manual persis seperti tersimpan, dan untuk
    // menentukan apakah sebuah grup HPP benar-benar baru (lihat plRebuildHpp).
    PL.savedHpp = {};
    (PL.lines || []).forEach(function(line) {
        if (line.section === 'hpp') { PL.savedHpp[plHppKey(line.vendor, line.currency)] = line; return; }
        $('#pl-lines-' + line.section + ' tbody').append(plRowHtml(line.section, line));
    });
    Num.formatAll();
    plRecalc();
    // Terapkan status HPP tersimpan langsung dari kolom is_up/is_manual (bukan
    // menebak dari nominal), sehingga tetap akurat walau HPP otomatis berubah.
    Object.keys(PL.savedHpp).forEach(function(key) {
        var line = PL.savedHpp[key];
        var $row = $('#pl-lines-hpp tbody tr').filter(function() { return $(this).attr('data-key') === key; });
        if (!$row.length) return;
        if (line.is_up) {
            $row.attr('data-up', '1').attr('data-manual', '0');
        } else if (line.is_manual) {
            $row.attr('data-up', '0').attr('data-manual', '1').find('.pl-hpp-amount').val(Num.format(parseFloat(line.amount) || 0, 4));
        }
    });
    plRecalc();
});
</script>
@endsection
