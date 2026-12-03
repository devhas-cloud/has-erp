@extends('layouts.app')

@php $isEdit = (bool) $template; @endphp

@section('title', $isEdit ? 'Edit Material Template' : 'New Material Template')
@section('page-title', $isEdit ? 'Edit Material Template' : 'New Material Template')

@section('styles')
@include('material-request.partials.form-kit')
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $isEdit ? 'Edit Template: '.$template->name : 'New Material Template' }}</h1>
        <p class="page-header-sub">Default material list for filling Material Requests. Qty = requirement per 1 set; when taken into an MR it can be multiplied by the number of sets.</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ route('material-request.index') }}#templates" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<div id="tp-form-root">
<div class="row g-3">
    <div class="col-xl-9">
        <div class="card-custom fade-in mb-3">
            <div class="card-header-custom"><span><span class="mr-step-no" data-step="header" data-no="1">1</span>Template Information</span></div>
            <div class="card-body-custom">
                <div class="row g-3">
                    <div class="col-lg-8">
                        <label class="form-label" for="tp-name">Template Name <span class="text-danger">*</span></label>
                        <input type="text" id="tp-name" class="form-control" maxlength="150" value="{{ $template->name ?? '' }}" placeholder="e.g. Standard Control Panel">
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label" for="tp-status">Status</label>
                        <select id="tp-status" class="form-select">
                            <option value="Active" @selected(($template->status ?? 'Active') === 'Active')>Active — shown on the MR form</option>
                            <option value="Inactive" @selected(($template->status ?? '') === 'Inactive')>Inactive — hidden</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="tp-desc">Description</label>
                        <input type="text" id="tp-desc" class="form-control" maxlength="2000" value="{{ $template->description ?? '' }}" placeholder="Optional — e.g. which product / project type it is for">
                    </div>
                </div>
            </div>
        </div>

        @include('material-request.partials.items-editor', ['editorTitle' => 'Material per 1 Set', 'editorStep' => 2])
    </div>

    <div class="col-xl-3">
        <div class="card-custom fade-in" style="position:sticky;top:80px">
            <div class="card-header-custom"><span><i class="fa-solid fa-clipboard-check me-2" style="color:var(--accent)"></i>Summary</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Material lines</td><td class="text-end fw-semibold" id="tp-sum-lines">0</td></tr>
                    <tr><td><span class="mr-kind mr-kind-material">Material</span></td><td class="text-end" id="tp-sum-material">0</td></tr>
                    <tr><td><span class="mr-kind mr-kind-serial">Serialized</span></td><td class="text-end" id="tp-sum-serial">0</td></tr>
                    <tr><td>Qty not entered</td><td class="text-end" id="tp-sum-empty">0</td></tr>
                </table>
                <button type="button" class="btn btn-primary w-100 mt-3" id="tp-save" onclick="tpSave()">
                    <i class="fa fa-check me-1"></i> {{ $isEdit ? 'Save Changes' : 'Save Template' }}
                </button>
                <div style="font-size:11px;color:var(--text-muted);margin-top:8px">Templates are shared by all users. Units follow the master product. <kbd>Ctrl</kbd>+<kbd>S</kbd> saves.</div>
            </div>
        </div>
    </div>
</div>

{{-- Layar < 1200px: ringkasan + tombol simpan menempel di bawah. --}}
<div class="mr-actionbar d-xl-none">
    <div class="mr-ab-info"><strong id="tp-ab-lines">0</strong> line(s) · <span id="tp-ab-empty">0 qty not entered</span></div>
    <button type="button" class="btn btn-primary btn-sm" id="tp-save-bar" onclick="tpSave()">
        <i class="fa fa-check me-1"></i> {{ $isEdit ? 'Save Changes' : 'Save Template' }}
    </button>
</div>
</div>
@endsection

@section('scripts')
<script>
const tpSaveUrl = '{{ $isEdit ? route("material-request.template-update", $template->id) : route("material-request.template-store") }}';
const tpSaveMethod = '{{ $isEdit ? "PUT" : "POST" }}';
const tpIndexUrl = '{{ route("material-request.index") }}#templates';
const tpInitial = @json($initialItems);
let tpSaveLabel = '';

function tpSummary(items) {
    var material = 0, serial = 0, empty = 0;
    items.forEach(function(it) {
        if (it.is_material) material++; else serial++;
        if (!(parseFloat(it.qty) > 0)) empty++;
    });
    $('#tp-sum-lines').text(items.length);
    $('#tp-sum-material').text(material);
    $('#tp-sum-serial').text(serial);
    $('#tp-sum-empty').html(empty ? '<span class="text-danger fw-semibold">' + empty + '</span>' : '0');
    $('#tp-ab-lines').text(items.length);
    $('#tp-ab-empty').html(empty ? '<span class="text-danger fw-semibold">' + empty + ' qty not entered</span>' : 'all qty entered');
    MrFormKit.step('items', items.length > 0 && empty === 0);
    MrFormKit.markDirty();
}

function tpSetSaving(on) {
    $('#tp-save, #tp-save-bar').prop('disabled', on);
    $('#tp-save').html(on ? '<span class="spinner-border spinner-border-sm me-1"></span> Saving...' : tpSaveLabel);
    $('#tp-save-bar').html(on ? '<span class="spinner-border spinner-border-sm me-1"></span> Saving...' : tpSaveLabel);
}

function tpSave() {
    if ($('#tp-save').prop('disabled')) return;
    var name = $('#tp-name').val().trim();
    if (!name) return MrFormKit.invalid('#tp-name', 'Template name is required.');
    var res = MrItems.collect();
    if (res.error) { toastr.error(res.error); return; }

    tpSetSaving(true);
    $.ajax({
        url: tpSaveUrl, method: tpSaveMethod, contentType: 'application/json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        data: JSON.stringify({ name: name, description: $('#tp-desc').val(), status: $('#tp-status').val(), items: res.items })
    }).done(function(r) {
        MrFormKit.clean();
        toastr.success(r.message || 'Saved.');
        setTimeout(function() { window.location.href = tpIndexUrl; }, 600);
    }).fail(function(xhr) {
        var j = xhr.responseJSON || {};
        toastr.error(j.errors ? j.errors[Object.keys(j.errors)[0]][0] : (j.message || 'Failed to save.'));
        tpSetSaving(false);
    });
}

$(document).ready(function() {
    tpSaveLabel = $('#tp-save').html();
    MrFormKit.init({ root: '#tp-form-root', save: tpSave });
    MrItems.init(tpInitial, tpSummary);
    $('#tp-name').on('input', function() { MrFormKit.step('header', !!this.value.trim()); }).trigger('input');
    MrFormKit.ready();
});
</script>
@endsection
