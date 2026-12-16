<?php

declare(strict_types=1);

namespace App\Application\Services\Currency;

use App\Application\Services\AuditLogger;
use App\Domain\Currency\Models\ExchangeRate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 1.7 — Alimentation quotidienne des taux officiels BCC.
 *
 * Les cours « moyens » publiés par la BCC sont enregistrés comme taux
 * officiels plateforme (company_id NULL, source BCC) :
 * 1 USD = x CDF, 1 EUR = y CDF… à la date de publication. Un taux déjà
 * présent pour la même date est mis à jour ; les taux propres aux sociétés
 * restent prioritaires dans la paie.
 *
 * Garde-fous : un cours qui s'écarte de plus de 20 % du dernier taux
 * officiel connu est refusé (page mal lue ou erreur de publication).
 */
final class BccExchangeRateImporter
{
    public const SOURCE = 'BCC';

    public const QUOTE_CURRENCY = 'CDF';

    /** Écart maximal accepté par rapport au dernier taux officiel connu. */
    private const MAX_VARIATION = 0.20;

    public function __construct(
        private readonly BccRatesParser $parser,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>|null  $currencies  null = config services.bcc.currencies
     * @return array{date: string, saved: list<array{currency: string, rate: float, status: string}>, skipped: list<array{currency: string, reason: string}>}
     *
     * @throws BccRatesException
     */
    public function import(?array $currencies = null, bool $dryRun = false, ?int $userId = null): array
    {
        $parsed = $this->parser->parse($this->download());
        $currencies = $currencies ?? $this->configuredCurrencies();

        $saved = [];
        $skipped = [];
        foreach ($currencies as $currency) {
            $currency = strtoupper(trim($currency));
            $rate = $parsed['rates'][$currency]['mid'] ?? null;
            if ($rate === null) {
                $skipped[] = ['currency' => $currency, 'reason' => 'Devise absente de la page BCC.'];

                continue;
            }

            $previous = $this->previousRate($currency, $parsed['date']);
            if ($previous !== null && abs($rate - $previous) / $previous > self::MAX_VARIATION) {
                $skipped[] = [
                    'currency' => $currency,
                    'reason' => sprintf('Écart de plus de %d %% avec le dernier taux (%s) : à vérifier et saisir à la main.', (int) (self::MAX_VARIATION * 100), $previous),
                ];

                continue;
            }

            $status = 'dry_run';
            if (! $dryRun) {
                // Recherche par jour : la colonne date peut contenir une heure selon le moteur SQL.
                $model = ExchangeRate::query()
                    ->whereNull('company_id')
                    ->where('base_currency', $currency)
                    ->where('quote_currency', self::QUOTE_CURRENCY)
                    ->where('source', self::SOURCE)
                    ->whereDate('rate_date', $parsed['date'])
                    ->first();
                if ($model === null) {
                    ExchangeRate::query()->create([
                        'company_id' => null,
                        'base_currency' => $currency,
                        'quote_currency' => self::QUOTE_CURRENCY,
                        'rate_date' => $parsed['date'],
                        'source' => self::SOURCE,
                        'rate' => $rate,
                        'created_by' => $userId,
                    ]);
                    $status = 'created';
                } elseif (abs((float) $model->rate - $rate) > 0.00000001) {
                    $model->forceFill(['rate' => $rate, 'created_by' => $userId ?? $model->created_by])->save();
                    $status = 'updated';
                } else {
                    $status = 'unchanged';
                }
            }
            $saved[] = ['currency' => $currency, 'rate' => $rate, 'status' => $status];
        }

        if (! $dryRun) {
            $this->audit->log('exchange_rate.bcc_imported', null, [
                'date' => $parsed['date'],
                'saved' => $saved,
                'skipped' => $skipped,
            ], 'exchange_rates', $userId);
        }
        if ($skipped !== []) {
            Log::warning('Taux BCC : devises non importées', ['date' => $parsed['date'], 'skipped' => $skipped]);
        }

        return ['date' => $parsed['date'], 'saved' => $saved, 'skipped' => $skipped];
    }

    /** @return list<string> */
    public function configuredCurrencies(): array
    {
        return array_values(array_filter(array_map(
            fn (string $c) => strtoupper(trim($c)),
            explode(',', (string) config('services.bcc.currencies', 'USD,EUR')),
        )));
    }

    private function download(): string
    {
        $url = (string) config('services.bcc.rates_url');
        try {
            $response = Http::timeout((int) config('services.bcc.timeout', 20))
                ->retry(2, 2000, throw: false)
                ->withHeaders(['Accept' => 'text/html', 'User-Agent' => 'BravoRH-ExchangeRates/1.0'])
                ->get($url);
        } catch (ConnectionException $e) {
            throw new BccRatesException('Page BCC injoignable : '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new BccRatesException(sprintf('Page BCC indisponible (HTTP %d).', $response->status()));
        }

        return (string) $response->body();
    }

    private function previousRate(string $currency, string $date): ?float
    {
        $rate = ExchangeRate::query()
            ->whereNull('company_id')
            ->where('base_currency', $currency)
            ->where('quote_currency', self::QUOTE_CURRENCY)
            ->whereDate('rate_date', '<', $date)
            ->orderByDesc('rate_date')
            ->value('rate');

        return $rate !== null && (float) $rate > 0 ? (float) $rate : null;
    }
}
