<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Services\Compliance\Exports\AffeBdsPreetabli;
use App\Application\Services\Compliance\Exports\AffeBdsPreetabliParser;
use App\Application\Services\Compliance\Exports\CdCnssDmfpExporter;
use App\Application\Services\Compliance\Exports\CdDgiIprExporter;
use App\Application\Services\Compliance\Exports\DeclarationExportDataset;
use App\Application\Services\Compliance\Exports\DeclarationExportDatasetBuilder;
use App\Application\Services\Compliance\Exports\MaCnssBdsExporter;
use App\Application\Services\Compliance\Exports\MaDgiIrXmlExporter;
use App\Application\Services\Compliance\Exports\XmlWorkfileExporter;
use App\Domain\Compliance\Models\ComplianceObligation;
use App\Domain\Compliance\Models\Declaration;
use App\Domain\Company\Models\Company;
use App\Engines\Exceptions\PayrollException;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Orchestrateur d'exports officiels / nominatifs.
 *
 * Formats :
 * - csv : nominatif générique
 * - xml : workfile interop
 * - ma_bds : BDS CNSS/DAMANCOM (TXT largeur fixe)
 * - ma_dgi_ir : XML IR retenue à la source
 * - cd_cnss_dmfp : DMFP CNSS RDC (CSV portail e-declaration)
 * - cd_dgi_ipr : Annexe IPR DGI RDC (CSV)
 */
final class ComplianceOfficialExportService
{
    public const FORMAT_CSV = 'csv';

    public const FORMAT_XML = 'xml';

    public const FORMAT_MA_BDS = 'ma_bds';

    public const FORMAT_MA_DGI_IR = 'ma_dgi_ir';

    public const FORMAT_CD_CNSS_DMFP = 'cd_cnss_dmfp';

    public const FORMAT_CD_DGI_IPR = 'cd_dgi_ipr';

    public const SUPPORTED_FORMATS = [
        self::FORMAT_CSV,
        self::FORMAT_XML,
        self::FORMAT_MA_BDS,
        self::FORMAT_MA_DGI_IR,
        self::FORMAT_CD_CNSS_DMFP,
        self::FORMAT_CD_DGI_IPR,
    ];

    public function __construct(
        private readonly DeclarationExportDatasetBuilder $datasetBuilder,
        private readonly MaCnssBdsExporter $maCnssBdsExporter,
        private readonly MaDgiIrXmlExporter $maDgiIrXmlExporter,
        private readonly CdCnssDmfpExporter $cdCnssDmfpExporter,
        private readonly CdDgiIprExporter $cdDgiIprExporter,
        private readonly XmlWorkfileExporter $xmlWorkfileExporter,
        private readonly AffeBdsPreetabliParser $preetabliParser,
    ) {
    }

    /**
     * @return array{declaration: Declaration, preetabli: AffeBdsPreetabli}
     */
    public function storePreetabli(
        Company $company,
        ComplianceObligation $obligation,
        string $period,
        UploadedFile $file,
        ?int $userId = null,
    ): array {
        $company->loadMissing('country');
        if (strtoupper((string) $company->country?->code) !== 'MA') {
            throw new PayrollException('Le préétabli AFFEBDS est réservé aux entreprises Maroc.');
        }
        $obligationCode = strtoupper((string) $obligation->code);
        $authority = strtoupper((string) ($obligation->authority ?? ''));
        if ($obligationCode !== 'CNSS_DECL' && ! str_contains($authority, 'CNSS')) {
            throw new PayrollException('Le préétabli AFFEBDS ne s’applique qu’aux obligations CNSS.');
        }

        $settings = is_array($company->settings) ? $company->settings : [];
        $affiliation = preg_replace('/\D+/', '', (string) ($settings['cnss_affiliation_number'] ?? '')) ?? '';
        $referencePeriod = Carbon::createFromFormat('Y-m', $period)->subMonthNoOverflow();
        $expectedPeriodToken = $referencePeriod->format('mY');

        $contents = $file->get();
        if (! is_string($contents) || $contents === '') {
            throw new PayrollException('Fichier préétabli illisible.');
        }

        $preetabli = $this->preetabliParser->parse(
            $contents,
            $file->getClientOriginalName() ?: 'AFFEBDS.txt',
            $affiliation !== '' ? $affiliation : null,
            $expectedPeriodToken,
        );

        $path = $file->storeAs(
            'declaration-preetablis/'.$company->id,
            sprintf(
                'AFFEBDS_%s_%s_%s.txt',
                $preetabli->affiliation,
                $preetabli->periodToken,
                now()->format('YmdHis'),
            ),
            'local',
        );

        $declaration = Declaration::query()->firstOrNew([
            'company_id' => $company->id,
            'compliance_obligation_id' => $obligation->id,
            'period' => $period,
        ]);

        if ($declaration->preetabli_path && Storage::disk('local')->exists($declaration->preetabli_path)) {
            Storage::disk('local')->delete($declaration->preetabli_path);
        }

        $declaration->preetabli_path = $path;
        $declaration->preetabli_meta = [
            'affiliation' => $preetabli->affiliation,
            'period_token' => $preetabli->periodToken,
            'transfer_id' => $preetabli->transferId,
            'issued_on' => $preetabli->issuedOn,
            'due_on' => $preetabli->dueOn,
            'city_code' => $preetabli->cityCode,
            'insured_count' => $preetabli->count(),
            'cnss_numbers' => $preetabli->cnssNumbers(),
            'warnings' => $preetabli->warnings,
            'source_filename' => $preetabli->sourceFilename,
            'uploaded_at' => now()->toIso8601String(),
            'uploaded_by' => $userId,
        ];
        if ($declaration->status === null || $declaration->status === '') {
            $declaration->status = 'draft';
        }
        $declaration->save();

        $declaration->events()->create([
            'user_id' => $userId,
            'event' => 'preetabli_imported',
            'details' => [
                'affiliation' => $preetabli->affiliation,
                'period_token' => $preetabli->periodToken,
                'insured_count' => $preetabli->count(),
                'source_filename' => $preetabli->sourceFilename,
            ],
        ]);

        return [
            'declaration' => $declaration->fresh(),
            'preetabli' => $preetabli,
        ];
    }

