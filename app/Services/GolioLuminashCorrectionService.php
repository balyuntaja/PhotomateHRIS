<?php

namespace App\Services;

use App\Models\ApprovalLog;
use App\Models\BoothHppAuditLog;
use App\Models\BoothSessionHpp;
use App\Models\Cabang;
use App\Models\InventoryTransaction;
use App\Models\Karyawan;
use App\Models\LuminashImportBatch;
use App\Models\LuminashImportRow;
use App\Models\SessionReport;
use App\Models\SessionTransaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Audit & koreksi idempoten data historis Rekap Sesi Golio dari sumber CSV Luminash,
 * beserta sinkronisasi Manajemen HPP dan audit/penyesuaian ledger inventory terkait.
 */
class GolioLuminashCorrectionService
{
    public const MANUAL_VERIFICATION_ISSUE = 'Sumber data jumlah cetak CSV Luminash tidak tersedia atau tidak lengkap — perlu pemeriksaan manual.';

    public function __construct(
        protected LuminashImportService $luminashImportService,
        protected BoothHppService $boothHppService,
        protected SessionReportInventoryService $inventoryService,
    ) {}

    /**
     * Audit seluruh rekap sesi Golio (atau filter tanggal tertentu) dan lakukan koreksi bila dryRun = false.
     *
     * @param  array<int, string>  $csvPaths  Path file CSV Luminash opsional (disk local atau path absolut/relatif) untuk pencocokan tambahan.
     * @return array{
     *     dry_run: bool,
     *     reports_scanned: int,
     *     reports_needing_correction: int,
     *     reports_corrected: int,
     *     reports_already_accurate: int,
     *     reports_manual_verification: int,
     *     total_delta_sheets: int,
     *     total_delta_sessions: int,
     *     hpp_created: int,
     *     hpp_corrected: int,
     *     hpp_posted_flagged: int,
     *     inventory_adjusted: int,
     *     inventory_manual_branch: int,
     *     batches_updated: int,
     *     details: array<int, array<string, mixed>>
     * }
     */
    public function auditAndCorrect(
        bool $dryRun = true,
        array $csvPaths = [],
        ?string $reportDate = null,
        ?Karyawan $actor = null,
    ): array {
        $externalCsvByOrderId = $this->loadExternalCsvMap($csvPaths);
        $golioCabangIds = $this->resolveGolioCabangIds();

        $summary = [
            'dry_run' => $dryRun,
            'reports_scanned' => 0,
            'reports_needing_correction' => 0,
            'reports_corrected' => 0,
            'reports_already_accurate' => 0,
            'reports_manual_verification' => 0,
            'total_delta_sheets' => 0,
            'total_delta_sessions' => 0,
            'hpp_created' => 0,
            'hpp_corrected' => 0,
            'hpp_posted_flagged' => 0,
            'inventory_adjusted' => 0,
            'inventory_manual_branch' => 0,
            'batches_updated' => 0,
            'details' => [],
        ];

        if ($golioCabangIds === []) {
            return $summary;
        }

        $query = SessionReport::query()
            ->whereIn('cabang_id', $golioCabangIds)
            ->with(['cabang', 'transactions'])
            ->orderBy('report_date')
            ->orderBy('id');

        if (filled($reportDate)) {
            $query->whereDate('report_date', Carbon::parse($reportDate)->toDateString());
        }

        $reports = $query->get();
        $summary['reports_scanned'] = $reports->count();

        foreach ($reports as $report) {
            $itemResult = $this->processReport($report, $externalCsvByOrderId, $dryRun, $actor);

            if ($itemResult['status'] === 'manual_verification') {
                $summary['reports_manual_verification']++;
            } elseif ($itemResult['status'] === 'corrected' || $itemResult['status'] === 'needs_correction') {
                $summary['reports_needing_correction']++;
                if (! $dryRun && $itemResult['report_changed']) {
                    $summary['reports_corrected']++;
                }
                $summary['total_delta_sheets'] += $itemResult['delta_sheets'];
                $summary['total_delta_sessions'] += $itemResult['delta_sessions'];
            } else {
                $summary['reports_already_accurate']++;
            }

            if ($itemResult['hpp_action'] === 'created') {
                $summary['hpp_created']++;
            } elseif ($itemResult['hpp_action'] === 'corrected') {
                $summary['hpp_corrected']++;
            } elseif ($itemResult['hpp_action'] === 'posted_flagged') {
                $summary['hpp_posted_flagged']++;
            }

            if ($itemResult['inventory_action'] === 'adjusted') {
                $summary['inventory_adjusted']++;
            } elseif ($itemResult['inventory_action'] === 'manual_branch') {
                $summary['inventory_manual_branch']++;
            }

            $summary['details'][] = $itemResult;
        }

        if (! $dryRun && Schema::hasColumn('luminash_import_batches', 'total_sheets')) {
            $summary['batches_updated'] = $this->reconcileBatchPrintTotals();
        }

        return $summary;
    }

