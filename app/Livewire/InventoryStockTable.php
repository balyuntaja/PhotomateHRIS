<?php

namespace App\Livewire;

use App\Filament\Concerns\GroupedStockRecordResolver;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryTransactionResource;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Services\InventoryService;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class InventoryStockTable extends Component implements HasActions, HasForms, HasTable
{
    use InteractsWithActions;
    use InteractsWithForms;
    use InteractsWithTable;

    public ?string $initialCabangId = null;

    public function mount(?string $initialCabangId = null): void
    {
        InventoryAccess::authorize();

        $this->initialCabangId = InventoryBranches::filterCanonicalId($initialCabangId);

        if ($this->initialCabangId !== null) {
            $this->tableFilters['cabang_id']['value'] = $this->initialCabangId;
        }
    }

    #[On('inventory-updated')]
    public function refreshStocks(): void
    {
        $this->flushCachedTableRecords();
    }

    #[On('inventory-branch-filter-changed')]
    public function syncBranchFilter(?string $cabangId): void
    {
        $canonical = InventoryBranches::filterCanonicalId($cabangId);
        $this->tableFilters['cabang_id']['value'] = $canonical;
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    protected function resolveTableRecord(?string $key): ?Model
    {
        return GroupedStockRecordResolver::resolve($this, $key);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(InventoryService::class)->stockQuery())
            ->columns([
                Tables\Columns\TextColumn::make('item.nama_barang')
                    ->label('Nama Barang')
                    ->searchable()
                    ->description(function (InventoryStock $record): ?string {
                        $parts = [];

                        if (filled($record->item?->kategori)) {
                            $parts[] = (string) $record->item->kategori;
                        }

                        if ($record->item && ! $record->item->is_active) {
                            $parts[] = 'Nonaktif';
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    })
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('inventory_branch_label')
                    ->label('Cabang')
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('jumlah')
                    ->label('Stok Saat Ini')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.'))
                    ->sortable()
                    ->alignCenter()
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('item.satuan')
                    ->label('Satuan')
                    ->badge()
                    ->color('info')
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('min_stok')
                    ->label('Batas Minimum')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.'))
                    ->sortable()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status Stok')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InventoryStock::STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => InventoryStock::STATUS_COLORS[$state] ?? 'gray')
                    ->tooltip(fn (InventoryStock $record): ?string => match ($record->status) {
                        InventoryStock::STATUS_HABIS => 'Barang terdaftar pada cabang ini dengan stok 0. Barang yang belum terdaftar tidak termasuk.',
                        InventoryStock::STATUS_MENIPIS => 'Stok masih di atas 0 tetapi sudah mencapai atau melewati batas minimum cabang.',
                        default => null,
                    }),

                Tables\Columns\TextColumn::make('last_transaction_at')
                    ->label('Terakhir Transaksi')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->placeholder('Belum ada transaksi'),
            ])
            ->searchPlaceholder('Cari nama barang')
            ->filters([
                Tables\Filters\SelectFilter::make('cabang_id')
                    ->label('Cabang')
                    ->options(fn (): array => InventoryBranches::options())
                    ->placeholder('Semua Cabang')
                    ->query(function (Builder $query, array $data): Builder {
                        $branchId = InventoryBranches::filterCanonicalId($data['value'] ?? null);

                        return $branchId === null
                            ? $query
                            : $query->where('cabang_id', $branchId);
                    }),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Status Stok')
                    ->options(InventoryStock::STATUS_LABELS)
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            InventoryStock::STATUS_HABIS => $query->where('jumlah', '<=', 0),
                            InventoryStock::STATUS_MENIPIS => $query
                                ->where('jumlah', '>', 0)
                                ->whereColumn('jumlah', '<=', 'min_stok'),
                            InventoryStock::STATUS_AMAN => $query
                                ->where('jumlah', '>', 0)
                                ->whereColumn('jumlah', '>', 'min_stok'),
                            default => $query,
                        };
                    }),

                Tables\Filters\SelectFilter::make('status_barang')
                    ->label('Status Barang')
                    ->options([
                        '1' => 'Aktif',
                        '0' => 'Nonaktif',
                    ])
                    ->placeholder('Semua Status')
                    ->default('1')
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if ($value === null || $value === '') {
                            return $query;
                        }

                        return $query->whereHas(
                            'item',
                            fn (Builder $itemQuery): Builder => $itemQuery->where('is_active', (bool) (int) $value),
                        );
                    }),
            ])
            ->headerActions([
                Tables\Actions\Action::make('tambah_barang')
                    ->label('Tambah Barang')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                    ->modalHeading('Tambah Barang Baru')
                    ->modalSubmitActionLabel('Simpan Barang')
                    ->modalWidth('2xl')
                    ->form(fn (): array => InventoryItemResource::itemFormSchema(includeInitialStock: true))
                    ->action(function (array $data, Tables\Actions\Action $action, Form $form): void {
                        try {
                            app(InventoryService::class)->createItem($data);
                        } catch (ValidationException $exception) {
                            InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Barang berhasil ditambahkan')
                            ->success()
                            ->send();

                        $this->dispatch('inventory-updated');
                    }),

                Tables\Actions\Action::make('distribusi_cabang')
                    ->label('Daftarkan ke Cabang')
                    ->icon('heroicon-o-building-storefront')
                    ->color('gray')
                    ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()) && $this->hasItemsWithAvailableBranches())
                    ->modalHeading('Kelola Distribusi Barang ke Cabang')
                    ->modalDescription('Daftarkan master barang yang sudah ada ke cabang Inventory lain yang belum memiliki data stok.')
                    ->modalSubmitActionLabel('Daftarkan ke Cabang')
                    ->form(fn (): array => InventoryItemResource::registerBranchFromCatalogForm())
                    ->action(function (array $data, Tables\Actions\Action $action, Form $form): void {
                        $item = InventoryItem::query()->findOrFail($data['inventory_item_id']);

                        try {
                            app(InventoryService::class)->registerBranchStock(
                                $item,
                                (string) $data['cabang_id'],
                                (int) $data['stok_awal'],
                                (int) $data['min_stok'],
                            );
                        } catch (ValidationException $exception) {
                            InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Barang didaftarkan ke cabang')
                            ->success()
                            ->send();

                        $this->dispatch('inventory-updated');
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('catat_transaksi')
                    ->label('Catat Transaksi')
                    ->icon('heroicon-m-arrows-right-left')
                    ->visible(fn (InventoryStock $record): bool => InventoryAccess::allowed(Auth::user())
                        && (bool) $record->item?->is_active)
                    ->modalHeading(fn (InventoryStock $record): string => 'Catat Transaksi: '.($record->item?->nama_barang ?? ''))
                    ->modalSubmitActionLabel('Simpan Transaksi')
                    ->modalWidth('2xl')
                    ->form(fn (): array => InventoryTransactionResource::transactionFormSchema())
                    ->fillForm(fn (InventoryStock $record): array => [
                        'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                        'tanggal_transaksi' => now()->toDateString(),
                        'inventory_item_id' => $record->inventory_item_id,
                        'cabang_id' => InventoryBranches::normalizeCabangIdForWrite((string) $record->cabang_id)
                            ?? (string) $record->cabang_id,
                        'idempotency_key' => Str::uuid()->toString(),
                    ])
                    ->action(function (array $data, Tables\Actions\Action $action, Form $form): void {
                        try {
                            app(InventoryService::class)->record($data);
                        } catch (ValidationException $exception) {
                            InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Transaksi stok berhasil dicatat')
                            ->success()
                            ->send();

                        $this->dispatch('inventory-updated');
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('ubah_barang')
                        ->label('Edit Informasi Barang')
                        ->icon('heroicon-m-pencil-square')
                        ->visible(fn (InventoryStock $record): bool => InventoryAccess::allowed(Auth::user()) && $record->item !== null)
                        ->modalHeading(fn (InventoryStock $record): string => 'Edit Barang: '.($record->item?->nama_barang ?? ''))
                        ->modalSubmitActionLabel('Simpan Perubahan')
                        ->modalWidth('2xl')
                        ->form(fn (): array => InventoryItemResource::itemFormSchema(includeInitialStock: false))
                        ->fillForm(fn (InventoryStock $record): array => [
                            'nama_barang' => $record->item?->nama_barang,
                            'kategori' => $record->item?->kategori,
                            'satuan' => $record->item?->satuan,
                            'min_stok_default' => $record->item?->min_stok_default,
                            'is_active' => (bool) $record->item?->is_active,
                        ])
                        ->action(function (InventoryStock $record, array $data, Tables\Actions\Action $action, Form $form): void {
                            if (! $record->item) {
                                return;
                            }

                            try {
                                app(InventoryService::class)->updateItem($record->item, $data);
                            } catch (ValidationException $exception) {
                                InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                            }

                            Notification::make()
                                ->title('Informasi barang diperbarui')
                                ->success()
                                ->send();

                            $this->dispatch('inventory-updated');
                        }),

                    Tables\Actions\Action::make('atur_minimum')
                        ->label('Atur Batas Minimum')
                        ->icon('heroicon-m-adjustments-horizontal')
                        ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                        ->form([
                            \Filament\Forms\Components\TextInput::make('min_stok')
                                ->label('Batas Minimum Stok')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->required()
                                ->helperText('Batas minimum khusus untuk cabang ini.'),
                        ])
                        ->fillForm(fn (InventoryStock $record): array => [
                            'min_stok' => $record->min_stok,
                        ])
                        ->action(function (InventoryStock $record, array $data): void {
                            app(InventoryService::class)->updateMinStock($record, (int) $data['min_stok']);

                            Notification::make()
                                ->title('Batas minimum stok diperbarui')
                                ->success()
                                ->send();

                            $this->dispatch('inventory-updated');
                        }),

                    Tables\Actions\Action::make('daftarkan_cabang')
                        ->label('Daftarkan ke Cabang Lain')
                        ->icon('heroicon-m-plus-circle')
                        ->visible(fn (InventoryStock $record): bool => InventoryAccess::allowed(Auth::user())
                            && $record->item !== null
                            && app(InventoryService::class)->availableBranchOptions($record->item) !== [])
                        ->modalHeading(fn (InventoryStock $record): string => 'Daftarkan ke Cabang: '.($record->item?->nama_barang ?? ''))
                        ->form(fn (InventoryStock $record): array => $record->item
                            ? InventoryItemResource::registerBranchForm($record->item)
                            : [])
                        ->action(function (InventoryStock $record, array $data, Tables\Actions\Action $action, Form $form): void {
                            if (! $record->item) {
                                return;
                            }

                            try {
                                app(InventoryService::class)->registerBranchStock(
                                    $record->item,
                                    (string) $data['cabang_id'],
                                    (int) $data['stok_awal'],
                                    (int) $data['min_stok'],
                                );
                            } catch (ValidationException $exception) {
                                InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                            }

                            Notification::make()
                                ->title('Barang didaftarkan ke cabang')
                                ->success()
                                ->send();

                            $this->dispatch('inventory-updated');
                        }),

                    Tables\Actions\Action::make('detail_barang')
                        ->label('Detail & Distribusi Cabang')
                        ->icon('heroicon-m-eye')
                        ->url(fn (InventoryStock $record): string => InventoryItemResource::getUrl('view', [
                            'record' => $record->inventory_item_id,
                        ])),

                    Tables\Actions\Action::make('nonaktifkan')
                        ->label('Nonaktifkan Barang')
                        ->icon('heroicon-m-no-symbol')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Nonaktifkan Barang')
                        ->modalDescription('Barang tidak dapat dipakai pada transaksi baru. Riwayat stok dan transaksi tetap tersimpan.')
                        ->modalSubmitActionLabel('Ya, nonaktifkan')
                        ->visible(fn (InventoryStock $record): bool => InventoryAccess::allowed(Auth::user())
                            && (bool) $record->item?->is_active)
                        ->action(function (InventoryStock $record): void {
                            InventoryAccess::authorize();

                            $record->item?->update(['is_active' => false]);

                            Notification::make()
                                ->title('Barang dinonaktifkan')
                                ->success()
                                ->send();

                            $this->dispatch('inventory-updated');
                        }),

                    Tables\Actions\Action::make('aktifkan')
                        ->label('Aktifkan Barang')
                        ->icon('heroicon-m-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Aktifkan Barang')
                        ->modalDescription('Barang akan kembali tersedia untuk transaksi stok baru.')
                        ->modalSubmitActionLabel('Ya, aktifkan')
                        ->visible(fn (InventoryStock $record): bool => InventoryAccess::allowed(Auth::user())
                            && $record->item !== null
                            && ! $record->item->is_active)
                        ->action(function (InventoryStock $record): void {
                            InventoryAccess::authorize();

                            $record->item?->update(['is_active' => true]);

                            Notification::make()
                                ->title('Barang diaktifkan')
                                ->success()
                                ->send();

                            $this->dispatch('inventory-updated');
                        }),
                ])
                    ->label('Kelola')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray'),
            ])
            ->defaultSort('cabang_id')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading('Belum ada persediaan barang')
            ->emptyStateDescription('Tambahkan barang baru atau daftarkan barang ke cabang untuk mulai memantau persediaan.')
            ->emptyStateIcon('heroicon-o-archive-box');
    }

    private function hasItemsWithAvailableBranches(): bool
    {
        $service = app(InventoryService::class);

        return InventoryItem::query()
            ->active()
            ->get()
            ->contains(fn (InventoryItem $item): bool => $service->availableBranchOptions($item) !== []);
    }

    public function render()
    {
        return view('livewire.inventory-stock-table');
    }
}
