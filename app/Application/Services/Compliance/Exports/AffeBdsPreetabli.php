<?php

declare(strict_types=1);

namespace App\Application\Services\Compliance\Exports;

/**
 * Représentation normalisée d'un préétabli AFFEBDS.
 *
 * @phpstan-type Insured array{
 *   sequence: int,
 *   cnss: string,
 *   raw_line: string,
 *   record_type: string
 * }
 */
final class AffeBdsPreetabli
{
    /**
     * @param  list<Insured>  $insureds
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly string $affiliation,
        public readonly string $periodToken,
        public readonly ?string $transferId,
        public readonly ?string $issuedOn,
        public readonly ?string $dueOn,
        public readonly string $cityCode,
        public readonly array $insureds,
        public readonly array $warnings,
        public readonly string $sourceFilename,
    ) {
    }

    /** @return list<string> */
    public function cnssNumbers(): array
    {
        return array_values(array_map(
            static fn (array $insured): string => $insured['cnss'],
            $this->insureds,
        ));
    }

    public function count(): int
    {
        return count($this->insureds);
    }
}
