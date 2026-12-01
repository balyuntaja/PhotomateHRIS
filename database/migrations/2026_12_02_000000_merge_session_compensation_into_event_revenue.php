<?php

use App\Services\SessionCompensationFinancialService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Hubungkan seluruh pembayaran ganti rugi yang sudah tercatat ke pendapatan event
        // (satu transaksi gabungan per event/rekap) dan arsipkan transaksi terpisah lama.
        app(SessionCompensationFinancialService::class)->migrateLegacyCompensationTransactions();
    }

    public function down(): void
    {
        // Histori pembayaran dan audit log dipertahankan; rollback tidak membuat
        // ulang transaksi pemasukan ganti rugi yang terpisah.
    }
};
