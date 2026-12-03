@extends('layouts.app')

@section('title', 'Direct Purchase Detail')
@section('page-title', 'Direct Purchase Detail')

@section('styles')
<style>
    .qt-action-bar {
        display: flex; gap: 8px; flex-wrap: wrap;
        background: #fff;
        border: 1px solid var(--card-border);
        border-radius: var(--radius);
        padding: 14px 16px;
        margin-bottom: 20px;
        align-items: center;
    }
    .qt-action-bar .spacer { flex: 1; }
    .info-table td { padding: 7px 0; vertical-align: top; line-height: 1.45; }
    .info-table td:first-child {
        color: var(--text-muted);
        width: 160px;
        font-size: 12px;
        font-weight: 500;
        white-space: nowrap;
        padding-right: 12px;
    }
    .info-table td:last-child { font-size: 13px; color: var(--text-primary); }
</style>
@endsection

@section('content')
@php
    $dpCurrency = $directPurchase->currencyCode();
    $dpBase = \App\Models\Currency::baseName();
    $dpForeign = $dpCurrency !== $dpBase;
    $dpRate = $directPurchase->exchangeRate();
    // Kurs yang benar-benar dipakai tiap penerimaan (per baris penerimaan).
    $receiptRates = $directPurchase->items->flatMap->goodsReceiptItems
        ->groupBy('goods_receipt_id')
        ->map(fn ($rows) => $rows->pluck('exchange_rate')->filter()->unique()->values());
    $sources = $sources ?? ['by_item' => collect(), 'requests' => collect(), 'projects' => collect(), 'approvers' => collect(), 'division' => null];
    // Sama dengan Form Pengajuan Uang: project dari MR asal; tanpa MR -> project tujuan DP.
    $sourceProjects = $sources['projects']->isNotEmpty() ? $sources['projects'] : collect([$directPurchase->project])->filter();
@endphp
<div class="page-header">
    <div>
        <h1 class="page-header-title">Direct Purchase #{{ $directPurchase->id }}</h1>
        <p class="page-header-sub">
            {{ $directPurchase->dp_number ?: 'No Document yet' }} &middot; {{ $directPurchase->supplier_name }}
        </p>
    </div>
    <div class="page-header-actions">
        <div class="dropdown d-inline-block">
            <button type="button" class="btn btn-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Print PDF</button>
            <ul class="dropdown-menu dropdown-menu-end" style="font-size:13px">
                <li><a class="dropdown-item" href="{{ route('direct-purchase.pdf', $directPurchase->id) }}" target="_blank">Direct Purchase</a></li>
                <li><a class="dropdown-item" href="{{ route('direct-purchase.finance-form', $directPurchase->id) }}" target="_blank">Form Pengajuan Uang (Finance)</a></li>
            </ul>
        </div>
        <a href="{{ route('direct-purchase.index') }}" class="btn btn-secondary btn-sm">
            Back
        </a>
    </div>
</div>

<div class="qt-action-bar">
    <span>{!! $directPurchase->statusBadgeHtml() !!}</span>
    <div class="spacer"></div>
    @if($directPurchase->status === 'draft' && (auth()->id() === $directPurchase->created_by || auth()->user()->role === 'Admin'))
        <a href="{{ route('direct-purchase.edit', $directPurchase->id) }}" class="btn btn-secondary btn-sm">
            Edit
        </a>
        <button type="button" class="btn btn-primary btn-sm" onclick="dpSubmit()">
            Submit Approval
        </button>
    @endif
    @if($directPurchase->status === 'waiting_approval' && $canApprove)
        <button type="button" class="btn btn-success btn-sm" onclick="dpApprove()">
            Approve
        </button>
        <button type="button" class="btn btn-danger btn-sm" onclick="dpOpenReject()">
            Reject
        </button>
    @endif
    @if($directPurchase->isReceivable())
        <a href="{{ route('goods-receipt.create', ['source_type' => 'dp', 'source_id' => $directPurchase->id]) }}" class="btn btn-primary btn-sm">
            Receive Goods
        </a>
    @endif
</div>

@if($directPurchase->status === 'rejected' && $directPurchase->approval_note)
<div class="qt-action-bar" style="border-color:#fecaca;background:#fef2f2;">
    <div>
        <div style="font-weight:600;font-size:13px;color:#7f1d1d">Rejection Reason</div>
        <div style="font-size:13px;color:#7f1d1d">{{ $directPurchase->approval_note }}</div>
    </div>
</div>
@endif

