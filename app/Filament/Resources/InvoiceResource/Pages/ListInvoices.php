<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Services\InvoiceSummaryService;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListInvoices extends ListRecords
{
    protected static string $resource = InvoiceResource::class;

    protected static string $view = 'filament.resources.invoice-resource.pages.list-invoices';

    public ?string $selectedPaymentStatus = null;

    public string $statusModalSearch = '';

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function openStatusModal(string $status): void
    {
        if (! in_array($status, InvoiceSummaryService::SUMMARY_STATUSES, true)) {
            return;
        }

        $this->selectedPaymentStatus = $status;
        $this->statusModalSearch = '';
    }

    public function closeStatusModal(): void
    {
        $this->selectedPaymentStatus = null;
        $this->statusModalSearch = '';
    }

    /**
     * Ambil seluruh data ringkasan untuk dashboard halaman Invoices secara efisien.
     *
     * @return array<string, mixed>
     */
    public function getDashboardViewData(): array
    {
        $service = app(InvoiceSummaryService::class);
        $today = $service->today();
        $endWindow = $today->copy()->addDays(InvoiceSummaryService::UPCOMING_DAYS);

        $upcomingEvents = $service->getUpcomingEvents($today);
        $paymentSummaryCards = $service->getPaymentStatusSummary();

        $selectedStatusCard = null;
        $statusModalInvoices = collect();

        if ($this->selectedPaymentStatus !== null) {
            $selectedStatusCard = collect($paymentSummaryCards)
                ->firstWhere('status', $this->selectedPaymentStatus);

            $statusModalInvoices = $service->getInvoicesByStatus(
                $this->selectedPaymentStatus,
                $this->statusModalSearch,
                $today,
            );
        }

        return [
            'upcomingEvents' => $upcomingEvents,
            'upcomingWindowLabel' => InvoiceSummaryService::formatEventDateRange($today, $endWindow),
            'paymentSummaryCards' => $paymentSummaryCards,
            'selectedPaymentStatus' => $this->selectedPaymentStatus,
            'selectedStatusCard' => $selectedStatusCard,
            'statusModalInvoices' => $statusModalInvoices,
        ];
    }
}
