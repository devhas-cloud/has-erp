@extends('layouts.app')

@section('title', $invoice ? 'Edit Invoice' : 'New Invoice')
@section('page-title', $invoice ? 'Edit Invoice' : 'New Invoice')

@section('content')
<style>
    .inv-section-sub { font-size: 12px; color: var(--text-muted); font-weight: 400; margin-left: 6px; }
    .inv-project-info {
        background: var(--accent-subtle);
        border: 1px dashed var(--card-border);
        border-radius: var(--radius-sm);
        padding: 10px 12px;
        font-size: 13px;
        color: var(--text-muted);
        min-height: 100%;
    }
    .inv-term-info {
        display: flex; gap: 10px; align-items: flex-start;
        padding: 9px 12px; font-size: 13px; border-radius: var(--radius-sm);
        background: var(--accent-soft); color: var(--text-primary);
    }
    .inv-term-info i { color: var(--accent); margin-top: 3px; }
    .inv-base-warn { font-size: 12.5px; color: #92400e; background: #fef3c7; border-radius: var(--radius-sm); padding: 7px 10px; margin-top: 4px; }
    .inv-pos-hint { font-size: 12.5px; color: #92400e; background: #fef3c7; border-radius: var(--radius-sm); padding: 7px 10px; margin: 0 0 8px; }
    .inv-locked { background: var(--accent-subtle) !important; }
    .inv-summary-row { display: flex; justify-content: space-between; align-items: center; padding: 7px 0; font-size: 14px; }
    .inv-summary-row + .inv-summary-row { border-top: 1px dashed var(--card-border); }
    .inv-summary-row .lbl { color: var(--text-muted); }
    .inv-summary-row .val { font-weight: 600; font-variant-numeric: tabular-nums; }
    .inv-summary-total {
        display: flex; justify-content: space-between; align-items: center;
        margin-top: 8px; padding: 12px 14px;
        background: var(--accent-soft); border-radius: var(--radius-sm);
        font-size: 15px; font-weight: 700;
    }
    .inv-summary-total .val { font-size: 18px; color: var(--accent); font-variant-numeric: tabular-nums; }
    #inv-items-body .inv-total { background: transparent; border-color: transparent; font-weight: 600; }
    .inv-desc[contenteditable="true"] {
        border: 1px solid var(--card-border, #ced4da);
        border-radius: .25rem;
        padding: .25rem .5rem;
        min-height: 34px;
        background: #fff;
        font-size: .85rem;
        line-height: 1.45;
        white-space: pre-wrap;
        margin-top: 6px;
    }
    .inv-desc[contenteditable="true"]:focus {
        outline: none;
        border-color: var(--accent);
    }
    .inv-desc[contenteditable="true"]:empty::before {
        content: attr(data-placeholder);
        color: #999;
    }
</style>

<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $invoice ? 'Edit Invoice' : 'New Invoice' }}</h1>
        <p class="page-header-sub">Complete the customer, shipping, item and billing term data.</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ $invoice ? route('invoice.show', $invoice->id) : route('invoice.index') }}" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-building me-2" style="color:var(--accent)"></i>Customer &amp; Project</span>
            </div>
            <div class="card-body-custom">
                <div class="mb-3">
                    <label class="form-label">Project <span class="text-danger">*</span></label>
                    <select id="inv-project" class="form-select" style="width:100%"></select>
                    <input type="hidden" id="inv-project-id" value="{{ $selectedProject['id'] ?? '' }}">
                </div>
                <div class="mb-3" id="inv-term-wrap" style="display:none">
                    <label class="form-label">Billing Term <span class="inv-section-sub">from the project billing schedule</span></label>
                    <select id="inv-term" class="form-select"></select>
                    <small style="color:var(--text-muted);display:none" id="inv-term-locked-hint"><i class="fa fa-lock me-1"></i>Locked terms cannot be billed yet. Terms are opened from the project detail by users with project edit access.</small>
                    <div id="inv-term-info" class="inv-term-info mt-2" style="display:none"></div>
                </div>
                <div class="mb-3" id="inv-nonterm-wrap" style="display:none">
                    <label class="form-label">Reason for Billing Outside the Schedule <span class="text-danger">*</span></label>
                    <textarea id="inv-non-term-reason" class="form-control" rows="2" maxlength="1000" placeholder="e.g. additional work outside the customer PO">{{ $invoice?->non_term_reason }}</textarea>
                    <small style="color:var(--text-muted)">Invoices without a billing term do not reduce the project's remaining terms and appear separately in the receivables report.</small>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Project Information</label>
                        <div id="inv-project-info" class="inv-project-info">Select a project to see its information.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Ship To</label>
                        <input type="text" id="inv-ship-to" class="form-control" value="{{ $invoice?->ship_to }}" placeholder="Destination province">
                        <small style="color:var(--text-muted)">Taken automatically from the company billing province.</small>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-file-invoice me-2" style="color:var(--accent)"></i>Detail Invoice</span>
            </div>
            <div class="card-body-custom">
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label">Invoice Date <span class="text-danger">*</span></label>
                        <input type="date" id="inv-date" class="form-control" value="{{ $invoice?->invoice_date?->format('Y-m-d') ?? now()->toDateString() }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label">Terms (Days)</label>
                        <div class="input-group">
                            <input type="number" id="inv-terms" class="form-control" min="0" max="3650" step="1" value="{{ is_numeric($invoice?->terms) ? (int) $invoice->terms : \App\Models\Invoice::DEFAULT_TERMS }}">
                            <span class="input-group-text">hari</span>
                        </div>
                    </div>
                    <div class="col-12">
                        <small style="color:var(--text-muted)">Due date: <strong id="inv-due-preview">—</strong></small>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Tax Invoice No. (Faktur Pajak)</label>
                        <input type="text" id="inv-tax-invoice" class="form-control" maxlength="50" value="{{ $invoice?->tax_invoice_number }}" placeholder="Can be filled after the invoice is Approved">
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-truck me-2" style="color:var(--accent)"></i>Shipping</span>
    </div>
    <div class="card-body-custom">
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label">Ship Date</label>
                <input type="date" id="inv-date-shipped" class="form-control" value="{{ $invoice?->date_shipped?->format('Y-m-d') }}">
            </div>
            <div class="col-md-4">
                <label class="form-label">Shipped Via</label>
                <input type="text" id="inv-shipping" class="form-control" maxlength="100" value="{{ $invoice?->shipping_method }}" placeholder="e.g. Direct">
            </div>
            <div class="col-md-4">
                <label class="form-label">No. DO</label>
                <input type="text" id="inv-do" class="form-control" maxlength="100" value="{{ $invoice?->do_number }}" placeholder="e.g. 2512322">
            </div>
        </div>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-header-custom d-flex justify-content-between align-items-center">
        <span><i class="fa-solid fa-list me-2" style="color:var(--accent)"></i>Item Invoice</span>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-soft btn-sm" id="inv-load-pos" onclick="invOpenPosPicker()" disabled title="Select a project first">
                <i class="fa fa-file-import me-1"></i> Take from POS
            </button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="invAddItem()">
                <i class="fa fa-plus me-1"></i> Add Item
            </button>
        </div>
    </div>
    <div class="card-body-custom p-2">
        <div id="inv-pos-hint" class="inv-pos-hint" style="display:none"></div>
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width:45px" class="text-center">#</th>
                        <th>Product / Service</th>
                        <th style="width:10%">Qty</th>
                        <th style="width:10%">Unit</th>
                        <th style="width:17%">Unit Price</th>
                        <th style="width:17%" class="text-end">Amount</th>
                        <th class="text-center" style="width:60px">Actions</th>
                    </tr>
                </thead>
                <tbody id="inv-items-body"></tbody>
            </table>
        </div>
        <div class="config-card-empty" id="inv-items-empty">
            <i class="fa-solid fa-inbox"></i> No items yet. Add at least one invoice item.
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-percent me-2" style="color:var(--accent)"></i>Billing Term, Tax &amp; Signatory</span>
            </div>
            <div class="card-body-custom">
                <div class="row g-3">
                    <div class="col-md-12">
                        <label class="form-label">Term Label</label>
                        <select id="inv-noted" class="form-control">
                            <option value="">Select Label</option>
                            <option value="Term 1" {{ $invoice?->noted == 'Term 1' ? 'selected' : '' }}>Term 1</option>
                            <option value="Term 2" {{ $invoice?->noted == 'Term 2' ? 'selected' : '' }}>Term 2</option>
                            <option value="Term 3" {{ $invoice?->noted == 'Term 3' ? 'selected' : '' }}>Term 3</option>
                            <option value="Term 4" {{ $invoice?->noted == 'Term 4' ? 'selected' : '' }}>Term 4</option>
                            <option value="DP" {{ $invoice?->noted == 'DP' ? 'selected' : '' }}>DP</option>
                            <option value="Settlement" {{ $invoice?->noted == 'Settlement' ? 'selected' : '' }}>Settlement</option>
                            <option value="Full Payment" {{ $invoice?->noted == 'Full Payment' ? 'selected' : '' }}>Full Payment</option>
                            <option value="Retensi" {{ $invoice?->noted == 'Retensi' ? 'selected' : '' }}>Retention</option>
                        </select>
                        <small style="color:var(--text-muted)">Shown on the PDF as the payment label, e.g. "Term 4".</small>
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Discount <span class="inv-section-sub">optional</span></label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" autocomplete="off" id="inv-disc-pct" class="form-control inv-number-input text-end" style="max-width:110px" placeholder="0" value="{{ $invoice?->discount_percent }}">
                            <span class="input-group-text">%</span>
                            <span class="input-group-text">or Rp</span>
                            <input type="text" inputmode="decimal" autocomplete="off" id="inv-disc-amt" class="form-control inv-number-input text-end" placeholder="Discount amount" value="{{ $invoice && ! $invoice->discount_percent ? $invoice->discount_amount : '' }}">
                        </div>
                        <small style="color:var(--text-muted)" id="inv-disc-hint">Defaults to the quotation discount. Enter a percentage or an amount.</small>
                        <small style="color:var(--text-muted);display:none" id="inv-disc-lock"><i class="fa fa-lock me-1"></i>Term invoice: the discount follows the contract (quotation / project breakdown) so the value after discount equals the project contract value.</small>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Payment Percentage (%)</label>
                        <input type="text" inputmode="decimal" autocomplete="off" id="inv-percent-payment" class="form-control inv-number-input text-end" value="{{ $invoice?->percent_payment ?? \App\Models\Invoice::DEFAULT_PERCENT_PAYMENT }}">
                        <small style="color:var(--text-muted);display:none" id="inv-percent-lock"><i class="fa fa-lock me-1"></i>Follows the billing term.</small>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">VAT / PPN (%)</label>
                        <input type="text" inputmode="decimal" autocomplete="off" id="inv-ppn" class="form-control inv-number-input text-end" value="{{ $invoice?->ppn ?? 11 }}">
                    </div>
                    <div class="col-12"><hr class="my-1"></div>
                    <div class="col-md-6">
                        <label class="form-label">Signatory</label>
                        <input type="text" id="inv-signer-name" class="form-control" maxlength="100" value="{{ $invoice?->signer_name ?? \App\Models\Invoice::DEFAULT_SIGNER_NAME }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Position</label>
                        <input type="text" id="inv-signer-position" class="form-control" maxlength="100" value="{{ $invoice?->signer_position ?? \App\Models\Invoice::DEFAULT_SIGNER_POSITION }}">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-calculator me-2" style="color:var(--accent)"></i>Payment Summary</span>
            </div>
            <div class="card-body-custom">
                <div class="inv-summary-row"><span class="lbl">Sub Total</span><span class="val" id="inv-subtotal">Rp 0</span></div>
                <div class="inv-summary-row" id="inv-discount-row"><span class="lbl" id="inv-discount-label">Discount</span><span class="val text-danger" id="inv-discount">- Rp 0</span></div>
                <div class="inv-summary-row"><span class="lbl" id="inv-net-label">Amount Before VAT</span><span class="val" id="inv-net-subtotal">Rp 0</span></div>
                <div class="inv-base-warn" id="inv-base-warn" style="display:none"></div>
                <div class="inv-summary-row"><span class="lbl" id="inv-amount-label">Payment</span><span class="val" id="inv-amount-payment">Rp 0</span></div>
                <div class="inv-summary-row"><span class="lbl" id="inv-ppn-label">PPN (11%)</span><span class="val" id="inv-ppn-amount">Rp 0</span></div>
                <div class="inv-summary-total"><span>Invoice Total</span><span class="val" id="inv-total-payment">Rp 0</span></div>

                <button type="button" class="btn btn-primary w-100 mt-3" onclick="invSave()">
                    <i class="fa fa-save me-1"></i> Save {{ $invoice ? 'Changes' : 'Invoice' }}
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('modals')
<div class="modal fade" id="invPosModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">
                    <i class="fa-solid fa-file-import me-2" style="color:var(--accent)"></i>Take Items from POS
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-custom align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:40px" class="text-center">
                                    <input type="checkbox" id="inv-pos-all" title="Select all">
                                </th>
                                <th>Product / Service</th>
                                <th style="width:80px" class="text-center">Qty</th>
                                <th style="width:90px">Unit</th>
                                <th style="width:150px" class="text-end">Unit Price</th>
                            </tr>
                        </thead>
                        <tbody id="inv-pos-body"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" onclick="invApplyPosItems()">
                    <i class="fa fa-plus me-1"></i> Add Selected Items
                </button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
