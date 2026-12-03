@extends('layouts.app')

@section('title', 'Material Request '.$mr->request_number)
@section('page-title', 'Material Request Details')

@php
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
    $requested = $mr->items->sum('qty');
    $handed = $mr->items->sum(fn ($item) => $item->handedQty());
    $progress = $requested > 0 ? (int) floor(min(1, $handed / $requested) * 100) : 0;
    $openQty = $mr->remainingQty();
    $lastHandover = $mr->handovers->sortByDesc('handover_date')->first();
    $isRejected = $mr->status === \App\Models\MaterialRequest::STATUS_REJECTED;
    $isCompleted = $mr->status === \App\Models\MaterialRequest::STATUS_COMPLETED;
    $materialLines = $mr->items->filter(fn ($item) => (bool) $item->masterProduct?->is_material)->count();

    // Satu aksi utama: Approve saat menunggu keputusan, Handover setelah approved.
    $primaryHandover = ! $canDecide && $canHandover && $openQty > 0;
    $moreEdit = $canManage && $canUpdate;
    $moreClose = $canClose && $canUpdate;
    $moreDelete = $canManage && $canDelete;

    // Garis alur: Submitted -> Approved/Rejected -> Handed Over -> Completed.
    $steps = [
        ['label' => 'Submitted', 'state' => 'done', 'who' => $mr->creator?->display_name, 'when' => $mr->created_at],
        $isRejected
            ? ['label' => 'Rejected', 'state' => 'rejected', 'who' => $mr->rejecter?->display_name, 'when' => $mr->rejected_at]
            : ['label' => 'Approved', 'state' => $mr->approved_at ? 'done' : 'current', 'who' => $mr->approver?->display_name, 'when' => $mr->approved_at],
        ['label' => 'Handed Over', 'state' => $isRejected ? 'todo' : ($progress >= 100 ? 'done' : ($mr->handovers->isNotEmpty() ? 'current' : 'todo')),
            'who' => $mr->handovers->isNotEmpty() ? $mr->handovers->count().' handover(s) · '.$progress.'%' : null, 'when' => $lastHandover?->handover_date],
        ['label' => 'Completed', 'state' => $isCompleted ? 'done' : 'todo', 'who' => $mr->closer ? 'Closed by '.$mr->closer->display_name : null, 'when' => $mr->closed_at],
    ];
@endphp

