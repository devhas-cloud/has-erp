@extends('layouts.app')

@php $isEdit = (bool) $pl; @endphp

@section('title', $isEdit ? 'Edit Packing List' : 'New Packing List')
@section('page-title', $isEdit ? 'Edit Packing List' : 'New Packing List')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $isEdit ? 'Edit '.$pl->packing_number : 'New Packing List' }}</h1>
        <p class="page-header-sub">One line = one package. Enter the description (from POS items or manually), dimensions and weight, then pick the project stock that goes into the package.</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ $isEdit ? route('packing-list.show', $pl->id) : route('packing-list.index') }}" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-9">
        <div class="card-custom fade-in mb-3">
            <div class="card-header-custom"><span><i class="fa-solid fa-diagram-project me-2" style="color:var(--accent)"></i>Project &amp; Warehouse</span></div>
            <div class="card-body-custom">
                <div class="row g-3">
                    <div class="col-lg-6">
                        <label class="form-label" for="pkl-project">Project <span class="text-danger">*</span></label>
                        <select id="pkl-project" class="form-select" {{ $isEdit ? 'disabled' : '' }}>
                            <option value="">— Select Project —</option>
                            @foreach($projects as $p)
                                <option value="{{ $p->id }}" @selected((int) ($pl->project_id ?? $preselectProjectId) === $p->id)>{{ $p->project_number }} — {{ $p->project_name }}</option>
                            @endforeach
                        </select>
                        <small style="color:var(--text-muted)">Active projects that own project stock.</small>
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="pkl-warehouse">Warehouse <span class="text-danger">*</span></label>
                        <select id="pkl-warehouse" class="form-select"><option value="">— Select a project first —</option></select>
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="pkl-date">Shipment Date <span class="text-danger">*</span></label>
                        <input type="date" id="pkl-date" class="form-control" value="{{ $pl?->packing_date?->toDateString() ?? now()->toDateString() }}">
                    </div>
                </div>
            </div>
        </div>

        <div class="card-custom fade-in mb-3">
            <div class="card-header-custom"><span><i class="fa-solid fa-location-dot me-2" style="color:var(--accent)"></i>Recipient &amp; Documents</span></div>
            <div class="card-body-custom">
                <div class="row g-3">
                    <div class="col-lg-6">
                        <label class="form-label" for="pkl-recipient">To <span class="text-danger">*</span></label>
                        <input type="text" id="pkl-recipient" class="form-control" maxlength="150" value="{{ $pl->recipient_name ?? '' }}">
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="pkl-phone">Phone</label>
                        <input type="text" id="pkl-phone" class="form-control" maxlength="100" value="{{ $pl->recipient_phone ?? '' }}">
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="pkl-attn">Attn</label>
                        <input type="text" id="pkl-attn" class="form-control" maxlength="150" value="{{ $pl->recipient_attn ?? '' }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="pkl-address">Address</label>
                        <textarea id="pkl-address" class="form-control" rows="2" maxlength="2000">{{ $pl->recipient_address ?? '' }}</textarea>
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="pkl-ref">PO/SPK No</label>
                        <input type="text" id="pkl-ref" class="form-control" maxlength="100" value="{{ $pl->customer_ref ?? '' }}">
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="pkl-ref-date">PO Date</label>
                        <input type="date" id="pkl-ref-date" class="form-control" value="{{ $pl?->customer_ref_date?->toDateString() }}">
                    </div>
                    <div class="col-lg-5">
                        <label class="form-label" for="pkl-marking">Marking</label>
                        <input type="text" id="pkl-marking" class="form-control" maxlength="150" value="{{ $pl->marking ?? '' }}">
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="pkl-signer">Shipper (name)</label>
                        <input type="text" id="pkl-signer" class="form-control" maxlength="150" value="{{ $pl->signer_name ?? auth()->user()->display_name }}">
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="pkl-position">Position</label>
                        <input type="text" id="pkl-position" class="form-control" maxlength="150" value="{{ $pl->signer_position ?? '' }}" placeholder="e.g. Logistics & Warehouse Manager">
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="pkl-note">Note</label>
                        <input type="text" id="pkl-note" class="form-control" maxlength="2000" value="{{ $pl->note ?? '' }}">
                    </div>
                </div>
            </div>
        </div>

        <div class="card-custom fade-in">
            <div class="card-header-custom d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="fa-solid fa-boxes-stacked me-2" style="color:var(--accent)"></i>Packages</span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="pkl-pos-btn" onclick="pklEditor.openPos()" disabled title="Select a project first"><i class="fa fa-file-invoice me-1"></i> From POS</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="pklEditor.addLine({})"><i class="fa fa-plus me-1"></i> Empty Package</button>
                </div>
            </div>
            <div class="card-body-custom p-2">
                <div id="pkl-pos-hint" style="display:none;font-size:12.5px;color:#92400e;background:#fef3c7;border-radius:var(--radius-sm);padding:7px 10px;margin:0 0 8px"></div>
                <div id="pkl-lines"></div>
                <div class="px-1" style="font-size:12px;color:var(--text-muted)"><i class="fa fa-circle-info me-1"></i>Each package must contain at least one item from project stock. Serialized units without a serial number cannot be selected.</div>
            </div>
        </div>
    </div>

    <div class="col-xl-3">
        <div class="card-custom fade-in" style="position:sticky;top:80px">
            <div class="card-header-custom"><span><i class="fa-solid fa-clipboard-check me-2" style="color:var(--accent)"></i>Summary</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Total packages</td><td class="text-end fw-semibold" id="pkl-sum-boxes">0</td></tr>
                    <tr><td>Total weight</td><td class="text-end fw-semibold" id="pkl-sum-kg">0 kg</td></tr>
                </table>
                <button type="button" class="btn btn-primary w-100 mt-3" id="pkl-save" onclick="pklSave()">
                    <i class="fa fa-save me-1"></i> {{ $isEdit ? 'Save Changes' : 'Save Draft' }}
                </button>
                <div style="font-size:11px;color:var(--text-muted);margin-top:8px">After saving, mark it <strong>Ready to Ship</strong> on the detail page. The goods stay reserved until shipped via Delivery Order.</div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