const invIsEdit = {{ $invoice ? 'true' : 'false' }};
const invStoreUrl = '{{ route("invoice.store") }}';
const invUpdateUrl = '{{ $invoice ? route("invoice.update", $invoice->id) : "" }}';
const invShowUrl = '{{ route("invoice.show", "__ID__") }}';
const invProjectSearchUrl = '{{ route("invoice.search-projects") }}';
const invProjectFetchUrl = '{{ route("invoice.fetch-project", "__ID__") }}';
const invInitialProject = @json($selectedProject);
const invInitialItems = @json($items);
const invInvoiceId = {{ $invoice?->id ?? 'null' }};
let invInitialTermId = @json($selectedTermId ?? null);
let invTerms = {};
let invPosItems = [];
let invProjectBase = null; // nilai kontrak project sesudah diskon, sebelum PPN (acuan invoice termin)
let invProjectQuote = null; // { subtotal, discount_percent, discount_amount } quotation project; null = project manual
let invPosModalInstance = null;

function invToRaw(value) {
    return String(value == null ? '' : value).replace(/,/g, '');
}

function invFormatInput(value) {
    var s = String(value == null ? '' : value).replace(/[^\d.]/g, '');
    if (s === '') return '';

    var parts = s.split('.');
    var intRaw = parts.shift();
    var dec = parts.join('').slice(0, 2);
    var hasDot = s.indexOf('.') !== -1;
    var int = intRaw === '' ? '' : Number(intRaw).toLocaleString('en-US');

    if (int === '' && hasDot) int = '0';

    return int + (hasDot ? '.' + dec : '');
}