    /**
     * @param  array<string, array<string, mixed>>  $externalCsvByOrderId
     * @return array<string, mixed>
     */
    protected function processReport(
        SessionReport $report,
        array $externalCsvByOrderId,
        bool $dryRun,
        ?Karyawan $actor,
    ): array {
        $resolved = $this->resolveAuthoritativeSources($report, $externalCsvByOrderId);

        if (! $resolved['complete']) {
            $alreadyFlagged = (bool) $report->needs_manual_sheet_verification
                && in_array(self::MANUAL_VERIFICATION_ISSUE, (array) ($report->validation_issues ?? []), true);

            if (! $dryRun && ! $alreadyFlagged) {
                $issues = array_values(array_unique(array_merge(
                    (array) ($report->validation_issues ?? []),
                    [self::MANUAL_VERIFICATION_ISSUE]
                )));

                $report->forceFill([
                    'needs_manual_sheet_verification' => true,
                    'validation_status' => 'HAS_ISSUE',
                    'validation_issues' => $issues,
                ])->saveQuietly();
            }

            return [
                'report_id' => $report->id,
                'report_number' => $report->report_number,
                'report_date' => $report->report_date?->toDateString(),
                'status' => 'manual_verification',
                'reason' => $resolved['reason'],
                'old_sessions' => (int) $report->total_transactions,
                'new_sessions' => (int) $report->total_transactions,
                'old_sheets' => (int) $report->total_sessions,
                'new_sheets' => (int) $report->total_sessions,
                'delta_sessions' => 0,
                'delta_sheets' => 0,
                'revenue' => (int) $report->grand_total_amount,
                'report_changed' => false,
                'hpp_action' => 'none',
                'inventory_action' => 'none',
            ];
        }

        $expectedSessions = $resolved['total_sessions'];
        $expectedSheets = $resolved['total_sheets'];
        $oldSessions = (int) $report->total_transactions;
        $oldSheets = (int) $report->total_sessions;

        $trxUpdates = $resolved['transaction_updates'];
        $reportNeedsUpdate = $oldSessions !== $expectedSessions
            || $oldSheets !== $expectedSheets
            || (int) $report->total_cash_sessions !== $resolved['cash_sheets']
            || (int) $report->total_cash_transactions !== $resolved['cash_sessions']
            || (int) $report->total_qris_sessions !== $resolved['qris_sheets']
            || (int) $report->total_qris_transactions !== $resolved['qris_sessions']
            || (bool) $report->needs_manual_sheet_verification
            || $trxUpdates !== [];

        $hppAction = 'none';
        $inventoryAction = 'none';

        if ($dryRun) {
            $hppStatus = $this->inspectHppSyncAction($report, $expectedSessions, $expectedSheets);
            $invStatus = $this->inspectInventorySyncAction($report);

            return [
                'report_id' => $report->id,
                'report_number' => $report->report_number,
                'report_date' => $report->report_date?->toDateString(),
                'status' => ($reportNeedsUpdate || $hppStatus !== 'none' || $invStatus === 'needs_adjustment')
                    ? 'needs_correction'
                    : 'ok',
                'reason' => $reportNeedsUpdate ? 'Ketidaksesuaian sesi/lembar dengan data CSV Luminash.' : 'Sesuai.',
                'old_sessions' => $oldSessions,
                'new_sessions' => $expectedSessions,
                'old_sheets' => $oldSheets,
                'new_sheets' => $expectedSheets,
                'delta_sessions' => $expectedSessions - $oldSessions,
                'delta_sheets' => $expectedSheets - $oldSheets,
                'revenue' => (int) $report->grand_total_amount,
                'report_changed' => $reportNeedsUpdate,
                'hpp_action' => $hppStatus,
                'inventory_action' => $invStatus,
            ];
        }

        DB::transaction(function () use (
            $report,
            $resolved,
            $trxUpdates,
            $oldSessions,
            $oldSheets,
            $expectedSessions,
            $expectedSheets,
            $reportNeedsUpdate,
            $actor,
            &$hppAction,
            &$inventoryAction
        ): void {
            /** @var SessionReport $lockedReport */
            $lockedReport = SessionReport::query()->lockForUpdate()->findOrFail($report->id);

            $actuallyChanged = false;

            foreach ($trxUpdates as $trxId => $targetSheetCount) {
                $trx = SessionTransaction::query()->where('session_report_id', $lockedReport->id)->find($trxId);
                if ($trx && (int) $trx->session_count !== (int) $targetSheetCount) {
                    $trx->session_count = (int) $targetSheetCount;
                    $trx->saveQuietly();
                    $actuallyChanged = true;
                }
            }

            $cleanedIssues = array_values(array_filter(
                (array) ($lockedReport->validation_issues ?? []),
                fn ($issue): bool => $issue !== self::MANUAL_VERIFICATION_ISSUE
            ));

            $nextValidationStatus = $cleanedIssues === [] ? 'VALID' : 'HAS_ISSUE';

            $dirtyOnReport = (int) $lockedReport->total_transactions !== $expectedSessions
                || (int) $lockedReport->total_sessions !== $expectedSheets
                || (int) $lockedReport->total_cash_sessions !== $resolved['cash_sheets']
                || (int) $lockedReport->total_cash_transactions !== $resolved['cash_sessions']
                || (int) $lockedReport->total_qris_sessions !== $resolved['qris_sheets']
                || (int) $lockedReport->total_qris_transactions !== $resolved['qris_sessions']
                || (bool) $lockedReport->needs_manual_sheet_verification
                || $cleanedIssues !== (array) ($lockedReport->validation_issues ?? []);

            if ($dirtyOnReport) {
                $lockedReport->forceFill([
                    'total_transactions' => $expectedSessions,
                    'total_sessions' => $expectedSheets,
                    'total_cash_sessions' => $resolved['cash_sheets'],
                    'total_cash_transactions' => $resolved['cash_sessions'],
                    'total_qris_sessions' => $resolved['qris_sheets'],
                    'total_qris_transactions' => $resolved['qris_sessions'],
                    'needs_manual_sheet_verification' => false,
                    'validation_issues' => $cleanedIssues,
                    'validation_status' => $nextValidationStatus,
                ])->saveQuietly();

                $actuallyChanged = true;
            }

            if ($actuallyChanged) {
                $logActorId = $actor?->karyawan_id
                    ?? $lockedReport->submitted_by
                    ?? Karyawan::query()->orderBy('karyawan_id')->value('karyawan_id');

                if ($logActorId) {
                    ApprovalLog::create([
                        'session_report_id' => $lockedReport->id,
                        'user_id' => $logActorId,
                        'action' => 'SHEETS_CORRECTED',
                        'note' => sprintf(
                            'Audit & koreksi Luminash CSV: Total Sesi %d → %d, Total Lembar %d → %d (nominal %s tidak berubah).',
                            $oldSessions,
                            $expectedSessions,
                            $oldSheets,
                            $expectedSheets,
                            number_format((int) $lockedReport->grand_total_amount, 0, ',', '.')
                        ),
                        'created_at' => now(),
                    ]);
                }
            }

            $hppAction = $this->syncHppForReport($lockedReport, $expectedSessions, $expectedSheets, $actor);
            $inventoryAction = $this->syncInventoryForReport($lockedReport, $actor);
        });

        return [
            'report_id' => $report->id,
            'report_number' => $report->report_number,
            'report_date' => $report->report_date?->toDateString(),
            'status' => ($reportNeedsUpdate || $hppAction !== 'none' || $inventoryAction === 'adjusted')
                ? 'corrected'
                : 'ok',
            'reason' => $reportNeedsUpdate ? 'Dikoreksi sesuai data CSV Luminash.' : 'Sudah sesuai.',
            'old_sessions' => $oldSessions,
            'new_sessions' => $expectedSessions,
            'old_sheets' => $oldSheets,
            'new_sheets' => $expectedSheets,
            'delta_sessions' => $expectedSessions - $oldSessions,
            'delta_sheets' => $expectedSheets - $oldSheets,
            'revenue' => (int) $report->grand_total_amount,
            'report_changed' => $reportNeedsUpdate,
            'hpp_action' => $hppAction,
            'inventory_action' => $inventoryAction,
        ];
    }

