@php
    $fmt = fn ($v) => number_format((float) $v, 2, ',', ' ');
    $fiscal = $s['fiscal_currency'];
    $contract = $s['contract_currency'];
    $lines = array_filter($s['lines'], fn ($l) => ($l['kind'] ?? '') !== 'summary' && (float) $l['amount'] != 0.0);
    $salary = array_filter($lines, fn ($l) => $l['kind'] !== 'tax_employer' && in_array($l['type'], ['earning', 'deduction'], true));
    $employer = array_filter($lines, fn ($l) => $l['kind'] === 'tax_employer');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Simulation de salaire') }}</title>
    <style>
        @@page { margin: 14mm 14mm 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; line-height: 1.4; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        h1 { font-size: 15pt; margin: 14px 0 2px; }
        h2 { font-size: 9.5pt; margin: 14px 0 4px; color: #2a6496; }
        .co-name { font-size: 11pt; font-weight: bold; margin: 0; }
        .muted { color: #555; font-size: 8pt; margin: 2px 0 0; }
        .kv td { padding: 2px 0; }
        .kv .k { color: #555; width: 38%; }
        .key td { border: 1px solid #c5dcec; padding: 8px 10px; }
        .key .label { font-size: 7.5pt; color: #555; }
        .key .value { font-size: 12.5pt; font-weight: bold; }
        .key .main { background: #e8f2fa; }
        .grid th { background: #e8f2fa; font-size: 8pt; padding: 5px; text-align: left; }
        .grid th.num { text-align: right; }
        .grid td { padding: 4px 5px; border-bottom: 1px solid #eef3f7; }
        .grid .total td { font-weight: bold; background: #f3f8fc; }
        .foot { margin-top: 16px; padding-top: 6px; border-top: 1px solid #c5dcec; font-size: 7.5pt; color: #555; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td>
                <p class="co-name">{{ $s['company']['name'] }}</p>
                @if($s['company']['address'])<p class="muted">{{ $s['company']['address'] }}</p>@endif
            </td>
            <td class="num"><p class="muted">{{ __('Établie le') }} {{ $s['issued_at'] }}</p></td>
        </tr>
    </table>

    <h1>{{ __('Simulation de salaire') }}</h1>
    <p class="muted">{{ __('Pour un mois complet, sur la base de la paie de :period.', ['period' => $s['period_label']]) }}</p>

    <h2>{{ __('Hypothèses') }}</h2>
    <table class="kv">
        @if($s['candidate_name'])<tr><td class="k">{{ __('Nom') }}</td><td><strong>{{ $s['candidate_name'] }}</strong></td></tr>@endif
        @if($s['job_title'])<tr><td class="k">{{ __('Poste') }}</td><td>{{ $s['job_title'] }}</td></tr>@endif
        <tr><td class="k">{{ __('Personnes à charge') }}</td><td>{{ $s['dependents'] }}</td></tr>
        @if($s['seniority_years'] > 0)<tr><td class="k">{{ __('Ancienneté') }}</td><td>{{ str_replace('.', ',', (string) $s['seniority_years']) }} {{ __('an(s)') }}</td></tr>@endif
        @if($s['is_expatriate'])<tr><td class="k">{{ __('Statut') }}</td><td>{{ __('Personnel expatrié') }}</td></tr>@endif
        @if($contract !== $fiscal)<tr><td class="k">{{ __('Taux de change') }}</td><td>1 {{ $contract }} = {{ $fmt($s['exchange_rate']) }} {{ $fiscal }}</td></tr>@endif
    </table>

    <table class="key" style="margin-top:12px;">
        <tr>
            <td><div class="label">{{ __('Salaire de base') }}</div><div class="value">{{ $fmt($s['base_salary']) }} {{ $contract }}</div></td>
            <td><div class="label">{{ __('Salaire brut') }}</div><div class="value">{{ $fmt($s['gross_contract']) }} {{ $contract }}</div></td>
            <td class="main"><div class="label">{{ __('Net à payer') }}</div><div class="value">{{ $fmt($s['net_payment']) }} {{ $contract }}</div></td>
        </tr>
    </table>

    <h2>{{ __('Détail du salaire') }} ({{ $fiscal }})</h2>
    <table class="grid">
        <thead><tr><th>{{ __('Rubrique') }}</th><th class="num">{{ __('Gain') }}</th><th class="num">{{ __('Retenue') }}</th></tr></thead>
        <tbody>
            @foreach($salary as $line)
                <tr>
                    <td>{{ $line['label'] }}</td>
                    <td class="num">{{ $line['type'] === 'earning' ? $fmt($line['amount']) : '' }}</td>
                    <td class="num">{{ $line['type'] === 'deduction' ? $fmt($line['amount']) : '' }}</td>
                </tr>
            @endforeach
            <tr class="total"><td>{{ __('Net') }}</td><td class="num" colspan="2">{{ $fmt($s['summary']['net']) }}</td></tr>
        </tbody>
    </table>

    @if($s['show_employer_cost'])
        <h2>{{ __('Coût pour l\'employeur') }} ({{ $fiscal }})</h2>
        <table class="grid">
            <tbody>
                <tr><td>{{ __('Salaire brut') }}</td><td class="num">{{ $fmt($s['summary']['gross']) }}</td></tr>
                @foreach($employer as $line)
                    <tr><td>{{ $line['label'] }}</td><td class="num">{{ $fmt($line['amount']) }}</td></tr>
                @endforeach
                <tr class="total"><td>{{ __('Coût total mensuel') }}</td><td class="num">{{ $fmt($s['employer_cost']) }}</td></tr>
            </tbody>
        </table>
    @endif

    <div class="foot">
        {{ __('Document indicatif, sans valeur contractuelle : les montants définitifs sont ceux du contrat et des bulletins de paie.') }}
        @foreach($s['notes'] as $note)<br>{{ $note }}@endforeach
    </div>
</body>
</html>