function invFormatStored(value) {
    var raw = invToRaw(value).trim();
    if (raw === '') return '';

    var n = Number(raw);
    if (!isFinite(n)) return invFormatInput(raw);

    return n.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}

function invNumber(value) {
    return Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}

function invMoney(value) {
    return 'Rp ' + invNumber(value);
}

function invCents(value) {
    return Math.round((parseFloat(invToRaw(value)) || 0) * 100);
}

function invFormatNum(el) {
    var $el = $(el);
    var start = 0;
    try { start = el.selectionStart || 0; } catch (e) {}

    var before = invToRaw($el.val()).slice(0, start);
    var digitsBefore = before.replace(/\D/g, '').length;
    var formatted = invFormatInput($el.val());
    var caret = 0;
    var seen = 0;

    for (var i = 0; i < formatted.length && seen < digitsBefore; i++) {
        caret = i + 1;
        if (/\d/.test(formatted[i])) seen++;
    }

    $el.val(formatted);
    try { el.setSelectionRange(caret, caret); } catch (e) {}
}

function invFormatAllStored(scope) {
    $(scope || document).find('.inv-number-input').each(function() {
        $(this).val(invFormatStored($(this).val()));
    });
}

function invInitProject() {
    $('#inv-project').select2({
        theme: 'bootstrap-5',
        width: '100%',
        placeholder: 'Search project...',
        allowClear: true,
        minimumInputLength: 0,
        ajax: {
            url: invProjectSearchUrl,
            dataType: 'json',
            delay: 250,
            data: function(params) { return { q: params.term || '' }; },
            processResults: function(data) { return data; }
        }
    });

    if (invInitialProject) {
        $('#inv-project').append(new Option(invInitialProject.text, invInitialProject.id, true, true));
        $('#inv-project-id').val(invInitialProject.id);
    }

    $('#inv-project').on('change', function() {
        var id = $(this).val();
        $('#inv-project-id').val(id || '');
        if (id) {
            invFetchProject(id, true);
        } else {
            invPosItems = [];
            $('#inv-load-pos').prop('disabled', true).attr('title', 'Select a project first');
            $('#inv-pos-hint').hide().empty();
            $('#inv-project-info').text('Select a project to see its information.');
            invRenderTerms([], null);
        }
    });
}

