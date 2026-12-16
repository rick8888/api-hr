<?php

declare(strict_types=1);

namespace App\Application\Services\Payment;

use App\Domain\Company\Models\Company;
use App\Domain\Payment\Models\PaymentBatch;
use App\Domain\Payment\Models\PaymentBatchItem;
use App\Engines\Exceptions\PayrollException;
use Illuminate\Support\Collection;

/**
 * Formats des fichiers de paiement de masse (3.3).
 *
 * Les banques et opérateurs de RDC ne publient pas leurs modèles : les formats
 * livrés s'inspirent des formats publics les plus proches et restent à valider
 * avec chaque banque / opérateur. Chaque société peut aussi décrire son propre
 * format (colonnes, séparateur, format du numéro…) sans développement.
 *
 *  - ISO 20022 pain.001.001.03 : norme internationale de virement, acceptée par
 *    les plateformes « entreprises » de la plupart des banques ;
 *  - M-Pesa : modèle B2C de Safaricom / Kopo Kopo (Phone Number, Amount, Name, Reason) ;
 *  - Airtel Money : lots Mobile Money de type pawaPay (MSISDN avec indicatif, sans « + ») ;
 *  - Rawbank, Equity BCDC, Orange Money : modèles supposés à partir des usages courants.
 */
final class PaymentFileFormats
{
    /** Champs disponibles pour une colonne. */
    public const FIELDS = [
        'beneficiary_name' => 'Nom du bénéficiaire',
        'first_name' => 'Prénom',
        'last_name' => 'Nom',
        'account' => 'Compte bancaire',
        'phone' => 'Numéro Mobile Money',
        'operator' => 'Opérateur',
        'amount' => 'Montant',
        'currency' => 'Devise',
        'reference' => 'Référence',
        'label' => 'Motif (Salaire AAAA-MM)',
        'matricule' => 'Matricule',
        'period' => 'Période',
        'execution_date' => "Date d'exécution",
        'line_number' => 'N° de ligne',
        'blank' => 'Colonne vide (signature…)',
    ];

    /** Formats de numéro : 243XXXXXXXXX, +243XXXXXXXXX, 0XXXXXXXXX, tel que saisi. */
    public const PHONE_FORMATS = ['international', 'plus', 'local', 'raw'];

