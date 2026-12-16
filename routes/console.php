<?php

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('demo:reset {--force : Exécuter sans demander confirmation}', function () {
    if (! app()->environment(['local', 'testing'])) {
        $this->error('La réinitialisation des données de démonstration est autorisée uniquement en local ou en test.');

        return 1;
    }

    $connection = config('database.default');
    $database = config("database.connections.{$connection}.database");
    $this->warn("Base ciblée : {$connection} / {$database}");
    $this->warn('Toutes les tables et les données de cette base seront supprimées.');

    if (! $this->option('force') && ! $this->confirm('Continuer et recharger les données de démonstration ?')) {
        $this->info('Réinitialisation annulée.');

        return 0;
    }

    return $this->call('migrate:fresh', [
        '--seed' => true,
        '--seeder' => DatabaseSeeder::class,
        '--force' => true,
    ]);
})->purpose('Réinitialise la base locale et recharge les données de démonstration');

Schedule::command('hr:generate-payrolls')->dailyAt('02:00');
Schedule::command('hr:send-probation-reminders')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('hr:send-objective-reminders')->dailyAt('08:15')->withoutOverlapping();

// 3.2 — Acquisition mensuelle des congés légaux (sociétés en mode mensuel ; rattrape les mois manquants).
Schedule::command('hr:accrue-legal-leave')->dailyAt('01:30')->withoutOverlapping();

// 1.7 — Taux officiels BCC : publication le matin (heure de Kinshasa), seconde tentative l'après-midi.
Schedule::command('hr:fetch-bcc-rates')->dailyAt('10:00')->timezone('Africa/Kinshasa')->withoutOverlapping();
Schedule::command('hr:fetch-bcc-rates')->dailyAt('15:00')->timezone('Africa/Kinshasa')->withoutOverlapping();