// ── Termin penagihan: persen terkunci & keterangan termin dari timeline project ──

function invRenderTerms(terms, selectedId) {
    invTerms = {};
    var html = '<option value="">— No term (billing outside the schedule) —</option>';
    (terms || []).forEach(function(t) {
        invTerms[t.id] = t;
        var label = t.name + ' · ' + invNumber(t.percent) + '%';
        if (t.invoice_number && !t.available) label += ' — already billed (' + t.invoice_number + ')';
        else if (!t.available && !t.unlocked) label += ' — 🔒 locked';
        html += '<option value="' + t.id + '"' + (t.available ? '' : ' disabled') + (String(t.id) === String(selectedId) ? ' selected' : '') + '>' + invEsc(label) + '</option>';
    });
    $('#inv-term').html(html);
    $('#inv-term-wrap').toggle((terms || []).length > 0);
    $('#inv-term-locked-hint').toggle((terms || []).some(function(t) { return !t.unlocked && !t.invoice_number; }));
    invApplyTerm(false);
}

function invApplyTerm(fillNoted) {
    var t = invTerms[$('#inv-term').val()];
    var $percent = $('#inv-percent-payment');

    $('#inv-nonterm-wrap').toggle(!t && !!$('#inv-project-id').val());

    if (!t) {
        $percent.prop('readonly', false).removeClass('inv-locked');
        $('#inv-percent-lock').hide();
        $('#inv-term-info').hide();
        invLockDiscount(false);
        invRecalc();
        return;
    }

    $percent.val(invFormatStored(t.percent)).prop('readonly', true).addClass('inv-locked');
    // Invoice termin dari project ber-quotation: diskon wajib sama dengan quotation.
    if (invProjectQuote) {
        invApplyQuoteDiscount(invProjectQuote);
        invLockDiscount(true);
    } else {
        invLockDiscount(false);
    }
    $('#inv-percent-lock').show();
    if (fillNoted) $('#inv-noted').val(t.name);

    var html = '<i class="fa-solid fa-timeline"></i><div><strong>' + invEsc(t.name) + '</strong> · ' + invNumber(t.percent) + '%';
    if (t.description) html += '<div style="color:var(--text-muted)">' + invEsc(t.description) + '</div>';
    html += '<div style="color:var(--text-muted)"><i class="fa fa-paperclip me-1" style="color:inherit;margin:0"></i>' + t.document_count + ' supporting document(s)'
        + (t.document_count ? '' : ' — can be uploaded from the project / invoice detail') + '</div></div>';
    $('#inv-term-info').html(html).show();
    invRecalc();
}

