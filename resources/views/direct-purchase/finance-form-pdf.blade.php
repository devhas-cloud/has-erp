<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Form Pengajuan Uang {{ $directPurchase->dp_number }}</title>
    <style>
        @page { margin: 10mm 12mm 12mm 12mm !important; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.5px; color: #111; line-height: 1.35; }
        table { border-collapse: collapse; width: 100%; }

        /* Kotak header formulir dokumen terkendali (sesuai FM-HAS-KEU-01-01). */
        table.form-head td { border: 1.2px solid #111; vertical-align: middle; }
        table.form-head .logo { width: 17%; text-align: center; padding: 6px; }
        table.form-head .dept { text-align: center; font-size: 17px; font-weight: 700; padding: 5px 4px; }
        table.form-head .title { text-align: center; font-size: 14px; font-weight: 700; padding: 9px 4px; }
        table.form-head .ctrl { width: 33%; padding: 0; vertical-align: top; }
        table.ctrl-rows td { border: 0; font-size: 9px; padding: 2px 5px; }
        table.ctrl-rows td.k { width: 52%; text-align: right; }
        table.ctrl-rows td.s { width: 4%; }
        table.form-sub td { border: 1.2px solid #111; border-top: 0; font-size: 9px; font-weight: 700; padding: 5px 6px; text-align: center; }

        table.info { margin-top: 14px; }
        table.info td { padding: 1.5px 0; font-size: 10px; vertical-align: top; }
        table.info td.k { width: 120px; }
        table.info td.s { width: 14px; }
        .section { margin-top: 12px; font-size: 10px; }

        table.items { margin-top: 3px; border: 1px solid #111; }
        table.items th { border: 1px solid #111; font-size: 9.5px; font-weight: 400; padding: 2px 4px; text-align: center; }
        table.items td { border-left: 1px solid #111; border-right: 1px solid #111; padding: 2px 4px; font-size: 9.5px; vertical-align: top; }
        table.items tbody tr { page-break-inside: avoid; }
        table.items td.c { text-align: center; }
        table.items td.r { text-align: right; white-space: nowrap; }
        table.items tr.filler td { height: 15px; }
        table.items tfoot td { border: 1px solid #111; padding: 2px 4px; }
        .item-desc { font-weight: 700; }
        .item-sub { font-size: 8.5px; color: #333; }

        table.sign { margin-top: 16px; page-break-inside: avoid; }
        table.sign td { width: 33.33%; text-align: center; font-size: 10px; vertical-align: top; }
        table.sign .space { height: 48px; }
        table.sign .name { font-weight: 700; text-decoration: underline; }
        table.sign .role { font-size: 9.5px; }
        table.sign .blank { color: #555; letter-spacing: 1px; }
        table.sign .gap td { height: 16px; }

        .doc-footer { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 7.5px; color: #777; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => \App\Support\Number::money($v);
    $dpCurrency = $directPurchase->currencyCode();
    $isForeign = $dpCurrency !== \App\Models\Currency::baseName();
    $totals = $directPurchase->totalsFrom($directPurchase->grandTotal());
    $totalIdr = round($totals['total'] * $rate, 2);
    $projects = $sources['projects']->isNotEmpty()
        ? $sources['projects']
        : collect([$directPurchase->project])->filter();
    $minRows = 8;
    $goods = $directPurchase->goodsItems();
    $charges = $directPurchase->chargeItems();
    $lineCount = $directPurchase->items->count() + ($totals['ppn'] > 0 ? 1 : 0);
    $fillers = max(0, $minRows - $lineCount);
    $creator = $directPurchase->creator;

    // Penanda tangan tetap sesuai formulir FM-HAS-KEU-01-01.
    $fixedSigners = [
        'approve' => ['label' => 'Disetujui oleh,', 'name' => 'Suraya', 'role' => 'GA & Logistic Director'],
        'check' => ['label' => 'Di periksa oleh,', 'name' => 'Bambang Slamet Setiadi', 'role' => 'Supervisor Finance'],
        'final' => ['label' => 'Persetujuan akhir,', 'name' => 'Limaran Madu Ratri', 'role' => 'Finance Director'],
    ];
    $cleanDesc = fn ($html) => trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], ' ', (string) $html)));
@endphp
    <div class="doc-footer">{{ $directPurchase->dp_number ?: 'DP #'.$directPurchase->id }} · dicetak {{ now()->format('d/m/Y H:i') }}</div>

    <table class="form-head">
        <tr>
            <td class="logo" rowspan="2"><img src="{{ public_path('img/has.jpg') }}" alt="HAS" style="width:95px;height:auto"></td>
            <td class="dept">FINANCE DEPARTMENT</td>
            <td class="ctrl" rowspan="2">
                <table class="ctrl-rows">
                    <tr><td class="k">NO. DOKUMEN</td><td class="s">:</td><td>FM-HAS-KEU-01-01</td></tr>
                    <tr><td class="k">NO. REVISI</td><td class="s">:</td><td>03</td></tr>
                    <tr><td class="k">BERLAKU EFEKTIF</td><td class="s">:</td><td>02 Januari 2025</td></tr>
                    <tr><td class="k" style="padding-top:14px">HALAMAN</td><td class="s" style="padding-top:14px">:</td><td style="padding-top:14px">01</td></tr>
                </table>
            </td>
        </tr>
        <tr>
            <td class="title">FORM PENGAJUAN UANG</td>
        </tr>
    </table>
    <table class="form-sub">
        <tr>
            <td style="width:17%">FORM NO.</td>
            <td style="width:28%">01-01</td>
            <td style="width:17%">DATE:</td>
            <td>{{ $directPurchase->date?->format('d/m/Y') }}</td>
        </tr>
    </table>

    <table class="info">
        <tr><td class="k">Diajukan oleh</td><td class="s">:</td><td></td></tr>
        <tr><td class="k">Nama</td><td class="s">:</td><td>{{ $creator?->display_name ?? '' }}</td></tr>
        <tr><td class="k">Divisi</td><td class="s">:</td><td>{{ $creator?->division?->division_name ?? '' }}</td></tr>
        <tr>
            <td class="k">Project / Event</td><td class="s">:</td>
            <td>
                @forelse($projects as $project)
                    <div>{{ $project->project_number }} — {{ $project->project_name }}</div>
                    @php $sales = $project->salesAchievements->pluck('salesPerson.display_name')->filter()->unique()->implode(', '); @endphp
                    @if($sales)<div>Sales {{ $sales }}</div>@endif
                @empty
                    —
                @endforelse
            </td>
        </tr>
    </table>

    <div class="section">MENGAJUKAN</div>
    <table class="items">
        <thead>
            <tr>
                <th style="width:8%">NO</th>
                <th>Keterangan</th>
                <th style="width:20%">Jumlah (Rp)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($goods as $i => $item)
                @php
                    $desc = $cleanDesc($item->description) ?: ($item->masterProduct?->name ?? '—');
                    $unitIdr = $item->price !== null ? (float) $item->price * $rate : null;
                @endphp
                <tr>
                    <td class="c">{{ $i + 1 }}</td>
                    <td>
                        <div class="item-desc">{{ $desc }}@if($unitIdr !== null) @ Rp. {{ $money($unitIdr) }} x {{ (int) $item->qty }}@endif</div>
                        @if($item->part_number)<div class="item-sub">Part No. {{ $item->part_number }}</div>@endif
                        @if($isForeign && $item->price !== null)<div class="item-sub">{{ $dpCurrency }} {{ $money($item->price) }} @ {{ \App\Support\Number::rate($rate) }}</div>@endif
                    </td>
                    <td class="r">{{ $money($item->amount() * $rate) }}</td>
                </tr>
            @endforeach
            @foreach($charges as $j => $charge)
                <tr>
                    <td class="c">{{ $goods->count() + $j + 1 }}</td>
                    <td><div class="item-desc">{{ $charge->description }}</div></td>
                    <td class="r">{{ $money($charge->amount() * $rate) }}</td>
                </tr>
            @endforeach
            @if($totals['ppn'] > 0)
                <tr>
                    <td class="c">{{ $directPurchase->items->count() + 1 }}</td>
                    <td><div class="item-desc">PPN {{ \App\Support\Number::percent($directPurchase->ppn_percent) }}%</div></td>
                    <td class="r">{{ $money($totals['ppn'] * $rate) }}</td>
                </tr>
            @endif
            @for($f = 0; $f < $fillers; $f++)
                <tr class="filler"><td></td><td></td><td></td></tr>
            @endfor
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2">Jumlah</td>
                <td class="r">{{ $money($totalIdr) }}</td>
            </tr>
            <tr>
                <td colspan="3" style="height:34px;vertical-align:top">Terbilang : {{ \App\Support\Terbilang::rupiah($totalIdr) }}</td>
            </tr>
        </tfoot>
    </table>
    <div style="margin-top:5px;font-size:9.5px">
        Pembelian di {{ $directPurchase->supplier_name ?: '—' }}@if($directPurchase->notes) · Catatan: {{ $directPurchase->notes }}@endif
    </div>

    <table class="sign">
        <tr><td>Diajukan oleh,</td><td>Mengetahui,</td><td>{{ $fixedSigners['approve']['label'] }}</td></tr>
        <tr><td class="space"></td><td class="space"></td><td class="space"></td></tr>
        <tr>
            <td>@if($creator)<div class="name">{{ $creator->display_name }}</div><div class="role">{{ $creator->division?->division_name }}</div>@else<div class="blank">(..............................)</div>@endif</td>
            <td>
                @forelse($sources['approvers'] as $approver)
                    <div class="name">{{ $approver->display_name }}</div><div class="role">{{ $approver->division?->division_name }}</div>
                @empty
                    <div class="blank">(..............................)</div>
                @endforelse
            </td>
            <td><div class="name">{{ $fixedSigners['approve']['name'] }}</div><div class="role">{{ $fixedSigners['approve']['role'] }}</div></td>
        </tr>
        <tr class="gap"><td></td><td></td><td></td></tr>
        <tr><td>{{ $fixedSigners['check']['label'] }}</td><td></td><td>{{ $fixedSigners['final']['label'] }}</td></tr>
        <tr><td class="space"></td><td></td><td class="space"></td></tr>
        <tr>
            <td><div class="name">{{ $fixedSigners['check']['name'] }}</div><div class="role">{{ $fixedSigners['check']['role'] }}</div></td>
            <td></td>
            <td><div class="name">{{ $fixedSigners['final']['name'] }}</div><div class="role">{{ $fixedSigners['final']['role'] }}</div></td>
        </tr>
    </table>
</body>
</html>
