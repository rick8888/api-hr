<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Services\Currency\BccExchangeRateImporter;
use App\Application\Services\Currency\BccRatesException;
use Illuminate\Console\Command;

/**
 * 1.7 — Récupère les cours officiels du jour publiés par la BCC.
 * Planifiée chaque jour (routes/console.php) ; relançable à la main.
 */
class FetchBccExchangeRatesCommand extends Command
{
    protected $signature = 'hr:fetch-bcc-rates
        {--currencies= : Devises séparées par des virgules (défaut : BCC_CURRENCIES, USD,EUR)}
        {--dry-run : Affiche les cours lus sans les enregistrer}';

    protected $description = 'Importe les taux de change officiels de la Banque Centrale du Congo';

    public function handle(BccExchangeRateImporter $importer): int
    {
        $currencies = $this->option('currencies')
            ? explode(',', (string) $this->option('currencies'))
            : null;

        try {
            $result = $importer->import($currencies, (bool) $this->option('dry-run'));
        } catch (BccRatesException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Cours BCC du '.$result['date']);
        foreach ($result['saved'] as $row) {
            $this->line(sprintf('  1 %s = %s CDF (%s)', $row['currency'], number_format($row['rate'], 4, ',', ' '), $row['status']));
        }
        foreach ($result['skipped'] as $row) {
            $this->warn(sprintf('  %s ignoré : %s', $row['currency'], $row['reason']));
        }

        return $result['saved'] === [] ? self::FAILURE : self::SUCCESS;
    }
}
