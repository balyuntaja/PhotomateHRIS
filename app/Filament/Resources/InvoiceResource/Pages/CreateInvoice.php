<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Url;

class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    #[Url(as: 'duplicate_from')]
    public ?int $duplicateFrom = null;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $sourceId = $this->duplicateFrom ?? request()->query('duplicate_from');

        if (filled($sourceId) && is_numeric($sourceId)) {
            $source = Invoice::with(['invoiceItems', 'cabang'])->find((int) $sourceId);

            if (! $source instanceof Invoice) {
                Notification::make()
                    ->title('Invoice sumber duplikasi tidak ditemukan.')
                    ->warning()
                    ->send();

                $this->form->fill();
                $this->callHook('afterFill');

                return;
            }

            abort_unless(
                InvoiceResource::canView($source) && InvoiceResource::canReplicate($source),
                403,
                'Anda tidak memiliki akses untuk menduplikasi invoice ini.'
            );

            $this->form->fill(InvoiceResource::buildDuplicateFormData($source));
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
        if (($data['status'] ?? null) !== 'Sebagian Dibayar') {
            $data['down_payment'] = 0;
            $data['dp_date'] = null;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
