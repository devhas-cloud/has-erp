@extends('layouts.app')

@section('title', 'Sales Target')
@section('page-title', 'Sales Target')

@section('styles')
<style>
    .st-table th { font-size: 11.5px; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); white-space: nowrap; }
    .st-table td { vertical-align: middle; font-size: 13px; }
    .st-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .st-sub { font-size: 11.5px; color: var(--text-muted); }
    .st-year { font-size: 16px; font-weight: 700; text-decoration: none; font-variant-numeric: tabular-nums; }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Sales Target</h1>
        <p class="page-header-sub">Yearly targets per quarter: visits per salesperson, achievement per selected division, and achievement per salesperson of the Sales division.</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <a href="{{ route('sales-target.create') }}" class="btn-accent">Add Target</a>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table class="table table-custom st-table mb-0">
                <thead>
                    <tr>
                        <th>Year</th>
                        <th class="st-num">Visits</th>
                        <th class="st-num">Division Achievement</th>
                        <th class="st-num">Sales Achievement</th>
                        <th>Last Updated</th>
                        <th class="text-center" style="width:90px">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($plans as $plan)
                        @php
                            $totals = $plan->totals();
                            $count = fn ($m) => $plan->lines->where('metric', $m)->count();
                        @endphp
                        <tr>
                            <td>
                                @if($canUpdate)
                                    <a href="{{ route('sales-target.edit', $plan->id) }}" class="st-year">{{ $plan->year }}</a>
                                @else
                                    <span class="st-year">{{ $plan->year }}</span>
                                @endif
                                @if($plan->note)<div class="st-sub">{{ $plan->note }}</div>@endif
                            </td>
                            <td class="st-num">{{ number_format($totals['visit'], 0, '.', ',') }}<div class="st-sub">{{ $count('visit') }} salesperson</div></td>
                            <td class="st-num">Rp {{ \App\Support\Number::money($totals['division_achievement']) }}<div class="st-sub">{{ $count('division_achievement') }} division(s)</div></td>
                            <td class="st-num">Rp {{ \App\Support\Number::money($totals['sales_achievement']) }}<div class="st-sub">{{ $count('sales_achievement') }} salesperson</div></td>
                            <td>{{ $plan->updater?->display_name ?? $plan->creator?->display_name ?? '—' }}<div class="st-sub">{{ $plan->updated_at?->format('d/m/Y H:i') }}</div></td>
                            <td class="text-center">
                                <div class="d-flex justify-content-center gap-1">
                                    @if($canUpdate)
                                        <a href="{{ route('sales-target.edit', $plan->id) }}" class="btn-icon" title="Edit" aria-label="Edit {{ $plan->year }}"><i class="fa fa-pen"></i></a>
                                    @endif
                                    @if($canDelete)
                                        <button type="button" class="btn-icon danger st-delete" data-url="{{ route('sales-target.destroy', $plan->id) }}" data-year="{{ $plan->year }}" title="Delete" aria-label="Delete {{ $plan->year }}"><i class="fa fa-trash-can"></i></button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center py-4" style="color:var(--text-muted)">No targets yet.@if($canCreate) Click <strong>Add Target</strong> to set this year's targets.@endif</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(document).on('click', '.st-delete', function() {
    var url = $(this).data('url'), year = $(this).data('year');
    Swal.fire({
        title: 'Delete targets for ' + year + '?',
        text: 'All visit, division and sales targets of ' + year + ' will be removed.',
        icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, delete', cancelButtonText: 'Cancel', confirmButtonColor: '#dc2626'
    }).then(function(r) {
        if (!r.isConfirmed) return;
        $.ajax({ url: url, method: 'DELETE', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
            .done(function(res) { toastr.success(res.message || 'Deleted.'); setTimeout(function() { location.reload(); }, 500); })
            .fail(function(xhr) { toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.'); });
    });
});
</script>
@endsection
