<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Karyawan;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class InvoiceController extends Controller
{
    public function generatePdf(Invoice $invoice)
    {
        $user = Auth::user();

        abort_unless(
            $user instanceof Karyawan && Gate::forUser($user)->allows('view', $invoice),
            403,
            'Anda tidak memiliki akses untuk melihat PDF invoice.'
        );

        $invoice->load('invoiceItems');

        $pdf = Pdf::loadView('pdf.invoice', compact('invoice'));

        return $pdf->stream($invoice->invoice_number . '.pdf');
    }
}