function invFetchProject(id, fillShipTo) {
    $.get(invProjectFetchUrl.replace('__ID__', id), { invoice_id: invInvoiceId || '' }).done(function(res) {
        var d = res.data;
        var html = '<strong style="color:var(--text-primary)">' + invEsc(d.project_number) + '</strong> — ' + invEsc(d.project_name);
        html += '<div>' + invEsc(d.company_name || '—') + '</div>';
        if (d.quotation_subtotal != null && parseFloat(d.discount_amount) > 0) {
            html += '<div>Subtotal ' + (d.quotation_number ? 'Quote' : 'Contract') + ': ' + invMoney(d.quotation_subtotal) + '</div>';
            html += '<div>Discount' + (parseFloat(d.discount_percent) > 0 ? ' ' + invNumber(d.discount_percent) + '%' : '') + ': <span class="text-danger">- ' + invMoney(d.discount_amount) + '</span></div>';
            html += '<div><strong style="color:var(--text-primary)">Contract Value (after discount, before VAT): ' + invMoney(d.before_ppn) + '</strong></div>';
        } else {
            html += '<div>Contract Value (before VAT): ' + invMoney(d.before_ppn) + '</div>';
        }
        html += '<div>Quote: ' + invEsc(d.quotation_number || '—') + ' (' + (d.quotation_items || []).length + ' item)</div>';
        html += '<div>POS: ' + invEsc(d.pos_number || '—') + ' (' + (d.pos_items || []).length + ' item)</div>';
        $('#inv-project-info').html(html);

        if (fillShipTo || !$.trim($('#inv-ship-to').val())) {
            $('#inv-ship-to').val(d.ship_to || '');
        }

        // Diskon default mengikuti penawaran: saat project dipilih, atau saat membuat invoice baru.
        if (fillShipTo || !invIsEdit) {
            invApplyQuoteDiscount(d);
        }

        invPosItems = d.pos_items || [];
        invProjectBase = d.before_ppn;
        invProjectQuote = d.quotation_subtotal != null
            ? { subtotal: d.quotation_subtotal, discount_percent: d.discount_percent, discount_amount: d.discount_amount, manual: !d.quotation_number }
            : null;
        $('#inv-load-pos')
            .prop('disabled', invPosItems.length === 0)
            .attr('title', invPosItems.length ? '' : 'This project has no POS yet');

        if (invPosItems.length === 0) {
            $('#inv-pos-hint').html('<i class="fa fa-circle-info me-1"></i>'
                + (d.pos_number
                    ? 'POS ' + invEsc(d.pos_number) + ' has no items — enter invoice items manually or fix the POS.'
                    : 'This project has no POS yet — enter invoice items manually or create a POS first.'))
                .show();
        } else {
            $('#inv-pos-hint').hide().empty();
        }

        // Termin awal hanya dipakai sekali (dari tombol "Buat Invoice" di timeline / data edit).
        var initialTerm = fillShipTo ? null : invInitialTermId;
        invInitialTermId = null;
        invRenderTerms(d.billing_terms || [], initialTerm);
        if (initialTerm && !invIsEdit) invApplyTerm(true);
    }).fail(function() {
        $('#inv-project-info').text('Failed to load the project information.');
    });
}

function invLockDiscount(locked) {
    $('#inv-disc-pct, #inv-disc-amt').toggleClass('inv-locked', locked).data('locked', locked ? 1 : 0);
    $('#inv-disc-pct').prop('readonly', locked);
    $('#inv-disc-hint').toggle(!locked);
    $('#inv-disc-lock').toggle(locked);
    invRecalc();
}

function invApplyQuoteDiscount(d) {
    var pct = parseFloat(d.discount_percent) || 0;
    var amt = parseFloat(d.discount_amount) || 0;

    $('#inv-disc-pct').val(pct > 0 ? invFormatStored(pct) : '');
    $('#inv-disc-amt').val(pct > 0 || amt <= 0 ? '' : invFormatStored(amt));
    invRecalc();
}

