<?php

namespace App\Services;

use App\Models\BoothSessionHpp;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Utils\RupiahHelper;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BoothHppAccountingService
{
    public const SOURCE_TYPE = 'booth_session_hpp';

    /**
     * Resolusi kategori pengeluaran untuk HPP Booth (Janus / Golio).
     */
    public function resolveHppCategory(string $boothType): FinancialCategory
    {
        $categoryName = "HPP {$boothType}";

        $category = FinancialCategory::query()
            ->where('name', $categoryName)
            ->where('transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->first();

        if ($category) {
            return $category;
        }

        // Cari atau buat parent category "Persediaan"
        $parent = FinancialParentCategory::query()
            ->where('name', 'Persediaan')
            ->first();

        if (! $parent) {
            $parent = FinancialParentCategory::create([
                'name' => 'Persediaan',
                'is_active' => true,
            ]);
        }

        return FinancialCategory::create([
            'name' => $categoryName,
            'group_name' => 'Operasional',
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'parent_category_id' => $parent->id,
            'is_active' => true,
        ]);
    }

    /**
     * Resolusi akun keuangan untuk booth.
     */
    public function resolveBoothAccountId(string $boothType): ?int
    {
        $account = FinancialAccount::query()
            ->where('name', 'like', "%{$boothType}%")
            ->where('is_active', true)
            ->first();

        return $account?->id ?? FinancialAccount::query()->where('is_active', true)->value('id');
    }

    /**
     * Posting HPP booth yang sudah dikonfirmasi ke modul Akuntansi (FinancialTransaction).
     * Bersifat idempoten: jika transaksi untuk source_id ini sudah ada, lakukan update amount.
     */
    public function postHpp(BoothSessionHpp $record, ?Karyawan $actor = null): FinancialTransaction
    {
        return DB::transaction(function () use ($record, $actor) {
            $lockedRecord = BoothSessionHpp::where('id', $record->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedRecord->status, [BoothSessionHpp::STATUS_CONFIRMED, BoothSessionHpp::STATUS_POSTED], true)) {
                throw new RuntimeException("Hanya data HPP dengan status Confirmed yang dapat diposting ke Akuntansi.");
            }

            if ((float) $lockedRecord->total_hpp <= 0 && $lockedRecord->hpp_rate_per_sheet > 0) {
                throw new RuntimeException("Total nominal HPP harus lebih dari Rp 0 untuk dapat diposting.");
            }

            $category = $this->resolveHppCategory($lockedRecord->booth_type);
            $accountId = $this->resolveBoothAccountId($lockedRecord->booth_type);
            $cabangId = $lockedRecord->cabang_id;

            $recapNumber = $lockedRecord->sessionReport?->report_number ?? "SR-{$lockedRecord->session_report_id}";
            $rateFormatted = RupiahHelper::format($lockedRecord->hpp_rate_per_sheet ?? 0);
            $description = "HPP {$lockedRecord->booth_type} ({$lockedRecord->total_sheets} lbr @ {$rateFormatted}) - Rekap {$recapNumber}";

            $sourceId = (string) $lockedRecord->id;
            $reportDate = $lockedRecord->report_date;
            $actorId = $actor?->karyawan_id ?? auth()->id();

            $attributes = [
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'amount' => (int) $lockedRecord->total_hpp,
                'transaction_date' => $reportDate?->toDateString(),
                'period_year' => $reportDate ? (int) $reportDate->year : null,
                'period_month' => $reportDate ? (int) $reportDate->month : null,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'description' => $description,
                'category_id' => $category->id,
                'parent_category_id' => $category->parent_category_id,
                'account_id' => $accountId,
                'cabang_id' => $cabangId,
            ];

            // Idempotency: periksa termasuk entri yang di-soft-delete (pasca-reopen atau terhapus manual)
            // agar pemulihan tidak memicu pelanggaran unique key (source_type, source_id).
            $transaction = FinancialTransaction::withTrashed()
                ->where('source_type', self::SOURCE_TYPE)
                ->where('source_id', $sourceId)
                ->lockForUpdate()
                ->first();

            if ($transaction) {
                if ($transaction->trashed()) {
                    $transaction->restore();
                }

                $transaction->fill($attributes + [
                    'updated_by' => $actorId,
                ])->save();
            } else {
                $transaction = FinancialTransaction::create($attributes + [
                    'source_type' => self::SOURCE_TYPE,
                    'source_id' => $sourceId,
                    'submitted_by' => $actorId,
                    'created_by' => $actorId,
                ]);
            }

            $lockedRecord->status = BoothSessionHpp::STATUS_POSTED;
            $lockedRecord->financial_transaction_id = $transaction->id;
            $lockedRecord->save();

            // Catat audit trail
            app(BoothHppService::class)->logAudit(
                $lockedRecord,
                'posted',
                $actor,
                "Diposting ke Akuntansi Transaksi #{$transaction->id} (" . RupiahHelper::format($lockedRecord->total_hpp) . ")"
            );

            return $transaction;
        });
    }

    /**
     * Balikkan (reverse) posting akuntansi saat data HPP dibuka kembali.
     */
    public function reverseHpp(
        BoothSessionHpp $record,
        ?Karyawan $actor = null,
        ?string $reason = null
    ): void {
        DB::transaction(function () use ($record, $actor, $reason) {
            $existing = FinancialTransaction::query()
                ->where('source_type', self::SOURCE_TYPE)
                ->where('source_id', (string) $record->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $trimmedReason = trim((string) $reason);
                if ($trimmedReason !== '' && ! str_starts_with((string) $existing->description, '[REVERSED:')) {
                    $existing->fill([
                        'description' => "[REVERSED: {$trimmedReason}] " . $existing->description,
                        'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                    ])->save();
                }

                $existing->delete();
            }

            $record->financial_transaction_id = null;
            $record->save();

            app(BoothHppService::class)->logAudit(
                $record,
                'reversed',
                $actor,
                "Jurnal transaksi HPP dibatalkan karena dibuka kembali: {$reason}"
            );
        });
    }
}
