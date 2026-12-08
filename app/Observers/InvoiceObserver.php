<?php

namespace App\Observers;

use App\Models\Invoice;
use App\Services\ExpressEventInvoiceService;
use App\Services\InvoiceFinancialService;
use App\Services\InvoiceScheduleSyncService;
use Illuminate\Support\Facades\Auth;

class InvoiceObserver
{
    /**
     * Sinkronkan pencatatan keuangan, nilai kontrak pada Event HPP Express,
     * serta jadwal CMS yang terhubung setiap invoice disimpan.
     */
    public function saved(Invoice $invoice): void
    {
        app(InvoiceFinancialService::class)->sync($invoice, Auth::user());
        app(ExpressEventInvoiceService::class)->syncEventsForInvoice($invoice);
        app(InvoiceScheduleSyncService::class)->syncFromInvoice($invoice);
    }

    /**
     * Sebelum invoice dihapus: sesuaikan Event HPP Express dan tangani jadwal CMS secara aman.
     */
    public function deleting(Invoice $invoice): void
    {
        app(ExpressEventInvoiceService::class)->handleInvoiceDeleting($invoice);
        app(InvoiceScheduleSyncService::class)->handleInvoiceDeleting($invoice);
    }

    /**
     * Invoice dihapus: batalkan pencatatan pemasukan yang berasal darinya.
     */
    public function deleted(Invoice $invoice): void
    {
        app(InvoiceFinancialService::class)->cancel($invoice);
    }
}
