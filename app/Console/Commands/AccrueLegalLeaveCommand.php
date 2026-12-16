<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Services\LegalLeaveService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Crédite chaque mois entier de service aux sociétés en acquisition mensuelle des congés légaux (3.2). */
class AccrueLegalLeaveCommand extends Command
{
    protected $signature = 'hr:accrue-legal-leave {--date= : Date de référence (AAAA-MM-JJ), aujourd\'hui par défaut}';

    protected $description = 'Acquisition mensuelle des congés légaux (idempotente : un crédit par salarié et par mois)';

    public function handle(LegalLeaveService $service): int
    {
        $date = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : CarbonImmutable::today();
        $credited = $service->accrueAll($date);
        $this->info("{$credited} crédit(s) mensuel(s) de congés enregistré(s).");

        return self::SUCCESS;
    }
}