@section('styles')
<style>
    .mr-steps { display: flex; gap: 0; padding: 4px 2px; overflow-x: auto; }
    .mr-step { flex: 1 1 0; min-width: 150px; position: relative; padding: 0 10px 0 34px; }
    .mr-step::before { content: ''; position: absolute; left: 14px; right: -14px; top: 13px; height: 2px; background: var(--card-border); }
    .mr-step:last-child::before { display: none; }
    .mr-step.is-done::before { background: var(--accent); }
    .mr-step-dot { position: absolute; left: 2px; top: 2px; width: 24px; height: 24px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 11px; background: #f1f5f9; color: var(--text-muted); border: 2px solid var(--card-border); z-index: 1; }
    .mr-step.is-done .mr-step-dot { background: var(--accent); border-color: var(--accent); color: #fff; }
    .mr-step.is-current .mr-step-dot { background: #fef3c7; border-color: #f59e0b; color: #92400e; }
    .mr-step.is-rejected .mr-step-dot { background: var(--danger-soft, #fee2e2); border-color: #dc2626; color: #7f1d1d; }
    .mr-step-label { font-size: 13px; font-weight: 600; color: var(--text-primary); }
    .mr-step.is-todo .mr-step-label { color: var(--text-muted); font-weight: 500; }
    .mr-step-meta { font-size: 11.5px; color: var(--text-muted); line-height: 1.35; }
    .mr-strip { display: flex; flex-wrap: wrap; gap: 6px 22px; font-size: 13px; }
    .mr-strip .k { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .03em; display: block; }
    .mr-strip .v { color: var(--text-primary); }
    .mr-kind { font-size: 10px; font-weight: 600; padding: 2px 7px; border-radius: 999px; white-space: nowrap; }
    .mr-kind-material { background: #e0f2fe; color: #075985; }
    .mr-kind-serial { background: #fef3c7; color: #92400e; }
    .mr-qty { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .mr-unit { color: var(--text-muted); font-size: 11.5px; }
    .mr-line-progress { height: 4px; margin-top: 4px; }
    .mr-sn { display: inline-block; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; padding: 1px 6px; margin: 2px 2px 0 0; border-radius: 5px; background: #f1f5f9; color: var(--text-secondary); }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title d-flex align-items-center gap-2 flex-wrap">{{ $mr->request_number }} {!! $mr->statusBadgeHtml() !!}</h1>
        <p class="page-header-sub">{{ $mr->project?->project_number }} — {{ $mr->project?->project_name }} &middot; {{ $mr->branch?->name }} &middot; {{ $mr->request_date?->format('d/m/Y') }}</p>
    </div>
    <div class="page-header-actions d-flex gap-2 flex-wrap align-items-center">
        <a href="{{ route('material-request.index') }}" class="btn btn-secondary btn-sm">Back</a>
        <a href="{{ route('material-request.pdf', $mr->id) }}" target="_blank" class="btn btn-outline-secondary btn-sm">Print PDF</a>
        @if($moreEdit || $moreClose || $moreDelete)
        <div class="dropdown">
            <button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">More</button>
            <ul class="dropdown-menu dropdown-menu-end" style="font-size:13px">
                @if($moreEdit)
                    <li><a class="dropdown-item" href="{{ route('material-request.edit', $mr->id) }}">Edit</a></li>
                @endif
                @if($moreClose)
                    <li><button type="button" class="dropdown-item" onclick="mrClose()">Close Remaining</button></li>
                @endif
                @if($moreDelete)
                    @if($moreEdit || $moreClose)<li><hr class="dropdown-divider"></li>@endif
                    <li><button type="button" class="dropdown-item text-danger" onclick="mrDelete()">Delete</button></li>
                @endif
            </ul>
        </div>
        @endif
        @if($canDecide)
            <button type="button" class="btn btn-outline-danger btn-sm" onclick="mrReject()">Reject</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="mrApprove()">Approve</button>
        @elseif($primaryHandover)
            <a href="{{ route('material-handover.create', ['material_request_id' => $mr->id]) }}" class="btn btn-primary btn-sm">Handover</a>
        @endif
    </div>
</div>

@if($isRejected)
<div class="alert alert-danger py-2" style="font-size:13px">
    <strong>Rejected</strong> by {{ $mr->rejecter?->display_name ?? '—' }} ({{ $mr->rejected_at?->format('d/m/Y H:i') }}): {{ $mr->reject_reason }}
    @if($moreEdit)<span class="ms-1">— revise it via <strong>More → Edit</strong> to resubmit.</span>@endif
</div>
@elseif($canDecide)
<div class="alert alert-warning py-2" style="font-size:13px">
    <strong>Waiting for your decision.</strong> Once approved, the warehouse can hand over the materials.
</div>
@elseif($primaryHandover)
<div class="alert alert-success py-2" style="font-size:13px">
    <strong>Approved</strong> — {{ $fmtQty($openQty) }} qty still open. Use <strong>Handover</strong> to send the materials to production.
</div>
@endif

<div class="card-custom fade-in mb-3">
    <div class="card-body-custom">
        <div class="mr-steps mb-3" aria-label="Status flow">
            @foreach($steps as $step)
                <div class="mr-step is-{{ $step['state'] }}">
                    <span class="mr-step-dot">{{ $loop->iteration }}</span>
                    <div class="mr-step-label">{{ $step['label'] }}</div>
                    @if($step['who'])<div class="mr-step-meta">{{ $step['who'] }}</div>@endif
                    @if($step['when'])<div class="mr-step-meta">{{ $step['when']->format($step['when']->format('H:i') === '00:00' ? 'd/m/Y' : 'd/m/Y H:i') }}</div>@endif
                </div>
            @endforeach
        </div>
        <div class="mr-strip pt-3" style="border-top:1px solid var(--card-border)">
            <div><span class="k">Requested by</span><span class="v">{{ $mr->creator?->display_name ?? '—' }}</span></div>
            <div><span class="k">Lines</span><span class="v">{{ $mr->items->count() }} ({{ $materialLines }} material · {{ $mr->items->count() - $materialLines }} serialized)</span></div>
            <div><span class="k">Handovers</span><span class="v">{{ $mr->handovers->count() }}</span></div>
            <div style="min-width:180px">
                <span class="k">Handed Over</span>
                <span class="d-flex align-items-center gap-2">
                    <span class="progress flex-grow-1" style="height:6px"><span class="progress-bar" style="width:{{ $progress }}%;background:var(--accent)"></span></span>
                    <span class="fw-semibold" style="font-size:12.5px">{{ $progress }}%</span>
                </span>
            </div>
            @if($mr->note)
            <div class="w-100"><span class="k">Note</span><span class="v">{{ $mr->note }}</span></div>
            @endif
        </div>
    </div>
</div>

<div class="card-custom fade-in mb-3">
    <div class="card-header-custom"><span>Requested Materials</span></div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width:45px" class="text-center">#</th>
                        <th>Product</th>
                        <th style="width:110px">Type</th>
                        <th class="text-end" style="width:130px">Requested</th>
                        <th class="text-end" style="width:150px">Handed Over</th>
                        <th class="text-end" style="width:130px">Open Qty</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($mr->items as $i => $item)
                        @php
                            $remaining = $item->remainingQty();
                            $lineHanded = $item->handedQty();
                            $linePct = $item->qty > 0 ? (int) floor(min(1, $lineHanded / $item->qty) * 100) : 0;
                            $isMaterial = (bool) $item->masterProduct?->is_material;
                        @endphp
                        <tr>
                            <td class="text-center" style="color:var(--text-muted)">{{ $i + 1 }}</td>
                            <td>
                                <div class="fw-semibold" style="color:var(--text-primary)">{{ $item->masterProduct?->name ?: '—' }}</div>
                                <div style="font-size:11.5px;color:var(--text-muted)">{{ $item->masterProduct?->code }}{{ $item->note ? ' · '.$item->note : '' }}</div>
                            </td>
                            <td><span class="mr-kind {{ $isMaterial ? 'mr-kind-material' : 'mr-kind-serial' }}">{{ $isMaterial ? 'Material' : 'Serialized' }}</span></td>
                            <td class="text-end mr-qty">{{ $fmtQty($item->qty) }} <span class="mr-unit">{{ $item->unit }}</span></td>
                            <td class="text-end mr-qty">
                                {{ $fmtQty($lineHanded) }} <span class="mr-unit">{{ $item->unit }}</span>
                                <div class="progress mr-line-progress" title="{{ $linePct }}%"><div class="progress-bar" style="width:{{ $linePct }}%;background:var(--accent)"></div></div>
                            </td>
                            <td class="text-end mr-qty">
                                @if($remaining > 0)
                                    <strong>{{ $fmtQty($remaining) }}</strong> <span class="mr-unit">{{ $item->unit }}</span>
                                @else
                                    <span style="color:var(--accent);font-size:12px;font-weight:600">Complete</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="px-2 pt-2" style="font-size:11.5px;color:var(--text-muted)">
            <span class="mr-kind mr-kind-material">Material</span> counted per qty &nbsp;·&nbsp; <span class="mr-kind mr-kind-serial">Serialized</span> handed over per serial number unit
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span>Handover History</span></div>
            <div class="card-body-custom p-2">
                @forelse($mr->handovers as $handover)
                    <a href="{{ route('material-handover.show', $handover->id) }}" class="d-flex justify-content-between align-items-center px-2 py-2 text-decoration-none" style="border-bottom:1px solid var(--card-border)">
                        <span>
                            <strong style="color:var(--text-primary)">{{ $handover->handover_number }}</strong>
                            <span style="font-size:12px;color:var(--text-muted)">&middot; {{ $handover->handover_date?->format('d/m/Y') }} &middot; {{ $handover->creator?->display_name }}</span>
                        </span>
                        <span style="font-size:12px;color:var(--text-muted)">{{ $handover->items->count() }} line(s)</span>
                    </a>
                @empty
                    <div class="text-center py-3" style="color:var(--text-muted);font-size:13px">No handovers yet.</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card-custom fade-in h-100">
            <div class="card-header-custom"><span>Materials at Production</span></div>
            <div class="card-body-custom p-2">
                <div class="px-2 pb-2" style="font-size:12px;color:var(--text-muted)">Remaining materials of this project at {{ $mr->branch?->name }} (all MRs) not yet consumed by production.</div>
                @forelse($pool as $row)
                    <div class="d-flex justify-content-between align-items-start px-2 py-1" style="border-bottom:1px solid var(--card-border);font-size:12.5px">
                        <span>
                            <span class="fw-semibold">{{ $row->stock?->masterProduct?->code }}</span>
                            <span style="color:var(--text-muted)">{{ $row->stock?->masterProduct?->name }}</span>
                            @if($row->stock?->serial_number)<span class="mr-sn">{{ $row->stock->serial_number }}</span>@endif
                        </span>
                        <span class="text-nowrap">{{ $fmtQty($row->remainingQty()) }} {{ $row->stock?->unit }}</span>
                    </div>
                @empty
                    <div class="text-center py-3" style="color:var(--text-muted);font-size:13px">No remaining materials.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
function mrPost(url, method, data, okMessage, redirect) {
    return $.ajax({ url: url, method: method, data: data || {}, headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .done(function(res) {
            toastr.success(res.message || okMessage);
            setTimeout(function() { window.location.href = redirect || window.location.href; }, 600);
        })
        .fail(function(xhr) {
            var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to process.';
            if (xhr.responseJSON && xhr.responseJSON.errors) msg = xhr.responseJSON.errors[Object.keys(xhr.responseJSON.errors)[0]][0];
            toastr.error(msg);
        });
}

function mrApprove() {
    Swal.fire({ title: 'Approve Material Request?', text: 'The warehouse can hand over the materials right away.', icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Approve', cancelButtonText: 'Cancel' })
        .then(function(r) { if (r.isConfirmed) mrPost('{{ route("material-request.approve", $mr->id) }}', 'POST', {}, 'Approved.'); });
}

function mrReject() {
    Swal.fire({ title: 'Reject Material Request?', input: 'text', inputLabel: 'Rejection reason', inputAttributes: { maxlength: 255 }, icon: 'warning', showCancelButton: true, confirmButtonText: 'Reject', cancelButtonText: 'Cancel',
        inputValidator: function(v) { if (!v) return 'A reason is required.'; } })
        .then(function(r) { if (r.isConfirmed) mrPost('{{ route("material-request.reject", $mr->id) }}', 'POST', { reason: r.value }, 'Rejected.'); });
}

function mrClose() {
    Swal.fire({ title: 'Close remaining request?', text: 'Materials not yet handed over will no longer be handed over.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, Close', cancelButtonText: 'Cancel' })
        .then(function(r) { if (r.isConfirmed) mrPost('{{ route("material-request.close", $mr->id) }}', 'PATCH', {}, 'Closed.'); });
}

function mrDelete() {
    Swal.fire({ title: 'Delete Material Request?', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, Delete', cancelButtonText: 'Cancel' })
        .then(function(r) { if (r.isConfirmed) mrPost('{{ route("material-request.destroy", $mr->id) }}', 'DELETE', {}, 'Deleted.', '{{ route("material-request.index") }}'); });
}
</script>
@endsection
