@extends('layouts.app')

@section('title', 'Warehouses')
@section('page-title', 'Warehouses')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Warehouses</h1>
        <p class="page-header-sub">Master data of warehouses / stock storage locations</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <button type="button" class="btn-accent" onclick="openCreateModal()">
            <i class="fa fa-plus"></i>
            <span>Add Warehouse</span>
        </button>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-warehouse me-2" style="color:var(--accent)"></i>Warehouse List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="warehouse-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Code</th>
                        <th>Name</th>
                        <th>Branch</th>
                        <th>Status</th>
                        <th class="text-center" style="width:130px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@push('modals')
<div class="modal fade" id="warehouseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title" id="warehouseModalTitle">Add Warehouse</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="warehouse-form" autocomplete="off">
                    <input type="hidden" id="warehouse-edit-id" value="">
                    <div class="mb-3">
                        <label class="form-label">Code <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="warehouse-code" class="form-control" maxlength="50" placeholder="e.g. G1" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Name <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="warehouse-name" class="form-control" maxlength="150" placeholder="e.g. Main Warehouse" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="warehouse-branch">Branch <span style="color:var(--danger)">*</span></label>
                        <select id="warehouse-branch" class="form-select" required>
                            <option value="">— Select Branch —</option>
                            @foreach($branches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                            @endforeach
                        </select>
                        <small style="color:var(--text-muted)">Office that owns the warehouse. Branches are managed in Configuration.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Status <span style="color:var(--danger)">*</span></label>
                        <select id="warehouse-status" class="form-select" required>
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-save-warehouse">
                    <i class="fa fa-save me-1"></i> Save
                </button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
let warehouseModalInstance = null;
let warehouseTable = null;

const warehouseEditUrl = '{{ route("warehouse.edit", "__ID__") }}';
const warehouseUpdateUrl = '{{ route("warehouse.update", "__ID__") }}';
const warehouseDeleteUrl = '{{ route("warehouse.destroy", "__ID__") }}';

function initWarehouseTable() {
    if (warehouseTable) warehouseTable.destroy();

    warehouseTable = $('#warehouse-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("warehouse.data") }}',
        order: [],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'code', orderable: false, searchable: true,
                render: function(data) { return '<strong style="color:var(--text-primary)">' + data + '</strong>'; }
            },
            { data: 'name', orderable: false, searchable: true },
            { data: 'branch_name', orderable: false, searchable: false,
                render: function(data) {
                    return data
                        ? '<span class="status-badge" style="background:var(--accent-soft);color:var(--accent);">' + $('<div>').text(data).html() + '</span>'
                        : '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">No branch yet</span>';
                }
            },
            { data: 'status', orderable: false, searchable: false,
                render: function(data) {
                    return data === 'Active'
                        ? '<span class="status-badge status-active">Active</span>'
                        : '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">Inactive</span>';
                }
            },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    @if($canUpdate)
                    btn += '<button class="btn-icon" title="Edit" onclick="openEditModal(' + data + ')"><i class="fa-solid fa-pen"></i></button>';
                    @endif
                    @if($canDelete)
                    btn += '<button class="btn-icon danger" title="Delete" onclick="deleteWarehouse(' + data + ', \'' + row.name.replace(/'/g, "\\'") + '\')"><i class="fa-solid fa-trash-can"></i></button>';
                    @endif
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function resetWarehouseForm() {
    document.getElementById('warehouse-form').reset();
    document.getElementById('warehouse-edit-id').value = '';
    document.getElementById('warehouse-status').value = 'Active';
    document.getElementById('warehouse-branch').value = '';
}

function openCreateModal() {
    resetWarehouseForm();
    document.getElementById('warehouseModalTitle').textContent = 'Add Warehouse';
    if (!warehouseModalInstance) warehouseModalInstance = new bootstrap.Modal(document.getElementById('warehouseModal'));
    warehouseModalInstance.show();
}

function openEditModal(id) {
    resetWarehouseForm();
    document.getElementById('warehouseModalTitle').textContent = 'Edit Warehouse';
    $.get(warehouseEditUrl.replace('__ID__', id), function(res) {
        var w = res.data;
        $('#warehouse-edit-id').val(w.id);
        $('#warehouse-code').val(w.code || '');
        $('#warehouse-name').val(w.name || '');
        $('#warehouse-status').val(w.status || 'Active');
        $('#warehouse-branch').val(w.branch_id || '');
        if (!warehouseModalInstance) warehouseModalInstance = new bootstrap.Modal(document.getElementById('warehouseModal'));
        warehouseModalInstance.show();
    });
}

$(document).on('click', '#btn-save-warehouse', function() {
    var code = $('#warehouse-code').val().trim();
    var name = $('#warehouse-name').val().trim();
    var status = $('#warehouse-status').val();
    var id = $('#warehouse-edit-id').val();
    var isEdit = !!id;

    if (!code) { toastr.error('Code is required.'); return; }
    if (!name) { toastr.error('Name is required.'); return; }
    if (!$('#warehouse-branch').val()) { toastr.error('Select a branch.'); return; }

    var payload = { code: code, name: name, branch_id: $('#warehouse-branch').val(), status: status };

    $('#btn-save-warehouse').prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Saving...');

    $.ajax({
        url: isEdit ? warehouseUpdateUrl.replace('__ID__', id) : '{{ route("warehouse.store") }}',
        method: isEdit ? 'PUT' : 'POST',
        data: payload,
        dataType: 'json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
    }).done(function(res) {
        toastr.success(res.message || 'Warehouse saved.');
        warehouseModalInstance.hide();
        warehouseTable.ajax.reload();
    }).fail(function(xhr) {
        var msg = 'An error occurred while saving.';
        if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
        if (xhr.responseJSON && xhr.responseJSON.errors) {
            var firstKey = Object.keys(xhr.responseJSON.errors)[0];
            msg = xhr.responseJSON.errors[firstKey][0];
        }
        toastr.error(msg);
    }).always(function() {
        $('#btn-save-warehouse').prop('disabled', false).html('<i class="fa fa-save me-1"></i> Save');
    });
});

function deleteWarehouse(id, name) {
    Swal.fire({
        title: 'Delete Warehouse?',
        text: 'Warehouse "' + name + '" will be permanently deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.ajax({
            url: warehouseDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Warehouse deleted.');
            warehouseTable.ajax.reload();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.');
        });
    });
}

$(document).ready(function() {
    initWarehouseTable();
});
</script>
@endsection