    /** @return array<string, array<string, mixed>> */
    public static function builtIn(): array
    {
        $csv = fn (string $label, string $method, ?string $operator, string $delimiter, array $columns, string $phone, string $source) => [
            'label' => $label,
            'method' => $method,
            'operator' => $operator,
            'type' => 'csv',
            'delimiter' => $delimiter,
            'header' => true,
            'decimal' => '.',
            'phone_format' => $phone,
            'columns' => array_map(fn ($c) => ['header' => $c[0], 'field' => $c[1]], $columns),
            'source' => $source,
            'built_in' => true,
        ];

        return [
            'generic_bank' => $csv('Générique — virement (CSV)', PaymentBatch::METHOD_BANK, null, ';', [
                ['Beneficiaire', 'beneficiary_name'], ['Compte', 'account'], ['Montant', 'amount'], ['Devise', 'currency'], ['Reference', 'reference'],
            ], 'raw', 'Format interne de l’application.'),
            'iso20022_pain001' => [
                'label' => 'ISO 20022 — pain.001.001.03 (XML)',
                'method' => PaymentBatch::METHOD_BANK,
                'operator' => null,
                'type' => 'pain001',
                'source' => 'Norme internationale de virement (ISO 20022). Compte et nom du donneur d’ordre à renseigner dans les réglages. [À VALIDER avec la banque]',
                'built_in' => true,
            ],
            'rawbank_multi' => $csv('Rawbank — virements multiples (CSV)', PaymentBatch::METHOD_BANK, null, ';', [
                ['Compte beneficiaire', 'account'], ['Nom beneficiaire', 'beneficiary_name'], ['Montant', 'amount'], ['Devise', 'currency'], ['Motif', 'label'], ['Reference', 'reference'],
            ], 'raw', 'Modèle supposé pour le menu « Virements multiples » de RawbankOnline. [À VALIDER avec Rawbank]'),
            'equity_bulk' => $csv('Equity BCDC — paiement groupé (CSV)', PaymentBatch::METHOD_BANK, null, ',', [
                ['AccountNumber', 'account'], ['BeneficiaryName', 'beneficiary_name'], ['Amount', 'amount'], ['Currency', 'currency'], ['Narration', 'label'], ['Reference', 'reference'],
            ], 'raw', 'Modèle supposé (plateforme entreprises Equity). [À VALIDER avec Equity BCDC]'),
            'generic_cash' => $csv('Espèces — état d’émargement (CSV)', PaymentBatch::METHOD_CASH, null, ';', [
                ['Beneficiaire', 'beneficiary_name'], ['Montant', 'amount'], ['Devise', 'currency'], ['Reference', 'reference'], ['Signature', 'blank'],
            ], 'raw', 'Format interne de l’application.'),
            'generic_mobile' => $csv('Générique — Mobile Money (CSV)', PaymentBatch::METHOD_MOBILE_MONEY, null, ';', [
                ['Numero', 'phone'], ['Operateur', 'operator'], ['Montant', 'amount'], ['Devise', 'currency'], ['Beneficiaire', 'beneficiary_name'], ['Reference', 'reference'],
            ], 'raw', 'Format interne de l’application.'),
            'mpesa_b2c' => $csv('M-Pesa — paiement de masse B2C (CSV)', PaymentBatch::METHOD_MOBILE_MONEY, 'mpesa', ',', [
                ['Phone Number', 'phone'], ['Amount', 'amount'], ['Name', 'beneficiary_name'], ['Reason', 'label'],
            ], 'international', 'Inspiré du modèle B2C M-Pesa (Safaricom / Kopo Kopo). [À VALIDER avec Vodacom RDC]'),
            'airtel_bulk' => $csv('Airtel Money — décaissement groupé (CSV)', PaymentBatch::METHOD_MOBILE_MONEY, 'airtel_money', ',', [
                ['MSISDN', 'phone'], ['Amount', 'amount'], ['Currency', 'currency'], ['Description', 'label'],
            ], 'international', 'Inspiré des lots Mobile Money (pawaPay : indicatif pays, sans « + »). [À VALIDER avec Airtel RDC]'),
            'orange_bulk' => $csv('Orange Money — paiement de masse (CSV)', PaymentBatch::METHOD_MOBILE_MONEY, 'orange_money', ';', [
                ['Numero', 'phone'], ['Montant', 'amount'], ['Devise', 'currency'], ['Nom', 'beneficiary_name'], ['Motif', 'label'],
            ], 'international', 'Modèle supposé (portail partenaire Orange Money). [À VALIDER avec Orange Money RDC]'),
        ];
    }

    /**
     * Formats utilisables par la société : livrés + personnalisés.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function forCompany(Company $company): array
    {
        $custom = [];
        foreach ((array) (($company->settings ?? [])['payment_files']['custom'] ?? []) as $format) {
            if (is_array($format) && isset($format['key'])) {
                $custom[(string) $format['key']] = $format + ['type' => 'csv', 'built_in' => false];
            }
        }

        return self::builtIn() + $custom;
    }

    /** Format par défaut d'un lot : réglage de la société, sinon format livré de l'opérateur, sinon générique. */
    public static function defaultKey(Company $company, PaymentBatch $batch): string
    {
        $defaults = (array) (($company->settings ?? [])['payment_files']['defaults'] ?? []);
        $formats = self::forCompany($company);
        $key = $batch->method === PaymentBatch::METHOD_MOBILE_MONEY
            ? ($defaults['mobile_money'][$batch->operator ?? ''] ?? null)
            : ($defaults[$batch->method] ?? null);
        if (is_string($key) && isset($formats[$key])) {
            return $key;
        }
        if ($batch->method === PaymentBatch::METHOD_MOBILE_MONEY) {
            foreach ($formats as $k => $f) {
                if (($f['built_in'] ?? false) && ($f['operator'] ?? null) === $batch->operator) {
                    return $k;
                }
            }

            return 'generic_mobile';
        }

        return $batch->method === PaymentBatch::METHOD_CASH ? 'generic_cash' : 'generic_bank';
    }

