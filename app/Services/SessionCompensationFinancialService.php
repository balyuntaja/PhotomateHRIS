<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportCompensationPayment;
use Illuminate\Support\Facades\DB;

class SessionCompensationFinancialService
{
    public const SOURCE = 'session_compensation_payment';

    public const CATEGORY_NAME = 'Pendapatan Ganti Rugi';

    public const ACCOUNT_NAME = 'Photomate Express';

    /**
     * Resolusi kategori pemasukan terpisah khusus untuk pendapatan ganti rugi
     * agar tidak tercampur dengan kategori Pendapatan Booth.
     */
    public function resolveCategory(): FinancialCategory
    {
        return FinancialCategory::firstOrCreate(
            [
                'parent_category_id' => null,
                'name' => self::CATEGORY_NAME,
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
            ],
            [
                'group_name' => null,
                'is_active' => true,
            ]
        );
    }

    /**
     * Resolusi akun keuangan yang sesuai untuk Express Sharing Profit.
     */
    public function resolveAccountId(SessionReport $report): ?int
    {
        $branchName = $report->resolveCabangWithTrashed()?->nama_cabang;

        if (filled($branchName)) {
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
        }

        return FinancialAccount::query()
            ->active()
            ->where('name', self::ACCOUNT_NAME)
            ->value('id')
            ?? FinancialAccount::query()->where('name', self::ACCOUNT_NAME)->value('id');
    }

    /**
     * Sinkronisasi satu pembayaran ganti rugi ke transaksi keuangan secara idempoten (1-to-1).
     * Pembayaran dengan status void akan membatalkan (soft delete) transaksi keuangannya.
     */
    public function syncPayment(SessionReportCompensationPayment $payment, ?Karyawan $actor = null): ?FinancialTransaction
    {
        return DB::transaction(function () use ($payment, $actor): ?FinancialTransaction {
            $existing = FinancialTransaction::withTrashed()
                ->where('source_type', self::SOURCE)
                ->where('source_id', (string) $payment->id)
                ->lockForUpdate()
                ->first();

            if ($payment->isVoid() || $payment->trashed()) {
                if ($existing && ! $existing->trashed()) {
                    $voidNote = filled($payment->void_reason) ? trim((string) $payment->void_reason) : 'Pembayaran dibatalkan';
                    $existing->fill([
                        'description' => '[DIBATALKAN: ' . $voidNote . '] ' . $existing->description,
                        'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                    ])->save();
                    $existing->delete();
                }

                return $existing;
            }

            $report = $payment->sessionReport()->with('cabang')->firstOrFail();
            $category = $this->resolveCategory();
            $accountId = $this->resolveAccountId($report);

            $party = filled($payment->paid_by)
                ? FinancialParty::firstOrCreate(
                    ['name' => trim((string) $payment->paid_by)],
                    ['type' => FinancialParty::TYPE_OTHER, 'is_active' => true]
                )
                : null;

            $recorderName = $payment->recorder?->nama_lengkap
                ?? $actor?->nama_lengkap;

            $attributes = [
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
                'amount' => (int) $payment->amount,
                'category_id' => $category->id,
                'parent_category_id' => null,
                'account_id' => $accountId,
                'party_id' => $party?->id,
                'cabang_id' => $report->cabang_id,
                'payment_method_id' => $payment->payment_method_id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'transaction_date' => $payment->payment_date->toDateString(),
                'period_year' => (int) $payment->payment_date->year,
                'period_month' => (int) $payment->payment_date->month,
                'counterparty' => $payment->paid_by,
                'description' => $this->descriptionForPayment($report, $payment),
                'evidence_path' => $payment->evidence_path,
                'submitted_by' => $payment->recorded_by ?? $actor?->karyawan_id,
                'submitted_by_name' => $recorderName,
            ];

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }

                $existing->fill($attributes + [
                    'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                ]);
                $existing->save();
                $transaction = $existing;
            } else {
                $transaction = FinancialTransaction::create($attributes + [
                    'source_type' => self::SOURCE,
                    'source_id' => (string) $payment->id,
                    'created_by' => $actor?->karyawan_id ?? $payment->recorded_by ?? auth()->id(),
                ]);
            }

            if ((int) $payment->financial_transaction_id !== (int) $transaction->id) {
                $payment->financial_transaction_id = $transaction->id;
                $payment->saveQuietly();
            }

            return $transaction;
        });
    }

    /**
     * Batalkan (soft delete) seluruh transaksi keuangan ganti rugi milik rekap sesi tertentu saat rekap dihapus.
     */
    public function reverseForReport(SessionReport $report, ?Karyawan $actor = null): int
    {
        $paymentIds = SessionReportCompensationPayment::withTrashed()
            ->where('session_report_id', $report->id)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        if ($paymentIds === []) {
            return 0;
        }

        $transactions = FinancialTransaction::query()
            ->where('source_type', self::SOURCE)
            ->whereIn('source_id', $paymentIds)
            ->get();

        $reversed = 0;
        foreach ($transactions as $trx) {
            $trx->fill([
                'description' => '[REVERSED: Rekap sesi ' . $report->report_number . ' dihapus] ' . $trx->description,
                'updated_by' => $actor?->karyawan_id ?? auth()->id(),
            ])->save();
            $trx->delete();
            $reversed++;
        }

        return $reversed;
    }

    protected function descriptionForPayment(SessionReport $report, SessionReportCompensationPayment $payment): string
    {
        $eventName = $report->resolved_event_name ?: 'Express Sharing Profit';
        $desc = sprintf(
            'Pendapatan Ganti Rugi · %s · %s (Pembayar: %s)',
            $report->report_number,
            $eventName,
            $payment->paid_by
        );

        if (filled($payment->notes)) {
            $desc .= ' — ' . trim((string) $payment->notes);
        }

        return $desc;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)) ?? '');
    }
}
