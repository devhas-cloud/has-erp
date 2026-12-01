@extends('layouts.app')

@section('title', $template ? 'Edit Template #'.$template->id : 'New Template')
@section('page-title', $template ? 'Edit Template' : 'New Template')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $template ? 'Edit Template #'.$template->id : 'New Template' }}</h1>
        <p class="page-header-sub">Create your own instrument part template with a title before using it. Items are arranged hierarchically — a parent line can have children via the ＋ button.</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ $indexUrl }}" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<form id="tpl-form" autocomplete="off">
    <input type="hidden" id="tpl-edit-id" value="{{ $template?->id }}">

    <div class="card-custom fade-in mb-3">
        <div class="card-header-custom">
            <span><i class="fa-solid fa-bookmark me-2" style="color:var(--accent)"></i>Template Details</span>
        </div>
        <div class="card-body-custom">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Template Title <span class="text-danger">*</span></label>
                    <input type="text" id="tpl-name" class="form-control" placeholder="e.g. Standard pH Meter + Flow" value="{{ $template?->name }}">
                </div>
                <div class="col-12">
                    <label class="form-label">Description</label>
                    <textarea id="tpl-description" class="form-control" rows="2" placeholder="Description (optional)">{{ $template?->description }}</textarea>
                </div>
            </div>
        </div>
    </div>

    <div class="card-custom fade-in mb-3">
        <div class="card-header-custom d-flex justify-content-between align-items-center">
            <span><i class="fa-solid fa-list me-2" style="color:var(--accent)"></i>List Part Instrument</span>
            <div class="d-flex gap-2 align-items-center">
                <button type="button" class="btn btn-primary btn-sm" onclick="openProductPickerAsParent()">
                    <i class="fa fa-plus me-1"></i> Add Item
                </button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="addItemRow({}, null)">
                    <i class="fa fa-plus me-1"></i> Add Manual Line
                </button>
            </div>
        </div>
        <div class="card-body-custom p-2">
            @include($editorView, [
                'items' => $items,
                'searchUrl' => $searchUrl,
            ])
        </div>
    </div>

    <div class="d-flex justify-content-end gap-2 mb-4">
        <a href="{{ $indexUrl }}" class="btn btn-secondary">Cancel</a>
        <button type="button" class="btn-accent" id="btn-save-tpl">
            <i class="fa fa-save me-1"></i> Save Template
        </button>
    </div>
</form>

@endsection

@section('scripts')
<script>
const tplStoreUrl = '{{ $storeUrl }}';
const tplUpdateUrl = '{{ $updateUrl }}';
const tplIndexUrl = '{{ $indexUrl }}';

$('#btn-save-tpl').on('click', function() {
    var name = $('#tpl-name').val().trim();
    if (!name) {
        toastr.error('The template title is required.');
        return;
    }

    var items = collectItems();
    if (!items) {
        toastr.error('The item description is required.');
        return;
    }

    var payload = {
        name: name,
        description: $('#tpl-description').val(),
        items: items
    };

    var id = $('#tpl-edit-id').val();
    var isEdit = !!id;
    var url = isEdit ? tplUpdateUrl.replace('__ID__', id) : tplStoreUrl;
    var method = isEdit ? 'PUT' : 'POST';

    $('#btn-save-tpl').prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Saving...');

    $.ajax({
        url: url,
        method: method,
        data: JSON.stringify(payload),
        contentType: 'application/json',
        dataType: 'json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
    }).done(function(res) {
        toastr.success(res.message || 'Template saved.');
        setTimeout(function() { window.location.href = tplIndexUrl; }, 600);
    }).fail(function(xhr) {
        var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'An error occurred while saving.';
        toastr.error(msg);
    }).always(function() {
        $('#btn-save-tpl').prop('disabled', false).html('<i class="fa fa-save me-1"></i> Save Template');
    });
});
</script>
@endsection