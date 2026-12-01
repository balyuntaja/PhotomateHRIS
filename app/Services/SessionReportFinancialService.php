<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialPaymentMethod;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\LuminashImportRow;
use App\Models\SessionReport;
use App\Models\SessionReportCompensationPayment;
use App\Utils\RupiahHelper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class SessionReportFinancialService
{
    public const CATEGORY_NAME = 'Pendapatan Booth';

    public const SOURCE = 'session_report';

    public const METHOD_CASH = 'CASH';

    public const METHOD_QRIS = 'QRIS';

    /**
     * Tidak ada transaksi lama yang perlu digabungkan.
     */
    public const CONSOLIDATION_NOTHING = 'nothing';

    /**
     * Transaksi lama terverifikasi dan siap digabungkan menjadi satu transaksi Grand Total.
     */
    public const CONSOLIDATION_READY = 'ready';

    /**
     * Transaksi lama tidak dapat dipastikan relasinya; hanya dilaporkan untuk ditinjau.
     */
    public const CONSOLIDATION_REVIEW = 'review';

    /**
     * Catat transaksi keuangan dari rekap sesi yang sudah disetujui secara idempoten
     * tanpa mengembalikan baris yang dihapus manual oleh pengguna.
     * Kategori selalu Pendapatan Booth (ditentukan backend, bukan input pengguna).
     *
     * @return int jumlah transaksi baru yang dibuat
     */
    public function record(SessionReport $report, ?Karyawan $actor = null): int
    {
        return $this->syncReportCore(
            report: $report,
            actor: $actor,
            restoreTrashed: false,
            updateExisting: false,
            allowLegacyConsolidation: false,
            requireActiveAfterSync: false,
            forceExpressSplitErrorCheck: true,
        );
    }

    /**
     * Pastikan seluruh transaksi keuangan untuk rekap sesi yang di-approve (atau diubah pasca-approval)
     * benar-benar terbentuk/diperbarui secara atomik & idempoten.
     * Mengembalikan transaksi yang sebelumnya di-soft-delete bila rekap di-approve ulang.
     *
     * @return int jumlah transaksi yang dibuat, dipulihkan, atau diperbarui
     */
    public function syncOnApproval(SessionReport $report, ?Karyawan $actor = null): int
    {
        return $this->syncReportCore(
            report: $report,
            actor: $actor,
            restoreTrashed: true,
            updateExisting: true,
            allowLegacyConsolidation: true,
            requireActiveAfterSync: true,
            forceExpressSplitErrorCheck: false,
        );
    }

    /**
     * Batalkan (soft delete) seluruh transaksi pemasukan yang bersumber dari rekap sesi ini
     * saat approval dibatalkan atau rekap sesi dihapus.
     */
    public function reverseForReport(SessionReport $report, ?Karyawan $actor = null, ?string $reason = null): int
    {
        return DB::transaction(function () use ($report, $actor, $reason): int {
            $sourceIds = array_merge(
                [$this->consolidatedSourceIdFor($report)],
                $this->legacySourceIds($report),
            );

            $transactions = FinancialTransaction::query()
                ->where('source_type', self::SOURCE)
                ->whereIn('source_id', $sourceIds)
                ->lockForUpdate()
                ->get();

            $actorId = $actor?->karyawan_id ?? auth()->id();
            $noteContext = filled($reason) ? trim($reason) : ('Rekap sesi ' . $report->report_number . ' dibatalkan');
            $prefix = '[REVERSED: ' . $noteContext . '] ';
            $reversed = 0;

            foreach ($transactions as $trx) {
                $updates = ['updated_by' => $actorId];
                if (! str_starts_with((string) $trx->description, '[REVERSED:')) {
                    $updates['description'] = $prefix . $trx->description;
                }
                $trx->fill($updates)->save();
                $trx->delete();
                $reversed++;
            }

            $this->linkCompensationPaymentsToTransaction($report, null);

            return $reversed;
        });
    }

    /**
     * Rekonsiliasi satu transaksi aktif agar tanggal, periode, akun, kategori, nominal,
     * dan informasi submitter selalu selaras dengan SessionReport sumber.
     */
    public function reconcileExistingReportTransactions(SessionReport $report, ?Karyawan $actor = null, bool $dryRun = false): int
    {
        if (! $report->isApproved()) {
            return 0;
        }

        if ($report->isExpressSharingProfit() && ! $dryRun) {
            $before = FinancialTransaction::query()
                ->where('source_type', self::SOURCE)
                ->where('source_id', $this->consolidatedSourceIdFor($report))
                ->first();

            $synced = $this->syncForExpressReport($report, $actor);

            if (! $synced) {
                return 0;
            }

            if (! $before) {
                return 1;
            }

            return $synced->updated_at?->gt($before->updated_at) ? 1 : 0;
        }

        $category = $this->pendapatanBoothCategory();
        $accountId = $this->resolveAccountId($report);
        $submitter = $this->resolveSubmitter($report);
        $actorId = $actor?->karyawan_id ?? auth()->id();
        $updated = 0;

        foreach ($this->plannedTransactions($report) as $plan) {
            $tx = FinancialTransaction::query()
                ->where('source_type', self::SOURCE)
                ->where('source_id', (string) $plan['source_id'])
                ->first();

            if (! $tx) {
                continue;
            }

            $attrs = $this->transactionAttributes($report, $plan, $category, $accountId, $submitter);
            $tx->fill($attrs);

            if ($tx->isDirty()) {
                if (! $dryRun) {
                    $tx->updated_by = $actorId;
                    $tx->save();
                }
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Audit & rekonsiliasi massal seluruh rekap sesi Approved (dan transaksi rekap yang batal)
     * agar tidak ada pendapatan rekap yang hilang, ganda, atau salah tanggal/akun.
     *
     * @return array{checked: int, created: int, restored: int, updated: int, merged: int, reversed_orphans: int, skipped_import: int, skipped_no_amount: int, needs_review: array<int, array<int, string>>}
     */
    public function reconcileAllApprovedReports(
        ?Karyawan $actor = null,
        ?string $cabangId = null,
        bool $dryRun = false,
        bool $restoreTrashed = false,
        bool $restoreSystemReversedOnly = false,
    ): array {
        $importedReportIds = Schema::hasTable('luminash_import_rows')
            ? LuminashImportRow::query()
                ->whereNotNull('session_report_id')
                ->pluck('session_report_id')
                ->map(fn ($id): int => (int) $id)
                ->all()
            : [];

        $stats = [
            'checked' => 0,
            'created' => 0,
            'restored' => 0,
            'updated' => 0,
            'merged' => 0,
            'reversed_orphans' => 0,
            'skipped_import' => 0,
            'skipped_no_amount' => 0,
            'needs_review' => [],
        ];

        // 1. Pastikan kategori & transaksi integrasi lama seragam
        $category = $this->pendapatanBoothCategory();

        if (! $dryRun) {
            FinancialTransaction::withTrashed()
                ->where('source_type', self::SOURCE)
                ->where(function ($q) use ($category): void {
                    $q->where('category_id', '!=', $category->id)
                        ->orWhereNull('parent_category_id');
                })
                ->update([
                    'category_id' => $category->id,
                    'parent_category_id' => $category->parent_category_id,
                    'updated_at' => now(),
                ]);
        }

        // 2. Pastikan seluruh rekap Approved memiliki transaksi akurat
        $query = SessionReport::query()
            ->where('status', SessionReport::STATUS_APPROVED)
            ->with(['cabang', 'submitter', 'crews', 'validCompensationPayments']);

        if (filled($cabangId)) {
            $query->where('cabang_id', $cabangId);
        }

        $query->chunkById(100, function ($reports) use (&$stats, $importedReportIds, $actor, $dryRun, $restoreTrashed, $restoreSystemReversedOnly): void {
            foreach ($reports as $report) {
                if (in_array((int) $report->id, $importedReportIds, true)) {
                    $stats['skipped_import']++;

                    continue;
                }

                if ($this->effectiveReportRevenue($report) <= 0) {
                    $stats['skipped_no_amount']++;

                    continue;
                }

                $stats['checked']++;

                if ($report->isExpressSharingProfit()) {
                    if (! $dryRun) {
                        $hadActive = FinancialTransaction::query()
                            ->where('source_type', self::SOURCE)
                            ->whereIn('source_id', array_merge(
                                [$this->consolidatedSourceIdFor($report)],
                                $this->legacySourceIds($report),
                            ))
                            ->exists();

                        $tx = $this->syncForExpressReport($report, $actor);

                        if ($tx) {
                            if ($hadActive) {
                                $stats['updated']++;
                            } else {
                                $stats['created']++;
                            }
                        }
                    }

                    continue;
                }

                $consolidation = $this->consolidationPlan($report);

                if ($consolidation['status'] === self::CONSOLIDATION_REVIEW) {
                    $stats['needs_review'][] = [$report->report_number, (string) $consolidation['reason']];

                    continue;
                }

                if ($consolidation['status'] === self::CONSOLIDATION_READY) {
                    if (! $dryRun) {
                        $this->consolidateLegacyTransactions($report, $consolidation);
                    }
                    $stats['merged']++;
                }

                $expectedSourceIds = $this->expectedSourceIds($report);

                if ($expectedSourceIds === []) {
                    $stats['needs_review'][] = [$report->report_number, 'Nominal rekap tidak dapat dipetakan'];

                    continue;
                }

                $existing = FinancialTransaction::withTrashed()
                    ->where('source_type', self::SOURCE)
                    ->whereIn('source_id', $expectedSourceIds)
                    ->get()
                    ->groupBy('source_id');

                $activeWrongRef = FinancialTransaction::query()
                    ->where('source_type', self::SOURCE)
                    ->where('description', 'like', '%' . $report->report_number . '%')
                    ->whereNotIn('source_id', $expectedSourceIds)
                    ->pluck('source_id');

                if ($activeWrongRef->isNotEmpty()) {
                    $stats['needs_review'][] = [
                        $report->report_number,
                        'Referensi transaksi berbeda: ' . $activeWrongRef->implode(', '),
                    ];

                    continue;
                }

                $trashedRows = $existing->flatten(1)->filter(fn (FinancialTransaction $tx): bool => $tx->trashed());

                if ($trashedRows->isNotEmpty()) {
                    $shouldRestore = $restoreTrashed || (
                        $restoreSystemReversedOnly
                        && $trashedRows->every(fn (FinancialTransaction $tx): bool => str_starts_with((string) $tx->description, '[REVERSED:'))
                    );

                    if (! $shouldRestore) {
                        $stats['needs_review'][] = [
                            $report->report_number,
                            'Transaksi referensi ' . $trashedRows->pluck('source_id')->implode(', ') . ' berstatus terhapus (soft delete)',
                        ];

                        continue;
                    }
                }

                if ($dryRun) {
                    $missingCount = count(array_diff($expectedSourceIds, $existing->keys()->all()));
                    $stats['created'] += $missingCount;
                    $stats['restored'] += $trashedRows->count();

                    continue;
                }

                $beforeActiveIds = FinancialTransaction::query()
                    ->where('source_type', self::SOURCE)
                    ->whereIn('source_id', $expectedSourceIds)
                    ->pluck('id')
                    ->all();

                $restoredNow = $trashedRows->count();
                $synced = $this->syncReportCore(
                    report: $report,
                    actor: $actor,
                    restoreTrashed: true,
                    updateExisting: true,
                    allowLegacyConsolidation: true,
                    requireActiveAfterSync: false,
                    forceExpressSplitErrorCheck: false,
                );

                if ($restoredNow > 0) {
                    $stats['restored'] += $restoredNow;
                    $stats['created'] += max(0, count($expectedSourceIds) - $existing->keys()->count());
                } elseif (empty($beforeActiveIds)) {
                    $stats['created'] += $synced;
                } elseif ($synced > 0) {
                    $stats['updated'] += $synced;
                }
            }
        });

        // 3. Rekap sesi yang statusnya bukan APPROVED tidak boleh meninggalkan transaksi aktif di Laporan Keuangan
        $orphanQuery = FinancialTransaction::query()
            ->where('source_type', self::SOURCE)
            ->when(filled($cabangId), fn ($q) => $q->where('cabang_id', $cabangId));

        $orphanTxs = $orphanQuery->get();
        if ($orphanTxs->isNotEmpty()) {
            $reportIds = $orphanTxs
                ->map(fn (FinancialTransaction $tx): int => (int) explode('-', (string) $tx->source_id)[0])
                ->filter()
                ->unique()
                ->values()
                ->all();

            $reportsMap = SessionReport::query()
                ->whereIn('id', $reportIds)
                ->get(['id', 'report_number', 'status'])
                ->keyBy('id');

            foreach ($orphanTxs as $trx) {
                $rid = (int) explode('-', (string) $trx->source_id)[0];
                $rep = $reportsMap->get($rid);

                if ($rep && $rep->status !== SessionReport::STATUS_APPROVED) {
                    if (! $dryRun) {
                        $this->reverseForReport($rep, $actor, 'Status rekap sesi ' . $rep->status);
                    }
                    $stats['reversed_orphans']++;
                }
            }
        }

        return $stats;
    }

    private function syncReportCore(
        SessionReport $report,
        ?Karyawan $actor,
        bool $restoreTrashed,
        bool $updateExisting,
        bool $allowLegacyConsolidation,
        bool $requireActiveAfterSync,
        bool $forceExpressSplitErrorCheck,
    ): int {
        return DB::transaction(function () use (
            $report,
            $actor,
            $restoreTrashed,
            $updateExisting,
            $allowLegacyConsolidation,
            $requireActiveAfterSync,
            $forceExpressSplitErrorCheck,
        ): int {
            $lockedReport = SessionReport::query()
                ->with(['cabang', 'submitter', 'crews', 'validCompensationPayments'])
                ->lockForUpdate()
                ->find($report->id);

            if (! $lockedReport) {
                return 0;
            }

            if ($requireActiveAfterSync && ! $lockedReport->isApproved()) {
                return 0;
            }

            if ($forceExpressSplitErrorCheck && $this->hasLegacySplitTransactions($lockedReport)) {
                throw new RuntimeException(
                    'Rekap ' . $lockedReport->report_number . ' masih memiliki transaksi lama per metode pembayaran. '
                    . 'Jalankan "php artisan keuangan:backfill-rekap-sesi" untuk menggabungkannya terlebih dahulu '
                    . 'agar pendapatan tidak tercatat dua kali.'
                );
            }

            if ($lockedReport->isExpressSharingProfit() && ($updateExisting || $restoreTrashed)) {
                $tx = $this->syncForExpressReport($lockedReport, $actor);

                if ($requireActiveAfterSync && $lockedReport->totalEventRevenue() > 0 && ! $tx) {
                    throw new RuntimeException('Gagal menyinkronkan transaksi pendapatan untuk rekap ' . $lockedReport->report_number . '.');
                }

                return $tx ? 1 : 0;
            }

            if ($allowLegacyConsolidation && $this->usesConsolidatedAmount($lockedReport)) {
                $plan = $this->consolidationPlan($lockedReport);
                if ($plan['status'] === self::CONSOLIDATION_READY) {
                    $this->consolidateLegacyTransactions($lockedReport, $plan);
                }
            } elseif ($this->hasLegacySplitTransactions($lockedReport)) {
                throw new RuntimeException(
                    'Rekap ' . $lockedReport->report_number . ' masih memiliki transaksi lama per metode pembayaran. '
                    . 'Jalankan "php artisan keuangan:backfill-rekap-sesi" untuk menggabungkannya terlebih dahulu '
                    . 'agar pendapatan tidak tercatat dua kali.'
                );
            }

            $category = $this->pendapatanBoothCategory();
            $accountId = $this->resolveAccountId($lockedReport);
            $submitter = $this->resolveSubmitter($lockedReport);
            $actorId = $actor?->karyawan_id ?? auth()->id();

            $plans = $this->plannedTransactions($lockedReport);
            $plannedSourceIds = array_map(fn (array $p): string => (string) $p['source_id'], $plans);
            $affected = 0;

            foreach ($plans as $plan) {
                $sourceId = (string) $plan['source_id'];

                /** @var FinancialTransaction|null $existing */
                $existing = FinancialTransaction::withTrashed()
                    ->where('source_type', self::SOURCE)
                    ->where('source_id', $sourceId)
                    ->lockForUpdate()
                    ->first();

                $attrs = $this->transactionAttributes($lockedReport, $plan, $category, $accountId, $submitter);

                if ($existing && $existing->trashed()) {
                    if (! $restoreTrashed) {
                        continue;
                    }

                    $existing->restore();
                    $existing->fill($attrs + ['updated_by' => $actorId]);
                    $existing->save();
                    $this->linkCompensationPaymentsToTransaction($lockedReport, $existing);
                    $affected++;

                    continue;
                }

                if ($existing) {
                    if ($updateExisting) {
                        $existing->fill($attrs);
                        if ($existing->isDirty()) {
                            $existing->updated_by = $actorId;
                            $existing->save();
                            $affected++;
                        }
                        $this->linkCompensationPaymentsToTransaction($lockedReport, $existing);
                    }

                    continue;
                }

                $transaction = FinancialTransaction::create($attrs + [
                    'created_by' => $actorId ?? $lockedReport->approved_by,
                ]);

                $this->linkCompensationPaymentsToTransaction($lockedReport, $transaction);
                $affected++;
            }

            if ($updateExisting) {
                $possibleIds = array_map('strval', array_merge(
                    [$this->consolidatedSourceIdFor($lockedReport)],
                    $this->legacySourceIds($lockedReport),
                ));
                $obsoleteIds = array_values(array_diff($possibleIds, $plannedSourceIds));

                if ($obsoleteIds !== []) {
                    FinancialTransaction::query()
                        ->where('source_type', self::SOURCE)
                        ->whereIn('source_id', $obsoleteIds)
                        ->get()
                        ->each(function (FinancialTransaction $obsolete) use ($actorId): void {
                            $obsolete->fill(['updated_by' => $actorId])->save();
                            $obsolete->delete();
                        });
                }
            }

            if ($requireActiveAfterSync && $plannedSourceIds !== []) {
                $activeCount = FinancialTransaction::query()
                    ->where('source_type', self::SOURCE)
                    ->whereIn('source_id', $plannedSourceIds)
                    ->count();

                if ($activeCount < count($plannedSourceIds)) {
                    throw new RuntimeException('Sinkronisasi transaksi keuangan gagal memverifikasi transaksi aktif untuk rekap ' . $lockedReport->report_number . '.');
                }
            }

            return $affected;
        });
    }

    /**
     * Sinkronkan satu transaksi pendapatan event untuk rekap Express Sharing Profit
     * dengan menggabungkan Pendapatan Booth (Cash + QRIS) dan Total Pembayaran Ganti Rugi.
     */
    public function syncForExpressReport(SessionReport $report, ?Karyawan $actor = null): ?FinancialTransaction
    {
        return DB::transaction(function () use ($report, $actor): ?FinancialTransaction {
            $lockedReport = SessionReport::query()
                ->with(['cabang', 'submitter', 'validCompensationPayments'])
                ->lockForUpdate()
                ->find($report->id);

            if (! $lockedReport || ! $lockedReport->isExpressSharingProfit()) {
                return null;
            }

            if (! $lockedReport->isApproved()) {
                return null;
            }

            $compAmount = $lockedReport->validCompensationAmount();
            $boothAmount = $lockedReport->boothRevenue();
            $totalAmount = $boothAmount + $compAmount;
            $methodCount = count($this->methodAmounts($lockedReport));

            $consolidatedSourceId = $this->consolidatedSourceIdFor($lockedReport);
            $splitSourceIds = $this->legacySourceIds($lockedReport);

            $existingRows = FinancialTransaction::withTrashed()
                ->where('source_type', self::SOURCE)
                ->whereIn('source_id', array_merge([$consolidatedSourceId], $splitSourceIds))
                ->lockForUpdate()
                ->get()
                ->keyBy('source_id');

            /** @var FinancialTransaction|null $consolidated */
            $consolidated = $existingRows->get($consolidatedSourceId);
            $activeSplits = $existingRows
                ->filter(fn (FinancialTransaction $tx, string $sid): bool => in_array($sid, $splitSourceIds, true) && ! $tx->trashed())
                ->values();

            if ($totalAmount <= 0) {
                foreach ($existingRows as $row) {
                    if (! $row->trashed()) {
                        $row->fill([
                            'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                        ])->save();
                        $row->delete();
                    }
                }

                $this->linkCompensationPaymentsToTransaction($lockedReport, null);

                return null;
            }

            $category = $this->pendapatanBoothCategory();
            $accountId = $this->resolveAccountId($lockedReport);
            $submitter = $this->resolveSubmitter($lockedReport);
            $actorId = $actor?->karyawan_id ?? auth()->id();

            // Jika ada pembayaran ganti rugi, lebih dari 1 metode, atau sudah berbentuk gabungan
            // maka seluruh pendapatan event disatukan ke satu transaksi gabungan.
            if ($compAmount > 0 || $methodCount > 1 || $consolidated !== null) {
                $targetAttributes = [
                    'transaction_type' => FinancialTransaction::TYPE_INCOME,
                    'amount' => $totalAmount,
                    'category_id' => $category->id,
                    'parent_category_id' => $category->parent_category_id,
                    'account_id' => $accountId,
                    'cabang_id' => $lockedReport->cabang_id,
                    'payment_method_id' => null,
                    'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                    'transaction_date' => $lockedReport->report_date,
                    'period_year' => (int) $lockedReport->report_date?->year,
                    'period_month' => (int) $lockedReport->report_date?->month,
                    'description' => $this->consolidatedDescription($lockedReport),
                    'source_type' => self::SOURCE,
                    'source_id' => $consolidatedSourceId,
                    'submitted_by' => $submitter?->karyawan_id,
                    'submitted_by_name' => $submitter?->nama_lengkap,
                ];

                if ($consolidated) {
                    if ($consolidated->trashed()) {
                        $consolidated->restore();
                    }
                    $consolidated->fill($targetAttributes + ['updated_by' => $actorId]);
                    $consolidated->save();
                    $transaction = $consolidated;

                    foreach ($activeSplits as $splitTx) {
                        $splitTx->delete();
                    }
                } elseif ($activeSplits->count() === 1) {
                    /** @var FinancialTransaction $singleSplit */
                    $singleSplit = $activeSplits->first();
                    $singleSplit->fill($targetAttributes + ['updated_by' => $actorId]);
                    $singleSplit->save();
                    $transaction = $singleSplit;
                } else {
                    foreach ($activeSplits as $splitTx) {
                        $splitTx->delete();
                    }

                    $transaction = FinancialTransaction::create($targetAttributes + [
                        'created_by' => $actorId ?? $lockedReport->approved_by,
                    ]);
                }

                $this->linkCompensationPaymentsToTransaction($lockedReport, $transaction);

                return $transaction;
            }

            // Kasus 1 metode tanpa ganti rugi: pertahankan atau pulihkan transaksi tunggal metodenya
            $methods = $this->methodAmounts($lockedReport);
            $targetMethod = array_key_first($methods);
            $targetSplitSourceId = $targetMethod ? $this->sourceIdFor($lockedReport, (string) $targetMethod) : null;
            $splitCandidate = $activeSplits->first()
                ?? ($targetSplitSourceId ? $existingRows->get($targetSplitSourceId) : null);

            if ($splitCandidate instanceof FinancialTransaction) {
                $method = $targetMethod
                    ?? (str_ends_with((string) $splitCandidate->source_id, '-' . self::METHOD_CASH)
                        ? self::METHOD_CASH
                        : self::METHOD_QRIS);

                if ($splitCandidate->trashed()) {
                    $splitCandidate->restore();
                }

                $splitCandidate->fill([
                    'amount' => $boothAmount,
                    'category_id' => $category->id,
                    'parent_category_id' => $category->parent_category_id,
                    'account_id' => $accountId,
                    'cabang_id' => $lockedReport->cabang_id,
                    'payment_method_id' => $this->paymentMethodId((string) $method),
                    'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                    'transaction_date' => $lockedReport->report_date,
                    'period_year' => (int) $lockedReport->report_date?->year,
                    'period_month' => (int) $lockedReport->report_date?->month,
                    'description' => $this->description($lockedReport, (string) $method),
                    'source_id' => $this->sourceIdFor($lockedReport, (string) $method),
                    'submitted_by' => $submitter?->karyawan_id,
                    'submitted_by_name' => $submitter?->nama_lengkap,
                    'updated_by' => $actorId,
                ]);
                $splitCandidate->save();

                $this->linkCompensationPaymentsToTransaction($lockedReport, $splitCandidate);

                return $splitCandidate;
            }

            $plans = $this->plannedTransactions($lockedReport);
            if ($plans !== []) {
                $plan = $plans[0];
                $attrs = $this->transactionAttributes($lockedReport, $plan, $category, $accountId, $submitter);
                $created = FinancialTransaction::create($attrs + [
                    'created_by' => $actorId ?? $lockedReport->approved_by,
                ]);

                $this->linkCompensationPaymentsToTransaction($lockedReport, $created);

                return $created;
            }

            return null;
        });
    }

    /**
     * Rekap dengan pencatatan gabungan: Newspaper Janus selalu Grand Total,
     * Express Sharing Profit digabung jika memiliki lebih dari satu metode (QRIS + tunai)
     * atau memiliki pembayaran ganti rugi.
     */
    private function usesConsolidatedAmount(SessionReport $report): bool
    {
        if ($report->isNewspaperJanus()) {
            return true;
        }

        if (! app(ExpressRekapService::class)->isExpressBranch($report)) {
            return false;
        }

        return count($this->methodAmounts($report)) > 1
            || $report->validCompensationAmount() > 0;
    }

    /**
     * Rencana transaksi keuangan sebuah rekap sesi. Satu rekap sesi hanya menghasilkan
     * satu transaksi untuk cabang dengan pencatatan gabungan.
     *
     * @return array<int, array{source_id: string, amount: int, payment_method_id: int|null, description: string}>
     */
    private function plannedTransactions(SessionReport $report): array
    {
        if (! $this->usesConsolidatedAmount($report)) {
            $plans = [];

            foreach ($this->methodAmounts($report) as $method => $amount) {
                $plans[] = [
                    'source_id' => $this->sourceIdFor($report, $method),
                    'amount' => $amount,
                    'payment_method_id' => $this->paymentMethodId($method),
                    'description' => $this->description($report, $method),
                ];
            }

            return $plans;
        }

        $amount = $this->consolidatedAmount($report);

        if ($amount <= 0) {
            return [];
        }

        return [[
            'source_id' => $this->consolidatedSourceIdFor($report),
            'amount' => $amount,
            'payment_method_id' => null,
            'description' => $this->consolidatedDescription($report),
        ]];
    }

    /**
     * Express Sharing Profit memakai penjumlahan QRIS + Tunai + Ganti Rugi; Janus memakai Grand Total.
     */
    private function consolidatedAmount(SessionReport $report): int
    {
        if (app(ExpressRekapService::class)->isExpressBranch($report)) {
            return $report->totalEventRevenue();
        }

        $grandTotal = (int) $report->grand_total_amount;

        if ($grandTotal > 0) {
            return $grandTotal;
        }

        return max(0, (int) $report->total_cash_amount) + max(0, (int) $report->total_qris_amount);
    }

    /**
     * Omzet efektif rekap sesi untuk sinkronisasi ke Laporan Keuangan across all branches.
     */
    public function effectiveReportRevenue(SessionReport $report): int
    {
        if ($report->isExpressSharingProfit()) {
            return $report->totalEventRevenue();
        }

        $grandTotal = max(0, (int) $report->grand_total_amount);

        if ($grandTotal > 0) {
            return $grandTotal;
        }

        return max(0, (int) $report->total_cash_amount) + max(0, (int) $report->total_qris_amount);
    }

    /**
     * Referensi sumber (source_id) yang seharusnya dimiliki sebuah rekap sesi beserta nominalnya.
     * Dipakai proses approval dan backfill agar keduanya selalu memakai format referensi yang sama.
     *
     * @return array<string, int>
     */
    public function expectedSources(SessionReport $report): array
    {
        $sources = [];

        foreach ($this->plannedTransactions($report) as $plan) {
            $sources[$plan['source_id']] = $plan['amount'];
        }

        return $sources;
    }

    /**
     * Daftar source_id sebagai string murni (mencegah PHP mengonversi key numerik '25' menjadi int 25
     * yang memicu type coercion pada query MySQL WHERE source_id IN (...)).
     *
     * @return array<int, string>
     */
    public function expectedSourceIds(SessionReport $report): array
    {
        return array_map(
            fn (array $plan): string => (string) $plan['source_id'],
            $this->plannedTransactions($report),
        );
    }

    /**
     * Referensi sumber gaya lama, yaitu satu transaksi per metode pembayaran.
     *
     * @return array<int, string>
     */
    private function legacySourceIds(SessionReport $report): array
    {
        return [
            $this->sourceIdFor($report, self::METHOD_CASH),
            $this->sourceIdFor($report, self::METHOD_QRIS),
        ];
    }

    /**
     * Periksa transaksi lama rekap sesi yang telanjur tercatat terpisah per metode pembayaran
     * dan tentukan apakah aman digabungkan menjadi satu transaksi Grand Total.
     *
     * Hanya transaksi yang benar-benar terhubung melalui referensi sumber rekap ini yang
     * dipertimbangkan; transaksi manual maupun transaksi cabang lain tidak pernah disentuh.
     *
     * @return array{status: string, reason: string|null, transactions: Collection<int, FinancialTransaction>, keep: FinancialTransaction|null, amount: int}
     */
    public function consolidationPlan(SessionReport $report): array
    {
        $plan = [
            'status' => self::CONSOLIDATION_NOTHING,
            'reason' => null,
            'transactions' => collect(),
            'keep' => null,
            'amount' => $this->consolidatedAmount($report),
        ];

        if (! $this->usesConsolidatedAmount($report)) {
            return $plan;
        }

        $existing = FinancialTransaction::withTrashed()
            ->where('source_type', self::SOURCE)
            ->where('source_id', $this->consolidatedSourceIdFor($report))
            ->first();

        $legacy = $this->legacySplitTransactions($report);

        if ($existing) {
            if (! $existing->trashed() || $legacy->isEmpty()) {
                return $plan;
            }

            $plan['status'] = self::CONSOLIDATION_REVIEW;
            $plan['reason'] = 'Transaksi gabungan sudah ada tetapi berstatus terhapus (soft delete)';

            return $plan;
        }

        if ($legacy->isEmpty()) {
            return $plan;
        }

        $reason = $this->consolidationBlocker($report, $legacy);

        $plan['status'] = $reason === null ? self::CONSOLIDATION_READY : self::CONSOLIDATION_REVIEW;
        $plan['reason'] = $reason;
        $plan['transactions'] = $legacy;
        $plan['keep'] = $reason === null ? $legacy->first() : null;

        return $plan;
    }

    /**
     * Gabungkan transaksi lama per metode pembayaran menjadi satu transaksi Grand Total.
     * Baris yang tidak dipertahankan di-soft delete sehingga tetap dapat ditelusuri (audit trail).
     *
     * @param  array{transactions: Collection<int, FinancialTransaction>, keep: FinancialTransaction|null}  $plan
     */
    public function consolidateLegacyTransactions(SessionReport $report, array $plan): void
    {
        $keep = $plan['keep'] ?? null;
        $target = $this->plannedTransactions($report)[0] ?? null;

        if (! $keep || ! $target) {
            return;
        }

        $category = $this->pendapatanBoothCategory();
        $accountId = $this->resolveAccountId($report);
        $submitter = $this->resolveSubmitter($report);

        DB::transaction(function () use ($plan, $keep, $target, $category, $accountId, $report, $submitter): void {
            $keep->fill(array_merge(
                $this->transactionAttributes($report, $target, $category, $accountId, $submitter),
                ['source_id' => (string) $target['source_id']],
            ));

            $keep->save();

            foreach ($plan['transactions'] as $transaction) {
                if ($transaction->getKey() === $keep->getKey()) {
                    continue;
                }

                $transaction->delete();
            }
        });
    }

    private function pendapatanBoothCategory(): FinancialCategory
    {
        $category = FinancialCategory::query()
            ->where('name', self::CATEGORY_NAME)
            ->where('transaction_type', FinancialTransaction::TYPE_INCOME)
            ->first();

        if (! $category) {
            throw new RuntimeException(
                'Kategori "' . self::CATEGORY_NAME . '" belum tersedia di master kategori keuangan. '
                . 'Tambahkan kategori tersebut terlebih dahulu sebelum menyetujui rekap sesi.'
            );
        }

        return $category;
    }

    /**
     * Transaksi lama sebuah rekap, termasuk yang sudah di-soft delete agar kondisinya
     * ikut dinilai sebelum ada perubahan data.
     *
     * @return Collection<int, FinancialTransaction>
     */
    private function legacySplitTransactions(SessionReport $report): Collection
    {
        return FinancialTransaction::withTrashed()
            ->where('source_type', self::SOURCE)
            ->whereIn('source_id', $this->legacySourceIds($report))
            ->orderBy('id')
            ->get();
    }

    /**
     * Masih ada transaksi lama aktif yang tidak boleh ditimpa transaksi gabungan baru.
     */
    private function hasLegacySplitTransactions(SessionReport $report): bool
    {
        if (! $this->usesConsolidatedAmount($report)) {
            return false;
        }

        return $this->legacySplitTransactions($report)
            ->contains(fn (FinancialTransaction $transaction): bool => ! $transaction->trashed());
    }

    /**
     * Alasan transaksi lama tidak boleh digabung otomatis; null berarti aman digabung.
     *
     * @param  Collection<int, FinancialTransaction>  $legacy
     */
    private function consolidationBlocker(SessionReport $report, Collection $legacy): ?string
    {
        $expectedTotal = $report->boothRevenue();
        $expectedLabel = app(ExpressRekapService::class)->isExpressBranch($report)
            ? 'total QRIS + Tunai'
            : 'Grand Total';

        if ($expectedTotal <= 0) {
            return $expectedLabel . ' rekap tidak valid (' . $expectedTotal . ')';
        }

        if ($legacy->contains(fn (FinancialTransaction $row): bool => $row->trashed())) {
            return 'Ada transaksi lama yang sudah berstatus terhapus (soft delete)';
        }

        if ($legacy->contains(fn (FinancialTransaction $row): bool => $row->transaction_type !== FinancialTransaction::TYPE_INCOME)) {
            return 'Ada transaksi lama yang bukan pemasukan';
        }

        $categoryId = $this->pendapatanBoothCategory()->id;
        $otherCategory = $legacy->first(
            fn (FinancialTransaction $row): bool => (int) $row->category_id !== $categoryId
        );

        if ($otherCategory) {
            return 'Ada transaksi lama dengan kategori berbeda (' . $otherCategory->category_id . ')';
        }

        $otherBranch = $legacy->first(fn (FinancialTransaction $row): bool => $row->cabang_id !== $report->cabang_id);

        if ($otherBranch) {
            return 'Transaksi lama terhubung ke cabang berbeda (' . ($otherBranch->cabang_id ?: 'tanpa cabang') . ')';
        }

        $expectedDate = $report->report_date?->toDateString();
        $otherDate = $legacy->first(
            fn (FinancialTransaction $row): bool => $row->transaction_date?->toDateString() !== $expectedDate
        );

        if ($otherDate) {
            return 'Ada transaksi lama dengan tanggal berbeda (' . ($otherDate->transaction_date?->toDateString() ?? '-') . ')';
        }

        if ($legacy->contains(
            fn (FinancialTransaction $row): bool => $row->payment_status !== FinancialTransaction::PAYMENT_STATUS_LUNAS
        )) {
            return 'Ada transaksi lama yang tidak berstatus lunas';
        }

        $accountId = $this->resolveAccountId($report);
        $otherAccount = $legacy->first(
            fn (FinancialTransaction $row): bool => filled($row->account_id) && (int) $row->account_id !== (int) $accountId
        );

        if ($otherAccount) {
            return 'Ada transaksi lama dengan akun berbeda (#' . $otherAccount->account_id . ')';
        }

        $legacyTotal = (int) $legacy->sum('amount');

        if ($legacyTotal !== $expectedTotal) {
            return 'Total transaksi lama ' . RupiahHelper::format($legacyTotal)
                . ' tidak sama dengan ' . $expectedLabel . ' ' . RupiahHelper::format($expectedTotal);
        }

        return null;
    }

    /**
     * Rincian pembayaran rekap sesi per metode (hanya nominal > 0).
     *
     * @return array<string, int>
     */
    private function methodAmounts(SessionReport $report): array
    {
        $amounts = [
            self::METHOD_CASH => (int) $report->total_cash_amount,
            self::METHOD_QRIS => (int) $report->total_qris_amount,
        ];

        return array_filter($amounts, fn (int $amount): bool => $amount > 0);
    }

    /**
     * Susun atribut transaksi keuangan standar dari rekap sesi sumber.
     *
     * @param  array{source_id: string, amount: int, payment_method_id: int|null, description: string}  $plan
     * @return array<string, mixed>
     */
    private function transactionAttributes(
        SessionReport $report,
        array $plan,
        FinancialCategory $category,
        ?int $accountId,
        ?Karyawan $submitter,
    ): array {
        return [
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => (int) $plan['amount'],
            'category_id' => $category->id,
            'parent_category_id' => $category->parent_category_id,
            'account_id' => $accountId,
            'cabang_id' => $report->cabang_id,
            'payment_method_id' => $plan['payment_method_id'],
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => $report->report_date,
            'period_year' => (int) $report->report_date?->year,
            'period_month' => (int) $report->report_date?->month,
            'description' => $plan['description'],
            'source_type' => self::SOURCE,
            'source_id' => (string) $plan['source_id'],
            'submitted_by' => $submitter?->karyawan_id,
            'submitted_by_name' => $submitter?->nama_lengkap,
        ];
    }

    private function resolveSubmitter(SessionReport $report): ?Karyawan
    {
        if ($report->relationLoaded('submitter') && $report->submitter instanceof Karyawan) {
            return $report->submitter;
        }

        if (filled($report->submitted_by)) {
            $submitter = Karyawan::withTrashed()->find($report->submitted_by);
            if ($submitter) {
                return $submitter;
            }
        }

        if ($report->relationLoaded('crews') && $report->crews->isNotEmpty()) {
            return $report->crews->first();
        }

        return $report->crews()->withTrashed()->first();
    }

    /**
     * Cocokkan akun keuangan dengan nama cabang rekap; null bila tidak ada akun yang cocok.
     */
    private function resolveAccountId(SessionReport $report): ?int
    {
        $branchName = $report->resolveCabangWithTrashed()?->nama_cabang;

        if (blank($branchName)) {
            return null;
        }

        $normalizedBranch = $this->normalize($branchName);

        $accountId = FinancialAccount::query()
            ->active()
            ->orderBy('sort_order')
            ->get()
            ->first(function (FinancialAccount $account) use ($normalizedBranch): bool {
                $normalizedAccount = $this->normalize($account->name);

                return $normalizedAccount !== '' && str_contains($normalizedBranch, $normalizedAccount);
            })
            ?->id;

        if ($accountId !== null) {
            return $accountId;
        }

        // Cabang "Express Sharing Profit" memakai akun Photomate Express bila
        // tidak ada akun yang namanya cocok langsung dengan nama cabang.
        if (app(ExpressRekapService::class)->isExpressBranch($report)) {
            return FinancialAccount::query()
                ->active()
                ->where('name', ExpressRekapService::ACCOUNT_NAME)
                ->value('id');
        }

        return null;
    }

    private function paymentMethodId(string $method): ?int
    {
        $name = $method === self::METHOD_CASH ? 'Cash' : 'QRIS';

        return FinancialPaymentMethod::query()->where('name', $name)->value('id');
    }

    private function description(SessionReport $report, string $method): string
    {
        $methodLabel = $method === self::METHOD_CASH ? 'Tunai' : 'QRIS';

        return $this->baseDescription($report) . ' · ' . $methodLabel;
    }

    /**
     * Satu rekap sesi = satu transaksi, sehingga keterangan cukup menyebut nomor rekap, cabang,
     * dan keterangan ganti rugi apabila pembayaran ganti rugi digabungkan.
     */
    private function consolidatedDescription(SessionReport $report): string
    {
        $description = $this->baseDescription($report);

        if (! app(ExpressRekapService::class)->isExpressBranch($report)) {
            return $description;
        }

        $compAmount = $report->validCompensationAmount();
        if ($compAmount > 0) {
            $eventName = $report->resolved_event_name;
            $eventSegment = filled($eventName) ? ' · ' . $eventName : '';

            return $description . $eventSegment . ' · Gabungan · Termasuk Ganti Rugi (' . RupiahHelper::format($compAmount) . ')';
        }

        return $description . ' · Gabungan';
    }

    private function linkCompensationPaymentsToTransaction(SessionReport $report, ?FinancialTransaction $transaction): void
    {
        if (! Schema::hasTable('session_report_compensation_payments')) {
            return;
        }

        SessionReportCompensationPayment::query()
            ->where('session_report_id', $report->id)
            ->where('status', SessionReportCompensationPayment::STATUS_VALID)
            ->update([
                'financial_transaction_id' => $transaction?->id,
            ]);
    }

    private function baseDescription(SessionReport $report): string
    {
        return 'Rekap Sesi ' . $report->report_number . ' · ' . ($report->resolveCabangWithTrashed()?->nama_cabang ?? '-');
    }

    /**
     * Referensi sumber transaksi gabungan: ID rekap sesi itu sendiri.
     */
    private function consolidatedSourceIdFor(SessionReport $report): string
    {
        return (string) $report->id;
    }

    private function sourceIdFor(SessionReport $report, string $method): string
    {
        return $report->id . '-' . $method;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)) ?? '');
    }
}