function invItemHtml(item) {
    item = item || {};

    var html = '<tr>';
    html += '<td class="text-center inv-item-num"></td>';
    html += '<td>';
    html += '<input type="hidden" class="inv-product-id" value="' + (item.product_id || '') + '">';
    html += '<input type="hidden" class="inv-product-name" value="' + invEsc(item.product_name || '') + '">';
    html += '<div class="form-control form-control-sm inv-desc" contenteditable="true" data-placeholder="Item description (required)">' + invDescHtml(item) + '</div>';
    html += '</td>';
    html += '<td><input type="text" inputmode="decimal" autocomplete="off" class="form-control form-control-sm inv-number-input inv-qty text-end" value="' + invFormatStored(item.qty) + '"></td>';
    html += '<td><input type="text" class="form-control form-control-sm inv-unit" value="' + invEsc(item.unit || '') + '" maxlength="50"></td>';
    html += '<td><input type="text" inputmode="decimal" autocomplete="off" class="form-control form-control-sm inv-number-input inv-unit-price text-end" value="' + invFormatStored(item.unit_price) + '"></td>';
    html += '<td class="text-end"><input type="text" class="form-control form-control-sm inv-total text-end" value="Rp 0" readonly></td>';
    html += '<td class="text-center"><button type="button" class="btn-icon text-danger" title="Delete" onclick="invRemoveItem(this)"><i class="fa fa-trash"></i></button></td>';
    html += '</tr>';

    return html;
}

function invEsc(value) {
    return String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function invDescHtml(item) {
    if (item && item.description != null && String(item.description).trim() !== '') {
        return String(item.description);
    }

    return invEsc(item && item.product_name ? item.product_name : '');
}

function invPlainText(html) {
    return $('<div>').html(html || '').text().replace(/\u00a0/g, ' ').trim();
}

function invAddItem(item) {
    var $row = $(invItemHtml(item));
    $('#inv-items-body').append($row);
    invRenumber();
    invRecalc();
}

function invRemoveItem(btn) {
    $(btn).closest('tr').remove();
    invRenumber();
    invRecalc();
}

function invRenumber() {
    $('#inv-items-body tr').each(function(i) {
        $(this).find('.inv-item-num').text(i + 1);
    });
    $('#inv-items-empty').toggle($('#inv-items-body tr').length === 0);
}

function invHasFilledItems() {
    return invCollectItems().some(function(item) {
        return invPlainText(item.description) !== '' || item.unit_price !== '';
    });
}

function invOpenPosPicker() {
    if (!invPosItems.length) {
        toastr.warning('This project has no POS, or the POS has no priced items.');
        return;
    }

    var html = '';
    invPosItems.forEach(function(item, index) {
        var description = invPlainText(item.description || '') || item.product_name || '—';

        html += '<tr>';
        html += '<td class="text-center"><input type="checkbox" class="inv-pos-check" value="' + index + '"></td>';
        html += '<td><div style="font-weight:600">' + invEsc(item.product_name || '') + '</div>';
        html += '<div style="font-size:12px;color:var(--text-muted)">' + invEsc(description) + '</div></td>';
        html += '<td class="text-center">' + invNumber(item.qty) + '</td>';
        html += '<td>' + invEsc(item.unit || '—') + '</td>';
        html += '<td class="text-end">' + invMoney(item.unit_price) + '</td>';
        html += '</tr>';
    });

    $('#inv-pos-body').html(html);
    $('#inv-pos-all').prop('checked', false);

    if (!invPosModalInstance) {
        invPosModalInstance = new bootstrap.Modal(document.getElementById('invPosModal'));
    }
    invPosModalInstance.show();
}

function invApplyPosItems() {
    var indexes = $('#inv-pos-body .inv-pos-check:checked').map(function() {
        return parseInt($(this).val(), 10);
    }).get();

    if (!indexes.length) {
        toastr.error('Select at least one POS item.');
        return;
    }

    var apply = function() {
        $('#inv-items-body').empty();
        indexes.forEach(function(index) { invAddItem(invPosItems[index]); });
        invPosModalInstance.hide();
        toastr.success(indexes.length + ' item(s) taken from the POS. Adjust if needed.');
    };

    if (invHasFilledItems()) {
        Swal.fire({
            title: 'Replace invoice items?',
            text: 'The existing items will be replaced with the selected POS items.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Replace',
            cancelButtonText: 'Cancel'
        }).then(function(result) {
            if (result.isConfirmed) apply();
        });
        return;
    }

    apply();
}

function invUpdateDuePreview() {
    var date = $('#inv-date').val();
    var terms = parseInt($('#inv-terms').val(), 10);
    if (!date || isNaN(terms)) { $('#inv-due-preview').text('—'); return; }

    var d = new Date(date + 'T00:00:00');
    d.setDate(d.getDate() + terms);
    $('#inv-due-preview').text(d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }));
}

