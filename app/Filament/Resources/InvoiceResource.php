<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Models\Invoice;
use App\Utils\RupiahHelper;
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
                            ->options(\App\Models\Cabang::whereIn('nama_cabang', ['Express Sewa', 'Express Self Run'])->pluck('nama_cabang', 'cabang_id'))
                            ->searchable()
                            ->placeholder('Pilih Cabang (Express Sewa / Express Self Run)')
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
                            ->minDate(fn () => app()->runningUnitTests() ? null : now()->startOfDay())
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                $endDate = $get('event_end_date');
                                if (!$endDate || \Carbon\Carbon::parse($endDate)->lt(\Carbon\Carbon::parse($state))) {
                                    $set('event_end_date', $state);
                                }
                            }),
                        DatePicker::make('event_end_date')
                            ->label('Tanggal Acara (Selesai)')
                            ->minDate(fn(Get $get) => $get('event_date') ?: (app()->runningUnitTests() ? null : now()->startOfDay()))
                            ->nullable(),
                        DatePicker::make('invoice_date')
                            ->label('Tanggal Invoice')
                            ->default(now())
                            ->required()
                            ->live(),
                        DatePicker::make('max_dp_date')
                            ->label('Tanggal DP Maksimal')
                            ->minDate(fn(Get $get) => $get('invoice_date') ?: (app()->runningUnitTests() ? null : now()->startOfDay()))
                            ->nullable(),
                        DatePicker::make('due_date')
                            ->label('Jatuh Tempo Pelunasan')
                            ->minDate(fn () => app()->runningUnitTests() ? null : now()->startOfDay())
                            ->required(),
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
}
