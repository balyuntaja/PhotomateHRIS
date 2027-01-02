<?php

namespace App\Services;

use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportAuditCorrection;
use App\Models\SessionTransaction;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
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
        protected PricingService $pricingService,
        protected SessionReportFinancialService $financialService,
    ) {}

    /**
     * Koreksi audit Total Sesi, Total Lembar, dan detail transaksi
     * (Newspaper Janus: harga otomatis dari lembar, izinkan 0 & hapus sesi;
     * Express Sharing Profit: lembar & nominal dapat diedit)
     * oleh Admin atau Super Admin pada Riwayat Rekap Sesi.
     *
     * @param  array<int|string, mixed>  $transactionSheets  Map [session_transaction_id => new_sheets] atau list item repeater
     * @param  array<int|string, mixed>  $transactionAmounts  Map [session_transaction_id => new_amount] khusus Express Sharing Profit
     * @param  array<int, int|string>  $deletedTransactionIds  Daftar ID session_transactions yang dihapus (khusus Newspaper Janus)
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
        array $transactionSheets = [],
        array $transactionAmounts = [],
        ?int $newCashAmount = null,
        ?int $newQrisAmount = null,
        array $deletedTransactionIds = [],
        ?string $newReportDate = null,
    ): SessionReport {
        if ((! $actor->isAdminOrSuperAdmin() && ! $actor->can('correct_session_report_audit'))
            || Gate::forUser($actor)->denies('correctAuditTotals', $report)) {
            throw new AuthorizationException('Hanya Admin atau Super Admin yang memiliki hak akses untuk mengoreksi total sesi dan total lembar audit.');
        }

        $isNewspaperJanus = $report->isNewspaperJanus() && ! $report->isExpressSharingProfit();
        $minTxSheets = $isNewspaperJanus ? 0 : 1;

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

        $normalizedTxMap = $this->normalizeTransactionSheetMap($transactionSheets, $errors, $minTxSheets);
        $normalizedAmountMap = $this->normalizeTransactionAmountMap($transactionAmounts, $errors);
        $normalizedDeletedIds = $this->normalizeDeletedTransactionIds($deletedTransactionIds, $errors);

        if ($normalizedDeletedIds !== [] && ! $isNewspaperJanus) {
            $errors['transaction_corrections'] = 'Penghapusan transaksi pada Edit Koreksi Audit hanya tersedia untuk cabang Newspaper Janus.';
        }

        if ($normalizedDeletedIds !== []) {
            $overlapIds = array_intersect($normalizedDeletedIds, array_keys($normalizedTxMap));
            if ($overlapIds !== []) {
                $errors['transaction_corrections'] = 'Transaksi yang dihapus tidak dapat sekaligus diubah jumlah lembarnya.';
            }
        }

        if ($newCashAmount !== null && $newCashAmount < 0) {
            $errors['new_cash_amount'] = 'Total Tunai setelah koreksi tidak boleh bernilai negatif.';
        }
        if ($newQrisAmount !== null && $newQrisAmount < 0) {
            $errors['new_qris_amount'] = 'Total QRIS setelah koreksi tidak boleh bernilai negatif.';
        }

        $normalizedNewReportDate = null;
        if ($newReportDate !== null && trim($newReportDate) !== '') {
            try {
                $normalizedNewReportDate = Carbon::parse(trim($newReportDate))->toDateString();
            } catch (\Throwable) {
                $errors['new_report_date'] = 'Tanggal sesi setelah koreksi tidak valid.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use (
            $report,
            $actor,
            $newTotalSessions,
            $newTotalSheets,
            $trimmedReason,
            $normalizedTxMap,
            $normalizedAmountMap,
            $newCashAmount,
            $newQrisAmount,
            $normalizedDeletedIds,
            $normalizedNewReportDate,
        ): SessionReport {
            /** @var SessionReport $lockedReport */
            $lockedReport = SessionReport::query()
                ->lockForUpdate()
                ->with(['cabang', 'transactions' => fn ($q) => $q->orderBy('id'), 'approver'])
                ->findOrFail($report->id);

            $oldReportDate = $lockedReport->report_date?->toDateString();
            $effectiveNewReportDate = $normalizedNewReportDate ?? $oldReportDate;
            $dateChanged = $effectiveNewReportDate !== null && $effectiveNewReportDate !== $oldReportDate;
            $effectiveDateForPricing = $effectiveNewReportDate ?? $lockedReport->report_date;
            $oldTotalSessions = $lockedReport->totalSessionCount();
            $oldTotalSheets = $lockedReport->totalSheetCount();
            $oldCashAmount = (int) $lockedReport->total_cash_amount;
            $oldQrisAmount = (int) $lockedReport->total_qris_amount;
            $oldGrandTotalAmount = (int) $lockedReport->grand_total_amount;

            $supportsTxPriceCorrection = $lockedReport->usesTransactionAuditPriceCorrection();
            $allowsCustomNominalEdit = $lockedReport->isExpressSharingProfit();
            $isJanusReport = $lockedReport->isNewspaperJanus() && ! $allowsCustomNominalEdit;
            $transactionChanges = [];
            $financialUpdated = false;
            $effectiveNewTotalSessions = $newTotalSessions;
            $effectiveNewTotalSheets = $newTotalSheets;

            $targetTxIds = $allowsCustomNominalEdit
                ? array_values(array_unique(array_merge(array_keys($normalizedTxMap), array_keys($normalizedAmountMap))))
                : array_keys($normalizedTxMap);

            if ($normalizedDeletedIds !== [] && (! $supportsTxPriceCorrection || ! $isJanusReport)) {
                throw ValidationException::withMessages([
                    'transaction_corrections' => 'Penghapusan transaksi pada Edit Koreksi Audit hanya tersedia untuk cabang Newspaper Janus.',
                ]);
            }

            if ($supportsTxPriceCorrection && ($targetTxIds !== [] || $normalizedDeletedIds !== [])) {
                $orderedTransactions = $lockedReport->transactions->values();
                $txNumberById = [];
                foreach ($orderedTransactions as $index => $trxItem) {
                    $txNumberById[(int) $trxItem->id] = $index + 1;
                }

                foreach (array_unique(array_merge($targetTxIds, $normalizedDeletedIds)) as $targetTxId) {
                    if (! isset($txNumberById[$targetTxId])) {
                        throw ValidationException::withMessages([
                            'transaction_corrections' => "Transaksi #{$targetTxId} tidak ditemukan pada rekap {$lockedReport->report_number}.",
                        ]);
                    }
                }

                // Perbarui atau hapus HANYA transaksi yang memang ditargetkan pada rekap ini.
                // Transaksi lain dan metode pembayaran setiap transaksi yang tersisa tetap utuh.
                foreach ($orderedTransactions as $trxItem) {
                    $trxId = (int) $trxItem->id;
                    $isDeleted = in_array($trxId, $normalizedDeletedIds, true);

                    if (! $isDeleted && ! in_array($trxId, $targetTxIds, true)) {
                        continue;
                    }

                    /** @var SessionTransaction $lockedTrx */
                    $lockedTrx = SessionTransaction::query()
                        ->where('session_report_id', $lockedReport->id)
                        ->lockForUpdate()
                        ->findOrFail($trxId);

                    $oldTrxSheets = (int) $lockedTrx->session_count;
                    $oldTrxAmount = (int) $lockedTrx->amount;

                    if ($isDeleted) {
                        $lockedTrx->delete();

                        $transactionChanges[] = [
                            'transaction_id' => $trxId,
                            'transaction_number' => $txNumberById[$trxId],
                            'payment_method' => (string) $lockedTrx->payment_method,
                            'payment_method_label' => (string) $lockedTrx->payment_method_label,
                            'action' => 'deleted',
                            'old_sheets' => $oldTrxSheets,
                            'new_sheets' => 0,
                            'old_amount' => $oldTrxAmount,
                            'new_amount' => 0,
                        ];

                        continue;
                    }

                    $newTrxSheets = array_key_exists($trxId, $normalizedTxMap)
                        ? $normalizedTxMap[$trxId]
                        : $oldTrxSheets;

                    if ($allowsCustomNominalEdit && array_key_exists($trxId, $normalizedAmountMap)) {
                        $newTrxAmount = $normalizedAmountMap[$trxId];
                    } elseif (! $allowsCustomNominalEdit && $newTrxSheets === 0) {
                        $newTrxAmount = 0;
                    } elseif ($newTrxSheets !== $oldTrxSheets) {
                        $newTrxAmount = $this->pricingService->calculateSessionPrice($newTrxSheets, $effectiveDateForPricing);
                    } else {
                        $newTrxAmount = $oldTrxAmount;
                    }

                    if ($newTrxSheets === $oldTrxSheets && $newTrxAmount === $oldTrxAmount) {
                        continue;
                    }

                    $lockedTrx->session_count = $newTrxSheets;
                    $lockedTrx->amount = $newTrxAmount;
                    $lockedTrx->save();

                    $transactionChanges[] = [
                        'transaction_id' => $trxId,
                        'transaction_number' => $txNumberById[$trxId],
                        'payment_method' => (string) $lockedTrx->payment_method,
                        'payment_method_label' => (string) $lockedTrx->payment_method_label,
                        'old_sheets' => $oldTrxSheets,
                        'new_sheets' => $newTrxSheets,
                        'old_amount' => $oldTrxAmount,
                        'new_amount' => $newTrxAmount,
                    ];
                }
            }

            if ($supportsTxPriceCorrection && $transactionChanges !== []) {
                // Hitung ulang seluruh ringkasan berdasarkan detail transaksi tersisa;
                // jika ada sesi dihapus dan pemanggil tidak mengubah Total Sesi terpisah, selaraskan ke jumlah transaksi tersisa.
                $freshTransactions = SessionTransaction::query()
                    ->where('session_report_id', $lockedReport->id)
                    ->orderBy('id')
                    ->get();

                $sumSheets = 0;
                $cashAmount = 0;
                $cashSheets = 0;
                $cashTrxCount = 0;
                $qrisAmount = 0;
                $qrisSheets = 0;
                $qrisTrxCount = 0;

                foreach ($freshTransactions as $txRow) {
                    $sheets = (int) $txRow->session_count;
                    $amount = (int) $txRow->amount;
                    $sumSheets += $sheets;

                    if (strtoupper((string) $txRow->payment_method) === 'QRIS') {
                        $qrisSheets += $sheets;
                        $qrisAmount += $amount;
                        $qrisTrxCount++;
                    } else {
                        $cashSheets += $sheets;
                        $cashAmount += $amount;
                        $cashTrxCount++;
                    }
                }

                if ($normalizedDeletedIds !== [] && $newTotalSessions === $oldTotalSessions) {
                    $effectiveNewTotalSessions = $freshTransactions->count();
                }

                $effectiveNewTotalSheets = $sumSheets;
                $newGrandTotalAmount = $cashAmount + $qrisAmount;

                $lockedReport->allowAuthorizedApprovedMutation(true);
                if ($dateChanged) {
                    $lockedReport->report_date = $effectiveNewReportDate;
                }
                $lockedReport->total_transactions = $effectiveNewTotalSessions;
                $lockedReport->total_sessions = $effectiveNewTotalSheets;
                $lockedReport->total_cash_amount = $cashAmount;
                $lockedReport->total_cash_sessions = $cashSheets;
                $lockedReport->total_cash_transactions = $cashTrxCount;
                $lockedReport->total_qris_amount = $qrisAmount;
                $lockedReport->total_qris_sessions = $qrisSheets;
                $lockedReport->total_qris_transactions = $qrisTrxCount;
                $lockedReport->grand_total_amount = $newGrandTotalAmount;
                $lockedReport->has_audit_correction = true;
                $lockedReport->saveQuietly();
                $lockedReport->allowAuthorizedApprovedMutation(false);

                $financialUpdated = $cashAmount !== $oldCashAmount
                    || $qrisAmount !== $oldQrisAmount
                    || $newGrandTotalAmount !== $oldGrandTotalAmount;
            } elseif ($allowsCustomNominalEdit && $lockedReport->transactions->isEmpty() && ($newCashAmount !== null || $newQrisAmount !== null)) {
                // Rekap Express Sharing Profit tanpa baris detail transaksi: perbarui nominal ringkasan langsung
                $cashAmount = $newCashAmount ?? $oldCashAmount;
                $qrisAmount = $newQrisAmount ?? $oldQrisAmount;
                $newGrandTotalAmount = $cashAmount + $qrisAmount;

                $lockedReport->allowAuthorizedApprovedMutation(true);
                if ($dateChanged) {
                    $lockedReport->report_date = $effectiveNewReportDate;
                }
                $lockedReport->total_transactions = $effectiveNewTotalSessions;
                $lockedReport->total_sessions = $effectiveNewTotalSheets;
                $lockedReport->total_cash_amount = $cashAmount;
                $lockedReport->total_qris_amount = $qrisAmount;
                $lockedReport->grand_total_amount = $newGrandTotalAmount;
                $lockedReport->has_audit_correction = true;
                $lockedReport->saveQuietly();
                $lockedReport->allowAuthorizedApprovedMutation(false);

                $financialUpdated = $cashAmount !== $oldCashAmount
                    || $qrisAmount !== $oldQrisAmount
                    || $newGrandTotalAmount !== $oldGrandTotalAmount;
            } else {
                // Cabang mode manual / CSV atau rekap tanpa koreksi rincian transaksi:
                // perbarui jumlah sesi & lembar (serta tanggal sesi bila dikoreksi) tanpa mengubah nominal uang.
                $lockedReport->allowAuthorizedApprovedMutation(true);
                if ($dateChanged) {
                    $lockedReport->report_date = $effectiveNewReportDate;
                }
                $lockedReport->total_transactions = $effectiveNewTotalSessions;
                $lockedReport->total_sessions = $effectiveNewTotalSheets;
                $lockedReport->has_audit_correction = true;

                if ($lockedReport->usesManualSessionInput()) {
                    $lockedReport->wedding_total_sessions = $effectiveNewTotalSessions;
                    $lockedReport->wedding_total_sheets = $effectiveNewTotalSheets;
                }

                $lockedReport->saveQuietly();
                $lockedReport->allowAuthorizedApprovedMutation(false);
            }

            $lockedReport->refresh();
            $lockedReport->load(['cabang', 'transactions' => fn ($q) => $q->orderBy('id'), 'approver']);

            $newCashAmount = (int) $lockedReport->total_cash_amount;
            $newQrisAmount = (int) $lockedReport->total_qris_amount;
            $newGrandTotalAmount = (int) $lockedReport->grand_total_amount;

            SessionReportAuditCorrection::create([
                'session_report_id' => $lockedReport->id,
                'report_number' => (string) $lockedReport->report_number,
                'old_report_date' => $oldReportDate,
                'new_report_date' => $effectiveNewReportDate,
                'old_total_sessions' => $oldTotalSessions,
                'new_total_sessions' => $effectiveNewTotalSessions,
                'old_total_sheets' => $oldTotalSheets,
                'new_total_sheets' => $effectiveNewTotalSheets,
                'old_cash_amount' => $oldCashAmount,
                'new_cash_amount' => $newCashAmount,
                'old_qris_amount' => $oldQrisAmount,
                'new_qris_amount' => $newQrisAmount,
                'old_grand_total_amount' => $oldGrandTotalAmount,
                'new_grand_total_amount' => $newGrandTotalAmount,
                'transaction_changes' => $transactionChanges !== [] ? $transactionChanges : null,
                'reason' => $trimmedReason,
                'corrected_by' => $actor->karyawan_id,
                'corrected_by_name' => (string) $actor->nama_lengkap,
                'corrected_at' => now(),
            ]);

            $this->branchBonusService->syncReportBonusAmount($lockedReport);

            if ($lockedReport->isApproved()) {
                if ($supportsTxPriceCorrection && $financialUpdated) {
                    $this->financialService->syncOnApproval($lockedReport, $actor);
                } elseif ($dateChanged && ! $lockedReport->isGolio()) {
                    $this->financialService->reconcileExistingReportTransactions($lockedReport, $actor);
                }

                $this->inventoryService->adjustExistingLinkedReportDelta(
                    $lockedReport,
                    $actor,
                    'koreksi audit riwayat rekap sesi: ' . $trimmedReason
                );

                if ($dateChanged) {
                    $this->inventoryService->syncDateCorrection(
                        $lockedReport,
                        $actor,
                        'koreksi tanggal audit riwayat rekap sesi: ' . $trimmedReason
                    );
                }

                $this->expressEventSyncService->syncEventsFromAuditCorrection(
                    $lockedReport,
                    $oldTotalSessions,
                    $oldTotalSheets,
                    $actor,
                    $trimmedReason,
                    syncRevenue: $financialUpdated,
                    syncDates: $dateChanged,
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

    /**
     * Normalisasi input koreksi per transaksi menjadi map [transaction_id => new_sheets].
     *
     * @param  array<int|string, mixed>  $raw
     * @param  array<string, string>  $errors
     * @return array<int, int>
     */
    protected function normalizeTransactionSheetMap(array $raw, array &$errors, int $minSheets = 1): array
    {
        if ($raw === []) {
            return [];
        }

        $map = [];

        foreach ($raw as $key => $value) {
            if (is_array($value)) {
                $txId = (int) ($value['session_transaction_id'] ?? $value['id'] ?? $key);
                $sheetsRaw = $value['new_sheets'] ?? $value['session_count'] ?? null;
            } else {
                $txId = (int) $key;
                $sheetsRaw = $value;
            }

            if ($txId <= 0) {
                continue;
            }

            $parsedSheets = $sheetsRaw !== null && $sheetsRaw !== '' && ! is_bool($sheetsRaw)
                ? filter_var($sheetsRaw, FILTER_VALIDATE_INT)
                : false;

            if ($parsedSheets === false || $parsedSheets < $minSheets) {
                $errors['transaction_corrections'] = $minSheets === 0
                    ? 'Jumlah lembar setiap transaksi tidak boleh bernilai negatif (minimal 0 lembar).'
                    : 'Jumlah lembar setiap transaksi minimal harus 1 lembar.';

                continue;
            }

            $map[$txId] = (int) $parsedSheets;
        }

        return $map;
    }

    /**
     * Normalisasi daftar ID transaksi yang akan dihapus dari rekap Newspaper Janus.
     *
     * @param  array<int, int|string>  $raw
     * @param  array<string, string>  $errors
     * @return array<int, int>
     */
    protected function normalizeDeletedTransactionIds(array $raw, array &$errors): array
    {
        if ($raw === []) {
            return [];
        }

        $ids = [];

        foreach ($raw as $value) {
            $parsedId = ! is_bool($value) && ! is_array($value)
                ? filter_var($value, FILTER_VALIDATE_INT)
                : false;

            if ($parsedId === false || $parsedId <= 0) {
                $errors['transaction_corrections'] = 'ID transaksi yang akan dihapus tidak valid.';

                continue;
            }

            $ids[] = (int) $parsedId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Normalisasi input koreksi nominal per transaksi (khusus Express Sharing Profit)
     * menjadi map [transaction_id => new_amount].
     *
     * @param  array<int|string, mixed>  $raw
     * @param  array<string, string>  $errors
     * @return array<int, int>
     */
    protected function normalizeTransactionAmountMap(array $raw, array &$errors): array
    {
        if ($raw === []) {
            return [];
        }

        $map = [];

        foreach ($raw as $key => $value) {
            if (is_array($value)) {
                $txId = (int) ($value['session_transaction_id'] ?? $value['id'] ?? $key);
                if (! array_key_exists('new_amount', $value) && ! array_key_exists('amount', $value)) {
                    continue;
                }
                $amountRaw = $value['new_amount'] ?? $value['amount'] ?? null;
            } else {
                $txId = (int) $key;
                $amountRaw = $value;
            }

            if ($txId <= 0) {
                continue;
            }

            if ($amountRaw === null || $amountRaw === '') {
                $errors['transaction_corrections'] = 'Nominal setiap transaksi wajib diisi dan tidak boleh bernilai negatif.';

                continue;
            }

            if (is_int($amountRaw) || is_float($amountRaw)) {
                $parsed = (int) round((float) $amountRaw);
                if ($parsed < 0) {
                    $errors['transaction_corrections'] = 'Nominal setiap transaksi tidak boleh bernilai negatif.';

                    continue;
                }

                $map[$txId] = $parsed;

                continue;
            }

            $rawString = trim((string) $amountRaw);
            if ($rawString === '' || str_starts_with($rawString, '-') || ! preg_match('/\d/', $rawString)) {
                $errors['transaction_corrections'] = 'Nominal setiap transaksi harus berupa angka bulat nonnegatif (>= 0).';

                continue;
            }

            $parsed = RupiahHelper::toInt($rawString);
            if ($parsed < 0) {
                $errors['transaction_corrections'] = 'Nominal setiap transaksi tidak boleh bernilai negatif.';

                continue;
            }

            $map[$txId] = $parsed;
        }

        return $map;
    }
}