    /**
     * @return array{filename: string, mime: string, content: string}
     */
    public function render(Company $company, PaymentBatch $batch, string $key): array
    {
        $format = self::forCompany($company)[$key] ?? null;
        if ($format === null) {
            throw new PayrollException("Format de fichier inconnu : {$key}.");
        }
        if (($format['method'] ?? null) !== $batch->method) {
            throw new PayrollException("Le format « {$format['label']} » ne convient pas à ce mode de paiement.");
        }
        $items = $batch->items()->with('employee:id,matricule,first_name,last_name')->orderBy('beneficiary_name')->get();
        $base = sprintf('paiement-%s-%s%s-%s', $batch->period, $batch->method, $batch->operator ? '-'.$batch->operator : '', strtolower($batch->currency));

        if (($format['type'] ?? 'csv') === 'pain001') {
            return ['filename' => $base.'.xml', 'mime' => 'application/xml', 'content' => $this->pain001($company, $batch, $items)];
        }

        return ['filename' => $base.'.csv', 'mime' => 'text/csv; charset=UTF-8', 'content' => $this->csv($format, $batch, $items)];
    }

    /** Numéro RDC normalisé : 243 + 9 chiffres, ou null s'il ne ressemble pas à un numéro RDC. */
    public static function drcMsisdn(string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        if (str_starts_with($digits, '00243')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            $digits = '243'.substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '243'.$digits;
        }

        return preg_match('/^243[89]\d{8}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Préfixes mobiles RDC par opérateur [À VALIDER : plan de numérotation ARPTC].
     *
     * @var array<string, list<string>>
     */
    public const DRC_PREFIXES = [
        'mpesa' => ['81', '82', '83'],
        'airtel_money' => ['97', '98', '99'],
        'orange_money' => ['80', '84', '85', '89'],
    ];

    /**
     * @param  array<string, mixed>  $format
     * @param  Collection<int, PaymentBatchItem>  $items
     */
    private function csv(array $format, PaymentBatch $batch, Collection $items): string
    {
        $delimiter = (string) ($format['delimiter'] ?? ';');
        $delimiter = $delimiter === '\t' ? "\t" : $delimiter;
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        if ($format['header'] ?? true) {
            fputcsv($handle, array_column($format['columns'], 'header'), $delimiter);
        }
        $line = 0;
        foreach ($items as $item) {
            $line++;
            fputcsv($handle, array_map(
                fn (array $column) => $this->value((string) $column['field'], $item, $batch, $format, $line),
                $format['columns'],
            ), $delimiter);
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    /** @param array<string, mixed> $format */
    private function value(string $field, PaymentBatchItem $item, PaymentBatch $batch, array $format, int $line): string
    {
        $amount = number_format((float) $item->amount, 2, (string) ($format['decimal'] ?? '.'), '');

        return match ($field) {
            'beneficiary_name' => (string) $item->beneficiary_name,
            'first_name' => (string) $item->employee?->first_name,
            'last_name' => (string) $item->employee?->last_name,
            'account' => $batch->method === PaymentBatch::METHOD_BANK ? (string) $item->account : '',
            'phone' => $batch->method === PaymentBatch::METHOD_MOBILE_MONEY ? $this->phone((string) $item->account, (string) ($format['phone_format'] ?? 'raw')) : '',
            'operator' => (string) $item->operator,
            'amount' => $amount,
            'currency' => (string) $item->currency,
            'reference' => (string) $item->reference,
            'label' => 'Salaire '.$batch->period,
            'matricule' => (string) $item->employee?->matricule,
            'period' => (string) $batch->period,
            'execution_date' => now()->toDateString(),
            'line_number' => (string) $line,
            default => '',
        };
    }

    private function phone(string $number, string $format): string
    {
        $msisdn = self::drcMsisdn($number);
        if ($msisdn === null || $format === 'raw') {
            return preg_replace('/\s+/', '', $number) ?? $number;
        }

        return match ($format) {
            'plus' => '+'.$msisdn,
            'local' => '0'.substr($msisdn, 3),
            default => $msisdn,
        };
    }

    /** @param Collection<int, PaymentBatchItem> $items */
    private function pain001(Company $company, PaymentBatch $batch, Collection $items): string
    {
        $debtor = (array) (($company->settings ?? [])['payment_files']['debtor'] ?? []);
        $account = trim((string) ($debtor['account'] ?? ''));
        if ($account === '') {
            throw new PayrollException('Format ISO 20022 : renseignez d’abord le compte de la société (donneur d’ordre) dans les réglages des fichiers de paiement.');
        }
        $x = fn (string $value, int $max = 140) => htmlspecialchars(mb_substr($value, 0, $max), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $msgId = sprintf('SAL%d-%s-%d', $company->id, str_replace('-', '', (string) $batch->period), $batch->id);
        $total = number_format((float) $items->sum('amount'), 2, '.', '');
        $count = $items->count();
        $date = now()->toDateString();
        $bic = trim((string) ($debtor['bic'] ?? ''));
        $agent = $bic !== ''
            ? "<FinInstnId><BIC>{$x($bic, 11)}</BIC></FinInstnId>"
            : '<FinInstnId><Othr><Id>NOTPROVIDED</Id></Othr></FinInstnId>';
        $name = $x((string) ($debtor['name'] ?? $company->name), 70);

        $tx = '';
        foreach ($items as $item) {
            $amount = number_format((float) $item->amount, 2, '.', '');
            $tx .= '<CdtTrfTxInf>'
                ."<PmtId><EndToEndId>{$x((string) $item->reference, 35)}</EndToEndId></PmtId>"
                ."<Amt><InstdAmt Ccy=\"{$x((string) $item->currency, 3)}\">{$amount}</InstdAmt></Amt>"
                ."<Cdtr><Nm>{$x((string) $item->beneficiary_name, 70)}</Nm></Cdtr>"
                ."<CdtrAcct><Id><Othr><Id>{$x((string) preg_replace('/\s+/', '', (string) $item->account), 34)}</Id></Othr></Id></CdtrAcct>"
                ."<RmtInf><Ustrd>{$x('Salaire '.$batch->period)}</Ustrd></RmtInf>"
                .'</CdtTrfTxInf>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<CstmrCdtTrfInitn>'
            ."<GrpHdr><MsgId>{$x($msgId, 35)}</MsgId><CreDtTm>".now()->format('Y-m-d\TH:i:s')."</CreDtTm><NbOfTxs>{$count}</NbOfTxs><CtrlSum>{$total}</CtrlSum><InitgPty><Nm>{$name}</Nm></InitgPty></GrpHdr>"
            ."<PmtInf><PmtInfId>{$x($msgId, 35)}</PmtInfId><PmtMtd>TRF</PmtMtd><NbOfTxs>{$count}</NbOfTxs><CtrlSum>{$total}</CtrlSum>"
            .'<PmtTpInf><CtgyPurp><Cd>SALA</Cd></CtgyPurp></PmtTpInf>'
            ."<ReqdExctnDt>{$date}</ReqdExctnDt>"
            ."<Dbtr><Nm>{$name}</Nm></Dbtr>"
            ."<DbtrAcct><Id><Othr><Id>{$x((string) preg_replace('/\s+/', '', $account), 34)}</Id></Othr></Id><Ccy>{$x((string) $batch->currency, 3)}</Ccy></DbtrAcct>"
            ."<DbtrAgt>{$agent}</DbtrAgt>"
            .'<ChrgBr>SLEV</ChrgBr>'
            .$tx
            .'</PmtInf></CstmrCdtTrfInitn></Document>'."\n";
    }
}
