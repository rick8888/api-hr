<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $payslip['code'] ?? 'Payslip' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111; }
        h1 { font-size: 18px; margin: 0 0 8px; }
        h2 { font-size: 14px; margin: 18px 0 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; }
        th { background: #f5f5f5; }
        .meta td { border: none; padding: 3px 0; }
        .right { text-align: right; }
        .net { font-size: 16px; font-weight: bold; margin-top: 16px; }
    </style>
</head>
<body>
    <h1>{{ __('Fiche de paie') }} {{ $payslip['code'] ?? '' }}</h1>
    <table class="meta">
        <tr>
            <td><strong>{{ __('Période :') }}</strong> {{ $payslip['period_label'] ?? '—' }}</td>
            <td><strong>{{ __('Statut :') }}</strong> {{ $payslip['status'] ?? '—' }}</td>
        </tr>
        <tr>
            <td><strong>{{ __('Salarié :') }}</strong> {{ $payslip['employee']['name'] ?? '—' }}</td>
            <td><strong>{{ __('Département :') }}</strong> {{ $payslip['employee']['department'] ?? '—' }}</td>
        </tr>
        <tr>
            <td><strong>{{ __('Poste :') }}</strong> {{ $payslip['employee']['designation'] ?? '—' }}</td>
            <td><strong>{{ __('Devise :') }}</strong> {{ $payslip['currency'] ?? 'USD' }}</td>
        </tr>
    </table>

    <h2>{{ __('Gains') }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ __('Libellé') }}</th>
                <th class="right">{{ __('Montant') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse(($payslip['earnings'] ?? []) as $line)
                <tr>
                    <td>{{ $line['label'] }}</td>
                    <td class="right">{{ number_format((float) $line['amount'], 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td>{{ __('Salaire de base') }}</td>
                    <td class="right">{{ number_format((float) ($payslip['basic_salary'] ?? 0), 2) }}</td>
                </tr>
                <tr>
                    <td>{{ __('Primes et avantages') }}</td>
                    <td class="right">{{ number_format((float) ($payslip['allowances'] ?? 0), 2) }}</td>
                </tr>
            @endforelse
            <tr>
                <td><strong>{{ __('Total des gains') }}</strong></td>
                <td class="right"><strong>{{ number_format((float) ($payslip['total_earnings'] ?? 0), 2) }}</strong></td>
            </tr>
        </tbody>
    </table>

    <h2>{{ __('Retenues') }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ __('Libellé') }}</th>
                <th class="right">{{ __('Montant') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse(($payslip['deduction_details'] ?? []) as $line)
                <tr>
                    <td>{{ $line['label'] }}</td>
                    <td class="right">{{ number_format((float) $line['amount'], 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="2">{{ __('Aucun détail') }}</td>
                </tr>
            @endforelse
            <tr>
                <td><strong>{{ __('Total des retenues') }}</strong></td>
                <td class="right"><strong>{{ number_format((float) ($payslip['deductions'] ?? 0), 2) }}</strong></td>
            </tr>
        </tbody>
    </table>

    <p class="net">{{ __('Salaire net :') }} {{ number_format((float) ($payslip['net_salary'] ?? 0), 2) }} {{ $payslip['currency'] ?? '' }}</p>
</body>
</html>
