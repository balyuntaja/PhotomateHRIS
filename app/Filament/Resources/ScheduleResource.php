<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ScheduleResource\Pages;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Schedule;
use App\Services\InvoiceScheduleSyncService;
use App\Services\InvoiceSummaryService;
use Carbon\Carbon;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ScheduleResource extends Resource
{
    protected static ?string $model = Schedule::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar';

    protected static ?string $navigationGroup = 'CMS';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof Karyawan) {
            return false;
        }

        return $user->isAdminOrSuperAdmin()
            || $user->role_id === 'R06'
            || $user->hasAnyNormalizedRole(['ceo'])
            || $user->can('view_any_schedule');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Placeholder::make('inactive_sync_banner')
                    ->hidden(fn (?Schedule $record): bool => ! ($record instanceof Schedule) || $record->is_active)
                    ->columnSpanFull()
                    ->content(function (Schedule $record): HtmlString {
                        $label = e($record->sync_status_label);

                        return new HtmlString(
                            '<div class="rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-600/40 dark:bg-amber-950/40 dark:text-amber-200">'
                            . '<strong>Status Jadwal: ' . $label . '.</strong> '
                            . 'Jadwal ini tidak tampil pada ketersediaan publik maupun daftar event di menu Invoices karena status invoice terkait sedang Draft, Dibatalkan, atau telah dihapus.'
                            . '</div>'
                        );
                    }),

                Forms\Components\Section::make('Sumber Data & Jenis Layanan')
                    ->schema([
                        Forms\Components\Select::make('invoice_id')
                            ->label('Sumber Invoice (Opsional)')
                            ->placeholder('Pilih Invoice aktif (selain Draft/Dibatalkan) atau kosongkan untuk jadwal manual...')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->live()
                            ->options(fn (?Schedule $record): array => static::getEligibleInvoiceOptions($record))
                            ->helperText('Pilih invoice aktif untuk mengisi data event secara otomatis. Invoice Draft dan Dibatalkan tidak ditampilkan.')
                            ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                if (blank($state)) {
                                    $set('invoice_number', null);

                                    return;
                                }

                                $invoice = Invoice::with(['cabang', 'invoiceItems'])->find((int) $state);
                                if (! $invoice instanceof Invoice || ! $invoice->canBeScheduled()) {
                                    return;
                                }

                                $syncService = app(InvoiceScheduleSyncService::class);
                                $attrs = $syncService->buildScheduleAttributesFromInvoice($invoice);

                                $set('invoice_number', $attrs['invoice_number']);
                                $set('cabang_id', $attrs['cabang_id']);
                                $set('service_category', $attrs['service_category']);
                                if (filled($attrs['express_service_type'])) {
                                    $set('express_service_type', $attrs['express_service_type']);
                                }
                                $set('client_name', $attrs['client_name']);
                                $set('title', $attrs['title']);
                                $set('event_location', $attrs['event_location']);
                                $set('person_in_charge', $attrs['person_in_charge']);
                                $set('start_date', $attrs['start_date']);
                                $set('end_date', $attrs['end_date']);

                                $defaultUsed = $syncService->resolveDefaultUsedSlots($invoice);
                                $set('used', $defaultUsed);
                                $currentCapacity = (int) ($get('capacity') ?? 2);
                                if ($currentCapacity < $defaultUsed) {
                                    $set('capacity', max(2, $defaultUsed));
                                }
                            })
                            ->rule(static fn (?Schedule $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                if (blank($value)) {
                                    return;
                                }

                                $invoice = Invoice::query()->find((int) $value);
                                if (! $invoice instanceof Invoice) {
                                    $fail('Invoice sumber tidak ditemukan.');

                                    return;
                                }

                                if (! $invoice->canBeScheduled()) {
                                    $fail('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.');

                                    return;
                                }

                                $duplicateExists = Schedule::query()
                                    ->where('invoice_id', $invoice->id)
                                    ->when($record !== null, fn (Builder $q) => $q->where('id', '!=', $record->id))
                                    ->exists();

                                if ($duplicateExists) {
                                    $fail("Invoice {$invoice->invoice_number} sudah memiliki jadwal CMS dan tidak boleh diduplikasi.");
                                }
                            })
                            ->columnSpanFull(),

                        Forms\Components\Select::make('service_category')
                            ->label('Kategori Layanan')
                            ->options(Schedule::SERVICE_CATEGORY_LABELS)
                            ->default(Schedule::CATEGORY_EXPRESS)
                            ->required()
                            ->live()
                            ->afterStateHydrated(function (Forms\Components\Select $component, $state, ?Schedule $record): void {
                                if ($record instanceof Schedule && blank($state)) {
                                    $component->state(
                                        filled($record->express_service_type)
                                            ? Schedule::CATEGORY_EXPRESS
                                            : Schedule::CATEGORY_NON_EXPRESS
                                    );
                                }
                            })
                            ->disabled(fn (Get $get): bool => static::isServiceLockedByInvoice($get('invoice_id')))
                            ->dehydrated()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if ($state !== Schedule::CATEGORY_EXPRESS) {
                                    $set('express_service_type', null);
                                    $set('cabang_id', null);
                                    $set('agreed_revenue', null);
                                    $set('agreement_info', null);
                                }
                            }),

                        Forms\Components\Select::make('express_service_type')
                            ->label('Jenis Layanan Express')
                            ->options(Schedule::EXPRESS_SERVICE_OPTIONS)
                            ->placeholder('Pilih Jenis Layanan Express...')
                            ->visible(fn (Get $get): bool => $get('service_category') === Schedule::CATEGORY_EXPRESS)
                            ->required(fn (Get $get): bool => $get('service_category') === Schedule::CATEGORY_EXPRESS)
                            ->live()
                            ->disabled(fn (Get $get): bool => static::isServiceLockedByInvoice($get('invoice_id')))
                            ->dehydrated()
                            ->helperText(fn (Get $get): ?string => static::isServiceLockedByInvoice($get('invoice_id'))
                                ? 'Mengikuti Cabang Layanan pada Invoice terhubung dan tidak dapat berbeda.'
                                : 'Wajib dipilih untuk seluruh jadwal layanan Express.')
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                if (blank($get('invoice_id'))) {
                                    $set('cabang_id', Schedule::resolveCabangForExpressType($state)?->cabang_id);
                                }
                            })
                            ->rule(static fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $category = $get('service_category');
                                if ($category === Schedule::CATEGORY_EXPRESS && (blank($value) || ! array_key_exists((string) $value, Schedule::EXPRESS_SERVICE_OPTIONS))) {
                                    $fail('Jenis layanan Express wajib dipilih (Express Self Run, Express Sewa, atau Express Sharing Profit).');

                                    return;
                                }

                                $invoiceId = $get('invoice_id');
                                if (filled($invoiceId)) {
                                    $invoice = Invoice::with('cabang')->find((int) $invoiceId);
                                    if ($invoice instanceof Invoice && $invoice->hasExplicitExpressBranch()) {
                                        $expected = $invoice->resolveExpressServiceType();
                                        if ($expected !== null && $value !== $expected) {
                                            $expectedLabel = Schedule::EXPRESS_SERVICE_OPTIONS[$expected] ?? $expected;
                                            $fail("Jenis layanan pada Schedule harus mengikuti Cabang Layanan pada Invoice ({$expectedLabel}).");
                                        }
                                    }
                                }
                            }),

                        Forms\Components\TextInput::make('invoice_number')
                            ->label('Nomor Invoice')
                            ->disabled()
                            ->dehydrated()
                            ->visible(fn (Get $get): bool => filled($get('invoice_id')) || filled($get('invoice_number'))),

                        Forms\Components\Hidden::make('cabang_id')
                            ->dehydrated(),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Informasi Event & Jadwal Operasional')
                    ->schema([
                        Forms\Components\TextInput::make('title')
                            ->label('Nama Event / Judul Jadwal')
                            ->required()
                            ->maxLength(255),

                        Forms\Components\TextInput::make('client_name')
                            ->label('Nama Klien / Mitra')
                            ->maxLength(255)
                            ->nullable(),

                        Forms\Components\TextInput::make('event_location')
                            ->label('Lokasi Event')
                            ->maxLength(255)
                            ->nullable(),

                        Forms\Components\TextInput::make('person_in_charge')
                            ->label('Person in Charge (PIC)')
                            ->maxLength(255)
                            ->nullable(),

                        Forms\Components\DatePicker::make('start_date')
                            ->label('Tanggal Acara Mulai')
                            ->minDate(fn (?Schedule $record) => static::resolveMinStartDate($record))
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                if (blank($state)) {
                                    return;
                                }

                                try {
                                    $start = Carbon::parse($state)->startOfDay();
                                    $endRaw = $get('end_date');
                                    if (blank($endRaw) || Carbon::parse($endRaw)->startOfDay()->lt($start)) {
                                        $set('end_date', $state);
                                    }
                                } catch (\Throwable) {
                                    // Invalid date handled by field validation rules.
                                }
                            }),

                        Forms\Components\DatePicker::make('end_date')
                            ->label('Tanggal Acara Selesai')
                            ->minDate(fn (Get $get, ?Schedule $record) => $get('start_date')
                                ? Carbon::parse($get('start_date'))
                                : static::resolveMinStartDate($record))
                            ->afterOrEqual('start_date')
                            ->required(),

                        Forms\Components\TextInput::make('used')
                            ->label('Slot / Device Terpakai')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->default(1),

                        Forms\Components\TextInput::make('capacity')
                            ->label('Kapasitas Maksimal')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->default(2),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Kesepakatan & Catatan')
                    ->schema([
                        Forms\Components\TextInput::make('agreed_revenue')
                            ->label('Estimasi / Kesepakatan Pendapatan (Opsional)')
                            ->rupiah()
                            ->nullable()
                            ->visible(fn (Get $get): bool => $get('service_category') === Schedule::CATEGORY_EXPRESS
                                && $get('express_service_type') === Schedule::EXPRESS_SHARING_PROFIT),

                        Forms\Components\Textarea::make('agreement_info')
                            ->label('Informasi Kesepakatan Event / Bagi Hasil (Opsional)')
                            ->rows(2)
                            ->nullable()
                            ->placeholder('Contoh: Skema bagi hasil 70:30 atau minimum garansi event')
                            ->visible(fn (Get $get): bool => $get('service_category') === Schedule::CATEGORY_EXPRESS
                                && $get('express_service_type') === Schedule::EXPRESS_SHARING_PROFIT),

                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan Operasional Jadwal')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->label('Nama Event / Jadwal')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Schedule $record): ?string => filled($record->event_location) ? $record->event_location : null),

                Tables\Columns\TextColumn::make('express_service_type')
                    ->label('Jenis Layanan')
                    ->badge()
                    ->formatStateUsing(fn (Schedule $record): string => $record->service_type_label)
                    ->color(fn (Schedule $record): string => match ($record->express_service_type) {
                        Schedule::EXPRESS_SELF_RUN => 'indigo',
                        Schedule::EXPRESS_SEWA => 'sky',
                        Schedule::EXPRESS_SHARING_PROFIT => 'purple',
                        default => 'gray',
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('No. Invoice')
                    ->searchable()
                    ->placeholder('Non-Invoice')
                    ->badge()
                    ->color(fn (Schedule $record): string => filled($record->invoice_id) ? 'primary' : 'gray')
                    ->url(function (Schedule $record): ?string {
                        if ($record->invoice_id === null || ! $record->invoice instanceof Invoice) {
                            return null;
                        }

                        return InvoiceResource::canView($record->invoice)
                            ? InvoiceResource::getUrl('edit', ['record' => $record->invoice_id])
                            : null;
                    }),

                Tables\Columns\TextColumn::make('client_name')
                    ->label('Klien')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('start_date')
                    ->label('Mulai')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('end_date')
                    ->label('Selesai')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('used')
                    ->label('Terpakai')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('capacity')
                    ->label('Kapasitas')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('sync_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (Schedule $record): string => $record->is_active
                        ? ($record->invoice_id ? 'Aktif (Terhubung)' : 'Aktif')
                        : $record->sync_status_label)
                    ->color(fn (Schedule $record): string => $record->is_active ? 'success' : 'warning')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('start_date', 'asc')
            ->filters([
                Tables\Filters\SelectFilter::make('express_service_type')
                    ->label('Jenis Layanan Express')
                    ->options(Schedule::EXPRESS_SERVICE_OPTIONS),

                Tables\Filters\SelectFilter::make('service_category')
                    ->label('Kategori Layanan')
                    ->options(Schedule::SERVICE_CATEGORY_LABELS),

                Tables\Filters\SelectFilter::make('is_active')
                    ->label('Status Aktif')
                    ->options([
                        '1' => 'Aktif',
                        '0' => 'Nonaktif',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('open_invoice')
                    ->label('Invoice')
                    ->icon('heroicon-o-document-text')
                    ->color('info')
                    ->url(fn (Schedule $record): string => InvoiceResource::getUrl('edit', ['record' => $record->invoice_id]))
                    ->visible(fn (Schedule $record): bool => $record->invoice_id !== null
                        && $record->invoice instanceof Invoice
                        && InvoiceResource::canView($record->invoice)),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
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
            'index' => Pages\ListSchedules::route('/'),
            'create' => Pages\CreateSchedule::route('/create'),
            'edit' => Pages\EditSchedule::route('/{record}/edit'),
        ];
    }

    /**
     * Daftar invoice aktif (selain Draft & Dibatalkan) yang tersedia untuk dihubungkan ke jadwal CMS.
     *
     * @return array<int, string>
     */
    public static function getEligibleInvoiceOptions(?Schedule $record = null): array
    {
        return Invoice::query()
            ->with(['cabang', 'invoiceItems'])
            ->whereNotIn('status', [
                InvoiceSummaryService::STATUS_DRAFT,
                InvoiceSummaryService::STATUS_CANCELLED,
            ])
            ->whereNotNull('event_date')
            ->where(function (Builder $query) use ($record): void {
                $query->whereDoesntHave('schedule');
                if ($record?->invoice_id !== null) {
                    $query->orWhere('id', $record->invoice_id);
                }
            })
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(function (Invoice $invoice): array {
                $dateStr = $invoice->event_date ? $invoice->event_date->format('d/m/Y') : '-';

                return [
                    $invoice->id => "{$invoice->invoice_number} — {$invoice->event_name} ({$invoice->client_name} · {$dateStr} · {$invoice->express_type_label})",
                ];
            })
            ->all();
    }

    public static function isServiceLockedByInvoice(mixed $invoiceId): bool
    {
        if (blank($invoiceId)) {
            return false;
        }

        $invoice = Invoice::with('cabang')->find((int) $invoiceId);

        return $invoice instanceof Invoice && $invoice->hasExplicitExpressBranch();
    }

    public static function resolveMinStartDate(?Schedule $record = null): ?Carbon
    {
        if (InvoiceResource::allowsPastEventAndDueDates()) {
            return null;
        }

        if ($record?->start_date && $record->start_date->lt(now()->startOfDay())) {
            return null;
        }

        return now()->startOfDay();
    }

    /**
     * Normalisasi dan validasi backend untuk data pembuatan/pembaruan Schedule.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeAndValidateFormData(array $data, ?Schedule $record = null): array
    {
        $syncService = app(InvoiceScheduleSyncService::class);
        $user = Auth::user();

        if (! ($user instanceof Karyawan) || ($record === null ? ! $user->can('create', Schedule::class) : ! $user->can('update', $record))) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengelola jadwal CMS.');
        }

        $category = $data['service_category'] ?? Schedule::CATEGORY_NON_EXPRESS;
        $invoiceId = isset($data['invoice_id']) && filled($data['invoice_id']) ? (int) $data['invoice_id'] : null;

        if ($invoiceId !== null) {
            $invoice = Invoice::with(['cabang', 'invoiceItems'])->find($invoiceId);
            if ($invoice instanceof Invoice && $invoice->hasExplicitExpressBranch()) {
                $expected = $invoice->resolveExpressServiceType();
                // Jika form field tidak dikirim karena disabled, pastikan nilainya sinkron;
                // jika dikirim dengan nilai berbeda secara manual/tampering, validator tetap menolak.
                if (! array_key_exists('express_service_type', $data) && $expected !== null) {
                    $data['service_category'] = Schedule::CATEGORY_EXPRESS;
                    $data['express_service_type'] = $expected;
                }
            }
        }

        try {
            $syncService->assertValidSchedulePayload($data, $record);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            $field = str_contains(strtolower($message), 'jenis layanan')
                ? 'express_service_type'
                : 'invoice_id';

            throw ValidationException::withMessages([
                "data.{$field}" => $message,
                $field => $message,
            ]);
        }

        if ($invoiceId !== null) {
            /** @var Invoice $invoice */
            $invoice = Invoice::with(['cabang', 'invoiceItems'])->findOrFail($invoiceId);
            $synced = $syncService->buildScheduleAttributesFromInvoice($invoice, $record);

            $data['invoice_id'] = $invoice->id;
            $data['invoice_number'] = $invoice->invoice_number;
            $data['cabang_id'] = $synced['cabang_id'];
            $data['service_category'] = $synced['service_category'];
            $data['express_service_type'] = $synced['express_service_type'] ?? ($data['express_service_type'] ?? null);
            if (blank($data['cabang_id']) && filled($data['express_service_type'])) {
                $data['cabang_id'] = Schedule::resolveCabangForExpressType((string) $data['express_service_type'])?->cabang_id;
            }
            $data['is_active'] = $invoice->canBeScheduled();
            $data['sync_status'] = $invoice->canBeScheduled()
                ? Schedule::SYNC_STATUS_SYNCED
                : ($invoice->isDraft() ? Schedule::SYNC_STATUS_INVOICE_DRAFT : Schedule::SYNC_STATUS_INVOICE_CANCELLED);
        } else {
            $data['invoice_id'] = null;
            $data['invoice_number'] = null;
            $data['is_active'] = true;
            $data['sync_status'] = Schedule::SYNC_STATUS_MANUAL;

            if ($category === Schedule::CATEGORY_EXPRESS) {
                $data['cabang_id'] = Schedule::resolveCabangForExpressType((string) ($data['express_service_type'] ?? ''))?->cabang_id;
            } else {
                $data['express_service_type'] = null;
                $data['cabang_id'] = null;
                $data['agreed_revenue'] = null;
                $data['agreement_info'] = null;
            }
        }

        if (($data['express_service_type'] ?? null) !== Schedule::EXPRESS_SHARING_PROFIT) {
            $data['agreed_revenue'] = null;
            $data['agreement_info'] = null;
        }

        return $data;
    }
}
