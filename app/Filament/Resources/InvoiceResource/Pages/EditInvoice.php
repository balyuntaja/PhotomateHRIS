<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\Invoice;
use App\Models\Schedule;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('create_schedule')
                ->label('Buat Schedule CMS')
                ->icon('heroicon-o-calendar-days')
                ->color('success')
                ->url(fn (Invoice $record): string => ScheduleResource::getUrl('create', ['invoice_id' => $record->getKey()]))
                ->authorize(fn (): bool => ScheduleResource::canAccess() && ScheduleResource::canCreate())
                ->visible(fn (Invoice $record): bool => $record->canBeScheduled()
                    && filled($record->event_date)
                    && ! $record->hasActiveSchedule()
                    && ScheduleResource::canAccess()
                    && ScheduleResource::canCreate()),
            Actions\Action::make('view_schedule')
                ->label('Lihat Schedule CMS')
                ->icon('heroicon-o-calendar')
                ->color('primary')
                ->url(fn (Invoice $record): string => ScheduleResource::getUrl('edit', ['record' => $record->schedule?->getKey()]))
                ->authorize(fn (Invoice $record): bool => $record->schedule instanceof Schedule && ScheduleResource::canAccess() && ScheduleResource::canView($record->schedule))
                ->visible(fn (Invoice $record): bool => $record->hasActiveSchedule()
                    && $record->schedule instanceof Schedule
                    && ScheduleResource::canAccess()
                    && ScheduleResource::canView($record->schedule)),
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
