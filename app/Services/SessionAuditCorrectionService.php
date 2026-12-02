<?php

namespace App\Services;

use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportAuditCorrection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SessionAuditCorrectionService
{
    public function __construct(
        protected SessionReportInventoryService $inventoryService,
        protected ExpressEventSyncService $expressEventSyncService,
        protected BoothHppService $boothHppService,
        protected BranchBonusService $branchBonusService,
    ) {}

    /**
     * Koreksi audit Total Sesi dan Total Lembar oleh Super Admin pada Riwayat Rekap Sesi.
     * Perubahan disinkronkan secara atomik ke SessionReport, Manajemen HPP, dan Inventory
     * tanpa mengubah nominal tunai, QRIS, Grand Total, transaksi keuangan, atau histori approval.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function correctTotals(
        SessionReport $report,
        Karyawan $actor,
        int $newTotalSessions,
        int $newTotalSheets,
        string $reason,
    ): SessionReport {
        if ((! $actor->isAdminOrSuperAdmin() && ! $actor->can('correct_session_report_audit'))
            || Gate::forUser($actor)->denies('correctAuditTotals', $report)) {
            throw new AuthorizationException('Hanya Admin atau Super Admin yang memiliki hak akses untuk mengoreksi total sesi dan total lembar audit.');
        }

        $errors = [];
        if ($newTotalSessions < 0) {
            $errors['new_total_sessions'] = 'Total Sesi setelah koreksi harus berupa bilangan bulat nonnegatif (>= 0).';
        }
        if ($newTotalSheets < 0) {
            $errors['new_total_sheets'] = 'Total Lembar setelah koreksi harus berupa bilangan bulat nonnegatif (>= 0).';
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            $errors['reason'] = 'Alasan koreksi wajib diisi.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($report, $actor, $newTotalSessions, $newTotalSheets, $trimmedReason): SessionReport {
            /** @var SessionReport $lockedReport */
            $lockedReport = SessionReport::query()
                ->lockForUpdate()
                ->with(['cabang', 'transactions', 'approver'])
                ->findOrFail($report->id);

            $oldTotalSessions = $lockedReport->totalSessionCount();
            $oldTotalSheets = $lockedReport->totalSheetCount();

            // Perbarui hanya kolom Total Sesi, Total Lembar, dan penanda koreksi audit;
            // pertahankan status approval, identitas approver, histori approval, dan seluruh nominal keuangan.
            $lockedReport->allowAuthorizedApprovedMutation(true);
            $lockedReport->total_transactions = $newTotalSessions;
            $lockedReport->total_sessions = $newTotalSheets;
            $lockedReport->has_audit_correction = true;

            if ($lockedReport->usesManualSessionInput()) {
                $lockedReport->wedding_total_sessions = $newTotalSessions;
                $lockedReport->wedding_total_sheets = $newTotalSheets;
            }

            $lockedReport->saveQuietly();
            $lockedReport->allowAuthorizedApprovedMutation(false);

            $lockedReport->refresh();
            $lockedReport->load(['cabang', 'transactions', 'approver']);

            SessionReportAuditCorrection::create([
                'session_report_id' => $lockedReport->id,
                'report_number' => (string) $lockedReport->report_number,
                'old_total_sessions' => $oldTotalSessions,
                'new_total_sessions' => $newTotalSessions,
                'old_total_sheets' => $oldTotalSheets,
                'new_total_sheets' => $newTotalSheets,
                'reason' => $trimmedReason,
                'corrected_by' => $actor->karyawan_id,
                'corrected_by_name' => (string) $actor->nama_lengkap,
                'corrected_at' => now(),
            ]);

            $this->branchBonusService->syncDailyBonusAmounts($lockedReport);

            if ($lockedReport->isApproved()) {
                $this->inventoryService->adjustExistingLinkedReportDelta(
                    $lockedReport,
                    $actor,
                    'koreksi audit riwayat rekap sesi: ' . $trimmedReason
                );

                $this->expressEventSyncService->syncEventsFromAuditCorrection(
                    $lockedReport,
                    $oldTotalSessions,
                    $oldTotalSheets,
                    $actor,
                    $trimmedReason
                );

                $this->boothHppService->syncReportFromAuditCorrection(
                    $lockedReport,
                    $oldTotalSessions,
                    $oldTotalSheets,
                    $actor,
                    $trimmedReason
                );
            }

            return $lockedReport->fresh([
                'cabang',
                'crews',
                'transactions',
                'approver',
                'submitter',
                'approvalLogs.user',
                'auditCorrections.corrector',
                'inventoryTransactions',
            ]);
        });
    }
}
