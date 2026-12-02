{{--  resources\views\emails\finance\ntb_mapping_report.blade.php  --}}

<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        @font-face {
            font-family: 'Sniglet';
            font-style: normal;
            font-weight: 400;
            src: url('{{ url('fonts/sniglet/Sniglet-Regular.ttf') }}') format('truetype');
        }
    </style>
</head>

@php
    $font      = "font-family:'Sniglet', 'Segoe UI', Arial, sans-serif; font-weight:400;";
    $fmtDate   = fn ($d) => \Carbon\Carbon::parse($d)->format('d M Y');
    $short     = fn ($d) => \Carbon\Carbon::parse($d)->format('D d M');
    $segName   = fn ($c) => \App\Services\Reports\NtbMappingService::SEGMENT_NAMES[$c] ?? '—';
    $issueText = \App\Services\Reports\NtbMappingService::ISSUES;

    $t       = $report['totals'];
    $counts  = $report['issueCounts'];
    $week    = $report['week'];
    $shown   = $week->take($topLimit);
    $pct     = fn ($p, $o) => $o > 0 ? round($p / $o * 100) . '%' : '—';

    $tiles = [
        ['label' => 'Opened, last 7 days', 'value' => number_format($t['week']['opened']), 'sub' => $short($report['weekStart']) . ' – ' . $short($report['asOf']),
         'fg' => '#005B82', 'bg' => '#E8F4FB', 'border' => '#B3D9ED'],
        ['label' => 'With problems, last 7 days', 'value' => number_format($t['week']['problems']), 'sub' => $pct($t['week']['problems'], $t['week']['opened']) . ' of accounts opened',
         'fg' => '#9a3412', 'bg' => '#FFF1E6', 'border' => '#FBC9A4'],
        ['label' => 'Opened, MTD', 'value' => number_format($t['mtd']['opened']), 'sub' => 'from ' . $fmtDate($report['mtdStart']),
         'fg' => '#4a6a1a', 'bg' => '#F4FAD4', 'border' => '#D0E06B'],
        ['label' => 'With problems, MTD', 'value' => number_format($t['mtd']['problems']), 'sub' => $pct($t['mtd']['problems'], $t['mtd']['opened']) . ' of accounts opened',
         'fg' => '#9a3412', 'bg' => '#FFF1E6', 'border' => '#FBC9A4'],
    ];

    $th = $font . 'padding:7px 8px; font-size:10.5px; text-transform:uppercase; letter-spacing:0.4px; color:#ffffff; background:#005B82; white-space:nowrap;';
    $td = $font . 'padding:6px 8px; font-size:12px; border-bottom:1px solid #EDEDED; vertical-align:top;';
    $section = fn ($title, $note) => '<div style="margin:0 0 10px; padding-bottom:8px; border-bottom:2px solid #E0E0E0;">'
        . '<span style="display:inline-block; width:5px; height:16px; background:#BED600; border-radius:3px; vertical-align:middle; margin-right:8px;"></span>'
        . '<span style="' . $font . ' font-size:16px; color:#005B82;">' . e($title) . '</span>'
        . '<span style="' . $font . ' font-size:11.5px; color:#979797;"> — ' . e($note) . '</span></div>';
@endphp