    /**
     * Cocokkan setiap transaksi pada rekap dengan sumber LuminashImportRow atau file CSV eksternal.
     *
     * @param  array<string, array<string, mixed>>  $externalCsvByOrderId
     * @return array<string, mixed>
     */
    protected function resolveAuthoritativeSources(SessionReport $report, array $externalCsvByOrderId): array
    {
        $transactions = $report->transactions()->orderBy('id')->get();
        $linkedRows = LuminashImportRow::query()
            ->where('session_report_id', $report->id)
            ->where('result', LuminashImportRow::RESULT_IMPORTED)
            ->get()
            ->keyBy('order_id');

        if ($transactions->isEmpty()) {
            return [
                'complete' => false,
                'reason' => 'Rekap sesi belum memiliki rincian transaksi untuk diaudit.',
            ];
        }

        $totalSheets = 0;
        $totalSessions = $transactions->count();
        $cashSheets = 0;
        $cashSessions = 0;
        $qrisSheets = 0;
        $qrisSessions = 0;
        $sourceAmountSum = 0;
        $transactionUpdates = [];
        $missingOrderIds = [];

        foreach ($transactions as $trx) {
            $orderId = $this->extractOrderId((string) $trx->notes);
            $source = null;

            if ($orderId !== null && isset($externalCsvByOrderId[$orderId])) {
                $source = [
                    'sheet_count' => $externalCsvByOrderId[$orderId]['sheet_count'],
                    'amount' => $externalCsvByOrderId[$orderId]['amount'],
                    'order_id' => $orderId,
                ];
            } elseif ($orderId !== null && $linkedRows->has($orderId)) {
                /** @var LuminashImportRow $row */
                $row = $linkedRows->get($orderId);
                $source = [
                    'sheet_count' => $row->effective_sheet_count,
                    'amount' => $row->amount,
                    'order_id' => $orderId,
                ];
            } elseif ($orderId !== null) {
                $dbRow = LuminashImportRow::query()
                    ->where('order_id', $orderId)
                    ->where('result', LuminashImportRow::RESULT_IMPORTED)
                    ->first();

                if ($dbRow) {
                    $source = [
                        'sheet_count' => $dbRow->effective_sheet_count,
                        'amount' => $dbRow->amount,
                        'order_id' => $orderId,
                    ];
                }
            }

            if ($source === null || $source['sheet_count'] === null || (int) $source['sheet_count'] < 1) {
                $missingOrderIds[] = $orderId ?? ('TRX#' . $trx->id);
                continue;
            }

            $sheetCount = (int) $source['sheet_count'];
            $sourceAmountSum += (int) ($source['amount'] ?? 0);

            if ((int) $trx->session_count !== $sheetCount) {
                $transactionUpdates[$trx->id] = $sheetCount;
            }

            $totalSheets += $sheetCount;

            if (strtoupper((string) $trx->payment_method) === 'QRIS') {
                $qrisSessions++;
                $qrisSheets += $sheetCount;
            } else {
                $cashSessions++;
                $cashSheets += $sheetCount;
            }
        }

        if ($missingOrderIds !== []) {
            return [
                'complete' => false,
                'reason' => 'Data sumber cetak CSV tidak ditemukan/lengkap untuk order: ' . implode(', ', array_slice($missingOrderIds, 0, 5)) . (count($missingOrderIds) > 5 ? '…' : ''),
            ];
        }

        if ($linkedRows->isNotEmpty() && $linkedRows->count() !== $transactions->count()) {
            return [
                'complete' => false,
                'reason' => sprintf(
                    'Jumlah baris sumber Luminash (%d) tidak sama dengan jumlah transaksi rekap (%d).',
                    $linkedRows->count(),
                    $transactions->count()
                ),
            ];
        }

        if ($sourceAmountSum !== (int) $report->grand_total_amount) {
            return [
                'complete' => false,
                'reason' => sprintf(
                    'Nominal sumber CSV (%s) berbeda dengan Grand Total rekap (%s).',
                    number_format($sourceAmountSum, 0, ',', '.'),
                    number_format((int) $report->grand_total_amount, 0, ',', '.')
                ),
            ];
        }

        return [
            'complete' => true,
            'total_sessions' => $totalSessions,
            'total_sheets' => $totalSheets,
            'cash_sessions' => $cashSessions,
            'cash_sheets' => $cashSheets,
            'qris_sessions' => $qrisSessions,
            'qris_sheets' => $qrisSheets,
            'transaction_updates' => $transactionUpdates,
        ];
    }

