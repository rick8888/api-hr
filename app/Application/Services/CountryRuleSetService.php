<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Domain\Payroll\Models\FinalSettlement;
use App\Domain\Platform\Models\CountryRuleSet;
use App\Engines\Exceptions\FormulaException;
use App\Engines\Exceptions\PayrollException;
use App\Engines\FormulaEngine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Règles pays datées (3.2) : règles de rupture et plan comptable de paie.
 *
 * La version en vigueur à une date est la dernière enregistrée dont la date
 * d'effet est atteinte ; à défaut, la règle du fichier livré avec l'application
 * (database/data/termination-rules.json, accounting-plans.json).
 */
final class CountryRuleSetService
{
    private const FILES = [
        CountryRuleSet::KIND_TERMINATION => 'data/termination-rules.json',
        CountryRuleSet::KIND_ACCOUNTING => 'data/accounting-plans.json',
        CountryRuleSet::KIND_LEAVE => 'data/leave-rules.json',
    ];

    /** Clés d'un plan comptable (hors « countries », propre au fichier). */
    private const ACCOUNTING_KEYS = ['description', 'journal', 'accounts', 'earning_rules', 'default_earning_account', 'taxes', 'tax_patterns', 'default_tax'];

    /** @var array<string, array<string, mixed>> */
    private static array $files = [];

