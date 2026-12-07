<?php

namespace App\Services;

use App\Models\ExpressEvent;
use App\Models\ExpressEventAuditLog;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ExpressEventAccountingService
{
    public const SOURCE_TYPE = 'express_event_hpp';

    /**
     * HPP Event hanya menjadi informasi biaya produksi. Method ini dipertahankan
     * untuk kompatibilitas pemanggil lama dan selalu menolak pencatatan expense.
     *
     * @return array<int, FinancialTransaction>
     * @deprecated HPP Express tidak lagi diposting sebagai FinancialTransaction.
     */
    public function postHpp(ExpressEvent $event, ?Karyawan $actor = null): array
    {
        throw new RuntimeException('HPP Express hanya disimpan sebagai biaya produksi dan tidak dapat diposting sebagai pengeluaran keuangan.');
    }

    /**
     * Membalik (reversal) seluruh entri jurnal HPP yang pernah diposting untuk event ini.
     *
     * @return int jumlah entri yang di-reverse
     */
    public function reverseHpp(ExpressEvent $event, string $reason, ?Karyawan $actor = null): int
    {
        return DB::transaction(function () use ($event, $reason, $actor) {
            $transactions = FinancialTransaction::query()
                ->where('source_type', self::SOURCE_TYPE)
                ->where(function ($q) use ($event) {
                    $q->where('source_id', (string) $event->id)
                        ->orWhere('source_id', 'like', "{$event->id}-%");
                })
                ->get();

            $count = 0;
            foreach ($transactions as $trx) {
                $trx->update([
                    'description' => "[REVERSED: {$reason}] " . $trx->description,
                    'updated_by' => $actor?->karyawan_id ?? auth()->id(),
                ]);
                $trx->delete(); // Soft delete with audit log
                $count++;
            }

            $latestHpp = $event->latestHpp;
            if ($latestHpp) {
                $latestHpp->update([
                    'calculation_status' => ExpressEvent::HPP_REVERSED,
                ]);
            }

            ExpressEventAuditLog::record(
                $event,
                'ACCOUNTING_REVERSED',
                ['reversed_transactions' => $count],
                null,
                "Jurnal HPP dibalik ({$count} transaksi): {$reason}"
            );

            return $count;
        });
    }
}
