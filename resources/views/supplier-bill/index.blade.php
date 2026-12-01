@extends('layouts.app')

@section('title', 'Supplier Bills')
@section('page-title', 'Supplier Bills')

@section('styles')
@include('partials.list-toolbar')
<style>
    .sb-main { font-weight: 600; color: var(--text-primary); }
    .sb-sub { font-size: 12px; color: var(--text-muted); }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Supplier Bills</h1>
        <p class="page-header-sub">Supplier invoices matched against the PO and Goods Receipt (3-way match). Once verified by Finance, the bill is recorded as a payable.</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <a href="{{ route('supplier-bill.create', ['type' => 'advance']) }}" class="btn btn-secondary btn-sm"><i class="fa fa-hand-holding-dollar me-1"></i> Down Payment</a>
        <a href="{{ route('supplier-bill.create') }}" class="btn-accent">
            <i class="fa fa-plus"></i>
            <span>New Bill</span>
        </a>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-file-invoice me-2" style="color:var(--accent)"></i>Supplier Bill List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="list-toolbar" id="sb-toolbar">
            <div class="lt-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="search" class="form-control" data-search placeholder="Search bill no., invoice no., tax invoice, supplier, PO no.…" autocomplete="off">
                <button type="button" class="lt-clear" title="Clear search"><i class="fa fa-xmark"></i></button>
            </div>
            <select class="form-select" data-filter="status" data-status-select aria-label="Status">
                <option value="">All Statuses</option>
                @foreach(\App\Models\SupplierBill::STATUS_LABELS as $key => $label)
                    <option value="{{ $key }}" data-label="{{ $label }}" @selected(request('status') === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @if($suppliers->count() > 1 || request('supplier_id'))
            <select class="form-select" data-filter="supplier_id" data-searchable aria-label="Supplier">
                <option value="">All Suppliers</option>
                @foreach($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected((int) request('supplier_id') === $supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </select>
            @endif
            <select class="form-select" data-filter="bill_type" aria-label="Bill type">
                <option value="">All Types</option>
                <option value="regular">Regular</option>
                <option value="advance">Down Payment</option>
            </select>
            <select class="form-select" data-filter="pph_pending" aria-label="Withholding slip">
                <option value="">All Withholding Tax</option>
                <option value="1">Withholding slip missing</option>
            </select>
            <select class="form-select" data-filter="overdue" aria-label="Due date">
                <option value="">All Due Dates</option>
                <option value="1" @selected(request('overdue') == 1)>Overdue</option>
            </select>
            <div class="lt-date" title="Bill date">
                <input type="date" class="form-control" data-filter="date_from" aria-label="From date">
                <span>–</span>
                <input type="date" class="form-control" data-filter="date_to" aria-label="To date">
            </div>
            <select class="form-select" data-filter="mine" aria-label="Creator">
                <option value="">All Creators</option>
                <option value="1">Created by Me</option>
            </select>
            <button type="button" class="btn btn-sm btn-outline-secondary lt-reset" data-reset disabled><i class="fa fa-rotate-left me-1"></i>Reset <span class="badge rounded-pill ms-1" style="display:none">0</span></button>
        </div>
        <div class="table-responsive">
            <table id="sb-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Bill No.</th>
                        <th>Supplier</th>
                        <th>Source</th>
                        <th>Date</th>
                        <th>Due Date</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">Outstanding</th>
                        <th>Status</th>
                        <th class="text-center" style="width:70px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
const sbShowUrl = '{{ route("supplier-bill.show", "__ID__") }}';
let sbTable = null;
let sbToolbar = null;

function sbEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }

$(document).ready(function() {
    sbToolbar = ListToolbar('#sb-toolbar', function() { return sbTable; });
    sbTable = $('#sb-table').DataTable({
        layout: ListToolbar.layout,
        language: ListToolbar.language,
        processing: true,
        serverSide: true,
        ajax: { url: '{{ route("supplier-bill.data") }}', data: function(d) { return sbToolbar.params(d); } },
        order: [],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'bill_number', orderable: false,
                render: function(data, type, row) {
                    return '<a href="' + sbShowUrl.replace('__ID__', row.id) + '" class="sb-main text-decoration-none">' + sbEsc(data) + '</a>'
                        + (row.bill_type === 'advance' ? ' <span class="badge" style="background:#fef3c7;color:#92400e;font-size:10px">Down Payment</span>' : '')
                        + '<div class="sb-sub">Inv. ' + sbEsc(row.supplier_invoice_number) + '</div>';
                }
            },
            { data: 'supplier_name', orderable: false, render: function(data) { return sbEsc(data); } },
            { data: 'source', orderable: false, render: function(data) { return '<span class="sb-sub">' + sbEsc(data) + '</span>'; } },
            { data: 'bill_date', orderable: false },
            { data: 'due_date', orderable: false,
                render: function(data, type, row) { return row.is_overdue ? '<span class="text-danger fw-semibold">' + data + ' <i class="fa fa-exclamation-circle"></i></span>' : data; }
            },
            { data: 'total_label', orderable: false, className: 'text-end', render: function(data) { return '<span style="white-space:nowrap">' + data + '</span>'; } },
            { data: 'outstanding_label', orderable: false, className: 'text-end fw-semibold', render: function(data) { return '<span style="white-space:nowrap">' + data + '</span>'; } },
            { data: 'status_badge', orderable: false },
            { data: 'id', orderable: false, className: 'text-center',
                render: function(data) { return '<a href="' + sbShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>'; }
            }
        ]
    });
    sbTable.on('xhr.dt', function(e, settings, json) { sbToolbar.statusCounts(json); });
});
</script>
@endsection