    protected function inspectHppSyncAction(SessionReport $report, int $expectedSessions, int $expectedSheets): string
    {
        if (! Schema::hasTable('booth_session_hpp') || $report->status !== SessionReport::STATUS_APPROVED) {
            return 'none';
        }

        $hpp = BoothSessionHpp::query()->where('session_report_id', $report->id)->first();
        if (! $hpp) {
            return 'created';
        }

        if ((int) $hpp->total_sheets === $expectedSheets && (int) $hpp->total_sessions === $expectedSessions) {
            return 'none';
        }

        return $hpp->isPosted() ? 'posted_flagged' : 'corrected';
    }

    protected function syncHppForReport(SessionReport $report, int $expectedSessions, int $expectedSheets, ?Karyawan $actor): string
    {
        if (! Schema::hasTable('booth_session_hpp') || $report->status !== SessionReport::STATUS_APPROVED) {
            return 'none';
        }

        $hpp = BoothSessionHpp::query()->where('session_report_id', $report->id)->lockForUpdate()->first();

        if (! $hpp) {
            $defaultRate = (float) (\App\Models\BoothSessionHppSetting::query()
                ->where('booth_type', BoothSessionHpp::BOOTH_GOLIO)
                ->value('default_rate_per_sheet') ?? 0);
            $hasDefaultRate = $defaultRate > 0;

            $created = BoothSessionHpp::create([
                'session_report_id' => $report->id,
                'booth_type' => BoothSessionHpp::BOOTH_GOLIO,
                'cabang_id' => $report->cabang_id,
                'report_date' => $report->report_date,
                'total_sheets' => $expectedSheets,
                'total_sessions' => $expectedSessions,
                'revenue' => (float) $report->grand_total_amount,
                'hpp_rate_per_sheet' => $hasDefaultRate ? $defaultRate : null,
                'total_hpp' => $hasDefaultRate ? round($expectedSheets * $defaultRate) : 0,
                'status' => $hasDefaultRate ? BoothSessionHpp::STATUS_CALCULATED : BoothSessionHpp::STATUS_PENDING,
                'reconciliation_status' => BoothSessionHpp::RECON_BALANCED,
            ]);

            BoothHppAuditLog::create([
                'booth_session_hpp_id' => $created->id,
                'user_id' => $actor?->karyawan_id,
                'action' => 'sheets_synced',
                'reason' => "Sinkronisasi HPP Golio dari audit Luminash ({$expectedSheets} lembar / {$expectedSessions} sesi).",
                'old_values' => null,
                'new_values' => [
                    'total_sheets' => $expectedSheets,
                    'total_sessions' => $expectedSessions,
                    'total_hpp' => $created->total_hpp,
                ],
                'created_at' => now(),
            ]);

            return 'created';
        }

        $needsSheetUpdate = (int) $hpp->total_sheets !== $expectedSheets || (int) $hpp->total_sessions !== $expectedSessions;
        $expectedTotalHpp = $hpp->hpp_rate_per_sheet !== null
            ? (float) round($expectedSheets * (float) $hpp->hpp_rate_per_sheet)
            : (float) $hpp->total_hpp;
        $needsHppUpdate = abs((float) $hpp->total_hpp - $expectedTotalHpp) > 0.01;

        if (! $needsSheetUpdate && ! $needsHppUpdate) {
            return 'none';
        }

        // Bila sudah diposting ke FinancialTransaction akuntansi, jangan mengubah jurnal akuntansi diam-diam;
        // tandai status rekonsiliasi agar Admin melakukan reopen & re-post secara resmi.
        if ($hpp->isPosted()) {
            $note = sprintf(
                'Selisih lembar hasil audit Luminash: operasional %d lembar (%d sesi), HPP terposting %d lembar.',
                $expectedSheets,
                $expectedSessions,
                (int) $hpp->total_sheets
            );

            $alreadyFlagged = $hpp->reconciliation_status === BoothSessionHpp::RECON_UNBALANCED
                && (string) $hpp->notes === $note;

            if (! $alreadyFlagged) {
                $oldValues = [
                    'reconciliation_status' => $hpp->reconciliation_status,
                    'notes' => $hpp->notes,
                ];

                $hpp->reconciliation_status = BoothSessionHpp::RECON_UNBALANCED;
                $hpp->notes = $note;
                $hpp->save();

                BoothHppAuditLog::create([
                    'booth_session_hpp_id' => $hpp->id,
                    'user_id' => $actor?->karyawan_id,
                    'action' => 'sheets_mismatch_posted',
                    'reason' => $note,
                    'old_values' => $oldValues,
                    'new_values' => [
                        'reconciliation_status' => BoothSessionHpp::RECON_UNBALANCED,
                        'expected_sheets' => $expectedSheets,
                        'expected_sessions' => $expectedSessions,
                    ],
                    'created_at' => now(),
                ]);
            }

            return 'posted_flagged';
        }

        $oldValues = [
            'total_sheets' => (int) $hpp->total_sheets,
            'total_sessions' => (int) $hpp->total_sessions,
            'total_hpp' => (float) $hpp->total_hpp,
            'reconciliation_status' => $hpp->reconciliation_status,
        ];

        $hpp->total_sheets = $expectedSheets;
        $hpp->total_sessions = $expectedSessions;
        $hpp->revenue = (float) $report->grand_total_amount;
        $hpp->total_hpp = $expectedTotalHpp;
        $hpp->reconciliation_status = BoothSessionHpp::RECON_BALANCED;
        $hpp->save();

        BoothHppAuditLog::create([
            'booth_session_hpp_id' => $hpp->id,
            'user_id' => $actor?->karyawan_id,
            'action' => 'sheets_synced',
            'reason' => sprintf(
                'Sinkronisasi Total Lembar HPP Golio dari %d → %d lembar (%d sesi).',
                $oldValues['total_sheets'],
                $expectedSheets,
                $expectedSessions
            ),
            'old_values' => $oldValues,
            'new_values' => [
                'total_sheets' => $expectedSheets,
                'total_sessions' => $expectedSessions,
                'total_hpp' => (float) $hpp->total_hpp,
                'reconciliation_status' => BoothSessionHpp::RECON_BALANCED,
            ],
            'created_at' => now(),
        ]);

        return 'corrected';
    }

