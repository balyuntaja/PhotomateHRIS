<?php

namespace App\Filament\Resources\ScheduleResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\Invoice;
use App\Models\Schedule;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditSchedule extends EditRecord
{
    protected static string $resource = ScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('open_invoice')
                ->label('Buka Invoice Terkait')
                ->icon('heroicon-o-document-text')
                ->color('info')
                ->url(fn (Schedule $record): string => InvoiceResource::getUrl('edit', ['record' => $record->invoice_id]))
                ->visible(fn (Schedule $record): bool => $record->invoice_id !== null
                    && $record->invoice instanceof Invoice
                    && InvoiceResource::canView($record->invoice)),
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Schedule $record */
        $record = $this->getRecord();

        return ScheduleResource::normalizeAndValidateFormData($data, $record);
    }
}