<div class="card-custom fade-in mb-3">
    <div class="card-header-custom">
        <span>Direct Purchase Information</span>
    </div>
    <div class="card-body-custom">
        <table class="info-table" style="width:100%">
            <tr>
                <td>Supplier</td>
                <td>
                    {{ $directPurchase->supplier_name }}
                    @if($directPurchase->supplier_phone)<br><span style="font-size:12px;color:var(--text-muted)">Phone: {{ $directPurchase->supplier_phone }}</span>@endif
                </td>
            </tr>
            <tr>
                <td>No. Document</td>
                <td>{{ $directPurchase->dp_number ?: '—' }}</td>
            </tr>
            <tr>
                <td>Date</td>
                <td>{{ $directPurchase->date?->format('d/m/Y') ?? '—' }}</td>
            </tr>
            @if($directPurchase->payment_term_days !== null)
            <tr>
                <td>Payment Terms</td>
                <td>{{ \App\Models\Supplier::termLabel($directPurchase->payment_term_days) }}</td>
            </tr>
            @endif
            @if($dpForeign)
            <tr>
                <td>Exchange Rate</td>
                <td>1 {{ $dpCurrency }} = {{ $dpBase }} {{ \App\Support\Number::rate($dpRate) }}
                    <div style="font-size:12px;color:var(--text-muted)">{{ $directPurchase->exchange_rate ? 'Set on this direct purchase — used to value goods on receipt' : 'Not set — current master rate is used' }}</div>
                </td>
            </tr>
            @endif
            <tr>
                <td>Goods Purpose</td>
                <td>
                    <span class="badge" style="background:var(--accent-soft);color:var(--accent);font-size:11px">{{ $directPurchase->purpose_label }}</span>
                    @if($directPurchase->purpose === 'project')
                        {{ $directPurchase->project ? $directPurchase->project->project_number.' — '.$directPurchase->project->project_name : '—' }}
                    @elseif($directPurchase->purpose === 'stock')
                        <span style="font-size:12px;color:var(--text-muted)">into warehouse as free stock</span>
                    @else
                        <span style="font-size:12px;color:var(--text-muted)">confirm receipt, not into stock</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td>Project Source</td>
                <td>
                    @forelse($sourceProjects as $project)
                        <div>
                            <a href="{{ route('project.show', $project->id) }}">{{ $project->project_number }}</a> — {{ $project->project_name }}
                            @php $sales = $project->salesAchievements->pluck('salesPerson.display_name')->filter()->unique()->implode(', '); @endphp
                            @if($sales)<span style="font-size:12px;color:var(--text-muted)">· Sales {{ $sales }}</span>@endif
                        </div>
                    @empty
                        <span style="color:var(--text-muted)">—</span>
                    @endforelse
                    @if($sources['requests']->isNotEmpty())
                        <div style="font-size:12px;color:var(--text-muted);margin-top:2px">
                            From Material Request
                            @foreach($sources['requests'] as $mr)<a href="{{ route('material-request.show', $mr->id) }}">{{ $mr->request_number }}</a>@if(! $loop->last), @endif @endforeach
                            @if($sources['division']) · requesting division {{ $sources['division']->division_name }}@endif
                        </div>
                        <div style="font-size:11.5px;color:var(--text-muted)">Traced from approved Material Requests with the same products that were still open when this direct purchase was created.</div>
                    @endif
                </td>
            </tr>
            @if($sources['approvers']->isNotEmpty())
            <tr>
                <td>Acknowledged By</td>
                <td>
                    {{ $sources['approvers']->map(fn ($u) => $u->display_name.($u->division ? ' ('.$u->division->division_name.')' : ''))->implode(', ') }}
                    <div style="font-size:12px;color:var(--text-muted)">Material Request approver — printed as "Mengetahui" on the finance form</div>
                </td>
            </tr>
            @endif
            <tr>
                <td>Created By</td>
                <td>{{ $directPurchase->creator?->display_name ?? '—' }} &middot; {{ $directPurchase->created_at?->format('d/m/Y H:i') }}</td>
            </tr>
            @if($directPurchase->final_checked_by)
            <tr>
                <td>{{ $directPurchase->status === 'approved' ? 'Approved By' : 'Rejected By' }}</td>
                <td>{{ $directPurchase->finalChecker?->display_name ?? '—' }} &middot; {{ ($directPurchase->approved_at ?? $directPurchase->rejected_at)?->format('d/m/Y H:i') }}</td>
            </tr>
            @endif
            <tr>
                <td>Notes</td>
                <td>{{ $directPurchase->notes ?: '—' }}</td>
            </tr>
        </table>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-header-custom">
        <span>Item List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Part Number</th>
                        <th>Description / Item Name</th>
                        <th class="text-center">Qty</th>
                        <th>Unit</th>
                        <th class="text-center">Received</th>
                        <th class="text-end">Unit Price</th>
                        <th class="text-end">Subtotal ({{ $dpCurrency }})</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($directPurchase->goodsItems() as $i => $item)
                        <tr>
                            <td class="text-center">{{ $i + 1 }}</td>
                            <td>{{ $item->part_number ?: '—' }}</td>
                            <td>
                                {!! $item->description ?: '—' !!}
                                @php $itemMrs = $sources['by_item'][$item->id] ?? collect(); @endphp
                                @if($itemMrs->isNotEmpty())
                                    <div style="font-size:11.5px;color:var(--text-muted);margin-top:2px">
                                        @foreach($itemMrs as $mr){{ $mr->request_number }}@if($mr->project) · {{ $mr->project->project_number }}@endif @if(! $loop->last) / @endif @endforeach
                                    </div>
                                @endif
                            </td>
                            <td class="text-center">{{ $item->qty ?? '—' }}</td>
                            <td>{{ $item->unit ?: '—' }}</td>
                            <td class="text-center">{{ $item->receivedQty() }} / {{ (int) $item->qty }}</td>
                            <td class="text-end">
                                @if($item->price !== null)
                                    {{ $item->currency ?: 'IDR' }} {{ \App\Support\Number::money($item->price) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-end">{{ \App\Support\Number::money($item->amount()) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center" style="color:var(--text-muted)">No items yet.</td>
                        </tr>
                    @endforelse
                    @foreach($directPurchase->chargeItems() as $charge)
                        <tr style="background:var(--bg-soft, #f9fafb)">
                            <td></td>
                            <td colspan="4"><span class="badge" style="background:#ede9fe;color:#5b21b6;font-size:10px">Other cost</span> {{ $charge->description }}</td>
                            <td class="text-center" style="color:var(--text-muted)">—</td>
                            <td></td>
                            <td class="text-end">{{ \App\Support\Number::money($charge->amount()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    @php($dpTotals = $directPurchase->totalsFrom($directPurchase->grandTotal()))
                    <tr>
                        <td colspan="7" class="text-end">Subtotal</td>
                        <td class="text-end fw-semibold">{{ \App\Support\Number::money($dpTotals['subtotal']) }}</td>
                    </tr>
                    @if($dpTotals['ppn'] > 0)
                    <tr>
                        <td colspan="7" class="text-end">VAT {{ \App\Support\Number::percent($directPurchase->ppn_percent) }}%</td>
                        <td class="text-end fw-semibold">{{ \App\Support\Number::money($dpTotals['ppn']) }}</td>
                    </tr>
                    @endif
                    <tr>
                        <td colspan="7" class="text-end fw-bold">Grand Total ({{ $dpCurrency }})</td>
                        <td class="text-end fw-bold">{{ \App\Support\Number::money($dpTotals['total']) }}</td>
                    </tr>
                    @if($dpForeign)
                    <tr>
                        <td colspan="7" class="text-end" style="color:var(--text-muted)">≈ {{ $dpBase }} <span style="font-size:12px">@ {{ \App\Support\Number::rate($dpRate) }}</span></td>
                        <td class="text-end fw-semibold">{{ \App\Support\Number::money($dpTotals['total'] * $dpRate) }}</td>
                    </tr>
                    @endif
                </tfoot>
            </table>
        </div>
    </div>
</div>

@if($directPurchase->status === 'approved')
<div class="card-custom fade-in mb-3">
    <div class="card-header-custom">
        <span>Goods Receiving</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th>No. Receipt</th>
                        <th>Date</th>
                        <th>Warehouse</th>
                        @if($dpForeign)<th class="text-end">Exchange Rate</th>@endif
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($directPurchase->goodsReceipts as $receipt)
                        <tr>
                            <td><a href="{{ route('goods-receipt.show', $receipt->id) }}">{{ $receipt->receipt_number }}</a></td>
                            <td>{{ $receipt->received_date?->format('d/m/Y') }}</td>
                            <td>{{ $receipt->warehouse?->name ?? 'Use directly' }}</td>
                            @if($dpForeign)
                                <td class="text-end">{{ ($receiptRates[$receipt->id] ?? collect())->map(fn ($r) => \App\Support\Number::rate($r))->implode(', ') ?: '—' }}</td>
                            @endif
                            <td>{!! $receipt->statusBadgeHtml() !!}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $dpForeign ? 5 : 4 }}" class="text-center" style="color:var(--text-muted)">No receiving yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

@if($directPurchase->supplierBills->isNotEmpty())
<div class="card-custom fade-in mb-3">
    <div class="card-header-custom"><span>Bills &amp; Payments</span></div>
    <div class="card-body-custom p-2">
        <table class="table table-custom align-middle mb-0">
            <tbody>
                @foreach($directPurchase->supplierBills as $bill)
                    <tr @if($bill->isVoid()) style="opacity:.55" @endif>
                        <td><a href="{{ route('supplier-bill.show', $bill->id) }}" class="fw-semibold">{{ $bill->bill_number }}</a></td>
                        <td>Due {{ $bill->due_date?->format('d/m/Y') }}</td>
                        <td class="text-end" style="white-space:nowrap">{{ $bill->currency }} {{ \App\Models\SupplierBill::formatMoney($bill->total) }}<div style="font-size:12px;color:var(--text-muted)">Balance {{ \App\Models\SupplierBill::formatMoney($bill->outstanding()) }}</div>@if($bill->isForeign())<div style="font-size:12px;color:var(--text-muted)">@ {{ \App\Support\Number::rate($bill->exchange_rate) }}@if($bill->rate_estimated) <span class="badge" style="background:#fef3c7;color:#92400e;font-size:10px" title="Rate filled from the master rate">estimated rate</span>@endif</div>@endif</td>
                        <td class="text-end">{!! $bill->statusBadgeHtml() !!}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@include('partials.purchase-documents', [
    'documents' => $documents,
    'types' => $directPurchase->documentTypes(),
    'uploadUrl' => route('direct-purchase.documents.store', $directPurchase->id),
    'canUpload' => $canCreate,
    'hint' => 'Optional — supplier quote / note. Once decided, documents can only be added.',
])
@endsection

@push('modals')
<div class="modal fade" id="dpRejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Reject Direct Purchase</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                    <textarea id="dp-reject-note" class="form-control" rows="3" placeholder="Rejection reason required"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="dp-btn-reject">
                    Reject
                </button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
let dpRejectModalInstance = null;
const dpId = {{ $directPurchase->id }};
const dpSubmitUrl = '{{ route("direct-purchase.submit", $directPurchase->id) }}';
const dpApproveUrl = '{{ route("direct-purchase.approve", $directPurchase->id) }}';
const dpRejectUrl = '{{ route("direct-purchase.reject", $directPurchase->id) }}';

function dpSubmit() {
    Swal.fire({
        title: 'Submit Approval?',
        text: 'Direct purchase will be submitted for approval.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Submit',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post(dpSubmitUrl, { _token: '{{ csrf_token() }}' })
            .done(function(res) {
                toastr.success(res.message || 'Submitted for approval.');
                setTimeout(function() { window.location.reload(); }, 800);
            }).fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to submit.');
            });
    });
}

function dpApprove() {
    Swal.fire({
        title: 'Approve Direct Purchase?',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Approve',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post(dpApproveUrl, { _token: '{{ csrf_token() }}' })
            .done(function(res) {
                toastr.success(res.message || 'Approved.');
                setTimeout(function() { window.location.reload(); }, 800);
            }).fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to approve.');
            });
    });
}

function dpOpenReject() {
    $('#dp-reject-note').val('');
    if (!dpRejectModalInstance) {
        dpRejectModalInstance = new bootstrap.Modal(document.getElementById('dpRejectModal'));
    }
    dpRejectModalInstance.show();
}

$(document).on('click', '#dp-btn-reject', function() {
    var note = $('#dp-reject-note').val().trim();
    if (!note) {
        toastr.error('Rejection reason is required.');
        return;
    }
    $('#dp-btn-reject').prop('disabled', true);
    $.ajax({
        url: dpRejectUrl,
        method: 'POST',
        data: { _token: '{{ csrf_token() }}', approval_note: note }
    }).done(function(res) {
        toastr.success(res.message || 'Rejected.');
        dpRejectModalInstance.hide();
        setTimeout(function() { window.location.reload(); }, 800);
    }).fail(function(xhr) {
        toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to reject.');
    }).always(function() {
        $('#dp-btn-reject').prop('disabled', false);
    });
});
</script>
@endsection
