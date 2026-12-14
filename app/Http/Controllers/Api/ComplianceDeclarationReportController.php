<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\ComplianceDeclarationReportService;
use App\Application\Services\ComplianceEvolutionReportService;
use App\Application\Services\ComplianceOfficialExportService;
use App\Application\Services\AuditLogger;
use App\Application\Services\TenantCompanyScope;
use App\Domain\Company\Models\Company;
use App\Domain\Compliance\Models\ComplianceObligation;
use App\Domain\Compliance\Models\Declaration;
use App\Domain\Compliance\Models\DeclarationPayment;
use App\Engines\Exceptions\PayrollException;
use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ComplianceDeclarationReportController extends Controller
{
    public const LEGACY_SETTLEMENT_REFERENCE = '__LEGACY_FULL_SETTLEMENT__';

    public function __construct(
        private readonly ComplianceDeclarationReportService $reportService,
        private readonly ComplianceEvolutionReportService $evolutionReport,
        private readonly ComplianceOfficialExportService $officialExport,
        private readonly TenantCompanyScope $tenantScope,
        private readonly AuditLogger $audit,
    ) {
    }

    public function evolution(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'end_period' => ['nullable', 'date_format:Y-m'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);

        $companyId = $this->tenantScope->companyIdFor(
            $request->user(),
            isset($validated['company_id']) ? (int) $validated['company_id'] : null,
        );
        if ($companyId === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Une entreprise doit être sélectionnée.');
        }

        $company = Company::query()->with('country')->findOrFail($companyId);
        $this->tenantScope->ensureOwnsCompany($request->user(), $company->id);

        $data = $this->evolutionReport->build(
            $company,
            (int) ($validated['months'] ?? 12),
            $validated['end_period'] ?? null,
        );

        return response()->json(['data' => $data]);
    }

    public function downloadOfficialExport(Request $request): Response
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'format' => ['nullable', 'in:csv,xml,ma_bds,ma_dgi_ir'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);

        try {
            $export = $this->officialExport->export(
                $company,
                $obligation,
                $validated['period'],
                $validated['format'] ?? 'csv',
            );
        } catch (PayrollException $e) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
        }

        $this->audit->log('compliance_declaration.official_export_downloaded', $obligation, [
            'company_id' => $company->id,
            'obligation_id' => $obligation->id,
            'period' => $validated['period'],
            'format' => $export['meta']['format'],
            'row_count' => $export['meta']['row_count'] ?? null,
            'warnings' => $export['meta']['warnings'] ?? [],
        ], userId: $request->user()->id);

        $headers = [
            'Content-Type' => $export['mime'],
            'Content-Disposition' => 'attachment; filename="'.$export['filename'].'"',
            'X-Export-Complete' => ($export['meta']['is_complete'] ?? false) ? '1' : '0',
            'X-Export-Notice' => $export['meta']['notice'] ?? '',
            'X-Export-Format' => (string) ($export['meta']['format'] ?? ''),
        ];
        if (! empty($export['meta']['warnings'])) {
            $headers['X-Export-Warnings-Count'] = (string) count($export['meta']['warnings']);
        }

        return response($export['content'], Response::HTTP_OK, $headers);
    }

    public function availableExportFormats(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);

        return response()->json([
            'data' => [
                'obligation_id' => $obligation->id,
                'formats' => $this->officialExport->availableFormats($company, $obligation),
            ],
        ]);
    }

    public function storePreetabli(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'file' => ['required', 'file', 'max:10240'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);
        $upload = $request->file('file');
        $extension = strtolower((string) $upload->getClientOriginalExtension());
        abort_unless(
            in_array($extension, ['txt', ''], true)
                || str_contains(strtolower((string) $upload->getClientMimeType()), 'text'),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Le préétabli doit être un fichier .txt AFFEBDS.',
        );

        try {
            $result = $this->officialExport->storePreetabli(
                $company,
                $obligation,
                $validated['period'],
                $upload,
                $request->user()->id,
            );
        } catch (PayrollException $e) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
        }

        $preetabli = $result['preetabli'];
        $declaration = $result['declaration'];
        $this->audit->log('compliance_declaration.preetabli_imported', $declaration, [
            'company_id' => $company->id,
            'obligation_id' => $obligation->id,
            'period' => $validated['period'],
            'affiliation' => $preetabli->affiliation,
            'insured_count' => $preetabli->count(),
        ], userId: $request->user()->id);

        return response()->json([
            'data' => [
                'declaration_id' => $declaration->id,
                'period' => $declaration->period,
                'preetabli' => [
                    'affiliation' => $preetabli->affiliation,
                    'period_token' => $preetabli->periodToken,
                    'transfer_id' => $preetabli->transferId,
                    'insured_count' => $preetabli->count(),
                    'warnings' => $preetabli->warnings,
                    'source_filename' => $preetabli->sourceFilename,
                    'has_file' => $declaration->preetabli_path !== null,
                ],
            ],
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request): JsonResponse
    {
        $data = $this->buildReport($request);

        return response()->json(['data' => $data]);
    }

    public function downloadPdf(Request $request): Response
    {
        $data = $this->buildReport($request);
        $filename = sprintf(
            'rapport-declarations-%s-%s.pdf',
            preg_replace('/[^A-Za-z0-9._-]/', '_', $data['company']['name']),
            $data['period'],
        );

        return Pdf::loadView('reports.compliance-declarations', ['report' => $data])
            ->setPaper('a4', 'landscape')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->download($filename);
    }

    public function showReceipt(Request $request): Response
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);
        $report = $this->buildReport($request);
        $obligation = collect($report['obligations'])
            ->firstWhere('id', (int) $validated['obligation_id']);
        abort_unless($obligation !== null, Response::HTTP_NOT_FOUND);

        $filename = sprintf(
            'recu-declaration-%s-%s-%s.pdf',
            preg_replace('/[^A-Za-z0-9._-]/', '_', $report['company']['name']),
            preg_replace('/[^A-Za-z0-9._-]/', '_', $obligation['code']),
            $report['period'],
        );
        $pdf = Pdf::loadView('reports.compliance-declaration-receipt', [
            'report' => $report,
            'obligation' => $obligation,
            'generatedAt' => now(),
        ])
            ->setPaper('a4')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->output();

        return response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function updatePayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'is_paid' => ['required', 'boolean'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);

        $report = $this->reportService->build($company, $validated['period']);
        $row = collect($report['obligations'])->firstWhere('id', $obligation->id);
        abort_unless($row !== null, Response::HTTP_NOT_FOUND, 'Obligation absente du rapport de période.');

        $declaration = DB::transaction(function () use ($validated, $company, $obligation, $request, $row) {
            $declaration = Declaration::query()->firstOrNew([
                'company_id' => $company->id,
                'compliance_obligation_id' => $obligation->id,
                'period' => $validated['period'],
            ]);
            $declaration->save();

            if ($validated['is_paid']) {
                abort_unless(
                    ($row['is_complete'] ?? false) === true,
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'Impossible de soldier : montants incomplets (bulletins manquants ou parts employeur absentes).',
                );

                foreach ($row['amounts'] ?? [] as $amount) {
                    $remaining = (float) ($amount['remaining'] ?? 0);
                    if ($remaining <= 0) {
                        continue;
                    }
                    $payment = $declaration->payments()->create([
                        'amount' => $remaining,
                        'currency' => strtoupper((string) $amount['currency']),
                        'paid_at' => now(),
                        'reference' => self::LEGACY_SETTLEMENT_REFERENCE,
                        'notes' => 'Soldé automatiquement depuis le marquage rapide (legacy).',
                        'paid_by' => $request->user()->id,
                    ]);
                    $declaration->events()->create([
                        'user_id' => $request->user()->id,
                        'event' => 'payment_recorded',
                        'details' => [
                            'payment_id' => $payment->id,
                            'amount' => (float) $payment->amount,
                            'currency' => $payment->currency,
                            'reference' => $payment->reference,
                            'via' => 'legacy_settle',
                        ],
                    ]);
                }

                $declaration->paid_at = now();
                $declaration->paid_by = $request->user()->id;
                $declaration->save();
                $declaration->events()->create([
                    'user_id' => $request->user()->id,
                    'event' => 'payment_marked_legacy',
                    'details' => ['period' => $validated['period'], 'converted_to_payments' => true],
                ]);
            } else {
                $manualPayments = $declaration->payments()
                    ->where(function ($q) {
                        $q->whereNull('reference')
                            ->orWhere('reference', '!=', self::LEGACY_SETTLEMENT_REFERENCE);
                    })
                    ->exists();
                abort_unless(
                    ! $manualPayments,
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'Des paiements structurés existent déjà. Annulez-les individuellement plutôt que d’utiliser le marquage rapide.',
                );

                $declaration->payments()
                    ->where('reference', self::LEGACY_SETTLEMENT_REFERENCE)
                    ->delete();
                $declaration->paid_at = null;
                $declaration->paid_by = null;
                $declaration->save();
                $declaration->events()->create([
                    'user_id' => $request->user()->id,
                    'event' => 'payment_unmarked_legacy',
                    'details' => ['period' => $validated['period']],
                ]);
            }

            $this->audit->log(
                $validated['is_paid'] ? 'compliance_declaration.payment_marked' : 'compliance_declaration.payment_unmarked',
                $declaration,
                [
                    'company_id' => $company->id,
                    'obligation_id' => $obligation->id,
                    'period' => $validated['period'],
                    'converted_to_payments' => (bool) $validated['is_paid'],
                ],
                userId: $request->user()->id,
            );

            return $declaration->load('paidBy:id,name');
        });

        return response()->json([
            'data' => [
                'obligation_id' => $obligation->id,
                'period' => $declaration->period,
                'is_paid' => $declaration->paid_at !== null,
                'paid_at' => $declaration->paid_at?->toIso8601String(),
                'paid_by' => $declaration->paidBy?->name,
            ],
        ]);
    }

    public function updateFiling(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'status' => ['required', 'in:draft,generated,submitted,accepted,rejected'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'rejection_reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:5000'],
            'submitted_at' => ['nullable', 'date'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);

        $declaration = DB::transaction(function () use ($validated, $request, $company, $obligation) {
            $declaration = Declaration::query()->firstOrNew([
                'company_id' => $company->id,
                'compliance_obligation_id' => $obligation->id,
                'period' => $validated['period'],
            ]);
            $previousStatus = $declaration->exists ? $declaration->status : 'draft';
            $nextStatus = $validated['status'];
            $this->assertFilingTransition($previousStatus, $nextStatus);

            if ($nextStatus === 'generated' && $declaration->generated_at === null) {
                $declaration->generated_at = now();
            }
            if ($nextStatus === 'submitted') {
                $declaration->submitted_at = $validated['submitted_at'] ?? $declaration->submitted_at ?? now();
                $declaration->submitted_by = $request->user()->id;
            }
            if ($nextStatus === 'draft') {
                $declaration->submitted_at = null;
                $declaration->submitted_by = null;
                $declaration->external_reference = null;
                $declaration->rejection_reason = null;
            }

            $declaration->status = $nextStatus;
            $declaration->external_reference = $validated['external_reference']
                ?? $declaration->external_reference;
            $declaration->rejection_reason = $nextStatus === 'rejected'
                ? $validated['rejection_reason']
                : null;

            if (in_array($nextStatus, ['generated', 'submitted'], true)) {
                $report = $this->reportService->build($company, $validated['period']);
                $obligationSnapshot = collect($report['obligations'])
                    ->firstWhere('id', $obligation->id);
                $declaration->payload = [
                    'frozen_at' => now()->toIso8601String(),
                    'frozen_on_status' => $nextStatus,
                    'period' => $validated['period'],
                    'company' => $report['company'],
                    'obligation' => $obligationSnapshot,
                    'report_is_complete' => $report['is_complete'] ?? false,
                    'notice' => $report['notice'] ?? null,
                ];
            }

            if ($request->hasFile('file')) {
                $newPath = $request->file('file')->store('declaration-submissions', 'local');
                if ($declaration->file_path && Storage::disk('local')->exists($declaration->file_path)) {
                    Storage::disk('local')->delete($declaration->file_path);
                }
                $declaration->file_path = $newPath;
            }

            $declaration->save();
            $declaration->events()->create([
                'user_id' => $request->user()->id,
                'event' => 'filing_status_changed',
                'details' => [
                    'from' => $previousStatus,
                    'to' => $nextStatus,
                    'external_reference' => $declaration->external_reference,
                    'rejection_reason' => $declaration->rejection_reason,
                    'has_file' => $declaration->file_path !== null,
                    'payload_frozen' => in_array($nextStatus, ['generated', 'submitted'], true),
                ],
            ]);
            $this->audit->log('compliance_declaration.filing_status_changed', $declaration, [
                'company_id' => $company->id,
                'obligation_id' => $obligation->id,
                'period' => $validated['period'],
                'from' => $previousStatus,
                'to' => $nextStatus,
                'payload_frozen' => in_array($nextStatus, ['generated', 'submitted'], true),
            ], userId: $request->user()->id);

            return $declaration;
        });

        return response()->json(['data' => $this->formatDeclaration($declaration->fresh())]);
    }

    public function storePayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'obligation_id' => ['required', 'integer', 'exists:compliance_obligations,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'currency' => ['required', 'string', 'size:3'],
            'paid_at' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'proof' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        [$company, $obligation] = $this->resolveCompanyAndObligation($request, $validated);

        $proofPath = $request->hasFile('proof')
            ? $request->file('proof')->store('declaration-payments', 'local')
            : null;

        $payment = DB::transaction(function () use ($validated, $request, $company, $obligation, $proofPath) {
            $declaration = Declaration::query()->firstOrNew([
                'company_id' => $company->id,
                'compliance_obligation_id' => $obligation->id,
                'period' => $validated['period'],
            ]);
            $declaration->save();

            $payment = $declaration->payments()->create([
                'amount' => $validated['amount'],
                'currency' => strtoupper($validated['currency']),
                'paid_at' => $validated['paid_at'],
                'reference' => $validated['reference'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'proof_path' => $proofPath,
                'paid_by' => $request->user()->id,
            ]);
            $declaration->events()->create([
                'user_id' => $request->user()->id,
                'event' => 'payment_recorded',
                'details' => [
                    'payment_id' => $payment->id,
                    'amount' => (float) $payment->amount,
                    'currency' => $payment->currency,
                    'reference' => $payment->reference,
                    'has_proof' => $payment->proof_path !== null,
                ],
            ]);
            $this->audit->log('compliance_declaration.payment_recorded', $payment, [
                'company_id' => $company->id,
                'obligation_id' => $obligation->id,
                'period' => $validated['period'],
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'reference' => $payment->reference,
            ], userId: $request->user()->id);

            return $payment->load('paidBy:id,name');
        });

        return response()->json([
            'data' => [
                'id' => $payment->id,
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'reference' => $payment->reference,
                'paid_by' => $payment->paidBy?->name,
                'has_proof' => $payment->proof_path !== null,
            ],
        ], Response::HTTP_CREATED);
    }

    public function downloadSubmissionFile(Request $request, Declaration $declaration): Response
    {
        $this->tenantScope->ensureOwnsCompany($request->user(), $declaration->company_id);
        abort_unless($declaration->file_path && Storage::disk('local')->exists($declaration->file_path), Response::HTTP_NOT_FOUND);

        return Storage::disk('local')->download($declaration->file_path);
    }

    public function downloadPaymentProof(Request $request, Declaration $declaration, DeclarationPayment $payment): Response
    {
        $this->tenantScope->ensureOwnsCompany($request->user(), $declaration->company_id);
        abort_unless((int) $payment->declaration_id === (int) $declaration->id, Response::HTTP_NOT_FOUND);
        abort_unless($payment->proof_path && Storage::disk('local')->exists($payment->proof_path), Response::HTTP_NOT_FOUND);

        return Storage::disk('local')->download($payment->proof_path);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(Request $request): array
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);
        $companyId = $this->tenantScope->companyIdFor(
            $request->user(),
            isset($validated['company_id']) ? (int) $validated['company_id'] : null,
        );

        if ($companyId === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Une entreprise doit être sélectionnée.');
        }

        $company = Company::query()->with('country')->findOrFail($companyId);
        $this->tenantScope->ensureOwnsCompany($request->user(), $company->id);

        $report = $this->reportService->build($company, $validated['period']);
        $obligations = ComplianceObligation::query()
            ->whereIn('id', collect($report['obligations'])->pluck('id'))
            ->get()
            ->keyBy('id');
        $declarations = Declaration::query()
            ->where('company_id', $company->id)
            ->where('period', $validated['period'])
            ->whereIn('compliance_obligation_id', $obligations->keys())
            ->get()
            ->keyBy('compliance_obligation_id');

        $report['obligations'] = collect($report['obligations'])
            ->map(function (array $row) use ($company, $obligations, $declarations) {
                $obligation = $obligations->get($row['id']);
                $row['export_formats'] = $obligation
                    ? $this->officialExport->availableFormats($company, $obligation)
                    : [];
                $declaration = $declarations->get($row['id']);
                $meta = is_array($declaration?->preetabli_meta) ? $declaration->preetabli_meta : [];
                $row['preetabli'] = [
                    'has_file' => $declaration?->preetabli_path !== null,
                    'affiliation' => $meta['affiliation'] ?? null,
                    'period_token' => $meta['period_token'] ?? null,
                    'transfer_id' => $meta['transfer_id'] ?? null,
                    'insured_count' => $meta['insured_count'] ?? null,
                    'source_filename' => $meta['source_filename'] ?? null,
                    'uploaded_at' => $meta['uploaded_at'] ?? null,
                    'warnings' => $meta['warnings'] ?? [],
                ];

                return $row;
            })
            ->values()
            ->all();

        return $report;
    }

    /**
     * @param array<string, mixed> $validated
     * @return array{Company, ComplianceObligation}
     */
    private function resolveCompanyAndObligation(Request $request, array $validated): array
    {
        $companyId = $this->tenantScope->companyIdFor(
            $request->user(),
            isset($validated['company_id']) ? (int) $validated['company_id'] : null,
        );
        if ($companyId === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Une entreprise doit être sélectionnée.');
        }

        $company = Company::query()->findOrFail($companyId);
        $this->tenantScope->ensureOwnsCompany($request->user(), $company->id);
        $obligation = ComplianceObligation::query()
            ->whereKey($validated['obligation_id'])
            ->where('country_id', $company->country_id)
            ->firstOrFail();

        return [$company, $obligation];
    }

    private function assertFilingTransition(string $current, string $next): void
    {
        $transitions = [
            'draft' => ['draft', 'generated', 'submitted'],
            'generated' => ['generated', 'submitted', 'draft'],
            'submitted' => ['submitted', 'accepted', 'rejected'],
            'accepted' => ['accepted'],
            'rejected' => ['rejected', 'generated', 'submitted'],
        ];
        abort_unless(
            in_array($next, $transitions[$current] ?? [], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Transition de déclaration invalide : {$current} → {$next}.",
        );
    }

    /** @return array<string, mixed> */
    private function formatDeclaration(Declaration $declaration): array
    {
        return [
            'id' => $declaration->id,
            'period' => $declaration->period,
            'status' => $declaration->status,
            'external_reference' => $declaration->external_reference,
            'rejection_reason' => $declaration->rejection_reason,
            'generated_at' => $declaration->generated_at?->toIso8601String(),
            'submitted_at' => $declaration->submitted_at?->toIso8601String(),
            'submitted_by' => $declaration->submittedBy?->name,
            'has_file' => $declaration->file_path !== null,
        ];
    }
}
