<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InventoryTransactionResource\Pages;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Karyawan;
use App\Services\InventoryService;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component as LivewireComponent;

class InventoryTransactionResource extends Resource
{
    protected static ?string $model = InventoryTransaction::class;

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Riwayat Stok';

    protected static ?string $modelLabel = 'Transaksi Stok';

    protected static ?string $pluralModelLabel = 'Transaksi Stok';

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'inventory-riwayat';

    public static function canViewAny(): bool
    {
        return InventoryAccess::allowed(Auth::user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return InventoryAccess::allowed(Auth::user())
            && $record instanceof InventoryTransaction
            && ! $record->isAutomaticSessionReport();
    }

    public static function canDelete(Model $record): bool
    {
        return InventoryAccess::allowed(Auth::user())
            && $record instanceof InventoryTransaction
            && ! $record->isAutomaticSessionReport();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['item', 'cabang', 'user', 'sessionReport']);
    }

    public static function form(Form $form): Form
    {
        return $form->schema(static::transactionFormSchema());
    }

    /**
     * Skema form transaksi stok (dipakai oleh halaman Create maupun modal Catat / Edit).
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function transactionFormSchema(?InventoryTransaction $editingRecord = null): array
    {
        $isEdit = $editingRecord !== null;

        $typeOptions = $isEdit && $editingRecord->jenis_transaksi !== InventoryTransaction::TYPE_ADJUSTMENT
            ? [
                InventoryTransaction::TYPE_IN => InventoryTransaction::TYPE_LABELS[InventoryTransaction::TYPE_IN],
                InventoryTransaction::TYPE_OUT => InventoryTransaction::TYPE_LABELS[InventoryTransaction::TYPE_OUT],
            ]
            : InventoryTransaction::TYPE_LABELS;

        $typeIcons = array_intersect_key(InventoryTransaction::TYPE_ICONS, $typeOptions);
        $typeColors = array_intersect_key(InventoryTransaction::TYPE_COLORS, $typeOptions);

        $fields = [];

        if ($isEdit) {
            $fields[] = Forms\Components\Placeholder::make('edit_info')
                ->label('Informasi Transaksi')
                ->content(sprintf(
                    '%s · Stok tercatat sebelumnya: %s → %s %s. Menyimpan perubahan akan menghitung ulang saldo stok dan seluruh transaksi setelahnya secara otomatis.',
                    $editingRecord->nomor_transaksi,
                    number_format((int) $editingRecord->stok_sebelum, 0, ',', '.'),
                    number_format((int) $editingRecord->stok_sesudah, 0, ',', '.'),
                    $editingRecord->item?->satuan ?? '',
                ))
                ->columnSpanFull();
        }

        $fields[] = Forms\Components\ToggleButtons::make('jenis_transaksi')
            ->label('Jenis Transaksi')
            ->options($typeOptions)
            ->icons($typeIcons)
            ->colors($typeColors)
            ->inline()
            ->default($editingRecord?->jenis_transaksi ?? InventoryTransaction::TYPE_IN)
            ->required()
            ->live()
            ->afterStateUpdated(function (Forms\Set $set, ?string $state) use ($isEdit): void {
                if (! $isEdit) {
                    $set('jumlah', null);
                    $set('stok_aktual', null);

                    return;
                }

                if ($state === InventoryTransaction::TYPE_ADJUSTMENT) {
                    $set('jumlah', null);
                } else {
                    $set('stok_aktual', null);
                }
            })
            ->columnSpanFull()
            ->validationMessages(['required' => 'Jenis transaksi wajib dipilih.']);

        $fields[] = Forms\Components\DatePicker::make('tanggal_transaksi')
            ->label('Tanggal Transaksi')
            ->default(now())
            ->required()
            ->validationMessages([
                'required' => 'Tanggal transaksi wajib diisi.',
                'date' => 'Tanggal transaksi tidak valid.',
            ]);

        $fields[] = Forms\Components\Select::make('inventory_item_id')
            ->label('Barang')
            ->options(function () use ($editingRecord): array {
                $options = InventoryItem::query()
                    ->active()
                    ->orderBy('nama_barang')
                    ->pluck('nama_barang', 'id')
                    ->all();

                if ($editingRecord && $editingRecord->inventory_item_id && ! array_key_exists($editingRecord->inventory_item_id, $options)) {
                    $inactiveName = $editingRecord->item?->nama_barang
                        ?? InventoryItem::query()->whereKey($editingRecord->inventory_item_id)->value('nama_barang');
                    if (filled($inactiveName)) {
                        $options[$editingRecord->inventory_item_id] = $inactiveName.' (Nonaktif)';
                    }
                }

                return $options;
            })
            ->searchable()
            ->required()
            ->live()
            ->validationMessages([
                'required' => 'Barang wajib dipilih.',
                'exists' => 'Barang tidak ditemukan.',
            ]);

        $fields[] = Forms\Components\Select::make('cabang_id')
            ->label('Cabang')
            ->options(fn (): array => InventoryBranches::options())
            ->searchable()
            ->required()
            ->live()
            ->validationMessages([
                'required' => 'Cabang wajib dipilih.',
                'exists' => 'Cabang tidak ditemukan.',
            ]);

        $fields[] = Forms\Components\TextInput::make('jumlah')
            ->label('Jumlah')
            ->numeric()
            ->integer()
            ->minValue(1)
            ->required(fn (Get $get): bool => in_array($get('jenis_transaksi'), [
                InventoryTransaction::TYPE_IN,
                InventoryTransaction::TYPE_OUT,
            ], true))
            ->visible(fn (Get $get): bool => in_array($get('jenis_transaksi'), [
                InventoryTransaction::TYPE_IN,
                InventoryTransaction::TYPE_OUT,
            ], true))
            ->live()
            ->suffix(fn (Get $get): string => (string) (InventoryItem::query()
                ->whereKey($get('inventory_item_id'))
                ->value('satuan') ?? ''))
            ->validationMessages([
                'required' => 'Jumlah transaksi wajib diisi.',
                'integer' => 'Jumlah transaksi harus berupa bilangan bulat.',
                'min' => 'Jumlah transaksi harus lebih dari nol.',
            ]);

        $fields[] = Forms\Components\TextInput::make('stok_aktual')
            ->label('Stok Aktual (hasil stock opname)')
            ->numeric()
            ->integer()
            ->minValue(0)
            ->required(fn (Get $get): bool => $get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT)
            ->visible(fn (Get $get): bool => $get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT)
            ->live()
            ->suffix(fn (Get $get): string => (string) (InventoryItem::query()
                ->whereKey($get('inventory_item_id'))
                ->value('satuan') ?? ''))
            ->helperText('Masukkan jumlah stok fisik yang sebenarnya. Selisih terhadap stok sistem akan dicatat.')
            ->validationMessages([
                'required' => 'Stok aktual wajib diisi untuk penyesuaian.',
                'integer' => 'Stok aktual harus berupa bilangan bulat.',
                'min' => 'Stok aktual tidak boleh negatif.',
            ]);

        $fields[] = Forms\Components\Textarea::make('alasan')
            ->label($isEdit ? 'Keterangan' : 'Alasan / Keterangan')
            ->rows(3)
            ->maxLength(500)
            ->required(fn (Get $get): bool => $get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT)
            ->helperText($isEdit
                ? 'Catat alasan perubahan atau keterangan transaksi.'
                : 'Wajib diisi untuk penyesuaian stok. Sebaiknya diisi untuk semua transaksi.')
            ->columnSpanFull()
            ->validationMessages([
                'required' => 'Alasan wajib diisi untuk penyesuaian stok.',
                'max' => 'Alasan maksimal 500 karakter.',
            ]);

        if (! $isEdit) {
            $fields[] = Forms\Components\Placeholder::make('ringkasan_stok')
                ->label('Stok Sistem')
                ->content(fn (Get $get): string => static::stockSystemLabel($get))
                ->columnSpanFull();

            $fields[] = Forms\Components\Hidden::make('idempotency_key')
                ->default(fn (): string => Str::uuid()->toString());
        }

        return [
            Forms\Components\Section::make('Detail Transaksi')
                ->schema($fields)
                ->columns(2),
        ];
    }

    /**
     * Form penyesuaian / pembalikan audit untuk transaksi otomatis yang tidak dapat diubah langsung.
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function automaticAdjustmentFormSchema(InventoryTransaction $record): array
    {
        return [
            Forms\Components\Placeholder::make('auto_source_notice')
                ->label('Sumber Transaksi Otomatis')
                ->content(sprintf(
                    'Transaksi %s berasal dari sinkronisasi Rekap Sesi (%s). Histori asli tetap dipertahankan; form ini mencatat transaksi penyesuaian/pembalikan baru agar jejak audit tetap utuh.',
                    $record->nomor_transaksi,
                    $record->reference_number ?? '-',
                ))
                ->columnSpanFull(),

            Forms\Components\ToggleButtons::make('jenis_transaksi')
                ->label('Jenis Penyesuaian')
                ->options([
                    InventoryTransaction::TYPE_IN => 'Barang Masuk (Pembalikan / Tambah)',
                    InventoryTransaction::TYPE_OUT => 'Barang Keluar (Koreksi Kurang)',
                    InventoryTransaction::TYPE_ADJUSTMENT => 'Penyesuaian Stok (Stock Opname)',
                ])
                ->colors([
                    InventoryTransaction::TYPE_IN => 'success',
                    InventoryTransaction::TYPE_OUT => 'danger',
                    InventoryTransaction::TYPE_ADJUSTMENT => 'warning',
                ])
                ->inline()
                ->default(InventoryTransaction::TYPE_IN)
                ->required()
                ->live()
                ->columnSpanFull(),

            Forms\Components\DatePicker::make('tanggal_transaksi')
                ->label('Tanggal Transaksi')
                ->default(now())
                ->required(),

            Forms\Components\Select::make('inventory_item_id')
                ->label('Barang')
                ->options(fn (): array => InventoryItem::query()
                    ->active()
                    ->orderBy('nama_barang')
                    ->pluck('nama_barang', 'id')
                    ->all())
                ->searchable()
                ->required()
                ->live(),

            Forms\Components\Select::make('cabang_id')
                ->label('Cabang')
                ->options(fn (): array => InventoryBranches::options())
                ->required()
                ->live(),

            Forms\Components\TextInput::make('jumlah')
                ->label('Jumlah')
                ->numeric()
                ->integer()
                ->minValue(1)
                ->required(fn (Get $get): bool => in_array($get('jenis_transaksi'), [
                    InventoryTransaction::TYPE_IN,
                    InventoryTransaction::TYPE_OUT,
                ], true))
                ->visible(fn (Get $get): bool => in_array($get('jenis_transaksi'), [
                    InventoryTransaction::TYPE_IN,
                    InventoryTransaction::TYPE_OUT,
                ], true)),

            Forms\Components\TextInput::make('stok_aktual')
                ->label('Stok Aktual (hasil stock opname)')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->required(fn (Get $get): bool => $get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT)
                ->visible(fn (Get $get): bool => $get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT),

            Forms\Components\Textarea::make('alasan')
                ->label('Keterangan Audit')
                ->rows(3)
                ->maxLength(500)
                ->required()
                ->columnSpanFull(),

            Forms\Components\Placeholder::make('ringkasan_stok')
                ->label('Stok Sistem Saat Ini')
                ->content(fn (Get $get): string => static::stockSystemLabel($get))
                ->columnSpanFull(),

            Forms\Components\Hidden::make('idempotency_key')
                ->default(fn (): string => Str::uuid()->toString()),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('nomor_transaksi')
                    ->label('No. Transaksi')
                    ->searchable()
                    ->copyable()
                    ->badge()
                    ->color('gray')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('tanggal_transaksi')
                    ->label('Tanggal Transaksi')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('item.nama_barang')
                    ->label('Barang')
                    ->searchable()
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('inventory_branch_label')
                    ->label('Cabang')
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('source_branch_label')
                    ->label('Cabang Sumber')
                    ->state(fn (InventoryTransaction $record): ?string => $record->source_branch_label !== $record->inventory_branch_label
                        ? $record->source_branch_label
                        : null)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('jenis_transaksi')
                    ->label('Jenis Transaksi')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InventoryTransaction::TYPE_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => InventoryTransaction::TYPE_COLORS[$state] ?? 'gray'),

                Tables\Columns\TextColumn::make('jumlah_masuk')
                    ->label('Jumlah Masuk')
                    ->state(fn (InventoryTransaction $record): int => $record->jumlah_masuk)
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? '+'.number_format($state, 0, ',', '.') : '-')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'gray')
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('jumlah_keluar')
                    ->label('Jumlah Keluar')
                    ->state(fn (InventoryTransaction $record): int => $record->jumlah_keluar)
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? '-'.number_format($state, 0, ',', '.') : '-')
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('stok_sebelum')
                    ->label('Stok Sebelum')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.'))
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('stok_sesudah')
                    ->label('Stok Sesudah')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.'))
                    ->alignCenter()
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('reference_number')
                    ->label('Referensi Rekap')
                    ->placeholder('-')
                    ->badge()
                    ->color('info')
                    ->url(fn (InventoryTransaction $record): ?string => $record->hasEditableSourceReport()
                        ? SessionReportResource::getUrl('view', ['record' => $record->session_report_id])
                        : null)
                    ->tooltip(fn (InventoryTransaction $record): ?string => match (true) {
                        $record->hasEditableSourceReport() => 'Transaksi otomatis dari Rekap Sesi. Klik untuk membuka sumber rekap.',
                        $record->isAutomaticSessionReport() => 'Transaksi otomatis dari Rekap Sesi (sumber rekap sudah tidak tersedia).',
                        default => null,
                    })
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('alasan')
                    ->label('Keterangan')
                    ->placeholder('-')
                    ->limit(40)
                    ->tooltip(fn (InventoryTransaction $record): ?string => filled($record->alasan) ? $record->alasan : null)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('user_name')
                    ->label('Pengguna')
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Dicatat')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Cari nomor transaksi, referensi rekap, atau nama barang')
            ->filters([
                Tables\Filters\Filter::make('rentang_tanggal')
                    ->label('Rentang Tanggal')
                    ->form([
                        Forms\Components\DatePicker::make('dari')
                            ->label('Dari Tanggal'),
                        Forms\Components\DatePicker::make('sampai')
                            ->label('Sampai Tanggal'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['dari'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('tanggal_transaksi', '>=', $data['dari']),
                            )
                            ->when(
                                filled($data['sampai'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('tanggal_transaksi', '<=', $data['sampai']),
                            );
                    }),

                Tables\Filters\SelectFilter::make('inventory_item_id')
                    ->label('Barang')
                    ->options(fn (): array => InventoryItem::query()
                        ->orderBy('nama_barang')
                        ->pluck('nama_barang', 'id')
                        ->all())
                    ->searchable(),

                Tables\Filters\SelectFilter::make('cabang_id')
                    ->label('Cabang')
                    ->options(fn (): array => InventoryBranches::options())
                    ->placeholder('Semua Cabang')
                    ->query(function (Builder $query, array $data): Builder {
                        $branchIds = InventoryBranches::expandCabangIds($data['value'] ?? null);

                        return $branchIds === null
                            ? $query
                            : $query->whereIn('cabang_id', $branchIds);
                    }),

                Tables\Filters\SelectFilter::make('jenis_transaksi')
                    ->label('Jenis Transaksi')
                    ->options(InventoryTransaction::TYPE_LABELS),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Pengguna')
                    ->options(fn (): array => Karyawan::query()
                        ->orderBy('nama_lengkap')
                        ->pluck('nama_lengkap', 'karyawan_id')
                        ->all())
                    ->searchable(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Detail')
                    ->infolist(fn (Infolist $infolist): Infolist => static::infolist($infolist)),

                Tables\Actions\Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-m-pencil-square')
                    ->color('warning')
                    ->visible(fn (InventoryTransaction $record): bool => static::canEdit($record))
                    ->modalHeading(fn (InventoryTransaction $record): string => 'Edit Transaksi '.$record->nomor_transaksi)
                    ->modalSubmitActionLabel('Simpan Perubahan')
                    ->modalWidth('2xl')
                    ->form(fn (InventoryTransaction $record): array => static::transactionFormSchema($record))
                    ->fillForm(fn (InventoryTransaction $record): array => [
                        'jenis_transaksi' => $record->jenis_transaksi,
                        'tanggal_transaksi' => $record->tanggal_transaksi?->toDateString(),
                        'inventory_item_id' => $record->inventory_item_id,
                        'cabang_id' => InventoryBranches::normalizeCabangIdForWrite((string) $record->cabang_id)
                            ?? (string) $record->cabang_id,
                        'jumlah' => in_array($record->jenis_transaksi, [
                            InventoryTransaction::TYPE_IN,
                            InventoryTransaction::TYPE_OUT,
                        ], true) ? $record->jumlah : null,
                        'stok_aktual' => $record->jenis_transaksi === InventoryTransaction::TYPE_ADJUSTMENT
                            ? $record->stok_sesudah
                            : null,
                        'alasan' => $record->alasan,
                    ])
                    ->action(function (
                        InventoryTransaction $record,
                        array $data,
                        Tables\Actions\Action $action,
                        Form $form,
                        LivewireComponent $livewire,
                    ): void {
                        try {
                            app(InventoryService::class)->updateTransaction($record, $data);
                        } catch (ValidationException $exception) {
                            static::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Transaksi stok diperbarui')
                            ->body('Saldo stok dan riwayat transaksi terkait telah dihitung ulang secara otomatis.')
                            ->success()
                            ->send();

                        $livewire->dispatch('inventory-updated');
                    }),

                Tables\Actions\DeleteAction::make('delete')
                    ->label('Hapus')
                    ->visible(fn (InventoryTransaction $record): bool => static::canDelete($record))
                    ->authorize('delete')
                    ->modalHeading('Hapus Transaksi Stok')
                    ->modalDescription(fn (InventoryTransaction $record): string => sprintf(
                        'Transaksi %s (%s) akan dihapus. Saldo stok dan seluruh transaksi berikutnya pada barang dan cabang terkait akan dihitung ulang secara otomatis.',
                        $record->nomor_transaksi,
                        $record->jenis_label,
                    ))
                    ->modalSubmitActionLabel('Ya, hapus & hitung ulang')
                    ->successNotificationTitle('Transaksi stok dihapus & saldo dihitung ulang')
                    ->using(function (InventoryTransaction $record, Tables\Actions\DeleteAction $action): bool {
                        try {
                            app(InventoryService::class)->deleteTransaction($record);

                            return true;
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->title('Transaksi tidak dapat dihapus')
                                ->body(collect($exception->errors())->flatten()->implode(' '))
                                ->danger()
                                ->send();

                            $action->halt();

                            return false;
                        }
                    })
                    ->after(function (LivewireComponent $livewire): void {
                        $livewire->dispatch('inventory-updated');
                    }),

                Tables\Actions\Action::make('koreksi_rekap')
                    ->label('Koreksi di Rekap')
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->color('info')
                    ->visible(fn (InventoryTransaction $record): bool => InventoryAccess::allowed(Auth::user())
                        && $record->hasEditableSourceReport())
                    ->url(fn (InventoryTransaction $record): string => SessionReportResource::getUrl('view', [
                        'record' => $record->session_report_id,
                    ])),

                Tables\Actions\Action::make('buat_penyesuaian')
                    ->label('Penyesuaian')
                    ->icon('heroicon-m-adjustments-horizontal')
                    ->color('gray')
                    ->visible(fn (InventoryTransaction $record): bool => InventoryAccess::allowed(Auth::user())
                        && $record->isAutomaticSessionReport())
                    ->modalHeading(fn (InventoryTransaction $record): string => 'Penyesuaian Terkait '.($record->reference_number ?: $record->nomor_transaksi))
                    ->modalSubmitActionLabel('Catat Penyesuaian')
                    ->modalWidth('2xl')
                    ->form(fn (InventoryTransaction $record): array => static::automaticAdjustmentFormSchema($record))
                    ->fillForm(fn (InventoryTransaction $record): array => [
                        'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                        'tanggal_transaksi' => now()->toDateString(),
                        'inventory_item_id' => $record->inventory_item_id,
                        'cabang_id' => InventoryBranches::normalizeCabangIdForWrite((string) $record->cabang_id)
                            ?? (string) $record->cabang_id,
                        'alasan' => sprintf(
                            'Penyesuaian stok terkait transaksi otomatis %s (%s)',
                            $record->reference_number ?: '-',
                            $record->nomor_transaksi,
                        ),
                        'idempotency_key' => Str::uuid()->toString(),
                    ])
                    ->action(function (
                        array $data,
                        Tables\Actions\Action $action,
                        Form $form,
                        LivewireComponent $livewire,
                    ): void {
                        try {
                            app(InventoryService::class)->record($data);
                        } catch (ValidationException $exception) {
                            static::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Transaksi penyesuaian dicatat')
                            ->body('Penyesuaian baru berhasil disimpan dengan mempertahankan histori transaksi otomatis asli.')
                            ->success()
                            ->send();

                        $livewire->dispatch('inventory-updated');
                    }),
            ])
            ->emptyStateHeading('Belum ada transaksi stok')
            ->emptyStateDescription('Catat barang masuk, barang keluar, atau penyesuaian stok untuk mulai membangun riwayat.')
            ->emptyStateIcon('heroicon-o-clock')
            ->defaultPaginationPageOption(25)
            ->paginated([10, 25, 50]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Detail Transaksi')
                ->schema([
                    Infolists\Components\TextEntry::make('nomor_transaksi')
                        ->label('No. Transaksi')
                        ->badge()
                        ->color('gray')
                        ->copyable(),

                    Infolists\Components\TextEntry::make('tanggal_transaksi')
                        ->label('Tanggal Transaksi')
                        ->date('d F Y'),

                    Infolists\Components\TextEntry::make('jenis_transaksi')
                        ->label('Jenis Transaksi')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => InventoryTransaction::TYPE_LABELS[$state] ?? (string) $state)
                        ->color(fn (?string $state): string => InventoryTransaction::TYPE_COLORS[$state] ?? 'gray'),

                    Infolists\Components\TextEntry::make('item.nama_barang')
                        ->label('Barang'),

                    Infolists\Components\TextEntry::make('inventory_branch_label')
                        ->label('Cabang')
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('source_branch_label')
                        ->label('Cabang Sumber Transaksi')
                        ->visible(fn (InventoryTransaction $record): bool => $record->source_branch_label !== $record->inventory_branch_label)
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('jumlah')
                        ->label('Jumlah Transaksi')
                        ->formatStateUsing(fn (int $state, InventoryTransaction $record): string => number_format($state, 0, ',', '.').' '.($record->item?->satuan ?? '')),

                    Infolists\Components\TextEntry::make('stok_sebelum')
                        ->label('Stok Sebelum')
                        ->numeric(),

                    Infolists\Components\TextEntry::make('stok_sesudah')
                        ->label('Stok Sesudah')
                        ->numeric()
                        ->weight('semibold'),

                    Infolists\Components\TextEntry::make('reference_number')
                        ->label('Referensi Rekap Sesi')
                        ->badge()
                        ->color('info')
                        ->copyable()
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('alasan')
                        ->label('Alasan / Keterangan')
                        ->placeholder('-')
                        ->columnSpanFull(),

                    Infolists\Components\TextEntry::make('user_name')
                        ->label('Pengguna')
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('created_at')
                        ->label('Waktu Pencatatan')
                        ->dateTime('d M Y H:i'),
                ])
                ->columns(3),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryTransactions::route('/'),
            'create' => Pages\CreateInventoryTransaction::route('/create'),
        ];
    }

    private static function stockSystemLabel(Get $get): string
    {
        $itemId = filled($get('inventory_item_id')) ? (int) $get('inventory_item_id') : null;
        $cabangId = filled($get('cabang_id')) ? (string) $get('cabang_id') : null;

        if ($itemId === null || $cabangId === null) {
            return 'Pilih barang dan cabang untuk melihat stok sistem saat ini.';
        }

        $snapshot = app(InventoryService::class)->stockSnapshot($itemId, $cabangId);

        if (! $snapshot) {
            return 'Barang belum terdaftar pada cabang ini. Menyimpan transaksi hanya akan membuat data stok untuk cabang tersebut.';
        }

        $label = 'Stok sistem: '.number_format($snapshot['jumlah'], 0, ',', '.')
            .' '.$snapshot['satuan']
            .' · Batas minimum: '.number_format($snapshot['min_stok'], 0, ',', '.')
            .' '.$snapshot['satuan']
            .' · Status: '.$snapshot['status'];

        if ($get('jenis_transaksi') === InventoryTransaction::TYPE_ADJUSTMENT && filled($get('stok_aktual'))) {
            $difference = (int) $get('stok_aktual') - $snapshot['jumlah'];
            $label .= ' · Selisih: '.($difference > 0 ? '+' : '').number_format($difference, 0, ',', '.').' '.$snapshot['satuan'];
        }

        return $label;
    }

    public static function throwModalValidationException(
        ValidationException $exception,
        ?string $statePath,
        object $action,
    ): never {
        $prefixed = [];
        $hasFormError = false;

        foreach ($exception->errors() as $field => $messages) {
            if ($field === 'transaksi') {
                continue;
            }

            $key = filled($statePath) ? $statePath.'.'.$field : $field;
            $prefixed[$key] = $messages;
            $hasFormError = true;
        }

        if ($hasFormError) {
            throw ValidationException::withMessages($prefixed);
        }

        Notification::make()
            ->title('Gagal menyimpan transaksi')
            ->body(collect($exception->errors())->flatten()->implode(' '))
            ->danger()
            ->send();

        if (method_exists($action, 'halt')) {
            $action->halt();
        }

        throw $exception;
    }

    public static function runSessionReportSync(): void
    {
        InventoryAccess::authorize();

        $service = app(\App\Services\SessionReportInventoryService::class);
        $paperItem = $service->resolvePhotoPaperItem();

        if (! $paperItem) {
            Notification::make()
                ->title('Master Barang Kertas Foto Belum Ditemukan')
                ->body('Pastikan barang aktif dengan nama "Kertas Foto" sudah terdaftar di Daftar Persediaan.')
                ->warning()
                ->send();

            return;
        }

        $result = $service->syncEligibleReports();

        if ($result['created'] > 0) {
            Notification::make()
                ->title('Sinkronisasi Rekap Sesi Berhasil')
                ->body(sprintf(
                    'Berhasil mencatat %d transaksi Barang Keluar otomatis dari %d rekap sesi Approved (Express & Newspaper Janus mulai 7 Nov 2026).',
                    $result['created'],
                    $result['processed'],
                ))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Riwayat Stok Sudah Tersinkronisasi')
            ->body(sprintf(
                'Seluruh %d rekap sesi Approved yang memenuhi kriteria (mulai 7 Nov 2026) sudah tercatat tanpa duplikasi.',
                $result['processed'],
            ))
            ->info()
            ->send();
    }
}
