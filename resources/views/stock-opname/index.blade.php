@extends('layouts.app')

@section('title', 'Stock Count')
@section('page-title', 'Stock Count')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Stock Count</h1>
        <p class="page-header-sub">Physical inventory count per warehouse (partial counts allowed). Variances become stock adjustments once posted by an approver.</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <a href="{{ route('stock-opname.create') }}" class="btn-accent">
            <i class="fa fa-plus"></i>
            <span>New Stock Count</span>
        </a>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-clipboard-list me-2" style="color:var(--accent)"></i>Stock Count List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="so-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Count No.</th>
                        <th>Date</th>
                        <th>Warehouse</th>
                        <th class="text-center">Lines</th>
                        <th>Created By</th>
                        <th>Status</th>
                        <th class="text-center" style="width:110px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
const soShowUrl = '{{ route("stock-opname.show", "__ID__") }}';
const soEditUrl = '{{ route("stock-opname.edit", "__ID__") }}';
const soDeleteUrl = '{{ route("stock-opname.destroy", "__ID__") }}';
let soTable = null;

function soDelete(id) {
    Swal.fire({ title: 'Delete Stock Count?', text: 'The draft will be permanently deleted.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, Delete', cancelButtonText: 'Cancel' })
        .then(function(result) {
            if (!result.isConfirmed) return;
            $.ajax({ url: soDeleteUrl.replace('__ID__', id), method: 'DELETE', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } })
                .done(function(res) { toastr.success(res.message || 'Deleted.'); soTable.ajax.reload(); })
                .fail(function(xhr) { toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.'); });
        });
}

$(document).ready(function() {
    soTable = $('#so-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("stock-opname.data") }}',
        order: [],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'opname_number', orderable: false, searchable: true,
                render: function(data) { return '<strong style="color:var(--text-primary)">' + data + '</strong>'; }
            },
            { data: 'opname_date', orderable: false, searchable: false },
            { data: 'warehouse_name', orderable: false, searchable: true },
            { data: 'item_count', orderable: false, searchable: false, className: 'text-center' },
            { data: 'creator', orderable: false, searchable: false },
            { data: 'status_badge', orderable: false, searchable: false },
            { data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    btn += '<a href="' + soShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>';
                    if (row.status === 'draft') {
                        @if($canUpdate)
                        btn += '<a href="' + soEditUrl.replace('__ID__', data) + '" class="btn-icon" title="Edit"><i class="fa-solid fa-pen"></i></a>';
                        @endif
                        @if($canDelete)
                        btn += '<button class="btn-icon danger" title="Delete" onclick="soDelete(' + data + ')"><i class="fa fa-trash-can"></i></button>';
                        @endif
                    }
                    return btn + '</div>';
                }
            }
        ]
    });
});
</script>
@endsection