    public function __construct(
        private readonly FormulaEngine $formulas,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Règles en vigueur à une date : [nom (plan comptable), règles] ou null.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public function effective(string $kind, string $countryCode, string $date): ?array
    {
        $countryCode = strtoupper($countryCode);
        $default = $this->fileDefault($kind, $countryCode);
        $version = CountryRuleSet::query()
            ->where('country_code', $countryCode)
            ->where('kind', $kind)
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->first();

        if ($version !== null) {
            return [$default[0] ?? $countryCode, (array) $version->payload];
        }

        return $default;
    }

    /** @return array<string, mixed> */
    public function history(string $kind, string $countryCode): array
    {
        $countryCode = strtoupper($countryCode);
        $this->ensureKind($kind);
        $today = now()->toDateString();
        $current = $this->currentVersionId($kind, $countryCode, $today);
        $default = $this->fileDefault($kind, $countryCode);

        return [
            'kind' => $kind,
            'country_code' => $countryCode,
            'name' => $default[0] ?? null,
            'file_default' => $default[1] ?? null,
            'file_is_current' => $current === null,
            'versions' => CountryRuleSet::query()
                ->with('author:id,name')
                ->where('country_code', $countryCode)
                ->where('kind', $kind)
                ->orderByDesc('effective_from')
                ->get()
                ->map(fn (CountryRuleSet $v) => [
                    'id' => $v->id,
                    'effective_from' => $v->effective_from->toDateString(),
                    'payload' => $v->payload,
                    'legal_reference' => $v->legal_reference,
                    'note' => $v->note,
                    'created_by' => $v->author?->name,
                    'created_at' => $v->created_at?->toIso8601String(),
                    'is_current' => $v->id === $current,
                    'is_future' => $v->effective_from->toDateString() > $today,
                ])
                ->all(),
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, string $kind, string $countryCode, array $data): CountryRuleSet
    {
        $countryCode = strtoupper($countryCode);
        $this->ensureKind($kind);
        $from = (string) $data['effective_from'];
        $exists = CountryRuleSet::query()
            ->where('country_code', $countryCode)
            ->where('kind', $kind)
            ->whereDate('effective_from', $from)
            ->exists();
        if ($exists) {
            throw new PayrollException("Une version commence déjà le {$from} : supprimez-la ou choisissez une autre date.");
        }
        $payload = match ($kind) {
            CountryRuleSet::KIND_TERMINATION => $this->termination((array) $data['payload']),
            CountryRuleSet::KIND_LEAVE => $this->leave((array) $data['payload']),
            default => $this->accounting((array) $data['payload']),
        };

        return DB::transaction(function () use ($actor, $kind, $countryCode, $from, $payload, $data) {
            $version = CountryRuleSet::query()->create([
                'country_code' => $countryCode,
                'kind' => $kind,
                'effective_from' => $from,
                'payload' => $payload,
                'legal_reference' => trim((string) ($data['legal_reference'] ?? '')) ?: null,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'created_by' => $actor->id,
            ]);
            $this->audit->log('country_rules.version_created', $version, [
                'country_code' => $countryCode,
                'kind' => $kind,
                'effective_from' => $from,
            ], 'country_rules', $actor->id);

            return $version;
        });
    }

    /** Seule une version pas encore en vigueur se supprime : sinon, en créer une nouvelle. */
    public function delete(User $actor, CountryRuleSet $version): void
    {
        if ($version->effective_from->toDateString() <= now()->toDateString()) {
            throw new PayrollException('Cette version est déjà en vigueur : créez plutôt une nouvelle version.');
        }

        DB::transaction(function () use ($actor, $version) {
            $version->delete();
            $this->audit->log('country_rules.version_deleted', $version, [
                'country_code' => $version->country_code,
                'kind' => $version->kind,
                'effective_from' => $version->effective_from->toDateString(),
            ], 'country_rules', $actor->id);
        });
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function termination(array $p): array
    {
        $days = filter_var($p['working_days_per_month'] ?? null, FILTER_VALIDATE_INT);
        if ($days === false || $days < 1 || $days > 31) {
            throw new PayrollException('Jours ouvrables par mois : nombre entier de 1 à 31.');
        }
        foreach (['notice_days_formula' => 'préavis', 'severance_formula' => 'indemnité de licenciement'] as $key => $label) {
            if (! $this->isValidFormula((string) ($p[$key] ?? ''))) {
                throw new PayrollException("Formule de {$label} invalide.");
            }
        }
        foreach (['notice_applies_to', 'severance_applies_to'] as $key) {
            $unknown = array_diff((array) ($p[$key] ?? []), FinalSettlement::REASONS);
            if ($unknown !== []) {
                throw new PayrollException('Motif de rupture inconnu : '.implode(', ', $unknown).'.');
            }
        }

        return [
            'description' => trim((string) ($p['description'] ?? '')),
            'working_days_per_month' => $days,
            'notice_days_formula' => trim((string) $p['notice_days_formula']),
            'notice_applies_to' => array_values(array_unique((array) ($p['notice_applies_to'] ?? []))),
            'severance_formula' => trim((string) $p['severance_formula']),
            'severance_applies_to' => array_values(array_unique((array) ($p['severance_applies_to'] ?? []))),
            'leave_indemnity' => (bool) ($p['leave_indemnity'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function accounting(array $p): array
    {
        $missing = array_diff(array_diff(self::ACCOUNTING_KEYS, ['description']), array_keys($p));
        if ($missing !== []) {
            throw new PayrollException('Plan comptable incomplet : '.implode(', ', $missing).'.');
        }
        if (! preg_match('/^[0-9A-Za-z_-]{1,10}$/', (string) $p['journal'])) {
            throw new PayrollException('Le code journal contient de 1 à 10 lettres ou chiffres.');
        }
        $accounts = (array) $p['accounts'];
        if ($accounts === []) {
            throw new PayrollException('Le plan doit contenir au moins un compte.');
        }
        foreach ($accounts as $key => $account) {
            if (! is_array($account) || ! preg_match('/^[0-9A-Za-z]{2,20}$/', (string) ($account['number'] ?? '')) || trim((string) ($account['label'] ?? '')) === '') {
                throw new PayrollException("Compte « {$key} » : numéro (2 à 20 chiffres ou lettres) et libellé obligatoires.");
            }
        }
        // Un renvoi vise un compte du plan, ou une paire « _national » / « _foreign ».
        $known = fn (string $ref) => isset($accounts[$ref]) || (isset($accounts[$ref.'_national']) && isset($accounts[$ref.'_foreign']));
        $refs = [(string) $p['default_earning_account']];
        foreach ((array) $p['earning_rules'] as $rule) {
            $this->ensurePattern((string) ($rule['pattern'] ?? ''));
            $refs[] = (string) ($rule['account'] ?? '');
        }
        foreach ((array) $p['tax_patterns'] as $rule) {
            $this->ensurePattern((string) ($rule['pattern'] ?? ''));
        }
        foreach ([...array_values((array) $p['taxes']), ...(array) $p['tax_patterns'], (array) $p['default_tax']] as $rule) {
            foreach (['employee_credit', 'employer_expense', 'employer_credit'] as $side) {
                if (isset($rule[$side])) {
                    $refs[] = (string) $rule[$side];
                }
            }
        }
        $unknown = array_unique(array_filter($refs, fn (string $ref) => ! $known($ref)));
        if ($unknown !== []) {
            throw new PayrollException('Comptes inconnus du plan : '.implode(', ', $unknown).'.');
        }

        return array_intersect_key($p, array_flip(self::ACCOUNTING_KEYS));
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function leave(array $p): array
    {
        $annual = (array) ($p['annual'] ?? []);
        $number = function (string $key, float $min, float $max, string $label) use ($annual): float {
            $value = $annual[$key] ?? null;
            if (! is_numeric($value) || (float) $value < $min || (float) $value > $max) {
                throw new PayrollException("{$label} : valeur entre {$min} et {$max}.");
            }

            return (float) $value;
        };
        $code = fn (mixed $value) => is_string($value) && preg_match('/^[A-Z0-9_]{2,40}$/', $value) === 1;
        if (! $code($annual['code'] ?? null) || trim((string) ($annual['name'] ?? '')) === '') {
            throw new PayrollException('Congé annuel : code (majuscules, chiffres, _) et libellé obligatoires.');
        }
        $others = [];
        foreach ((array) ($p['other_types'] ?? []) as $type) {
            if (! $code($type['code'] ?? null) || trim((string) ($type['name'] ?? '')) === '') {
                throw new PayrollException('Chaque type de congé a un code (majuscules, chiffres, _) et un libellé.');
            }
            if ($type['code'] === $annual['code'] || isset($others[$type['code']])) {
                throw new PayrollException("Code de congé en double : {$type['code']}.");
            }
            $others[$type['code']] = [
                'code' => $type['code'],
                'name' => trim((string) $type['name']),
                'proof_required' => (bool) ($type['proof_required'] ?? false),
            ];
        }

        return [
            'description' => trim((string) ($p['description'] ?? '')),
            'annual' => [
                'code' => $annual['code'],
                'name' => trim((string) $annual['name']),
                'days_per_month' => $number('days_per_month', 0, 5, 'Jours par mois de service'),
                'minor_days_per_month' => $number('minor_days_per_month', 0, 5, 'Jours par mois (jeunes travailleurs)'),
                'minor_age' => (int) $number('minor_age', 0, 25, 'Âge des jeunes travailleurs'),
                'seniority_every_years' => (int) $number('seniority_every_years', 0, 50, "Période d'ancienneté (années)"),
                'seniority_extra_days' => $number('seniority_extra_days', 0, 10, "Jours ajoutés par période d'ancienneté"),
                'allow_carry_forward' => (bool) ($annual['allow_carry_forward'] ?? true),
                'allow_encashment' => (bool) ($annual['allow_encashment'] ?? true),
            ],
            'other_types' => array_values($others),
        ];
    }

    private function ensurePattern(string $pattern): void
    {
        if ($pattern === '' || @preg_match('/'.str_replace('/', '\/', $pattern).'/', '') === false) {
            throw new PayrollException("Motif de rubrique invalide : « {$pattern} ».");
        }
    }

    private function isValidFormula(string $expression): bool
    {
        $expression = trim($expression);
        if ($expression === '' || ! $this->formulas->isValid($expression)) {
            return false;
        }
        try {
            $this->formulas->evaluate($expression);
        } catch (FormulaException) {
            return false;
        } catch (\Throwable) {
            // Division par zéro avec des variables à 0 : syntaxe correcte.
        }

        return true;
    }

    private function currentVersionId(string $kind, string $countryCode, string $date): ?int
    {
        $id = CountryRuleSet::query()
            ->where('country_code', $countryCode)
            ->where('kind', $kind)
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private function fileDefault(string $kind, string $countryCode): ?array
    {
        $this->ensureKind($kind);
        if (! isset(self::$files[$kind])) {
            $path = database_path(self::FILES[$kind]);
            self::$files[$kind] = is_readable($path)
                ? (array) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
                : [];
        }
        $file = self::$files[$kind];

        if ($kind !== CountryRuleSet::KIND_ACCOUNTING) {
            $rules = $file[$countryCode] ?? null;

            return is_array($rules) ? [$countryCode, $rules] : null;
        }
        foreach ($file as $name => $plan) {
            if (is_array($plan) && in_array($countryCode, (array) ($plan['countries'] ?? []), true)) {
                return [(string) $name, array_intersect_key($plan, array_flip(self::ACCOUNTING_KEYS))];
            }
        }

        return null;
    }

    private function ensureKind(string $kind): void
    {
        if (! in_array($kind, CountryRuleSet::KINDS, true)) {
            throw new PayrollException("Type de règles inconnu : {$kind}.");
        }
    }
}
