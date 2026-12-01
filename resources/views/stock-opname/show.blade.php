@extends('layouts.app')

@section('title', 'Stock Count Details')
@section('page-title', 'Stock Count Details')

@php
    $fmt = fn ($v) => \App\Support\StockCost::format($v);
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
    $plusValue = $opname->items->sum(fn ($i) => max($i->difference(), 0) * (float) $i->unit_cost);
    $minusValue = $opname->items->sum(fn ($i) => max(-$i->difference(), 0) * (float) $i->unit_cost);
@endphp

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Stock Count {{ $opname->opname_number }}</h1>
        <p class="page-header-sub">{{ $opname->warehouse?->code }} — {{ $opname->warehouse?->name }} &middot; {{ $opname->opname_date?->format('d/m/Y') }}</p>
    </div>
    <div class="page-header-actions">
        <a href="{{ route('stock-opname.index') }}" class="btn btn-secondary btn-sm">
            <i class="fa fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<div class="qt-action-bar">
    <span>{!! $opname->statusBadgeHtml() !!}</span>
    @if($opname->isDraft())
    <div class="d-flex gap-2 flex-wrap">
        @if($canUpdate)
            <a href="{{ route('stock-opname.edit', $opname->id) }}" class="btn btn-secondary btn-sm"><i class="fa-solid fa-pen me-1"></i> Edit</a>
        @endif
        @if($canApprove)
            <button type="button" class="btn btn-primary btn-sm" id="so-post-btn" onclick="soPost()"><i class="fa fa-check-double me-1"></i> Post Adjustment</button>
        @endif
    </div>
    @endif
</div>

@if($opname->isDraft())
<div class="alert alert-info py-2" style="font-size:13px">
    <i class="fa fa-circle-info me-1"></i> The <strong>System</strong> column is the stock line balance when the counted qty was saved. At posting, the variance is applied to the current balance.
    @if(count($changed))
        <div class="mt-1" style="color:#b45309"><i class="fa fa-triangle-exclamation me-1"></i>{{ count($changed) }} stock line(s) changed since counting (goods moved in/out). Make sure the count is still valid before posting.</div>
    @endif
</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span><i class="fa-solid fa-circle-info me-2" style="color:var(--accent)"></i>Information</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Warehouse</td><td>{{ $opname->warehouse ? $opname->warehouse->code.' — '.$opname->warehouse->name.' ('.$opname->warehouse->branch_label.')' : '—' }}</td></tr>
                    <tr><td>Created By</td><td>{{ $opname->creator?->display_name ?? '—' }} &middot; {{ $opname->created_at?->format('d/m/Y H:i') }}</td></tr>
                    @if($opname->posted_at)
                    <tr><td>Posted By</td><td>{{ $opname->postedBy?->display_name ?? '—' }} &middot; {{ $opname->posted_at->format('d/m/Y H:i') }}</td></tr>
                    @endif
                    <tr><td>Note</td><td>{{ $opname->note ?: '—' }}</td></tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span><i class="fa-solid fa-scale-balanced me-2" style="color:var(--accent)"></i>Variance Value ({{ \App\Models\Currency::baseName() }})</span></div>
            <div class="card-body-custom">
                <table class="info-table" style="width:100%">
                    <tr><td>Surplus (+)</td><td class="text-end">{{ $fmt($plusValue) }}</td></tr>
                    <tr><td>Shortage (−)</td><td class="text-end">{{ $fmt($minusValue) }}</td></tr>
                    <tr><td class="fw-semibold">Net</td><td class="text-end fw-semibold" style="color:{{ $plusValue - $minusValue < 0 ? 'var(--danger)' : 'inherit' }}">{{ $fmt($plusValue - $minusValue) }}</td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom"><span><i class="fa-solid fa-list-check me-2" style="color:var(--accent)"></i>Count Results</span></div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Serial / Batch</th>
                        <th>Ownership</th>
                        <th class="text-center">System</th>
                        <th class="text-center">Counted</th>
                        <th class="text-center">Variance</th>
                        <th class="text-end">Unit Cost</th>
                        <th class="text-end">Variance Value</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($opname->items as $item)
                        @php $diff = $item->difference(); @endphp
                        <tr>
                            <td>
                                <div class="fw-semibold" style="font-size:13px">{{ $item->masterProduct?->name ?? '—' }}</div>
                                <div style="font-size:11px;color:var(--text-muted)">{{ $item->masterProduct?->code }}</div>
                            </td>
                            <td style="font-size:12px">
                                @if($item->isFound())
                                    <span class="badge" style="background:var(--info-soft);color:#1e40af;font-size:10px">Found</span>
                                    {{ $item->serial_number ? 'S/N '.$item->serial_number : '' }}{{ $item->batch_number ? ' · Batch '.$item->batch_number : '' }}
                                @elseif($item->stock)
                                    <a href="{{ route('stock-detail.show', $item->stock_id) }}">{{ $item->stock->identity_label }}</a>
                                @endif
                            </td>
                            <td style="font-size:12px">{{ $item->project ? $item->project->project_number.' — '.$item->project->project_name : 'General Stock' }}</td>
                            <td class="text-center">
                                {{ $fmtQty($item->system_qty) }}
                                @isset($changed[$item->id])<div style="font-size:11px;color:#b45309">now {{ $fmtQty($changed[$item->id]) }}</div>@endisset
                            </td>
                            <td class="text-center">{{ $fmtQty($item->counted_qty) }}</td>
                            <td class="text-center fw-semibold" style="color:{{ $diff > 0 ? 'var(--accent)' : ($diff < 0 ? 'var(--danger)' : 'inherit') }}">{{ $diff > 0 ? '+'.$fmtQty($diff) : $fmtQty($diff) }}</td>
                            <td class="text-end">{{ $fmt($item->unit_cost) }}</td>
                            <td class="text-end">{{ $fmt($diff * (float) $item->unit_cost) }}</td>
                            <td>{{ $item->remark ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
function soPost() {
    Swal.fire({
        title: 'Post Adjustment?',
        text: 'Count variances will be recorded as stock adjustments. The document cannot be changed afterwards.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Post',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $('#so-post-btn').prop('disabled', true);
        $.ajax({ url: '{{ route("stock-opname.approve", $opname->id) }}', method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } })
            .done(function(res) { toastr.success(res.message || 'Posted.'); setTimeout(function() { window.location.reload(); }, 700); })
            .fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to post.');
                $('#so-post-btn').prop('disabled', false);
            });
    });
}
</script>
@endsection