@include('partials.stock-pick')
@include('partials.shipment-lines')
<script>
const pklProjectUrl = '{{ route("packing-list.project-data") }}';
const pklSaveUrl = '{{ $isEdit ? route("packing-list.update", $pl->id) : route("packing-list.store") }}';
const pklSaveMethod = '{{ $isEdit ? "PUT" : "POST" }}';
const pklShowUrl = '{{ route("packing-list.show", "__ID__") }}';
const pklIsEdit = {{ $isEdit ? 'true' : 'false' }};
const pklInitialBoxes = @json($initialBoxes);
let pklInitialWarehouse = @json($pl?->warehouse_id);
const pklSaveLabel = $('#pkl-save').html();

function pklEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }

const pklEditor = ShipmentLines({
    el: '#pkl-lines',
    boxMode: true,
    stockUrl: '{{ route("packing-list.stock-options") }}',
    params: function() { return { project_id: $('#pkl-project').val(), warehouse_id: $('#pkl-warehouse').val() }; },
    onChange: function() {
        $('#pkl-sum-boxes').text(pklEditor ? pklEditor.count() : 0);
        $('#pkl-sum-kg').text(Num.format(pklEditor ? pklEditor.totalWeight() : 0, 2) + ' kg');
    }
});

function pklLoadProject() {
    var projectId = $('#pkl-project').val();
    $('#pkl-warehouse').html('<option value="">— Select a project first —</option>');
    if (!projectId) {
        pklEditor.setPosItems([]);
        $('#pkl-pos-btn').prop('disabled', true).attr('title', 'Select a project first');
        $('#pkl-pos-hint').hide().empty();
        pklEditor.reloadStocks(true);
        return;
    }

    $.get(pklProjectUrl, { project_id: projectId }).done(function(res) {
        var opts = '<option value="">— Select Warehouse —</option>';
        (res.warehouses || []).forEach(function(w) { opts += '<option value="' + w.id + '">' + pklEsc(w.label) + '</option>'; });
        $('#pkl-warehouse').html(opts);
        var wh = pklInitialWarehouse || ((res.warehouses || []).length === 1 ? res.warehouses[0].id : '');
        if (wh) $('#pkl-warehouse').val(String(wh));
        pklInitialWarehouse = null;

        var posItems = res.pos_items || [];
        pklEditor.setPosItems(posItems);
        $('#pkl-pos-btn').prop('disabled', posItems.length === 0)
            .attr('title', posItems.length ? '' : 'This project has no POS yet');
        if (posItems.length) {
            $('#pkl-pos-hint').hide().empty();
        } else {
            $('#pkl-pos-hint').html('<i class="fa fa-circle-info me-1"></i>' + (res.pos_number
                ? 'POS ' + pklEsc(res.pos_number) + ' has no items — enter the description manually or fix the POS.'
                : 'This project has no POS yet — enter the description manually or create a POS first.')).show();
        }
        var d = res.defaults || {};
        if (!pklIsEdit) {
            $('#pkl-recipient').val(d.name || '');
            $('#pkl-phone').val(d.phone || '');
            $('#pkl-address').val(d.address || '');
            $('#pkl-ref').val(d.customer_ref || '');
            $('#pkl-ref-date').val(d.customer_ref_date || '');
            $('#pkl-marking').val(d.marking || '');
        }
        if (pklEditor.count() === 0 && pklInitialBoxes.length) pklInitialBoxes.forEach(function(b) { pklEditor.addLine(b); });
        else pklEditor.reloadStocks(!pklIsEdit);
    });
}

