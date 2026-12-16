<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Solde de tout compte') }} — {{ $s['employee']['name'] }}</title>
    <style>
        @@page { margin: 14mm 14mm 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; line-height: 1.4; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        h1 { font-size: 15pt; margin: 0 0 2px; letter-spacing: .5px; }
        .sub { color: #555; font-size: 8pt; margin: 0 0 14px; }
        .head td { padding: 0; }
        .co-name { font-size: 11pt; font-weight: bold; margin: 0 0 2px; }
        .muted { color: #555; font-size: 8pt; }
        .card { border: 1px solid #c5dcec; padding: 8px 10px; margin-bottom: 12px; }
        .card-title { font-size: 8pt; font-weight: bold; text-transform: uppercase; color: #2a6496; margin: 0 0 6px; }
        .kv td { padding: 2px 0; }
        .kv .k { color: #555; width: 45%; }
        .lines th { background: #e8f2fa; font-size: 8pt; text-align: left; padding: 5px 6px; border-bottom: 1px solid #c5dcec; }
        .lines td { padding: 6px; border-bottom: 1px solid #eef3f7; }
        .lines .total td { font-weight: bold; background: #d7ebf8; border-top: 1px solid #7eb3d9; }
        .note { font-size: 7.5pt; color: #444; margin: 6px 0 0; }
        .ack { margin-top: 16px; font-size: 8.5pt; }
        .sign td { width: 50%; padding: 8px 6px 0; }
        .sign .box { border: 1px solid #bbb; height: 70px; margin-top: 4px; }
        .foot { margin-top: 18px; padding-top: 6px; border-top: 1px solid #c5dcec; font-size: 6.5pt; color: #666; }
        .watermark {
            position: fixed; top: 38%; left: 0; right: 0; text-align: center;
            font-size: 70pt; color: rgba(200, 30, 30, .12); transform: rotate(-30deg); font-weight: bold;
        }
    </style>
</head>
<body>
    @if($s['watermark'])
        <div class="watermark">{{ $s['watermark'] }}</div>
    @endif

    <table class="head">
        <tr>
            <td style="width:60%;">
                <p class="co-name">{{ $s['company']['name'] }}</p>
                @if($s['company']['address'])<p class="muted" style="margin:0;">{{ $s['company']['address'] }}</p>@endif
                <p class="muted" style="margin:2px 0 0;">
                    @if($s['company']['tax_id'])NIF : {{ $s['company']['tax_id'] }}@endif
                    @if($s['company']['registration']) · RCCM : {{ $s['company']['registration'] }}@endif
                    @if($s['company']['cnss']) · {{ __('N° CNSS') }} : {{ $s['company']['cnss'] }}@endif
                </p>
            </td>
            <td class="num" style="width:40%;">
                <p class="muted" style="margin:0;">{{ __('Établie le') }} {{ $s['issued_at'] }}</p>
                @if($s['validated_at'])<p class="muted" style="margin:0;">{{ __('Validé le') }} {{ $s['validated_at'] }}</p>@endif
            </td>
        </tr>
    </table>

    <div style="margin-top:16px;">
        <h1>{{ __('DÉCOMPTE FINAL — SOLDE DE TOUT COMPTE') }}</h1>
        <p class="sub">{{ __('Sommes dues au titre de la rupture du contrat de travail') }}</p>
    </div>

    <table>
        <tr>
            <td style="width:50%; padding-right:6px;">
                <div class="card">
                    <p class="card-title">{{ __('Salarié') }}</p>
                    <table class="kv">
                        <tr><td class="k">{{ __('Nom') }}</td><td><strong>{{ $s['employee']['name'] }}</strong></td></tr>
                        <tr><td class="k">{{ __('Matricule') }}</td><td>{{ $s['employee']['matricule'] }}</td></tr>
                        <tr><td class="k">{{ __('Emploi') }}</td><td>{{ $s['employee']['job_title'] ?: '—' }}</td></tr>
                        @if($s['employee']['ssn'])<tr><td class="k">{{ __('N° de sécurité sociale') }}</td><td>{{ $s['employee']['ssn'] }}</td></tr>@endif
                    </table>
                </div>
            </td>
            <td style="width:50%; padding-left:6px;">
                <div class="card">
                    <p class="card-title">{{ __('Contrat') }}</p>
                    <table class="kv">
                        <tr><td class="k">{{ __('Entrée') }}</td><td>{{ $s['employee']['hired_at'] }}</td></tr>
                        <tr><td class="k">{{ __('Sortie') }}</td><td>{{ $s['termination_date'] }}</td></tr>
                        <tr><td class="k">{{ __('Motif') }}</td><td>{{ $s['reason'] }}</td></tr>
                        <tr><td class="k">{{ __('Ancienneté') }}</td><td>{{ $s['seniority'] }}</td></tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <div class="card">
        <p class="card-title">{{ __('Base de calcul') }}</p>
        <table class="kv">
            <tr><td class="k">{{ __('Salaire mensuel de référence') }} @if($s['reference_source'])<span class="muted">({{ $s['reference_source'] }})</span>@endif</td><td class="num">{{ $s['reference_salary'] }}</td></tr>
            <tr><td class="k">{{ __('Taux journalier') }}</td><td class="num">{{ $s['daily_rate'] }}</td></tr>
        </table>
    </div>

    <table class="lines">
        <thead>
            <tr>
                <th style="width:45%;">{{ __('Élément') }}</th>
                <th>{{ __('Base') }}</th>
                <th class="num" style="width:22%;">{{ __('Montant brut') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($s['rows'] as $row)
                <tr>
                    <td>{{ $row['label'] }}</td>
                    <td class="muted">{{ $row['basis'] }}</td>
                    <td class="num">{{ $row['amount'] }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="muted">{{ __('Aucune indemnité de rupture due.') }}</td></tr>
            @endforelse
            <tr class="total">
                <td colspan="2">{{ __('Total des indemnités (brut)') }}</td>
                <td class="num">{{ $s['total_gross'] }}</td>
            </tr>
        </tbody>
    </table>
    <p class="note">
        {{ __('Ces montants sont intégrés au bulletin de paie de :period, qui supporte les cotisations sociales et l\'impôt correspondants.', ['period' => $s['payroll_period']]) }}
    </p>

    @if($s['exit_payroll'])
        <div class="card" style="margin-top:12px;">
            <p class="card-title">{{ __('Bulletin de sortie') }} ({{ $s['payroll_period'] }})</p>
            <table class="kv">
                <tr><td class="k">{{ __('Salaire brut du mois (indemnités comprises)') }}</td><td class="num">{{ $s['exit_payroll']['gross'] }}</td></tr>
                <tr><td class="k">{{ __('Retenues') }}</td><td class="num">{{ $s['exit_payroll']['deductions'] }}</td></tr>
                <tr><td class="k"><strong>{{ __('Net à payer') }}</strong></td><td class="num"><strong>{{ $s['exit_payroll']['net'] }}</strong></td></tr>
                @if($s['exit_payroll']['net_payment'])
                    <tr><td class="k"><strong>{{ __('Net versé') }}</strong></td><td class="num"><strong>{{ $s['exit_payroll']['net_payment'] }}</strong></td></tr>
                @endif
            </table>
        </div>
    @endif

    <p class="ack">
        {!! __('Je soussigné(e) :employee reconnais avoir reçu de :company les sommes détaillées ci-dessus en paiement des salaires, indemnités et accessoires dus au titre de l\'exécution et de la rupture de mon contrat de travail.', ['employee' => '<strong>'.e($s['employee']['name']).'</strong>', 'company' => '<strong>'.e($s['company']['name']).'</strong>']) !!}
    </p>

    <table class="sign">
        <tr>
            <td>
                {{ __('Pour l\'employeur') }}<br><span class="muted">{{ __('Nom, qualité, cachet') }}</span>
                <div class="box"></div>
            </td>
            <td>
                {{ __('Le salarié') }}<br><span class="muted">{{ __('Mention manuscrite « Pour solde de tout compte », date') }}</span>
                <div class="box"></div>
            </td>
        </tr>
    </table>

    <p class="foot">
        {{ __('Fait à :city, le …………………, en deux exemplaires.', ['city' => $s['company']['city'] ?: '…………………']) }}
        @if($s['rules_note'])<br>{{ __('Règles appliquées :') }} {{ $s['rules_note'] }}@endif
    </p>
</body>
</html>
