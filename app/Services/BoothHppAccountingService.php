<?php

namespace App\Services;

use App\Models\BoothSessionHpp;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BoothHppAccountingService
{
    public const SOURCE_TYPE = 'booth_session_hpp';

    /**
     * HPP adalah data biaya produksi untuk analisis, bukan pengeluaran kas baru.
     * Method dipertahankan agar pemanggil lama gagal dengan pesan yang jelas tanpa
     * membuat transaksi atau mengubah status HPP.
     *
     * @deprecated HPP Booth tidak lagi diposting sebagai FinancialTransaction.
     */
    public function postHpp(BoothSessionHpp $record, ?Karyawan $actor = null): FinancialTransaction
    {
        throw new RuntimeException('HPP Booth hanya disimpan sebagai biaya produksi dan tidak dapat diposting sebagai pengeluaran keuangan.');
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
