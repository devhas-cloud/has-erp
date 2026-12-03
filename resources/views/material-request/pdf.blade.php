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
        table.items tfoot td { font-weight: 700; background: #f3f3f3; }
        table.sign { width: 100%; margin-top: 26px; page-break-inside: avoid; }
        table.sign td { width: 33.33%; text-align: center; font-size: 10px; vertical-align: top; }
        table.sign .space { height: 60px; }
        table.sign .name { border-top: 1px solid #111; margin: 0 22px; padding-top: 2px; font-weight: 700; }
        table.sign .when { font-size: 8.5px; color: #555; }
    </style>
</head>
<body>
@php
    $fmtQty = fn ($v) => \App\Support\StockCost::qty($v);
    $money = fn ($v) => \App\Support\Number::money($v);
    $prices = $prices ?? collect();
    $baseCode = \App\Models\Currency::baseName();
    $pricedTotal = $prices->filter()->sum('amount_base');
    $unpricedLines = $mr->items->filter(fn ($item) => ! ($prices[$item->id] ?? null))->count();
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
                <th style="width:4%">No</th>
                <th style="width:12%">Code</th>
                <th>Product</th>
                <th style="width:8%">Type</th>
                <th style="width:10%">Requested</th>
                <th style="width:10%">Handed Over</th>
                <th style="width:9%">Open Qty</th>
                <th style="width:11%">Purchase Price ({{ $baseCode }})</th>
                <th style="width:12%">Amount ({{ $baseCode }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach($mr->items as $i => $item)
                @php $isMaterial = (bool) $item->masterProduct?->is_material; @endphp
                <tr>
                    <td class="c">{{ $i + 1 }}</td>
                    <td>{{ $item->masterProduct?->code }}</td>
                    <td>
                        {{ $item->masterProduct?->name ?: '—' }}
                        @if($item->note)<div class="muted">{{ $item->note }}</div>@endif
                    </td>
                    <td class="c">{{ $isMaterial ? 'Material' : 'Serialized' }}</td>
                    <td class="r">{{ $fmtQty($item->qty) }} {{ $item->unit }}</td>
                    <td class="r">{{ $fmtQty($item->handedQty()) }} {{ $item->unit }}</td>
                    <td class="r">{{ $fmtQty($item->remainingQty()) }} {{ $item->unit }}</td>
                    @php $price = $prices[$item->id] ?? null; @endphp
                        <td class="r">
                            @if($price)
                                {{ $money($price['unit_base']) }}
                                @if($price['currency'] !== $baseCode)<div class="muted">{{ \App\Support\Number::moneyWithCode($price['unit_currency'], $price['currency']) }}</div>@endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="r">{{ $price ? $money($price['amount_base']) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="8" class="r">Total estimated purchase value</td>
                <td class="r">{{ $prices->filter()->isNotEmpty() ? $money($pricedTotal) : '—' }}</td>
            </tr>
        </tfoot>
    </table>
    <div class="muted" style="margin-top:3px">
        Purchase prices are current master prices converted at the current exchange rate (estimate, not the actual issue cost).
        @if($unpricedLines) {{ $unpricedLines }} line(s) without a purchase price in the master are excluded from the total. @endif
    </div>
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

    <table class="sign">
        <tr><td>Requested by (Production),</td><td>Approved by,</td><td>Received by (Warehouse),</td></tr>
        <tr><td class="space"></td><td class="space"></td><td class="space"></td></tr>
        <tr>
            <td><div class="name">{{ $mr->creator?->display_name ?? '' }}&nbsp;</div><div class="when">{{ $mr->created_at?->format('d/m/Y') }}</div></td>
            <td><div class="name">{{ $mr->approver?->display_name ?? '' }}&nbsp;</div><div class="when">{{ $mr->approved_at?->format('d/m/Y') }}</div></td>
            <td><div class="name">&nbsp;</div></td>
        </tr>
    </table>
</body>
</html>
