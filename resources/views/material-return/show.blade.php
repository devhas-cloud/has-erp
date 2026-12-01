@extends('layouts.app')

@section('title', 'Material Return Details')
@section('page-title', 'Material Return Details')

@php
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
    $fmtMoney = fn ($v) => \App\Support\StockCost::format($v);
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">{{ $return->return_number }}</h1>
        <p class="page-header-sub">{{ $return->return_date?->format('d/m/Y') }} &middot; {{ $return->branch?->name }}</p>
    </div>
    <div class="page-header-actions d-flex gap-2 flex-wrap">
        <a href="{{ route('material-return.index') }}" class="btn btn-secondary btn-sm">Back</a>
        @if($canDecide)
            <button type="button" class="btn btn-outline-danger btn-sm" onclick="returReject()"><i class="fa fa-xmark me-1"></i> Reject</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="returApprove()"><i class="fa fa-check me-1"></i> Approve</button>
        @endif
    </div>
</div>

@if($return->status === \App\Models\MaterialReturn::STATUS_REJECTED)
<div class="alert alert-danger py-2" style="font-size:13px">
    <i class="fa fa-circle-xmark me-1"></i>Ditolak oleh {{ $return->rejecter?->display_name ?? '—' }} ({{ $return->rejected_at?->format('d/m/Y H:i') }}): {{ $return->reject_reason }}
</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom d-flex justify-content-between align-items-center">
                <span>Information</span>
                {!! $return->statusBadgeHtml() !!}
            </div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Return No.</td><td class="fw-semibold" style="font-variant-numeric:tabular-nums">{{ $return->return_number }}</td></tr>
                    <tr><td>Branch</td><td>{{ $return->branch?->name }}</td></tr>
                    <tr><td>Date</td><td>{{ $return->return_date?->format('d/m/Y') }}</td></tr>
                    <tr><td>Recorded By</td><td>{{ $return->creator?->display_name ?? '—' }} <span style="color:var(--text-muted)">&middot; {{ $return->created_at?->format('d/m/Y H:i') }}</span></td></tr>
                    @if($return->approver)
                    <tr><td>Approved</td><td>{{ $return->approver->display_name }} <span style="color:var(--text-muted)">&middot; {{ $return->approved_at?->format('d/m/Y H:i') }}</span></td></tr>
                    @endif
                    @if($return->note)
                    <tr><td>Note</td><td>{{ $return->note }}</td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span>Summary</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Items</td><td class="text-end fw-semibold">{{ $return->items->count() }}</td></tr>
                    <tr><td>Total value</td><td class="text-end fw-semibold">{{ $fmtMoney($return->totalValue()) }}</td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom d-flex justify-content-between align-items-center">
        <span>Returned Materials</span>
        <span style="font-size:12.5px;color:var(--text-muted)">Nilai {{ $fmtMoney($return->totalValue()) }}</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width:45px" class="text-center">#</th>
                        <th>Item</th>
                        <th>Serial / Batch</th>
                        <th>Source Project</th>
                        <th>From Warehouse</th>
                        <th class="text-end" style="width:110px">Qty</th>
                        <th class="text-end" style="width:110px">Unit Cost</th>
                        <th class="text-end" style="width:130px">Value</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($return->items as $i => $item)
                        <tr>
                            <td class="text-center" style="color:var(--text-muted)">{{ $i + 1 }}</td>
                            <td>
                                <div class="fw-semibold" style="color:var(--text-primary)">{{ $item->masterProduct?->code }}</div>
                                <div style="font-size:11.5px;color:var(--text-muted)">{{ $item->masterProduct?->name }}</div>
                            </td>
                            <td style="font-size:12.5px">{{ $item->stock?->serial_number ?: ($item->stock?->batch_number ?: '—') }}</td>
                            <td style="font-size:12.5px">{{ $item->project ? $item->project->project_number.' — '.$item->project->project_name : '—' }}</td>
                            <td>{{ $item->warehouse?->code }} — {{ $item->warehouse?->name }}</td>
                            <td class="text-end" style="font-variant-numeric:tabular-nums">{{ $fmtQty($item->qty) }} <span style="color:var(--text-muted);font-size:12px">{{ $item->unit }}</span></td>
                            <td class="text-end" style="font-variant-numeric:tabular-nums">{{ $fmtMoney($item->unit_cost) }}</td>
                            <td class="text-end" style="font-variant-numeric:tabular-nums">{{ $fmtMoney($item->value()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="px-2 pt-2" style="font-size:12px;color:var(--text-muted)">Unit cost as at handover. Materials go back to the source warehouse as general stock.</div>
    </div>
</div>
@endsection

@section('scripts')
<script>
function returPost(url, method, data, okMessage) {
    return $.ajax({ url: url, method: method, data: data || {}, headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .done(function(res) {
            toastr.success(res.message || okMessage);
            setTimeout(function() { window.location.reload(); }, 600);
        })
        .fail(function(xhr) {
            var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to process.';
            if (xhr.responseJSON && xhr.responseJSON.errors) msg = xhr.responseJSON.errors[Object.keys(xhr.responseJSON.errors)[0]][0];
            toastr.error(msg);
        });
}

function returApprove() {
    Swal.fire({ title: 'Approve Material Return?', text: 'The materials will become general stock again in the source warehouse.', icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Approve', cancelButtonText: 'Cancel' })
        .then(function(r) { if (r.isConfirmed) returPost('{{ route("material-return.approve", $return->id) }}', 'POST', {}, 'Disetujui.'); });
}

function returReject() {
    Swal.fire({ title: 'Reject Material Return?', input: 'text', inputLabel: 'Rejection reason', inputAttributes: { maxlength: 255 }, icon: 'warning', showCancelButton: true, confirmButtonText: 'Reject', cancelButtonText: 'Cancel',
        inputValidator: function(v) { if (!v) return 'A reason is required.'; } })
        .then(function(r) { if (r.isConfirmed) returPost('{{ route("material-return.reject", $return->id) }}', 'POST', { reason: r.value }, 'Ditolak.'); });
}
</script>
@endsection