    /**
     * @return list<array{id: string, label: string, extension: string, available: bool, reason: ?string}>
     */
    public function availableFormats(Company $company, ComplianceObligation $obligation): array
    {
        $company->loadMissing('country');
        $country = strtoupper((string) ($company->country?->code ?? ''));
        $code = strtoupper((string) $obligation->code);
        $authority = strtoupper((string) ($obligation->authority ?? ''));

        $formats = [
            [
                'id' => self::FORMAT_CSV,
                'label' => 'CSV nominatif',
                'extension' => 'csv',
                'available' => true,
                'reason' => null,
            ],
            [
                'id' => self::FORMAT_XML,
                'label' => 'XML workfile (audit)',
                'extension' => 'xml',
                'available' => true,
                'reason' => null,
            ],
            [
                'id' => self::FORMAT_MA_BDS,
                'label' => 'BDS CNSS / DAMANCOM (.txt)',
                'extension' => 'txt',
                'available' => $country === 'MA' && (
                    $code === 'CNSS_DECL' || str_contains($authority, 'CNSS')
                ),
                'reason' => $country === 'MA'
                    ? null
                    : 'Réservé aux obligations CNSS Maroc.',
            ],
            [
                'id' => self::FORMAT_MA_DGI_IR,
                'label' => 'XML IR DGI (retenue à la source)',
                'extension' => 'xml',
                'available' => $country === 'MA' && (
                    $code === 'IR_DECL' || str_contains($authority, 'DGI') || $obligation->type === 'fiscal'
                ),
                'reason' => $country === 'MA'
                    ? null
                    : 'Réservé aux déclarations fiscales Maroc.',
            ],
            [
                'id' => self::FORMAT_CD_CNSS_DMFP,
                'label' => 'DMFP CNSS RDC (.csv)',
                'extension' => 'csv',
                'available' => $country === 'CD' && (
                    $code === 'CNSS_RDC_DECL' || str_contains($authority, 'CNSS')
                ),
                'reason' => $country === 'CD'
                    ? null
                    : 'Réservé aux obligations CNSS RDC.',
            ],
            [
                'id' => self::FORMAT_CD_DGI_IPR,
                'label' => 'Annexe IPR DGI RDC (.csv)',
                'extension' => 'csv',
                'available' => $country === 'CD' && (
                    $code === 'IPR_DECL' || str_contains($authority, 'DGI') || $obligation->type === 'fiscal'
                ),
                'reason' => $country === 'CD'
                    ? null
                    : 'Réservé aux déclarations fiscales RDC.',
            ],
        ];

        return array_map(function (array $format) {
            if ($format['available'] === false && $format['reason'] === null) {
                $format['reason'] = 'Format non applicable à cette obligation.';
            }

            return $format;
        }, $formats);
    }