<body style="margin:0; padding:0; background:#EDEDED; {{ $font }} color:#2a2a2a;">
<div style="max-width:1000px; margin:0 auto; padding:16px 10px;">
    <div style="background:#ffffff; border-radius:12px; overflow:hidden; border:1px solid #E0E0E0;">

        {{-- HEADER --}}
        <table width="100%" cellpadding="0" cellspacing="0" bgcolor="#005B82" style="width:100%; background:#005B82;">
            <tr>
                <td style="padding:18px 22px 16px; background:#005B82;" bgcolor="#005B82">
                    <div style="{{ $font }} font-size:21px; color:#ffffff; margin:0 0 4px;">NTB Account Mapping Check</div>
                    <div style="{{ $font }} font-size:12px; color:#ccecf7;">New accounts with a missing or wrong RM, MIS code or segment — Finance Analytics</div>
                    <div style="margin-top:10px;">
                        <span style="{{ $font }} display:inline-block; padding:4px 10px; border-radius:999px; background:rgba(255,255,255,0.16); border:1px solid rgba(255,255,255,0.28); font-size:11.5px; color:#ffffff;">
                            Last 7 days <span style="color:#BED600;">{{ $short($report['weekStart']) }} – {{ $fmtDate($report['asOf']) }}</span>
                            &nbsp;·&nbsp; MTD from <span style="color:#BED600;">{{ $fmtDate($report['mtdStart']) }}</span>
                        </span>
                    </div>
                </td>
            </tr>
        </table>

        <div style="padding:16px 22px 18px;">

            {{-- KPI STRIP --}}
            <table width="100%" cellpadding="0" cellspacing="0" style="width:100%; margin:0 0 18px;">
                <tr>
                    @foreach ($tiles as $tile)
                        <td width="25%" style="padding:0 {{ $loop->last ? 0 : 4 }}px 0 {{ $loop->first ? 0 : 4 }}px; vertical-align:top;">
                            <div style="background:{{ $tile['bg'] }}; border:1px solid {{ $tile['border'] }}; border-radius:10px; padding:10px;">
                                <div style="{{ $font }} font-size:9.5px; text-transform:uppercase; letter-spacing:0.5px; color:{{ $tile['fg'] }}; margin-bottom:4px;">{{ $tile['label'] }}</div>
                                <div style="{{ $font }} font-size:22px; color:{{ $tile['fg'] }}; line-height:1.15;">{{ $tile['value'] }}</div>
                                <div style="{{ $font }} font-size:10.5px; color:{{ $tile['fg'] }}; opacity:0.75; margin-top:2px;">{{ $tile['sub'] }}</div>
                            </div>
                        </td>
                    @endforeach
                </tr>
            </table>

            {{-- ISSUE SUMMARY --}}
            {!! $section('Problems by type', 'an account can have more than one') !!}
            <table width="100%" cellpadding="0" cellspacing="0" style="width:100%; border-collapse:collapse; margin:0 0 20px;">
                <tr>
                    <th style="{{ $th }} text-align:left;">Issue</th>
                    <th style="{{ $th }} text-align:right;">Last 7 days</th>
                    <th style="{{ $th }} text-align:right;">MTD</th>
                </tr>
                @foreach ($issueText as $key => $label)
                    @continue($counts['week'][$key] === 0 && $counts['mtd'][$key] === 0)
                    <tr style="background:{{ $loop->even ? '#FAFAFA' : '#ffffff' }};">
                        <td style="{{ $td }}">{{ $label }}</td>
                        <td style="{{ $td }} text-align:right; font-size:13px; color:{{ $counts['week'][$key] > 0 ? '#9a3412' : '#979797' }};">{{ number_format($counts['week'][$key]) }}</td>
                        <td style="{{ $td }} text-align:right; font-size:13px; color:{{ $counts['mtd'][$key] > 0 ? '#9a3412' : '#979797' }};">{{ number_format($counts['mtd'][$key]) }}</td>
                    </tr>
                @endforeach
                @if ($t['mtd']['problems'] === 0 && $t['week']['problems'] === 0)
                    <tr><td colspan="3" style="{{ $td }} color:#4a6a1a; background:#F4FAD4;">Every account opened in both periods is mapped correctly.</td></tr>
                @endif
            </table>

            {{-- PROBLEM ACCOUNTS (LAST 7 DAYS) --}}
            {!! $section('Problem accounts, last 7 days', $week->count() > $topLimit
                ? "first {$topLimit} of {$week->count()}; full list (and MTD) in the attachment"
                : 'MTD list in the attachment') !!}

            @if ($week->isEmpty())
                <div style="{{ $font }} font-size:12.5px; color:#646464; padding:12px; background:#F5F5F5; border-radius:8px;">
                    No problem accounts opened in the last 7 days.
                </div>
            @else
                <table width="100%" cellpadding="0" cellspacing="0" style="width:100%; border-collapse:collapse;">
                    <tr>
                        <th style="{{ $th }} text-align:left;">Opened</th>
                        <th style="{{ $th }} text-align:left;">Customer</th>
                        <th style="{{ $th }} text-align:left;">Branch</th>
                        <th style="{{ $th }} text-align:left;">Segment<br><span style="opacity:0.8;">account / customer</span></th>
                        <th style="{{ $th }} text-align:left;">RM</th>
                        <th style="{{ $th }} text-align:left;">Issues</th>
                    </tr>
                    @foreach ($shown as $a)
                        <tr style="background:{{ $loop->even ? '#FAFAFA' : '#ffffff' }};">
                            <td style="{{ $td }} white-space:nowrap;">{{ $short($a->date_opened) }}</td>
                            <td style="{{ $td }}">
                                {{ $a->customer_name ?: '—' }}
                                @if ($a->customer_type === 'NTB')<span style="font-size:10px; color:#005B82; background:#E8F4FB; border-radius:4px; padding:0 4px;">NTB</span>@endif
                                <br><span style="font-size:10.5px; color:#979797;">CIF {{ $a->cif ?? '—' }} · {{ $a->account_no }}</span>
                            </td>
                            <td style="{{ $td }}">{{ $a->branch }}</td>
                            <td style="{{ $td }}">
                                {{ $segName($a->account_segment) }} / {{ $segName($a->customer_segment) }}
                                <br><span style="font-size:10.5px; color:#979797;">{{ $a->subsegment ?? 'no MIS code' }}</span>
                            </td>
                            <td style="{{ $td }}">
                                {{ $a->rm_code ?? '—' }}
                                @if ($a->rm_name)<br><span style="font-size:10.5px; color:#979797;">{{ $a->rm_name }}{{ $a->rm_segment ? ' · ' . $a->rm_segment : '' }}</span>@endif
                            </td>
                            <td style="{{ $td }} color:#9a3412;">
                                @foreach ($a->issues as $key)
                                    <span style="display:inline-block; margin:0 0 2px; padding:1px 6px; background:#FFF1E6; border-radius:4px; font-size:11px;">{{ $issueText[$key] }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </table>
            @endif

            <div style="{{ $font }} font-size:11px; color:#646464; margin-top:16px; padding:10px 12px; background:#f9fbe8; border-left:4px solid #BED600; border-radius:8px; line-height:1.55;">
                NTB = the customer's first account was opened in this report's window. Customer segment uses all of the customer's accounts
                (Corporate over Commercial over Consumer) plus the manual CIF reclassifications. RM = account officer (acc_ofcr) on the account.
            </div>
        </div>

        <div style="{{ $font }} padding:10px 22px; font-size:11px; color:#979797; background:#EDEDED; border-top:1px solid #E0E0E0;">
            Ecobank — Automated Finance Report · NTB Account Mapping
        </div>
    </div>
</div>
</body>
</html>