function invCollectItems() {
    var items = [];

    $('#inv-items-body tr').each(function() {
        var $row = $(this);
        items.push({
            product_id: $row.find('.inv-product-id').val(),
            product_name: $row.find('.inv-product-name').val(),
            description: $row.find('.inv-desc').html() || '',
            qty: invToRaw($row.find('.inv-qty').val()),
            unit: $row.find('.inv-unit').val(),
            unit_price: invToRaw($row.find('.inv-unit-price').val())
        });
    });

    return items;
}

function invRecalc() {
    var subtotalCents = 0;

    $('#inv-items-body tr').each(function() {
        var $row = $(this);
        var totalCents = Math.round((parseFloat(invToRaw($row.find('.inv-qty').val())) || 0)
            * (parseFloat(invToRaw($row.find('.inv-unit-price').val())) || 0) * 100);

        subtotalCents += totalCents;
        $row.find('.inv-total').val(invMoney(totalCents / 100));
    });

    var discPct = parseFloat(invToRaw($('#inv-disc-pct').val())) || 0;
    var discountCents = discPct > 0
        ? Math.round(subtotalCents * discPct / 100)
        : invCents($('#inv-disc-amt').val());
    var netCents = subtotalCents - discountCents;

    $('#inv-disc-amt').prop('readonly', discPct > 0 || !!$('#inv-disc-amt').data('locked'));
    if (discPct > 0) $('#inv-disc-amt').val(invFormatStored(discountCents / 100));

    var percent = parseFloat(invToRaw($('#inv-percent-payment').val())) || 0;
    var ppnPercent = parseFloat(invToRaw($('#inv-ppn').val())) || 0;
    var amountCents = Math.round(netCents * percent / 100);
    var ppnCents = Math.round(amountCents * ppnPercent / 100);
    var totalCents = amountCents + ppnCents;

    var termLabel = $.trim($('#inv-noted').val()) || 'Payment';

    $('#inv-subtotal').text(invMoney(subtotalCents / 100));
    $('#inv-discount-row').toggle(discountCents !== 0);
    $('#inv-discount-label').text('Discount' + (discPct > 0 ? ' (' + invNumber(discPct) + '%)' : ''));
    $('#inv-discount').text('- ' + invMoney(discountCents / 100));
    $('#inv-net-label').text(discountCents !== 0 ? 'Amount After Discount (before VAT)' : 'Amount Before VAT');
    $('#inv-net-subtotal').text(invMoney(netCents / 100)).toggleClass('text-danger', netCents < 0);
    $('#inv-amount-label').text(termLabel + ' (' + invNumber(percent) + '%)');
    $('#inv-amount-payment').text(invMoney(amountCents / 100));
    $('#inv-ppn-label').text('PPN (' + invNumber(ppnPercent) + '%)');
    $('#inv-ppn-amount').text(invMoney(ppnCents / 100));
    $('#inv-total-payment').text(invMoney(totalCents / 100));

    var baseMismatch = invTermBaseMismatch(subtotalCents, netCents);
    var warn = '';
    if (baseMismatch && invProjectQuote) {
        warn = '<i class="fa fa-triangle-exclamation me-1"></i>The term invoice subtotal (' + invMoney(subtotalCents / 100)
            + ') must equal the ' + (invProjectQuote.manual ? 'project contract' : 'quotation') + ' subtotal (' + invMoney(invProjectQuote.subtotal) + ', before discount).'
            + (invProjectQuote.manual ? '' : ' Take all items from the quotation.');
    } else if (baseMismatch) {
        warn = '<i class="fa fa-triangle-exclamation me-1"></i>A term invoice must equal the project contract value ('
            + invMoney(invProjectBase) + ' before VAT).';
    }
    $('#inv-base-warn').toggle(baseMismatch).html(warn);
}

// Invoice termin: project ber-quotation -> sub total item wajib = subtotal quotation
// (sebelum diskon; diskon mengikuti quotation). Project manual -> nilai = nilai kontrak project.
function invTermBaseMismatch(subtotalCents, netCents) {
    if (!$('#inv-term').val() || invProjectBase === null) return false;
    if (invProjectQuote) return subtotalCents !== Math.round(parseFloat(invProjectQuote.subtotal) * 100);
    return netCents !== Math.round(parseFloat(invProjectBase) * 100);
}

