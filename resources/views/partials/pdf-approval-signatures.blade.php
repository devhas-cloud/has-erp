{{--
    Blok persetujuan cetak (5 penanda tangan) sesuai formulir FM-HAS-KEU-01-01 —
    dipakai Form Pengajuan Uang (Direct Purchase) dan PDF Material Request.
    Param: $submitter (User|null)      -> "Diajukan oleh"
           $acknowledgers (Collection) -> "Mengetahui" (mis. approver Material Request)
    Pejabat tetap (Disetujui / Di periksa / Persetujuan akhir) di-hardcode di sini.
--}}
@php
    $acknowledgers = collect($acknowledgers ?? [])->filter();
    $fixedSigners = [
        'approve' => ['label' => 'Disetujui oleh,', 'name' => 'Suraya', 'role' => 'GA & Logistic Director'],
        'check' => ['label' => 'Di periksa oleh,', 'name' => 'Bambang Slamet Setiadi', 'role' => 'Supervisor Finance'],
        'final' => ['label' => 'Persetujuan akhir,', 'name' => 'Limaran Madu Ratri', 'role' => 'Finance Director'],
    ];
    $cell = 'width:33.33%;text-align:center;font-size:10px;vertical-align:top';
    $name = 'font-weight:700;text-decoration:underline';
    $role = 'font-size:9.5px';
    $blank = '<div style="color:#555;letter-spacing:1px">(..............................)</div>';
@endphp
<table style="width:100%;border-collapse:collapse;margin-top:16px;page-break-inside:avoid">
    <tr><td style="{{ $cell }}">Diajukan oleh,</td><td style="{{ $cell }}">Mengetahui,</td><td style="{{ $cell }}">{{ $fixedSigners['approve']['label'] }}</td></tr>
    <tr><td style="height:48px"></td><td></td><td></td></tr>
    <tr>
        <td style="{{ $cell }}">
            @if($submitter ?? null)
                <div style="{{ $name }}">{{ $submitter->display_name }}</div><div style="{{ $role }}">{{ $submitter->division?->division_name }}</div>
            @else
                {!! $blank !!}
            @endif
        </td>
        <td style="{{ $cell }}">
            @forelse($acknowledgers as $person)
                <div style="{{ $name }}">{{ $person->display_name }}</div><div style="{{ $role }}">{{ $person->division?->division_name }}</div>
            @empty
                {!! $blank !!}
            @endforelse
        </td>
        <td style="{{ $cell }}"><div style="{{ $name }}">{{ $fixedSigners['approve']['name'] }}</div><div style="{{ $role }}">{{ $fixedSigners['approve']['role'] }}</div></td>
    </tr>
    <tr><td style="height:16px"></td><td></td><td></td></tr>
    <tr><td style="{{ $cell }}">{{ $fixedSigners['check']['label'] }}</td><td style="{{ $cell }}"></td><td style="{{ $cell }}">{{ $fixedSigners['final']['label'] }}</td></tr>
    <tr><td style="height:48px"></td><td></td><td></td></tr>
    <tr>
        <td style="{{ $cell }}"><div style="{{ $name }}">{{ $fixedSigners['check']['name'] }}</div><div style="{{ $role }}">{{ $fixedSigners['check']['role'] }}</div></td>
        <td style="{{ $cell }}"></td>
        <td style="{{ $cell }}"><div style="{{ $name }}">{{ $fixedSigners['final']['name'] }}</div><div style="{{ $role }}">{{ $fixedSigners['final']['role'] }}</div></td>
    </tr>
</table>
