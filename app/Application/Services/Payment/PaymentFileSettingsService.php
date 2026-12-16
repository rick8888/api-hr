<?php

declare(strict_types=1);

namespace App\Application\Services\Payment;

use App\Application\Services\AuditLogger;
use App\Application\Services\TenantCompanyScope;
use App\Domain\Company\Models\Company;
use App\Domain\Payment\Models\PaymentBatch;
use App\Engines\Exceptions\PayrollException;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Réglages des fichiers de paiement d'une société (3.3) : format par défaut par
 * mode / opérateur, compte donneur d'ordre (ISO 20022) et formats personnalisés.
 */
final class PaymentFileSettingsService
{
    private const OPERATORS = ['mpesa', 'airtel_money', 'orange_money'];

    public function __construct(
        private readonly TenantCompanyScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function show(User $actor, ?int $companyId = null): array
    {
        $company = $this->company($actor, $companyId);
        $settings = (array) (($company->settings ?? [])['payment_files'] ?? []);

        return [
            'formats' => collect(PaymentFileFormats::forCompany($company))
                ->map(fn (array $f, string $key) => ['key' => $key] + $f)
                ->values()
                ->all(),
            'fields' => PaymentFileFormats::FIELDS,
            'phone_formats' => PaymentFileFormats::PHONE_FORMATS,
            'defaults' => [
                'bank' => PaymentFileFormats::defaultKey($company, new PaymentBatch(['method' => PaymentBatch::METHOD_BANK])),
                'mobile_money' => collect(self::OPERATORS)->mapWithKeys(fn (string $op) => [
                    $op => PaymentFileFormats::defaultKey($company, new PaymentBatch(['method' => PaymentBatch::METHOD_MOBILE_MONEY, 'operator' => $op])),
                ])->all(),
            ],
            'debtor' => [
                'name' => $settings['debtor']['name'] ?? $company->name,
                'account' => $settings['debtor']['account'] ?? '',
                'bic' => $settings['debtor']['bic'] ?? '',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(User $actor, array $data, ?int $companyId = null): array
    {
        $company = $this->company($actor, $companyId);
        $settings = $company->settings ?? [];
        $current = (array) ($settings['payment_files'] ?? []);

        $custom = array_key_exists('custom', $data)
            ? array_values(array_map(fn (array $f) => $this->customFormat($f), (array) $data['custom']))
            : (array) ($current['custom'] ?? []);
        $keys = array_column($custom, 'key');
        if (count($keys) !== count(array_unique($keys))) {
            throw new PayrollException('Deux formats personnalisés portent le même nom.');
        }
        $next = ['custom' => $custom] + $current;
        $formats = PaymentFileFormats::forCompany(new Company(['settings' => ['payment_files' => $next]]));

        if (array_key_exists('defaults', $data)) {
            $defaults = ['bank' => $data['defaults']['bank'] ?? null, 'mobile_money' => []];
            $this->ensureFormat($formats, $defaults['bank'], PaymentBatch::METHOD_BANK, null);
            foreach (self::OPERATORS as $op) {
                $key = $data['defaults']['mobile_money'][$op] ?? null;
                $this->ensureFormat($formats, $key, PaymentBatch::METHOD_MOBILE_MONEY, $op);
                $defaults['mobile_money'][$op] = $key;
            }
            $next['defaults'] = $defaults;
        }
        if (array_key_exists('debtor', $data)) {
            $next['debtor'] = [
                'name' => trim((string) ($data['debtor']['name'] ?? '')) ?: null,
                'account' => trim((string) ($data['debtor']['account'] ?? '')),
                'bic' => strtoupper(trim((string) ($data['debtor']['bic'] ?? ''))),
            ];
            if ($next['debtor']['bic'] !== '' && preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $next['debtor']['bic']) !== 1) {
                throw new PayrollException('Code BIC invalide (8 ou 11 caractères).');
            }
        }

        $settings['payment_files'] = $next;
        $company->forceFill(['settings' => $settings])->save();
        $this->audit->log('payment_files.settings_updated', $company, ['custom' => count($custom)], 'payroll', $actor->id);

        return $this->show($actor, $company->id);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function customFormat(array $f): array
    {
        $label = trim((string) ($f['label'] ?? ''));
        $method = (string) ($f['method'] ?? '');
        if ($label === '' || ! in_array($method, [PaymentBatch::METHOD_BANK, PaymentBatch::METHOD_MOBILE_MONEY], true)) {
            throw new PayrollException('Format personnalisé : nom et mode de paiement (virement ou Mobile Money) obligatoires.');
        }
        $operator = $method === PaymentBatch::METHOD_MOBILE_MONEY && in_array($f['operator'] ?? null, self::OPERATORS, true) ? $f['operator'] : null;
        $delimiter = (string) ($f['delimiter'] ?? ';');
        if (! in_array($delimiter, [';', ',', '\t', '|'], true)) {
            throw new PayrollException("Format « {$label} » : séparateur ; , | ou tabulation.");
        }
        $columns = [];
        foreach ((array) ($f['columns'] ?? []) as $column) {
            $field = (string) ($column['field'] ?? '');
            if (! array_key_exists($field, PaymentFileFormats::FIELDS)) {
                throw new PayrollException("Format « {$label} » : champ inconnu « {$field} ».");
            }
            $columns[] = ['header' => mb_substr(trim((string) ($column['header'] ?? '')), 0, 60), 'field' => $field];
        }
        if ($columns === [] || count($columns) > 30) {
            throw new PayrollException("Format « {$label} » : de 1 à 30 colonnes.");
        }
        $phone = (string) ($f['phone_format'] ?? 'international');

        return [
            'key' => 'custom_'.Str::slug($label, '_'),
            'label' => mb_substr($label, 0, 80),
            'method' => $method,
            'operator' => $operator,
            'type' => 'csv',
            'delimiter' => $delimiter,
            'header' => (bool) ($f['header'] ?? true),
            'decimal' => ($f['decimal'] ?? '.') === ',' ? ',' : '.',
            'phone_format' => in_array($phone, PaymentFileFormats::PHONE_FORMATS, true) ? $phone : 'international',
            'columns' => $columns,
            'source' => 'Format personnalisé de la société.',
        ];
    }

    /** @param array<string, array<string, mixed>> $formats */
    private function ensureFormat(array $formats, mixed $key, string $method, ?string $operator): void
    {
        if ($key === null) {
            return;
        }
        $format = $formats[(string) $key] ?? null;
        if ($format === null || $format['method'] !== $method || ($operator !== null && ($format['operator'] ?? null) !== null && $format['operator'] !== $operator)) {
            throw new PayrollException("Le format « {$key} » ne convient pas à ce mode de paiement.");
        }
    }

    private function company(User $actor, ?int $companyId): Company
    {
        $id = $this->scope->companyIdFor($actor, $companyId);
        if ($id === null) {
            throw new PayrollException('Précisez l’entreprise (company_id).');
        }

        return Company::query()->findOrFail($id);
    }
}
