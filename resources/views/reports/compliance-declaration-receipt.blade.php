<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #1f2937; font-size: 11px; line-height: 1.5; }
        h1 { color: #111827; font-size: 22px; margin: 0; }
        h2 { color: #374151; font-size: 13px; margin: 22px 0 8px; }
        .brand { color: #2563eb; font-size: 12px; font-weight: bold; letter-spacing: 1px; }
        .header { border-bottom: 2px solid #2563eb; margin-bottom: 22px; padding-bottom: 14px; }
        .muted { color: #6b7280; }
        .reference { color: #1d4ed8; font-size: 14px; font-weight: bold; }
        .summary { background: #f3f4f6; border-radius: 6px; padding: 12px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
        th { background: #f3f4f6; }
        .number { text-align: right; white-space: nowrap; }
        .notice { border-top: 1px solid #d1d5db; color: #6b7280; font-size: 9px; margin-top: 28px; padding-top: 10px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="brand">BravoRH</div>
        <h1>Reçu de suivi de déclaration</h1>
        <div class="muted">Document généré le {{ $generatedAt->locale('fr')->translatedFormat('d F Y à H:i') }}</div>
    </div>

    <div class="summary">
        <div class="reference">{{ $obligation['code'] }} — {{ $report['period'] }}</div>
        <strong>{{ $obligation['name'] }}</strong><br>
        Entreprise : {{ $report['company']['name'] }}
        @if($report['company']['country'])
            — {{ $report['company']['country'] }}
        @endif
        <br>
        Organisme : {{ $obligation['authority'] ?: 'Non renseigné' }}<br>
        Période de référence : {{ $obligation['reference_period_label'] }}<br>
        Échéance : {{ \Carbon\Carbon::parse($obligation['due_date'])->locale('fr')->translatedFormat('d F Y') }}
    </div>

    <h2>État du dépôt</h2>
    <table>
        <tbody>
            <tr>
                <th>Statut</th>
                <td>{{ ['draft' => 'À préparer', 'generated' => 'Prête à déposer', 'submitted' => 'Soumise', 'accepted' => 'Acceptée', 'rejected' => 'Rejetée'][$obligation['filing']['status']] ?? $obligation['filing']['status'] }}</td>
                <th>Référence de l’organisme</th>
                <td>{{ $obligation['filing']['external_reference'] ?: '—' }}</td>
            </tr>
            <tr>
                <th>Date de dépôt</th>
                <td>{{ $obligation['filing']['submitted_at'] ? \Carbon\Carbon::parse($obligation['filing']['submitted_at'])->locale('fr')->translatedFormat('d F Y à H:i') : '—' }}</td>
                <th>Déposé par</th>
                <td>{{ $obligation['filing']['submitted_by'] ?: '—' }}</td>
            </tr>
            @if($obligation['filing']['status'] === 'rejected')
                <tr>
                    <th>Motif du rejet</th>
                    <td colspan="3">{{ $obligation['filing']['rejection_reason'] ?: '—' }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <h2>Montants déclarés estimés et paiements enregistrés</h2>
    <table>
        <thead>
            <tr>
                <th>Devise</th>
                <th class="number">Part salariale</th>
                <th class="number">Part patronale</th>
                <th class="number">Montant estimé</th>
                <th class="number">Payé</th>
                <th class="number">Solde</th>
            </tr>
        </thead>
        <tbody>
            @forelse($obligation['amounts'] as $amount)
                <tr>
                    <td>{{ $amount['currency'] }}</td>
                    <td class="number">{{ number_format($amount['employee'], 2, ',', ' ') }}</td>
                    <td class="number">{{ number_format($amount['employer'], 2, ',', ' ') }}</td>
                    <td class="number">{{ $amount['is_complete'] ? number_format($amount['total'], 2, ',', ' ') : 'À confirmer' }}</td>
                    <td class="number">{{ number_format($amount['paid'], 2, ',', ' ') }}</td>
                    <td class="number">{{ $amount['is_complete'] ? number_format($amount['remaining'], 2, ',', ' ') : 'À confirmer' }}</td>
                </tr>
                @if(! empty($amount['missing_payroll_periods']) || ! empty($amount['missing_employer_codes']))
                    <tr>
                        <td colspan="6" class="muted">
                            @if(! empty($amount['missing_payroll_periods']))
                                Bulletins manquants : {{ implode(', ', $amount['missing_payroll_periods']) }}.
                            @endif
                            @if(! empty($amount['missing_employer_codes']))
                                Part patronale manquante pour : {{ implode(', ', $amount['missing_employer_codes']) }}.
                            @endif
                        </td>
                    </tr>
                @endif
            @empty
                <tr><td colspan="6">Aucun montant de paie disponible ou calculable pour cette obligation.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if(count($obligation['payment']['payments']))
        <h2>Historique des règlements saisis</h2>
        <table>
            <thead>
                <tr><th>Date</th><th>Référence</th><th>Montant</th><th>Saisi par</th></tr>
            </thead>
            <tbody>
                @foreach($obligation['payment']['payments'] as $payment)
                    <tr>
                        <td>{{ $payment['paid_at'] ? \Carbon\Carbon::parse($payment['paid_at'])->locale('fr')->translatedFormat('d F Y à H:i') : '—' }}</td>
                        <td>{{ $payment['reference'] ?: '—' }}</td>
                        <td>{{ number_format($payment['amount'], 2, ',', ' ') }} {{ $payment['currency'] }}</td>
                        <td>{{ $payment['paid_by'] ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="notice">
        Ce reçu est un récapitulatif interne généré par BravoRH à partir des informations enregistrées dans la plateforme.
        Il ne constitue ni un accusé officiel de l’organisme ni une preuve de dépôt ou de paiement.
    </p>
</body>
</html>
