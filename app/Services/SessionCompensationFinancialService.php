<?php

namespace App\Services;

use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportCompensationPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SessionCompensationFinancialService
{
    /**
     * Referensi sumber lama untuk histori transaksi terpisah yang telah digabung
     * ke transaksi pendapatan event (Pendapatan Booth).
     */
    public const SOURCE = 'session_compensation_payment';

    public const CATEGORY_NAME = 'Pendapatan Ganti Rugi';

    public const ACCOUNT_NAME = 'Photomate Express';

    public function __construct(
        protected SessionReportFinancialService $reportFinancialService,
    ) {}

    /**
     * Sinkronkan pendapatan ganti rugi langsung ke transaksi pendapatan event rekap sesi
     * (tidak pernah membuat transaksi pemasukan terpisah berkategori Pendapatan Ganti Rugi).
     */
    public function syncForReport(SessionReport $report, ?Karyawan $actor = null): ?FinancialTransaction
    {
        return DB::transaction(function () use ($report, $actor): ?FinancialTransaction {
            $this->archiveLegacyCompensationTransactions($report, $actor);

            $transaction = $this->reportFinancialService->syncForExpressReport($report, $actor);

            if ($transaction === null && Schema::hasTable('session_report_compensation_payments')) {
                SessionReportCompensationPayment::query()
                    ->where('session_report_id', $report->id)
                    ->where('status', SessionReportCompensationPayment::STATUS_VALID)
                    ->update(['financial_transaction_id' => null]);
            }

            return $transaction;
        });
    }

    /**
     * Alias untuk menjaga kompatibilitas pemanggil yang meneruskan satu record pembayaran.
     */
    public function syncPayment(SessionReportCompensationPayment $payment, ?Karyawan $actor = null): ?FinancialTransaction
    {
        $report = $payment->sessionReport()->first();

        return $report ? $this->syncForReport($report, $actor) : null;
    }

    /**
     * Batalkan (soft delete) transaksi keuangan terkait saat rekap sesi dihapus.
     */
    public function reverseForReport(SessionReport $report, ?Karyawan $actor = null): int
    {
        $reversed = $this->archiveLegacyCompensationTransactions(
            $report,
            $actor,
            '[REVERSED: Rekap sesi ' . $report->report_number . ' dihapus] '
        );

        if ($report->isExpressSharingProfit()) {
            $eventTransactions = FinancialTransaction::query()
                ->where('source_type', SessionReportFinancialService::SOURCE)
                ->whereIn('source_id', [
                    (string) $report->id,
                    $report->id . '-' . SessionReportFinancialService::METHOD_CASH,
                    $report->id . '-' . SessionReportFinancialService::METHOD_QRIS,
                ])
                ->get();

            foreach ($eventTransactions as $trx) {
                $prefix = '[REVERSED: Rekap sesi ' . $report->report_number . ' dihapus] ';
                if (! str_starts_with((string) $trx->description, $prefix)) {
                    $trx->fill([
                        'description' => $prefix . $trx->description,
                        'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                    ])->save();
                }
                $trx->delete();
                $reversed++;
            }
        }

        return $reversed;
    }

    /**
     * Migrasi idempoten untuk menggabungkan data ganti rugi lama yang sebelumnya tercatat
     * sebagai transaksi terpisah 'Pendapatan Ganti Rugi' menjadi satu transaksi pendapatan event.
     *
     * @return array{reports_processed: int, legacy_transactions_archived: int, events_reconciled: int}
     */
    public function migrateLegacyCompensationTransactions(?Karyawan $actor = null): array
    {
        if (! Schema::hasTable('session_report_compensation_payments')) {
            return [
                'reports_processed' => 0,
                'legacy_transactions_archived' => 0,
                'events_reconciled' => 0,
            ];
        }

        $reportIdsFromPayments = SessionReportCompensationPayment::withTrashed()
            ->distinct()
            ->pluck('session_report_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $legacyTxQuery = FinancialTransaction::query()
            ->where('source_type', self::SOURCE);

        $legacyTxPaymentIds = (clone $legacyTxQuery)
            ->pluck('source_id')
            ->filter(fn ($id): bool => is_scalar($id) && ctype_digit((string) $id))
            ->map(fn ($id): int => (int) $id)
            ->all();

        $reportIdsFromLegacyTx = $legacyTxPaymentIds !== []
            ? SessionReportCompensationPayment::withTrashed()
                ->whereIn('id', $legacyTxPaymentIds)
                ->pluck('session_report_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->all()
            : [];

        $reportIds = array_values(array_unique(array_merge($reportIdsFromPayments, $reportIdsFromLegacyTx)));

        $archivedCount = 0;
        $reportsProcessed = 0;
        $eventsReconciled = 0;

        foreach ($reportIds as $reportId) {
            $report = SessionReport::with(['cabang', 'validCompensationPayments'])->find($reportId);

            if (! $report) {
                continue;
            }

            $archivedCount += $this->archiveLegacyCompensationTransactions($report, $actor);

            if ($report->isExpressSharingProfit()) {
                $this->reportFinancialService->syncForExpressReport($report, $actor);
                app(ExpressEventSyncService::class)->reconcileEventsForReport($report);
                $eventsReconciled++;
            }

            $reportsProcessed++;
        }

        // Pengamanan tambahan: arsipkan transaksi lama tersisa jika payment asalnya sudah tidak ada.
        $orphanLegacyTxs = FinancialTransaction::query()
            ->where('source_type', self::SOURCE)
            ->get();

        foreach ($orphanLegacyTxs as $orphanTx) {
            $prefix = '[DIMIGRASIKAN: Transaksi ganti rugi terpisah dinonaktifkan] ';
            if (! str_starts_with((string) $orphanTx->description, $prefix)) {
                $orphanTx->fill([
                    'description' => $prefix . $orphanTx->description,
                    'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                ])->save();
            }
            $orphanTx->delete();
            $archivedCount++;
        }

        return [
            'reports_processed' => $reportsProcessed,
            'legacy_transactions_archived' => $archivedCount,
            'events_reconciled' => $eventsReconciled,
        ];
    }

    /**
     * Arsipkan (soft delete) transaksi pemasukan terpisah gaya lama dengan source_type
     * session_compensation_payment agar tidak terjadi pencatatan pendapatan ganda.
     */
    protected function archiveLegacyCompensationTransactions(
        SessionReport $report,
        ?Karyawan $actor = null,
        ?string $customPrefix = null
    ): int {
        if (! Schema::hasTable('session_report_compensation_payments')) {
            return 0;
        }

        $payments = SessionReportCompensationPayment::withTrashed()
            ->where('session_report_id', $report->id)
            ->get(['id', 'financial_transaction_id']);

        if ($payments->isEmpty()) {
            return 0;
        }

        $paymentIdStrings = $payments->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $linkedTxIds = $payments->pluck('financial_transaction_id')->filter()->unique()->all();

        $legacyTransactions = FinancialTransaction::query()
            ->where('source_type', self::SOURCE)
            ->where(function ($query) use ($paymentIdStrings, $linkedTxIds): void {
                $query->whereIn('source_id', $paymentIdStrings);
                if ($linkedTxIds !== []) {
                    $query->orWhereIn('id', $linkedTxIds);
                }
            })
            ->get();

        $prefix = $customPrefix ?? ('[DIMIGRASIKAN: Digabung ke pendapatan event ' . $report->report_number . '] ');
        $archived = 0;

        foreach ($legacyTransactions as $trx) {
            if (! str_starts_with((string) $trx->description, $prefix)) {
                $trx->fill([
                    'description' => $prefix . $trx->description,
                    'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                ])->save();
            }
            $trx->delete();
            $archived++;
        }

        return $archived;
    }
}
