@extends('layouts.app')

@section('title', 'Customer Receipts')
@section('page-title', 'Customer Receipts')

@section('styles')
@include('partials.list-toolbar')
<style>
    .cr-main { font-weight: 600; color: var(--text-primary); }
    .cr-sub { font-size: 12px; color: var(--text-muted); }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Customer Receipts</h1>
        <p class="page-header-sub">Incoming customer payments for Approved invoices. The amount follows the invoice total; the invoice becomes Paid once the receipt is posted by a Finance approver.</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <a href="{{ route('customer-receipt.create') }}" class="btn-accent"><i class="fa fa-plus"></i><span>New Receipt</span></a>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-hand-holding-dollar me-2" style="color:var(--accent)"></i>Customer Receipt List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="list-toolbar" id="cr-toolbar">
            <div class="lt-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="search" class="form-control" data-search placeholder="Search receipt no., invoice, reference, customer, project…" autocomplete="off">
                <button type="button" class="lt-clear" title="Clear search"><i class="fa fa-xmark"></i></button>
            </div>
            <select class="form-select" data-filter="status" data-status-select aria-label="Status">
                <option value="">All Statuses</option>
                @foreach(\App\Models\CustomerReceipt::STATUS_LABELS as $key => $label)
                    <option value="{{ $key }}" data-label="{{ $label }}">{{ $label }}</option>
                @endforeach
            </select>
            @if($companies->count() > 1)
            <select class="form-select" data-filter="company_id" data-searchable aria-label="Customer">
                <option value="">All Customers</option>
                @foreach($companies as $company)
                    <option value="{{ $company->id }}">{{ $company->account_name }}</option>
                @endforeach
            </select>
            @endif
            <select class="form-select" data-filter="method" aria-label="Method">
                <option value="">All Methods</option>
                @foreach(\App\Models\CustomerReceipt::METHOD_LABELS as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <div class="lt-date" title="Received date">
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
            <table id="cr-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Receipt No.</th>
                        <th>Customer / Project</th>
                        <th>Invoice</th>
                        <th>Date</th>
                        <th>Method / Reference</th>
                        <th class="text-end">Amount</th>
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
const crShowUrl = '{{ route("customer-receipt.show", "__ID__") }}';
const crInvoiceUrl = '{{ route("invoice.show", "__ID__") }}';
let crTable = null;
let crToolbar = null;

function crEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }

$(document).ready(function() {
    crToolbar = ListToolbar('#cr-toolbar', function() { return crTable; });
    crTable = $('#cr-table').DataTable({
        layout: ListToolbar.layout,
        language: ListToolbar.language,
        processing: true,
        serverSide: true,
        ajax: { url: '{{ route("customer-receipt.data") }}', data: function(d) { return crToolbar.params(d); } },
        order: [],
        columns: [
            { data: 'DT_RowIndex', orderable: false, className: 'text-center' },
            { data: 'receipt_number', orderable: false, render: function(data, type, row) { return '<a href="' + crShowUrl.replace('__ID__', row.id) + '" class="cr-main text-decoration-none">' + crEsc(data) + '</a>'; } },
            { data: 'company_name', orderable: false, render: function(data, type, row) { return crEsc(data) + '<div class="cr-sub">' + crEsc(row.project_label) + '</div>'; } },
            { data: 'invoice_number', orderable: false, render: function(data, type, row) { return '<a href="' + crInvoiceUrl.replace('__ID__', row.invoice_id) + '" class="text-decoration-none">' + crEsc(data) + '</a>'; } },
            { data: 'receipt_date', orderable: false },
            { data: 'method_label', orderable: false, render: function(data, type, row) { return crEsc(data) + '<div class="cr-sub">' + crEsc(row.reference_number) + '</div>'; } },
            { data: 'amount_label', orderable: false, className: 'text-end fw-semibold', render: function(data) { return '<span style="white-space:nowrap">' + crEsc(data) + '</span>'; } },
            { data: 'status_badge', orderable: false },
            { data: 'id', orderable: false, className: 'text-center', render: function(data) { return '<a href="' + crShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>'; } }
        ]
    });
    crTable.on('xhr.dt', function(e, settings, json) { crToolbar.statusCounts(json); });
});
</script>
@endsection