    protected function inspectInventorySyncAction(SessionReport $report): string
    {
        if (! $this->inventoryService->hasReferenceColumns()) {
            return 'manual_branch';
        }

        $hasLinkedInventory = InventoryTransaction::query()
            ->where('session_report_id', $report->id)
            ->where('reference_type', SessionReportInventoryService::REFERENCE_TYPE)
            ->exists();

        if (! $hasLinkedInventory) {
            return 'manual_branch';
        }

        $netDeducted = $this->inventoryService->getNetDeductedSheets($report);

        return $netDeducted !== $report->totalSheetCount() ? 'needs_adjustment' : 'ok';
    }

    protected function syncInventoryForReport(SessionReport $report, ?Karyawan $actor): string
    {
        if (! $this->inventoryService->hasReferenceColumns()) {
            return 'manual_branch';
        }

        $hasLinkedInventory = InventoryTransaction::query()
            ->where('session_report_id', $report->id)
            ->where('reference_type', SessionReportInventoryService::REFERENCE_TYPE)
            ->exists();

        if (! $hasLinkedInventory && ! $this->inventoryService->isEligibleForAutoDeduction($report)) {
            return 'manual_branch';
        }

        $adjustedTx = $this->inventoryService->adjustExistingLinkedReportDelta(
            $report,
            $actor,
            'penyesuaian selisih total lembar hasil audit Luminash CSV'
        );

        if ($adjustedTx !== null) {
            return 'adjusted';
        }

        return $hasLinkedInventory ? 'ok' : 'manual_branch';
    }

