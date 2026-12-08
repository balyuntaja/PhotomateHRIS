<?php

namespace App\Filament\Resources\ScheduleResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\Invoice;
use App\Services\InvoiceScheduleSyncService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Url;

class CreateSchedule extends CreateRecord
{
    protected static string $resource = ScheduleResource::class;

    #[Url(as: 'invoice_id')]
    public ?int $invoiceId = null;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $sourceId = $this->invoiceId ?? request()->query('invoice_id');

        if (filled($sourceId) && is_numeric($sourceId)) {
            $invoice = Invoice::with(['cabang', 'invoiceItems', 'schedule'])->find((int) $sourceId);

            if (! $invoice instanceof Invoice) {
                Notification::make()
                    ->title('Invoice sumber tidak ditemukan.')
                    ->warning()
                    ->send();

                $this->form->fill();
                $this->callHook('afterFill');

                return;
            }

            abort_unless(
                InvoiceResource::canView($invoice),
                403,
                'Anda tidak memiliki akses untuk melihat invoice ini.'
            );

            if (! $invoice->canBeScheduled()) {
                Notification::make()
                    ->title('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.')
                    ->warning()
                    ->send();

                $this->form->fill();
                $this->callHook('afterFill');

                return;
            }

            if ($invoice->schedule !== null && ! $invoice->schedule->trashed()) {
                Notification::make()
                    ->title('Invoice ini sudah terhubung dengan jadwal CMS.')
                    ->info()
                    ->send();

                $this->redirect(ScheduleResource::getUrl('edit', ['record' => $invoice->schedule->id]));

                return;
            }

            $syncService = app(InvoiceScheduleSyncService::class);
            $attrs = $syncService->buildScheduleAttributesFromInvoice($invoice);
            $used = $syncService->resolveDefaultUsedSlots($invoice);

            $this->form->fill(array_merge($attrs, [
                'used' => $used,
                'capacity' => max(2, $used),
            ]));
            $this->callHook('afterFill');

            return;
        }

        $this->form->fill();
        $this->callHook('afterFill');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ScheduleResource::normalizeAndValidateFormData($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
