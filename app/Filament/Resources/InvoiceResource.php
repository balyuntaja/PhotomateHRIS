<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Schedule;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\Action;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof \App\Models\Karyawan) {
            return false;
        }

        return $user->isAdminOrSuperAdmin()
            || $user->role_id === 'R06'
            || $user->hasAnyNormalizedRole(['ceo'])
            || $user->can('view_any_invoice');
    }

    protected static ?string $navigationGroup = 'Invoice';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Informasi Invoice')
                    ->schema([
                        TextInput::make('invoice_number')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('Auto Generated')
                            ->columnSpan(1),
                        Select::make('cabang_id')
                            ->label('Cabang Layanan (Express)')
                            ->options(\App\Models\Cabang::whereIn('nama_cabang', [
                                'Express Sewa',
                                'Express Self Run',
                                'Express Sharing Profit',
                            ])->orderBy('nama_cabang')->pluck('nama_cabang', 'cabang_id'))
                            ->searchable()
                            ->placeholder('Pilih Cabang (Express Sewa / Express Self Run / Express Sharing Profit)')
                            ->visible(fn () => \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'cabang_id'))
                            ->nullable()
                            ->columnSpan(1),
                        TextInput::make('client_name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('event_name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('event_location')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('person_in_charge')
                            ->required()
                            ->maxLength(255),
                        DatePicker::make('event_date')
                            ->label('Tanggal Acara (Mulai)')
                            ->minDate(fn () => static::allowsPastEventAndDueDates() ? null : now()->startOfDay())
                            ->required()
                            ->rules(['date'])
                            ->rule(static fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (blank($value) || static::allowsPastEventAndDueDates()) {
                                    return;
                                }

                                try {
                                    $eventDate = Carbon::parse($value)->startOfDay();
                                } catch (\Throwable) {
                                    return;
                                }

                                if ($eventDate->lt(now()->startOfDay())) {
                                    $fail('Tanggal Acara (Mulai) minimal harus hari ini atau setelahnya.');
                                }
                            })
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                if (blank($state)) {
                                    return;
                                }

                                try {
                                    $startDate = Carbon::parse($state);
                                    $endDate = $get('event_end_date');
                                    if (!$endDate || Carbon::parse($endDate)->lt($startDate)) {
                                        $set('event_end_date', $state);
                                    }
                                } catch (\Throwable) {
                                    // Invalid date strings are handled by field validation rules.
                                }
                            }),
                        DatePicker::make('event_end_date')
                            ->label('Tanggal Acara (Selesai)')
                            ->minDate(fn(Get $get) => $get('event_date') ?: (static::allowsPastEventAndDueDates() ? null : now()->startOfDay()))
                            ->nullable()
                            ->rules(['nullable', 'date'])
                            ->rule(static fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                if (blank($value)) {
                                    return;
                                }

                                try {
                                    $endDate = Carbon::parse($value)->startOfDay();
                                } catch (\Throwable) {
                                    return;
                                }

                                $startRaw = $get('event_date');
                                if (filled($startRaw)) {
                                    try {
                                        if ($endDate->lt(Carbon::parse($startRaw)->startOfDay())) {
                                            $fail('Tanggal Acara (Selesai) tidak boleh lebih awal dari Tanggal Acara (Mulai).');
                                        }
                                    } catch (\Throwable) {
                                        // Validasi format event_date ditangani oleh field event_date.
                                    }

                                    return;
                                }

                                if (! static::allowsPastEventAndDueDates() && $endDate->lt(now()->startOfDay())) {
                                    $fail('Tanggal Acara (Selesai) minimal harus hari ini atau setelahnya.');
                                }
                            }),
                        DatePicker::make('invoice_date')
                            ->label('Tanggal Invoice')
                            ->default(now())
                            ->required()
                            ->rules(['date'])
                            ->live(),
                        DatePicker::make('max_dp_date')
                            ->label('Tanggal DP Maksimal')
                            ->minDate(fn(Get $get) => $get('invoice_date') ?: (static::allowsPastEventAndDueDates() ? null : now()->startOfDay()))
                            ->nullable()
                            ->rules(['nullable', 'date']),
                        DatePicker::make('due_date')
                            ->label('Jatuh Tempo Pelunasan')
                            ->minDate(fn () => static::allowsPastEventAndDueDates() ? null : now()->startOfDay())
                            ->required()
                            ->rules(['date'])
                            ->rule(static fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (blank($value) || static::allowsPastEventAndDueDates()) {
                                    return;
                                }

                                try {
                                    $dueDate = Carbon::parse($value)->startOfDay();
                                } catch (\Throwable) {
                                    return;
                                }

                                if ($dueDate->lt(now()->startOfDay())) {
                                    $fail('Jatuh Tempo Pelunasan minimal harus hari ini atau setelahnya.');
                                }
                            }),
                    ])->columns(2),

                Forms\Components\Section::make('Detail Layanan')
                    ->schema([
                        Repeater::make('invoiceItems')
                            ->relationship()
                            ->schema([
                                Select::make('item_type')
                                    ->label('Tipe')
                                    ->options([
                                        'service' => 'Jasa / Layanan',
                                        'product' => 'Barang / Item',
                                    ])
                                    ->default('service')
                                    ->required()
                                    ->afterStateHydrated(function (Select $component, $state, $record) {
                                        if (blank($state) && $record) {
                                            $isProduct = ($record->duration === '-' || empty($record->duration)) &&
                                                         (empty($record->time_range) || $record->time_range === '-');
                                            $component->state($isProduct ? 'product' : 'service');
                                        }
                                    })
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                        if ($state === 'product') {
                                            $set('is_tba', false);
                                            $set('start_time', null);
                                            $set('end_time', null);
                                            $set('duration', '-');
                                        } else {
                                            $set('duration', '0 Jam');
                                            self::calculateDuration($get, $set);
                                        }
                                    })
                                    ->columnSpan(1),
                                TextInput::make('service_description')
                                    ->datalist([
                                        'Sewa Photobooth Paket Platinum',
                                        'Sewa Photobooth Paket Gold',
                                        'Sewa Photobooth Paket Silver',
                                        'Self Run Photobooth Paket Platinum',
                                        'Self Run Photobooth Paket Gold',
                                        'Self Run Photobooth Paket Silver',
                                    ])
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                                        $prices = [
                                            'Sewa Photobooth Paket Platinum' => 2699000,
                                            'Sewa Photobooth Paket Gold' => 2199000,
                                            'Sewa Photobooth Paket Silver' => 1599000,
                                        ];
                                        if ($state && array_key_exists($state, $prices)) {
                                            $set('price', $prices[$state]);
                                            $deviceCount = intval($get('device_count') ?? 1);
                                            $set('amount', $prices[$state] * $deviceCount);
                                            self::updateTotals($get, $set);
                                        }
                                    })
                                    ->required()
                                    ->columnSpan(3),
                                Forms\Components\Toggle::make('is_tba')
                                    ->label('Waktu TBA')
                                    ->default(false)
                                    ->live()
                                    ->visible(fn(Get $get) => $get('item_type') === 'service')
                                    ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                        if ($state) {
                                            $set('start_time', null);
                                            $set('end_time', null);
                                            $set('duration', '');
                                        } else {
                                            $set('duration', '0 Jam');
                                            self::calculateDuration($get, $set);
                                        }
                                    })
                                    ->columnSpan(1),
                                TextInput::make('duration')
                                    ->default('-')
                                    ->required()
                                    ->dehydrated(true)
                                    ->visible(fn(Get $get) => $get('item_type') === 'service')
                                    ->placeholder(fn(Get $get) => $get('is_tba') ? 'Contoh: 3 Jam' : '-')
                                    ->readOnly(fn(Get $get) => !$get('is_tba'))
                                    ->columnSpan(1),
                                TextInput::make('start_time')
                                    ->label('Waktu Mulai')
                                    ->type('time')
                                    ->visible(fn(Get $get) => $get('item_type') === 'service' && !$get('is_tba'))
                                    ->required(fn(Get $get) => $get('item_type') === 'service' && !$get('is_tba'))
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn(Get $get, Set $set) => self::calculateDuration($get, $set))
                                    ->columnSpan(1),
                                TextInput::make('end_time')
                                    ->label('Waktu Selesai')
                                    ->type('time')
                                    ->visible(fn(Get $get) => $get('item_type') === 'service' && !$get('is_tba'))
                                    ->required(fn(Get $get) => $get('item_type') === 'service' && !$get('is_tba'))
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn(Get $get, Set $set) => self::calculateDuration($get, $set))
                                    ->columnSpan(1),
                                TextInput::make('price')
                                    ->label('Harga')
                                    ->rupiah()
                                    ->required()
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Get $get, Set $set) {
                                        $price = RupiahHelper::toInt($get('price') ?? 0);
                                        $deviceCount = max(1, intval($get('device_count') ?? 1));
                                        $set('amount', $price * $deviceCount);
                                        self::updateTotals($get, $set);
                                    })
                                    ->columnSpan(2),
                                TextInput::make('device_count')
                                    ->label('Jumlah (Device)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required()
                                    ->default(1)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Get $get, Set $set) {
                                        $price = RupiahHelper::toInt($get('price') ?? 0);
                                        $deviceCount = max(1, intval($get('device_count') ?? 1));
                                        $set('amount', $price * $deviceCount);
                                        self::updateTotals($get, $set);
                                    })
                                    ->columnSpan(1),
                                TextInput::make('amount')
                                    ->label('Total')
                                    ->rupiah()
                                    ->required()
                                    ->readOnly()
                                    ->default(0)
                                    ->columnSpan(1),
                            ])
                            ->live()
                            ->afterStateUpdated(fn(Get $get, Set $set) => self::updateTotals($get, $set))
                            ->columns(4)
                            ->defaultItems(1)
                    ]),

                Forms\Components\Section::make('Perhitungan')
                    ->schema([
                        TextInput::make('subtotal')
                            ->rupiah()
                            ->required()
                            ->readOnly()
                            ->default(0),
                        TextInput::make('discount')
                            ->rupiah()
                            ->required()
                            ->default(0)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn(Get $get, Set $set) => self::updateTotals($get, $set)),
                        TextInput::make('total')
                            ->rupiah()
                            ->required()
                            ->readOnly()
                            ->default(0),
                    ])->columns(3),

                Forms\Components\Section::make('Metode Pembayaran')
                    ->schema([
                        TextInput::make('payment_bank')
                            ->maxLength(255)
                            ->default('Bank Jago'),
                        TextInput::make('payment_account_name')
                            ->maxLength(255)
                            ->default('Billy Aldo Yudha Perwira'),
                        TextInput::make('payment_account_number')
                            ->maxLength(255)
                            ->default('104332064900'),
                    ])->columns(3),

                Forms\Components\Section::make('Status & Catatan')
                    ->schema([
                        Select::make('status')
                            ->options([
                                'Draft' => 'Draft',
                                'Belum Dibayar' => 'Belum Dibayar',
                                'Sebagian Dibayar' => 'Sebagian Dibayar',
                                'Lunas' => 'Lunas',
                                'Dibatalkan' => 'Dibatalkan',
                            ])
                            ->default('Draft')
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                if ($state !== 'Sebagian Dibayar') {
                                    $set('down_payment', 0);
                                    $set('dp_date', null);
                                }
                            }),
                        TextInput::make('down_payment')
                            ->label('Down Payment (DP) yang Dibayar')
                            ->rupiah()
                            ->default(0)
                            ->visible(fn(Get $get) => $get('status') === 'Sebagian Dibayar')
                            ->required(fn(Get $get) => $get('status') === 'Sebagian Dibayar')
                            ->live(onBlur: true)
                            ->helperText(fn(Get $get) => 'Sisa Pembayaran: ' . RupiahHelper::format(max(0, RupiahHelper::toInt($get('total') ?? 0) - RupiahHelper::toInt($get('down_payment') ?? 0))))
                            ->maxValue(fn(Get $get) => RupiahHelper::toInt($get('total') ?? 0))
                            ->minValue(0),
                        DatePicker::make('dp_date')
                            ->label('Tanggal Bayar DP')
                            ->visible(fn(Get $get) => $get('status') === 'Sebagian Dibayar')
                            ->required(fn(Get $get) => $get('status') === 'Sebagian Dibayar'),
                        Textarea::make('notes')
                            ->default(<<<'TEXT'
                                • Pembayaran DP dilaksanakan pada hari H dan maksimal H+1 dari invoice terbit.
                                • Pelunasan maksimal H-7 dari tanggal acara.
                                • Outdoor diwajibkan bagi penyelenggara acara untuk menyediakan tenda atau tempat beratap. Apabila tidak terpenuhi, Photomate berhak memindahkan posisi atau bahkan membatalkan kerja sama dan DP hangus.
                                • DP yang telah dibayarkan tidak dapat dikembalikan atau dikurangi.
                                • Perubahan tanggal setelah DP perlu pengecekan availability jadwal Photomate dan berhak membatalkan apabila jadwal penuh serta DP akan hangus.
                                TEXT)
                            ->columnSpanFull(),
                    ])->columns(1),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('invoice_date', 'desc')
            ->columns([
                TextColumn::make('invoice_number')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('invoice_date')
                    ->label('Tanggal Invoice')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('max_dp_date')
                    ->label('Tanggal DP Maksimal')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_date')
                    ->label('Jatuh Tempo Pelunasan')
                    ->date('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('client_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('event_date')
                    ->label('Tanggal Acara')
                    ->formatStateUsing(function ($record) {
                        if (!$record->event_date) {
                            return '-';
                        }
                        if ($record->event_end_date && $record->event_end_date->ne($record->event_date)) {
                            return $record->event_date->format('d M Y') . ' - ' . $record->event_end_date->format('d M Y');
                        }
                        return $record->event_date->format('d M Y');
                    })
                    ->sortable(),
                TextColumn::make('total')
                    ->formatStateUsing(fn($state): string => RupiahHelper::format($state))
                    ->description(
                        fn(Invoice $record): ?string =>
                        $record->status === 'Sebagian Dibayar'
                        ? 'DP: ' . RupiahHelper::format($record->down_payment) . ' (Sisa: ' . RupiahHelper::format($record->total - $record->down_payment) . ')'
                        : null
                    )
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn(string $state): string => match ($state) {
                        'Draft' => 'gray',
                        'Belum Dibayar' => 'warning',
                        'Sebagian Dibayar' => 'info',
                        'Lunas' => 'success',
                        'Dibatalkan' => 'danger',
                        default => 'gray',
                    })
                    ->searchable(),
                TextColumn::make('schedule_sync_badge')
                    ->label('Schedule CMS')
                    ->badge()
                    ->state(function (Invoice $record): string {
                        if (! $record->canBeScheduled()) {
                            return $record->isDraft() ? 'Draft (Tidak Masuk CMS)' : 'Nonaktif';
                        }

                        return $record->hasActiveSchedule() ? 'Terjadwal' : 'Belum Terjadwal';
                    })
                    ->color(function (Invoice $record): string {
                        if (! $record->canBeScheduled()) {
                            return 'gray';
                        }

                        return $record->hasActiveSchedule() ? 'success' : 'warning';
                    })
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'Draft' => 'Draft',
                        'Belum Dibayar' => 'Belum Dibayar',
                        'Sebagian Dibayar' => 'Sebagian Dibayar',
                        'Lunas' => 'Lunas',
                        'Dibatalkan' => 'Dibatalkan',
                    ]),
            ])
            ->actions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    Action::make('createSchedule')
                        ->label('Buat Schedule CMS')
                        ->icon('heroicon-o-calendar-days')
                        ->color('success')
                        ->url(fn(Invoice $record): string => ScheduleResource::getUrl('create', ['invoice_id' => $record->getKey()]))
                        ->authorize(fn(): bool => ScheduleResource::canAccess() && ScheduleResource::canCreate())
                        ->visible(fn(Invoice $record): bool => $record->canBeScheduled()
                            && filled($record->event_date)
                            && ! $record->hasActiveSchedule()
                            && ScheduleResource::canAccess()
                            && ScheduleResource::canCreate()),
                    Action::make('viewSchedule')
                        ->label('Lihat Schedule CMS')
                        ->icon('heroicon-o-calendar')
                        ->color('primary')
                        ->url(fn(Invoice $record): string => ScheduleResource::getUrl('edit', ['record' => $record->schedule?->getKey()]))
                        ->authorize(fn(Invoice $record): bool => $record->schedule instanceof Schedule && ScheduleResource::canAccess() && ScheduleResource::canView($record->schedule))
                        ->visible(fn(Invoice $record): bool => $record->hasActiveSchedule()
                            && $record->schedule instanceof Schedule
                            && ScheduleResource::canAccess()
                            && ScheduleResource::canView($record->schedule)),
                    Action::make('duplicate')
                        ->label('Duplicate Invoice')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('info')
                        ->url(fn(Invoice $record): string => static::getUrl('create', ['duplicate_from' => $record->getKey()]))
                        ->authorize(fn(Invoice $record): bool => static::canReplicate($record) && static::canCreate())
                        ->visible(fn(Invoice $record): bool => static::canReplicate($record) && static::canCreate()),
                    Action::make('pdf')
                        ->label('Download PDF')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn(Invoice $record) => route('invoice.pdf', $record))
                        ->openUrlInNewTab()
                        ->authorize(fn(Invoice $record): bool => static::canView($record))
                        ->visible(fn(Invoice $record): bool => static::canView($record)),
                    Action::make('markAsPaid')
                        ->label('Mark as Paid')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->authorize(fn(Invoice $record): bool => static::canEdit($record))
                        ->action(fn(Invoice $record) => $record->update(['status' => 'Lunas']))
                        ->visible(fn(Invoice $record): bool => $record->status !== 'Lunas' && static::canEdit($record)),
                    DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }

    public static function updateTotals(Get|callable $get, Set|callable $set): void
    {
        $items = $get('invoiceItems') ?? $get('../../invoiceItems');
        $subtotal = 0;

        if (is_array($items)) {
            foreach ($items as $item) {
                $price = RupiahHelper::toInt($item['price'] ?? 0);
                $deviceCount = max(1, intval($item['device_count'] ?? 1));

                // If price is 0 but amount is set (legacy safeguard), use amount,
                // otherwise calculate on-the-fly using price * deviceCount.
                $itemAmount = RupiahHelper::toInt($item['amount'] ?? 0);
                if ($price === 0 && $itemAmount > 0) {
                    $subtotal += $itemAmount;
                } else {
                    $subtotal += ($price * $deviceCount);
                }
            }
        }

        $discount = RupiahHelper::toInt($get('discount') ?? $get('../../discount') ?? 0);
        $total = max(0, $subtotal - $discount);

        if ($get('invoiceItems') !== null) {
            $set('subtotal', $subtotal);
            $set('total', $total);
        } else {
            $set('../../subtotal', $subtotal);
            $set('../../total', $total);
        }
    }

    public static function calculateDuration(Get $get, Set $set): void
    {
        if ($get('is_tba')) {
            return;
        }

        $start = $get('start_time');
        $end = $get('end_time');

        if ($get('item_type') === 'product') {
            $set('duration', '-');
            return;
        }

        if ($start && $end) {
            try {
                $startTime = \Carbon\Carbon::parse($start);
                $endTime = \Carbon\Carbon::parse($end);

                if ($endTime->lt($startTime)) {
                    $endTime->addDay();
                }

                $diffInMinutes = $startTime->diffInMinutes($endTime);
                $hours = floor($diffInMinutes / 60);
                $minutes = $diffInMinutes % 60;

                $durationStr = '';
                if ($hours > 0) {
                    $durationStr .= $hours . ' Jam';
                }
                if ($minutes > 0) {
                    $durationStr .= ($hours > 0 ? ' ' : '') . $minutes . ' Menit';
                }

                $set('duration', $durationStr ?: '0 Jam');
            } catch (\Exception $e) {
                // ignore
            }
        } else {
            $set('duration', '0 Jam');
        }
    }

    /**
     * Tentukan apakah user yang sedang login diizinkan menginput tanggal acara & pelunasan lampau.
     * Admin (non-Super Admin) diizinkan, sedangkan Super Admin tetap mengikuti validasi minimal hari ini.
     */
    public static function allowsPastEventAndDueDates(?Karyawan $user = null): bool
    {
        $user ??= Auth::user();

        if (! $user instanceof Karyawan) {
            return false;
        }

        return ! $user->isStrictSuperAdmin() && $user->isAdminOrSuperAdmin();
    }

    /**
     * Siapkan data form Create Invoice hasil duplikasi dari invoice sumber
     * (selalu berstatus Draft, nomor invoice baru, tanggal invoice hari ini, tanpa DP/riwayat pembayaran).
     *
     * @return array<string, mixed>
     */
    public static function buildDuplicateFormData(Invoice $source): array
    {
        $source->loadMissing(['invoiceItems']);

        $items = [];
        $subtotal = 0;

        foreach ($source->invoiceItems as $item) {
            $isProduct = $item->item_type === 'product'
                || (blank($item->item_type)
                    && ($item->duration === '-' || empty($item->duration))
                    && (empty($item->time_range) || $item->time_range === '-'));

            $itemType = $isProduct ? 'product' : 'service';
            $price = max(0, (int) round((float) $item->price));
            $deviceCount = max(1, (int) ($item->device_count ?? 1));
            $lineAmount = ($price === 0 && (float) $item->amount > 0)
                ? (int) round((float) $item->amount)
                : ($price * $deviceCount);

            $subtotal += $lineAmount;
            $isTba = ! $isProduct && (bool) $item->is_tba;

            $items[(string) Str::uuid()] = [
                'item_type' => $itemType,
                'service_description' => (string) $item->service_description,
                'is_tba' => $isTba,
                'start_time' => ($isProduct || $isTba) ? null : $item->start_time,
                'end_time' => ($isProduct || $isTba) ? null : $item->end_time,
                'duration' => $isProduct ? '-' : ($item->duration ?: ($isTba ? '' : '-')),
                'price' => $price,
                'device_count' => $deviceCount,
                'amount' => $lineAmount,
            ];
        }

        $discount = max(0, (int) round((float) ($source->discount ?? 0)));
        $total = max(0, $subtotal - $discount);

        $data = [
            'invoice_number' => Invoice::generateNextInvoiceNumber(),
            'cabang_id' => $source->cabang_id,
            'client_name' => (string) $source->client_name,
            'event_name' => (string) $source->event_name,
            'event_location' => (string) $source->event_location,
            'person_in_charge' => (string) $source->person_in_charge,
            'event_date' => $source->event_date?->toDateString(),
            'event_end_date' => $source->event_end_date?->toDateString(),
            'invoice_date' => now()->toDateString(),
            'max_dp_date' => $source->max_dp_date?->toDateString(),
            'due_date' => $source->due_date?->toDateString(),
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'payment_bank' => filled($source->payment_bank) ? (string) $source->payment_bank : 'Bank Jago',
            'payment_account_name' => filled($source->payment_account_name) ? (string) $source->payment_account_name : 'Billy Aldo Yudha Perwira',
            'payment_account_number' => filled($source->payment_account_number) ? (string) $source->payment_account_number : '104332064900',
            'status' => 'Draft',
            'down_payment' => 0,
            'dp_date' => null,
            'notes' => filled($source->notes) ? (string) $source->notes : null,
        ];

        if ($items !== []) {
            $data['invoiceItems'] = $items;
        }

        return $data;
    }
}