    protected function reconcileBatchPrintTotals(): int
    {
        $updated = 0;

        LuminashImportBatch::query()
            ->orderBy('id')
            ->chunkById(100, function (Collection $batches) use (&$updated): void {
                foreach ($batches as $batch) {
                    $stats = DB::table('luminash_import_rows')
                        ->where('batch_id', $batch->id)
                        ->where('result', LuminashImportRow::RESULT_IMPORTED)
                        ->selectRaw('
                            COALESCE(SUM(COALESCE(print_count, 0)), 0) as total_prints,
                            COALESCE(SUM(COALESCE(extra_prints, 0)), 0) as total_extra_prints,
                            COALESCE(SUM(COALESCE(sheet_count, COALESCE(print_count, 0) + COALESCE(extra_prints, 0))), 0) as total_sheets
                        ')
                        ->first();

                    $totalPrints = (int) ($stats->total_prints ?? 0);
                    $totalExtraPrints = (int) ($stats->total_extra_prints ?? 0);
                    $totalSheets = (int) ($stats->total_sheets ?? 0);

                    if (
                        (int) $batch->total_prints !== $totalPrints
                        || (int) $batch->total_extra_prints !== $totalExtraPrints
                        || (int) $batch->total_sheets !== $totalSheets
                    ) {
                        $batch->update([
                            'total_prints' => $totalPrints,
                            'total_extra_prints' => $totalExtraPrints,
                            'total_sheets' => $totalSheets,
                        ]);
                        $updated++;
                    }
                }
            });

        return $updated;
    }

    /**
     * @param  array<int, string>  $csvPaths
     * @return array<string, array{sheet_count: int|null, amount: int|null, payment_method: string|null, date: string|null}>
     */
    protected function loadExternalCsvMap(array $csvPaths): array
    {
        $map = [];

        foreach ($csvPaths as $rawPath) {
            $path = trim((string) $rawPath);
            if ($path === '') {
                continue;
            }

            $rows = $this->parseExternalCsvPath($path);
            $analyzed = $this->luminashImportService->analyze($rows);

            foreach ($analyzed['rows'] as $entry) {
                $status = strtolower(trim((string) ($entry['status_raw'] ?? '')));
                $paymentMethod = strtolower(trim((string) ($entry['payment_method'] ?? '')));

                if ($status !== 'complete' || $paymentMethod === 'voucher') {
                    continue;
                }

                $orderId = (string) ($entry['order_id'] ?? '');
                if ($orderId === '') {
                    continue;
                }

                $map[$orderId] = [
                    'sheet_count' => $entry['sheet_count'],
                    'amount' => $entry['amount'],
                    'payment_method' => $entry['session_payment_method'] ?? null,
                    'date' => $entry['transaction_at']?->toDateString(),
                ];
            }
        }

        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function parseExternalCsvPath(string $path): array
    {
        if (is_file($path)) {
            $tempKey = 'luminash-imports/tmp-audit-' . uniqid('', true) . '.csv';
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Gagal membaca file CSV: {$path}");
            }
            Storage::disk('local')->put($tempKey, $content);

            try {
                return $this->luminashImportService->parse($tempKey, 'local');
            } finally {
                Storage::disk('local')->delete($tempKey);
            }
        }

        return $this->luminashImportService->parse($path, 'local');
    }

    protected function extractOrderId(string $notes): ?string
    {
        if (preg_match('/\bOrder\s+([A-Za-z0-9_-]+)/i', $notes, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    protected function resolveGolioCabangIds(): array
    {
        return Cabang::withTrashed()
            ->get(['cabang_id', 'nama_cabang'])
            ->filter(fn (Cabang $cabang): bool => str_contains(strtolower((string) $cabang->nama_cabang), 'golio'))
            ->pluck('cabang_id')
            ->values()
            ->all();
    }
}