    /**
     * @return array{
     *   filename: string,
     *   mime: string,
     *   content: string,
     *   meta: array<string, mixed>
     * }
     */
    public function export(
        Company $company,
        ComplianceObligation $obligation,
        string $period,
        string $format = self::FORMAT_CSV,
    ): array {
        $format = strtolower($format);
        if (! in_array($format, self::SUPPORTED_FORMATS, true)) {
            throw new PayrollException(
                'Format d\'export non supporté : '.$format.'. Formats : '.implode(', ', self::SUPPORTED_FORMATS)
            );
        }

        $available = collect($this->availableFormats($company, $obligation))
            ->firstWhere('id', $format);
        if (($available['available'] ?? false) !== true) {
            throw new PayrollException($available['reason'] ?? 'Format non disponible pour cette obligation.');
        }

        $dataset = $this->datasetBuilder->build($company, $obligation, $period);
        $preetabli = $format === self::FORMAT_MA_BDS
            ? $this->loadStoredPreetabli($company, $obligation, $period, $dataset)
            : null;

        $export = match ($format) {
            self::FORMAT_CSV => $this->exportCsv($dataset),
            self::FORMAT_XML => $this->xmlWorkfileExporter->export($dataset),
            self::FORMAT_MA_BDS => $this->maCnssBdsExporter->export($dataset, $preetabli),
            self::FORMAT_MA_DGI_IR => $this->maDgiIrXmlExporter->export($dataset),
            self::FORMAT_CD_CNSS_DMFP => $this->cdCnssDmfpExporter->export($dataset),
            self::FORMAT_CD_DGI_IPR => $this->cdDgiIprExporter->export($dataset),
        };

        $export['meta'] = array_merge($export['meta'], [
            'country' => $dataset->countryCode(),
            'obligation_code' => $dataset->obligation['code'],
            'period' => $period,
            'row_count' => $export['meta']['employee_count'] ?? $dataset->employeeCount(),
            'is_complete' => $dataset->isComplete,
            'warnings' => $dataset->warnings,
        ]);

        return $export;
    }

    /**
     * @return array{filename: string, mime: string, content: string, meta: array<string, mixed>}
     */
    private function exportCsv(DeclarationExportDataset $dataset): array
    {
        $rows = [[
            'matricule',
            'employee_id',
            'last_name',
            'first_name',
            'national_id',
            'social_security_number',
            'payroll_period',
            'payroll_status',
            'currency',
            'gross',
            'taxable',
            'net',
            'declared_days',
            'capped_gross',
            'situation_code',
            'rule_code',
            'employee_amount',
            'employer_amount',
            'obligation_code',
            'authority',
            'due_period',
            'due_date',
        ]];

        foreach ($dataset->employees as $employee) {
            $codes = $dataset->linkedCodes !== []
                ? $dataset->linkedCodes
                : ['_TOTAL'];
            foreach ($codes as $code) {
                $amounts = $employee['contributions'][$code] ?? [
                    'employee' => $employee['employee_total'],
                    'employer' => $employee['employer_total'],
                ];
                $rows[] = [
                    $employee['matricule'],
                    (string) $employee['employee_id'],
                    $employee['last_name'],
                    $employee['first_name'],
                    $employee['national_id'],
                    $employee['social_security_number'],
                    $employee['payroll_period'],
                    $employee['payroll_status'],
                    $employee['currency'],
                    number_format((float) $employee['gross'], 2, '.', ''),
                    number_format((float) $employee['taxable'], 2, '.', ''),
                    number_format((float) $employee['net'], 2, '.', ''),
                    (string) $employee['declared_days'],
                    number_format((float) $employee['capped_gross'], 2, '.', ''),
                    trim((string) $employee['situation_code']),
                    $code,
                    number_format((float) $amounts['employee'], 2, '.', ''),
                    number_format((float) $amounts['employer'], 2, '.', ''),
                    (string) $dataset->obligation['code'],
                    (string) ($dataset->obligation['authority'] ?? ''),
                    $dataset->duePeriod,
                    (string) ($dataset->reportRow['due_date'] ?? ''),
                ];
            }
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';');
        }
        rewind($handle);
        $content = stream_get_contents($handle) ?: '';
        fclose($handle);

        $safeCompany = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $dataset->company['name']) ?: 'company';
        $safeCode = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $dataset->obligation['code']) ?: 'obligation';

        return [
            'filename' => sprintf(
                'export-declaration-%s-%s-%s-%s.csv',
                $dataset->countryCode(),
                $safeCode,
                $safeCompany,
                $dataset->duePeriod,
            ),
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
            'meta' => [
                'format' => self::FORMAT_CSV,
                'employee_count' => $dataset->employeeCount(),
                'notice' => 'Export nominatif CSV (interop). Pour DAMANCOM utilisez le format ma_bds.',
            ],
        ];
    }

    private function loadStoredPreetabli(
        Company $company,
        ComplianceObligation $obligation,
        string $period,
        DeclarationExportDataset $dataset,
    ): ?AffeBdsPreetabli {
        $declaration = Declaration::query()
            ->where('company_id', $company->id)
            ->where('compliance_obligation_id', $obligation->id)
            ->where('period', $period)
            ->first();

        if ($declaration?->preetabli_path === null
            || ! Storage::disk('local')->exists($declaration->preetabli_path)
        ) {
            return null;
        }

        $contents = Storage::disk('local')->get($declaration->preetabli_path);
        if (! is_string($contents) || $contents === '') {
            return null;
        }

        $expectedPeriod = Carbon::parse($dataset->referenceStart)->format('mY');
        $affiliation = (string) ($dataset->company['cnss_affiliation_number'] ?? '');

        return $this->preetabliParser->parse(
            $contents,
            basename($declaration->preetabli_path),
            $affiliation !== '' ? $affiliation : null,
            $expectedPeriod,
        );
    }
}
