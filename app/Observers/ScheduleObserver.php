<?php

namespace App\Observers;

use App\Models\Schedule;
use App\Services\InvoiceScheduleSyncService;

class ScheduleObserver
{
    /**
     * Sinkronkan perubahan jadwal operasional (tanggal, lokasi, PIC, judul)
     * ke Invoice yang terhubung secara idempoten.
     */
    public function saved(Schedule $schedule): void
    {
        app(InvoiceScheduleSyncService::class)->syncFromSchedule($schedule);
    }

    /**
     * Tangani penghapusan jadwal CMS dengan aman tanpa menghapus Invoice
     * dan tanpa meninggalkan bentrok unique invoice_id pada record soft-deleted.
     */
    public function deleting(Schedule $schedule): void
    {
        app(InvoiceScheduleSyncService::class)->handleScheduleDeleting($schedule);
    }
}
