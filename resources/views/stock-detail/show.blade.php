@extends('layouts.app')

@section('title', 'Stock History')
@section('page-title', 'Stock History')

@php
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
    $product = $stock->masterProduct;
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $product?->code }} &middot; {{ $stock->identity_label }}</h1>
        <p class="page-header-sub">{{ $product?->name }} — {{ $stock->isSerialized() ? 'Serialized item' : 'Material (quantity-based)' }}</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ route('stock-detail.index') }}" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left me-1"></i> Back</a>
    </div>
</div>

@php $activeLoan = \App\Models\ItemLoanItem::activeFor($stock->id)?->itemLoan; @endphp
@if($activeLoan)
    <div class="mb-3" style="border:1px solid #fde68a;background:#fffbeb;color:#78350f;border-radius:var(--radius);padding:10px 14px;font-size:13px">
        <strong>On loan</strong> to {{ $activeLoan->borrowerLabel() }}{{ $activeLoan->isExternal() && $activeLoan->borrower_company ? ' ('.$activeLoan->borrower_company.')' : '' }}
        since {{ $activeLoan->loan_date->format('d/m/Y') }}, due back {{ $activeLoan->due_date->format('d/m/Y') }}{{ $activeLoan->isOverdue() ? ' — overdue' : '' }}.
        The unit stays in stock but cannot be used by other documents.
        <a href="{{ route('item-loan.show', $activeLoan->id) }}" class="fw-semibold">{{ $activeLoan->loan_number }}</a>
    </div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span><i class="fa-solid fa-box me-2" style="color:var(--accent)"></i>Current Position</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>On Hand</td><td><strong>{{ $fmtQty($stock->qty) }}</strong> {{ $stock->unit }} <span style="color:var(--text-muted)">of {{ $fmtQty($stock->qty_in) }} received</span>
                        @unless($stock->is_open)<span class="badge bg-secondary ms-1">Fully issued</span>@endunless</td></tr>
                    <tr><td>Warehouse</td><td>{{ $stock->warehouse?->code }} — {{ $stock->warehouse?->name }}</td></tr>
                    <tr><td>Ownership</td><td>{{ $stock->project ? 'Project '.$stock->project->project_number.' — '.$stock->project->project_name : 'General Stock' }}</td></tr>
                    <tr><td>Note</td><td>{{ $stock->note ?: '—' }}</td></tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span><i class="fa-solid fa-barcode me-2" style="color:var(--accent)"></i>Identification</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Serial No.</td><td>{{ $stock->serial_number ?: ($stock->isSerialized() ? 'Not entered' : '—') }}</td></tr>
                    <tr><td>Batch / Lot No.</td><td>{{ $stock->batch_number ?: '—' }}</td></tr>
                    <tr><td>Received Date</td><td>{{ $stock->received_date?->format('d/m/Y') }}</td></tr>
                    <tr><td>Expiry Date</td><td>{{ $stock->expiry_date?->format('d/m/Y') ?? '—' }}</td></tr>
                    <tr><td>Supplier Warranty</td><td>{{ $stock->warranty_until ? 'until '.$stock->warranty_until->format('d/m/Y') : '—' }}{{ $stock->supplier ? ' · '.$stock->supplier->name : '' }}</td></tr>
                    @if($lineage->isNotEmpty())
                        <tr><td>Split From</td><td>
                            @foreach($lineage as $origin)
                                <a href="{{ route('stock-detail.show', $origin->id) }}">#{{ $origin->id }}</a>@if(! $loop->last) → @endif
                            @endforeach
                        </td></tr>
                    @endif
                    @if($stock->children->isNotEmpty())
                        <tr><td>Split Into</td><td>
                            @foreach($stock->children as $child)
                                <a href="{{ route('stock-detail.show', $child->id) }}">#{{ $child->id }}</a> ({{ $fmtQty($child->qty_in) }}, {{ $child->warehouse?->code }}{{ $child->project ? ' · '.$child->project->project_number : '' }})@if(! $loop->last), @endif
                            @endforeach
                        </td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-clock-rotate-left me-2" style="color:var(--accent)"></i>History</span></div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Transaction</th>
                        <th>Document</th>
                        <th>Warehouse</th>
                        <th>Ownership</th>
                        <th class="text-end">Qty</th>
                        <th class="text-end">Balance</th>
                        <th>Remarks</th>
                        <th>By</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td>{{ $log->log_date?->format('d/m/Y') }}</td>
                            <td>{{ $log->type_label }}@if($log->stock_id !== $stock->id) <span style="font-size:11px;color:var(--text-muted)">(line #{{ $log->stock_id }})</span>@endif</td>
                            <td>
                                @php [$docLabel, $docUrl] = $log->ref_document; @endphp
                                @if($docUrl)<a href="{{ $docUrl }}">{{ $docLabel }}</a>@else{{ $docLabel }}@endif
                            </td>
                            <td>{{ $log->warehouse?->code }}</td>
                            <td>{{ $log->project ? $log->project->project_number : 'General' }}</td>
                            <td class="text-end {{ $log->qty < 0 ? 'text-danger' : '' }}">{{ $log->qty == 0 ? '—' : ($log->qty > 0 ? '+' : '').$fmtQty($log->qty) }}</td>
                            <td class="text-end">{{ $fmtQty($log->qty_after) }}</td>
                            <td style="font-size:12px">{{ $log->note }}</td>
                            <td style="font-size:12px">{{ $log->creator?->display_name ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center py-4" style="color:var(--text-muted)">No history yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
