<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Material Request {{ $mr->request_number }}</title>
    <style>
        @page { margin: 12mm 14mm 16mm 14mm !important; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 10px; color: #111; line-height: 1.35; }
        table { border-collapse: collapse; }
        .doc-footer { position: fixed; bottom: -10mm; left: 0; right: 0; }
        .doc-footer td { font-size: 7.5px; color: #777; }
        .doc-footer td.pg { text-align: right; }
        .doc-footer td.pg:after { content: counter(page); }
        h1 { font-family: 'DejaVu Serif', serif; font-size: 16px; margin: 16px 0 8px; }
        table.meta { width: 100%; }
        table.meta td { padding: 1px 0; font-size: 10px; vertical-align: top; }
        table.meta td.k { width: 95px; color: #444; }
        table.meta td.sep { width: 10px; }
        table.items { width: 100%; margin-top: 12px; border: 1.5px solid #111; }
        table.items th { border: 1px solid #111; background: #e5e5e5; font-size: 9.5px; font-weight: 700; padding: 4px; text-align: center; }
        table.items td { border: 1px solid #111; padding: 4px; font-size: 9.5px; vertical-align: top; }
        table.items tr { page-break-inside: avoid; }
        table.items thead { display: table-header-group; }
        table.items td.c { text-align: center; }
        table.items td.r { text-align: right; white-space: nowrap; }
        .muted { color: #555; font-size: 8.5px; }
    </style>
</head>
<body>
@php
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
@endphp
    <div class="doc-footer">
        <table style="width:100%"><tr><td>Material Request {{ $mr->request_number }} · printed {{ now()->format('d/m/Y H:i') }}</td><td class="pg">Page </td></tr></table>
    </div>

    @include('partials.pdf-letterhead')

    <h1>MATERIAL REQUEST</h1>

    <table class="meta">
        <tr>
            <td style="width:55%">
                <table style="width:100%">
                    <tr><td class="k">MR No.</td><td class="sep">:</td><td>{{ $mr->request_number }}</td></tr>
                    <tr><td class="k">Date</td><td class="sep">:</td><td>{{ $mr->request_date?->format('d/m/Y') }}</td></tr>
                    <tr><td class="k">Status</td><td class="sep">:</td><td>{{ $mr->status_label }}</td></tr>
                </table>
            </td>
            <td style="width:45%">
                <table style="width:100%">
                    <tr><td class="k">Project</td><td class="sep">:</td><td>{{ $mr->project?->project_number }} — {{ $mr->project?->project_name }}</td></tr>
                    <tr><td class="k">Branch</td><td class="sep">:</td><td>{{ $mr->branch?->name ?? '—' }}</td></tr>
                    <tr><td class="k">Requested by</td><td class="sep">:</td><td>{{ $mr->creator?->display_name ?? '—' }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width:6%">No</th>
                <th style="width:20%">Code</th>
                <th>Product</th>
                <th style="width:18%">Request</th>
            </tr>
        </thead>
        <tbody>
            @foreach($mr->items as $i => $item)
                <tr>
                    <td class="c">{{ $i + 1 }}</td>
                    <td>{{ $item->masterProduct?->code }}</td>
                    <td>
                        {{ $item->masterProduct?->name ?: '—' }}
                        @if($item->note)<div class="muted">{{ $item->note }}</div>@endif
                    </td>
                    <td class="r">{{ $fmtQty($item->qty) }} {{ $item->unit }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="muted" style="margin-top:3px">{{ $mr->items->count() }} line(s) · {{ $mr->handovers->count() }} handover(s) so far</div>

    @if($mr->note)
        <div style="margin-top:8px;font-size:9.5px"><strong>Note:</strong> {{ $mr->note }}</div>
    @endif
    @if($mr->status === \App\Models\MaterialRequest::STATUS_REJECTED && $mr->reject_reason)
        <div style="margin-top:6px;font-size:9.5px"><strong>Rejection reason:</strong> {{ $mr->reject_reason }}</div>
    @endif
    @if($mr->closer)
        <div style="margin-top:6px;font-size:9.5px">Remaining request closed by {{ $mr->closer->display_name }} on {{ $mr->closed_at?->format('d/m/Y H:i') }}.</div>
    @endif

    @include('partials.pdf-approval-signatures', ['submitter' => $mr->creator, 'acknowledgers' => [$mr->approver]])
</body>
</html>