function invValidate() {
    if (!$('#inv-project-id').val()) { toastr.error('A project is required.'); return false; }
    if (!$('#inv-date').val()) { toastr.error('The invoice date is required.'); return false; }

    var items = invCollectItems();
    if (items.length === 0) { toastr.error('Add at least one invoice item.'); return false; }

    for (var i = 0; i < items.length; i++) {
        if (!invPlainText(items[i].description)) { toastr.error('The item description on line ' + (i + 1) + ' is required.'); return false; }
        if (!(parseFloat(items[i].qty) > 0)) { toastr.error('Qty on line ' + (i + 1) + ' must be greater than 0.'); return false; }
        if (items[i].unit_price === '' || parseFloat(items[i].unit_price) < 0) { toastr.error('Harga satuan baris ' + (i + 1) + ' wajib diisi.'); return false; }
    }

    var percent = parseFloat(invToRaw($('#inv-percent-payment').val())) || 0;
    if (percent < 0 || percent > 100) { toastr.error('The payment percentage must be between 0 and 100.'); return false; }

    var ppn = parseFloat(invToRaw($('#inv-ppn').val())) || 0;
    if (ppn < 0 || ppn > 100) { toastr.error('VAT must be between 0 and 100.'); return false; }

    var discPct = parseFloat(invToRaw($('#inv-disc-pct').val())) || 0;
    if (discPct < 0 || discPct > 100) { toastr.error('The discount percentage must be between 0 and 100.'); return false; }

    if (!$('#inv-term').val() && !$.trim($('#inv-non-term-reason').val())) {
        toastr.error('An invoice without a term is billed outside the project schedule. Enter the reason.');
        $('#inv-non-term-reason').focus();
        return false;
    }

    var subtotalCents = items.reduce(function(sum, item) {
        return sum + Math.round((parseFloat(item.qty) || 0) * (parseFloat(item.unit_price) || 0) * 100);
    }, 0);
    if (discPct === 0 && invCents($('#inv-disc-amt').val()) > subtotalCents) {
        toastr.error('The discount cannot exceed the subtotal.');
        return false;
    }

    invRecalc();
    if ($('#inv-base-warn').is(':visible')) {
        toastr.error(invProjectQuote
            ? 'The term invoice subtotal must equal the ' + (invProjectQuote.manual ? 'project contract' : 'quotation') + ' subtotal (before discount).'
            : 'The term invoice value must equal the project contract value.');
        return false;
    }

    return true;
}

function invSave() {
    if (!invValidate()) return;

    var fd = new FormData();
    fd.append('_token', '{{ csrf_token() }}');
    if (invIsEdit) fd.append('_method', 'PUT');

    fd.append('project_id', $('#inv-project-id').val());
    fd.append('billing_term_id', $('#inv-term').val() || '');
    fd.append('invoice_date', $('#inv-date').val());
    fd.append('date_shipped', $('#inv-date-shipped').val());
    fd.append('terms', $('#inv-terms').val());
    fd.append('do_number', $('#inv-do').val());
    fd.append('shipping_method', $('#inv-shipping').val());
    fd.append('noted', $('#inv-noted').val());
    fd.append('non_term_reason', $('#inv-term').val() ? '' : $.trim($('#inv-non-term-reason').val()));
    fd.append('tax_invoice_number', $.trim($('#inv-tax-invoice').val()));
    fd.append('signer_name', $('#inv-signer-name').val());
    fd.append('signer_position', $('#inv-signer-position').val());
    fd.append('ship_to', $('#inv-ship-to').val());
    fd.append('percent_payment', invToRaw($('#inv-percent-payment').val()));
    fd.append('ppn', invToRaw($('#inv-ppn').val()));

    var discPct = invToRaw($('#inv-disc-pct').val()).trim();
    if (parseFloat(discPct) > 0) {
        fd.append('discount_percent', discPct);
    } else {
        fd.append('discount_amount', invToRaw($('#inv-disc-amt').val()).trim() || 0);
    }

    invCollectItems().forEach(function(item, i) {
        fd.append('items[' + i + '][product_id]', item.product_id);
        fd.append('items[' + i + '][product_name]', item.product_name);
        fd.append('items[' + i + '][description]', item.description);
        fd.append('items[' + i + '][qty]', item.qty);
        fd.append('items[' + i + '][unit]', item.unit);
        fd.append('items[' + i + '][unit_price]', item.unit_price);
    });

    $.ajax({
        url: invIsEdit ? invUpdateUrl : invStoreUrl,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false
    }).done(function(res) {
        toastr.success(res.message || 'Invoice saved.');
        setTimeout(function() {
            window.location.href = res.redirect || invShowUrl.replace('__ID__', res.id);
        }, 600);
    }).fail(function(xhr) {
        var message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to save the invoice.';
        toastr.error(message);
    });
}

$(document).on('input', '.inv-number-input', function() {
    invFormatNum(this);
    invRecalc();
});

$(document).on('input', '#inv-noted', invRecalc);
$(document).on('change', '#inv-term', function() { invApplyTerm(true); });
$(document).on('input change', '#inv-date, #inv-terms', invUpdateDuePreview);
$(document).on('change', '#inv-pos-all', function() {
    $('#inv-pos-body .inv-pos-check').prop('checked', $(this).is(':checked'));
});

$(document).ready(function() {
    invInitProject();
    invFormatAllStored();

    (invInitialItems.length ? invInitialItems : [{}]).forEach(function(item) {
        invAddItem(item);
    });

    if (invInitialProject) {
        invFetchProject(invInitialProject.id, false);
    }

    invRecalc();
    invUpdateDuePreview();
});
</script>
@endsection
