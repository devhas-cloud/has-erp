@extends('layouts.app')

@section('title', 'Invoice')
@section('page-title', 'Invoice')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Invoice</h1>
        <p class="page-header-sub">Project invoices with billing terms, VAT (PPN) %, approval status and payment status.</p>
    </div>
    @if($canCreate ?? false)
    <div class="page-header-actions">
        <a href="{{ route('invoice.create') }}" class="btn-accent">
            <i class="fa fa-plus"></i>
            <span>New Invoice</span>
        </a>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="fa-solid fa-file-invoice-dollar me-2" style="color:var(--accent)"></i>Invoice List</span>
        @php
            $invFilterChips = array_filter([
                request()->filled('company_id') ? 'Selected customer' : null,
                request()->filled('project_id') ? 'Selected project' : null,
                request()->boolean('overdue') ? 'Overdue only' : null,
            ]);
        @endphp
        @if($invFilterChips)
            <span class="d-flex align-items-center gap-2" style="font-size:12px;color:var(--text-muted)">
                <i class="fa fa-filter"></i>
                @foreach($invFilterChips as $chip)
                    <span class="status-badge" style="background:#f1f5f9;color:#475569">{{ $chip }}</span>
                @endforeach
                <a href="{{ route('invoice.index') }}" class="btn btn-secondary btn-sm py-0"><i class="fa fa-rotate-left me-1"></i>Reset</a>
            </span>
        @endif
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="inv-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>No Invoice</th>
                        <th>Date</th>
                        <th>Project</th>
                        <th>Company</th>
                        <th>Due Date</th>
                        <th class="text-end">Subtotal</th>
                        <th class="text-center">PPN</th>
                        <th class="text-end">Total</th>
                        <th>Approval</th>
                        <th>Payment Status</th>
                        <th class="text-center" style="width:120px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
let invTable = null;

const invShowUrl = '{{ route("invoice.show", "__ID__") }}';
const invEditUrl = '{{ route("invoice.edit", "__ID__") }}';
const invDeleteUrl = '{{ route("invoice.destroy", "__ID__") }}';
const invCanUpdate = {{ $canUpdate ? 'true' : 'false' }};
const invCanDelete = {{ $canDelete ? 'true' : 'false' }};

// Filter dari URL (mis. drill-down Laporan Piutang: company_id / project_id / overdue).
const invQuery = new URLSearchParams(window.location.search);
const invFilters = {
    company_id: invQuery.get('company_id') || '',
    project_id: invQuery.get('project_id') || '',
    overdue: invQuery.get('overdue') || ''
};

function invNumber(value) {
    return Number(value || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
}

function invHtml(value) {
    return String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function invMoney(value) {
    return invNumber(value);
}

function initInvTable() {
    if (invTable) invTable.destroy();

    invTable = $('#inv-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: '{{ route("invoice.data") }}',
            data: function(d) {
                d.company_id = invFilters.company_id;
                d.project_id = invFilters.project_id;
                d.overdue = invFilters.overdue;
            }
        },
        order: [],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'invoice_number', orderable: false, searchable: true,
                render: function(data) { return '<strong style="color:var(--text-primary)">' + invHtml(data) + '</strong>'; }
            },
            { data: 'invoice_date', orderable: false, searchable: false },
            { data: 'project_number', orderable: false, searchable: true,
                render: function(data, type, row) {
                    return '<div style="font-weight:600">' + invHtml(data) + '</div><div style="font-size:12px;color:var(--text-muted)">' + invHtml(row.project_name) + '</div>';
                }
            },
            { data: 'company_name', orderable: false, searchable: true, render: function(data) { return invHtml(data); } },
            { data: 'due_date', orderable: false, searchable: false },
            { data: 'subtotal', orderable: false, searchable: false, className: 'text-end',
                render: function(data) { return invMoney(data); }
            },
            { data: 'ppn', orderable: false, searchable: false, className: 'text-center',
                render: function(data) { return invNumber(data) + '%'; }
            },
            { data: 'total_payment', orderable: false, searchable: false, className: 'text-end',
                render: function(data) { return invMoney(data); }
            },
            { data: 'approval_badge', orderable: false, searchable: false },
            { data: 'status_badge', orderable: false, searchable: false },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var modifiable = row.approval_status === 'draft' || row.approval_status === 'rejected';
                    var btn = '<div class="d-flex justify-content-center gap-1 flex-wrap">';
                    btn += '<a href="' + invShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>';
                    if (invCanUpdate && modifiable) {
                        btn += '<a href="' + invEditUrl.replace('__ID__', data) + '" class="btn-icon" title="Edit"><i class="fa fa-pen"></i></a>';
                    }
                    if (invCanDelete && modifiable) {
                        btn += '<button class="btn-icon text-danger" title="Delete" onclick="invDelete(' + data + ')"><i class="fa fa-trash"></i></button>';
                    }
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function invDelete(id) {
    Swal.fire({
        title: 'Delete Invoice?',
        text: 'The invoice and its items will be deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#dc2626'
    }).then(function(result) {
        if (!result.isConfirmed) return;

        $.ajax({
            url: invDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            data: { _token: '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Invoice deleted.');
            invTable.ajax.reload(null, false);
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete the invoice.');
        });
    });
}

$(document).ready(function() {
    initInvTable();
});
</script>
@endsection