$(document).on('change', '#pkl-project', pklLoadProject);
$(document).on('change', '#pkl-warehouse', function() { pklEditor.reloadStocks(true); });

function pklSave() {
    if (!$('#pkl-project').val()) { toastr.error('Select a project.'); return; }
    if (!$('#pkl-warehouse').val()) { toastr.error('Select a warehouse.'); return; }
    if (!$.trim($('#pkl-recipient').val())) { toastr.error('Enter the recipient (To).'); return; }
    var boxes = pklEditor.lines();
    if (!boxes.length) { toastr.error('Add at least one package.'); return; }
    for (var i = 0; i < boxes.length; i++) {
        if (!boxes[i].description) { toastr.error('Package ' + (i + 1) + ': enter a description.'); return; }
        if (!boxes[i].qty || boxes[i].qty <= 0) { toastr.error('Package ' + (i + 1) + ': enter the ship qty.'); return; }
        if (!boxes[i].stocks.length) { toastr.error('Package ' + (i + 1) + ': pick at least one item from stock.'); return; }
    }

    $('#pkl-save').prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Saving...');
    $.ajax({
        url: pklSaveUrl, method: pklSaveMethod, contentType: 'application/json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        data: JSON.stringify({
            project_id: $('#pkl-project').val(),
            warehouse_id: $('#pkl-warehouse').val(),
            packing_date: $('#pkl-date').val(),
            recipient_name: $.trim($('#pkl-recipient').val()),
            recipient_phone: $('#pkl-phone').val(),
            recipient_attn: $('#pkl-attn').val(),
            recipient_address: $('#pkl-address').val(),
            customer_ref: $('#pkl-ref').val(),
            customer_ref_date: $('#pkl-ref-date').val() || null,
            marking: $('#pkl-marking').val(),
            signer_name: $('#pkl-signer').val(),
            signer_position: $('#pkl-position').val(),
            note: $('#pkl-note').val(),
            boxes: boxes
        })
    }).done(function(res) {
        toastr.success(res.message || 'Saved.');
        setTimeout(function() { window.location.href = pklShowUrl.replace('__ID__', res.id); }, 600);
    }).fail(function(xhr) {
        var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to save.';
        if (xhr.responseJSON && xhr.responseJSON.errors) msg = xhr.responseJSON.errors[Object.keys(xhr.responseJSON.errors)[0]][0];
        toastr.error(msg);
        $('#pkl-save').prop('disabled', false).html(pklSaveLabel);
    });
}

$(document).ready(function() {
    $('#pkl-project').select2({ theme: 'bootstrap-5', width: '100%' });
    if ($('#pkl-project').val()) pklLoadProject();
});
</script>
@endsection
