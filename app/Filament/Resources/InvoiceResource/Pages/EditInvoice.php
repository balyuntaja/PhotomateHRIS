<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('duplicate')
                ->label('Duplicate Invoice')
                ->icon('heroicon-o-document-duplicate')
                ->color('info')
                ->url(fn (Invoice $record): string => InvoiceResource::getUrl('create', ['duplicate_from' => $record->getKey()]))
                ->authorize(fn (Invoice $record): bool => InvoiceResource::canReplicate($record) && InvoiceResource::canCreate())
                ->visible(fn (Invoice $record): bool => InvoiceResource::canReplicate($record) && InvoiceResource::canCreate()),
            Actions\DeleteAction::make(),
        ];
    }
}
