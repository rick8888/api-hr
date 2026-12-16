@php
    $fmt = fn ($v) => number_format((float) $v, 2, ',', ' ');
    $eCodes = $c['employee_tax_codes'];
    $rCodes = $c['employer_tax_codes'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Attestation de rémunérations :year', ['year' => $c['year']]) }} — {{ $c['employee']['name'] }}</title>
    <style>
        @@page { margin: 12mm 10mm 14mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #111; line-height: 1.35; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        h1 { font-size: 13pt; margin: 0 0 2px; letter-spacing: .4px; }
        .sub { color: #555; font-size: 7.5pt; margin: 0 0 10px; }
        .co-name { font-size: 10.5pt; font-weight: bold; margin: 0 0 2px; }
        .muted { color: #555; font-size: 7.5pt; }
        .card { border: 1px solid #c5dcec; padding: 6px 8px; margin-bottom: 10px; }
        .card-title { font-size: 7.5pt; font-weight: bold; text-transform: uppercase; color: #2a6496; margin: 0 0 4px; }
        .kv td { padding: 1px 0; }
        .kv .k { color: #555; width: 38%; }
        .grid th { background: #e8f2fa; font-size: 6.8pt; padding: 4px 3px; border-bottom: 1px solid #c5dcec; text-align: right; }
        .grid th:first-child { text-align: left; }
        .grid td { padding: 3px; border-bottom: 1px solid #eef3f7; font-size: 7.2pt; }
        .grid .total td { font-weight: bold; background: #d7ebf8; border-top: 1px solid #7eb3d9; }
        .note { font-size: 6.8pt; color: #444; margin: 6px 0 0; }
        .sign { margin-top: 14px; width: 50%; margin-left: 50%; }
        .sign .box { border: 1px solid #bbb; height: 60px; margin-top: 4px; }
        .foot { margin-top: 14px; padding-top: 5px; border-top: 1px solid #c5dcec; font-size: 6.3pt; color: #666; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width:60%;">
                <p class="co-name">{{ $c['company']['name'] }}</p>
                @if($c['company']['address'])<p class="muted" style="margin:0;">{{ $c['company']['address'] }}</p>@endif
                <p class="muted" style="margin:2px 0 0;">
                    @if($c['company']['tax_id'])NIF : {{ $c['company']['tax_id'] }}@endif
                    @if($c['company']['registration']) · RCCM : {{ $c['company']['registration'] }}@endif
                    @if($c['company']['cnss']) · {{ __('N° CNSS') }} : {{ $c['company']['cnss'] }}@endif
                </p>
            </td>
            <td class="num" style="width:40%;"><p class="muted" style="margin:0;">Établie le {{ $c['issued_at'] }}</p></td>
        </tr>
    </table>

    <div style="margin-top:12px;">
        <h1>{{ __('ATTESTATION ANNUELLE DE RÉMUNÉRATIONS ET DE RETENUES') }} — {{ $c['year'] }}</h1>
        <p class="sub">{{ __('Sommes versées et retenues opérées au titre de l\'année :year (bulletins validés ou payés) — montants en :currency', ['year' => $c['year'], 'currency' => $c['currency']]) }}</p>
        @if($c['provisional_until'])<p class="sub"><strong>{{ __('Situation provisoire : année en cours, arrêtée à la paie de :month.', ['month' => $c['provisional_until']]) }}</strong></p>@endif
    </div>

    <div class="card">
        <p class="card-title">{{ __('Salarié') }}</p>
        <table class="kv">
            <tr><td class="k">{{ __('Nom et prénom') }}</td><td><strong>{{ $c['employee']['name'] }}</strong></td></tr>
            <tr><td class="k">{{ __('Matricule') }}</td><td>{{ $c['employee']['matricule'] }}</td></tr>
            @if($c['employee']['job_title'])<tr><td class="k">{{ __('Fonction') }}</td><td>{{ $c['employee']['job_title'] }}</td></tr>@endif
            @if($c['employee']['tax_number'])<tr><td class="k">{{ __('N° d\'identification fiscale') }}</td><td>{{ $c['employee']['tax_number'] }}</td></tr>@endif
            @if($c['employee']['ssn'])<tr><td class="k">{{ __('N° de sécurité sociale') }}</td><td>{{ $c['employee']['ssn'] }}</td></tr>@endif
            <tr><td class="k">{{ __('Date d\'entrée') }}</td><td>{{ $c['employee']['hired_at'] }}@if($c['employee']['terminated_at']) — {{ __('sortie le') }} {{ $c['employee']['terminated_at'] }}@endif</td></tr>
        </table>
    </div>

    <table class="grid">
        <thead>
            <tr>
                <th>{{ __('Mois') }}</th>
                <th>{{ __('Brut') }}</th>
                <th>{{ __('Imposable') }}</th>
                @foreach($eCodes as $code)<th>{{ $code['label'] }}</th>@endforeach
                <th>{{ __('Net') }}</th>
                @foreach($rCodes as $code)<th>{{ $code['label'] }} {{ __('(empl.)') }}</th>@endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($c['months'] as $m)
                <tr>
                    <td>{{ $m['label'] }}</td>
                    <td class="num">{{ $fmt($m['gross']) }}</td>
                    <td class="num">{{ $fmt($m['taxable']) }}</td>
                    @foreach($eCodes as $code)<td class="num">{{ $fmt($m['employee_taxes'][$code['code']] ?? 0) }}</td>@endforeach
                    <td class="num">{{ $fmt($m['net']) }}</td>
                    @foreach($rCodes as $code)<td class="num">{{ $fmt($m['employer_taxes'][$code['code']] ?? 0) }}</td>@endforeach
                </tr>
            @endforeach
            <tr class="total">
                <td>{{ __('Total') }} {{ $c['year'] }}</td>
                <td class="num">{{ $fmt($c['totals']['gross']) }}</td>
                <td class="num">{{ $fmt($c['totals']['taxable']) }}</td>
                @foreach($eCodes as $code)<td class="num">{{ $fmt($c['totals']['employee_taxes'][$code['code']] ?? 0) }}</td>@endforeach
                <td class="num">{{ $fmt($c['totals']['net']) }}</td>
                @foreach($rCodes as $code)<td class="num">{{ $fmt($c['totals']['employer_taxes'][$code['code']] ?? 0) }}</td>@endforeach
            </tr>
        </tbody>
    </table>

    <p class="note">
        {{ __('Total des retenues salariales :') }} <strong>{{ $fmt($c['totals']['employee_charges']) }} {{ $c['currency'] }}</strong>
        · {{ __('Total des charges patronales :') }} <strong>{{ $fmt($c['totals']['employer_charges']) }} {{ $c['currency'] }}</strong>.
        {{ __('Les rappels et régularisations sont rattachés au mois de leur versement.') }}
    </p>

    <div class="sign">
        <p style="margin:0;">{{ __('Cachet et signature de l\'employeur') }}</p>
        <div class="box"></div>
    </div>

    <p class="foot">
        {{ __('Document établi à partir des bulletins de paie enregistrés. [À VALIDER] Ce récapitulatif ne remplace pas le formulaire officiel de déclaration annuelle (DGI / CNSS) dont le modèle doit être confirmé avec l\'administration.') }}
    </p>
</body>
</html>
