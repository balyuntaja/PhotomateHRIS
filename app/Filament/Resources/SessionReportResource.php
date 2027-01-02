<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SessionReportResource\Pages;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Services\BranchBonusService;
use App\Services\LuminashImportService;
use App\Services\PricingService;
use App\Services\SessionWorkflowService;
use App\Utils\RupiahHelper;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class SessionReportResource extends Resource
{
    protected static ?string $model = SessionReport::class;

    protected static ?string $navigationGroup = 'Session Management';

    protected static ?string $navigationIcon = 'heroicon-o-camera';

    protected static ?string $navigationLabel = 'Rekap Sesi';

    protected static ?string $modelLabel = 'Rekap Sesi';

    protected static ?string $pluralModelLabel = 'Rekap Sesi';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return Auth::check();
    }

    public static function form(Form $form): Form
    {
        $pricingService = app(PricingService::class);

        $resolveReport = function ($record = null, $livewire = null): ?SessionReport {
            if ($record instanceof SessionReport) {
                return $record;
            }
            if ($record instanceof \App\Models\SessionTransaction) {
                return $record->sessionReport;
            }
            if ($livewire && method_exists($livewire, 'getRecord')) {
                $parent = $livewire->getRecord();
                return $parent instanceof SessionReport ? $parent : null;
            }
            return null;
        };

        $isApproved = fn ($record = null, $livewire = null): bool => (bool) $resolveReport($record, $livewire)?->isApproved();

        // Crew (Karyawan) terkunci jika APPROVED atau sudah lewat batas waktu input rekap.
        // Rekap berstatus REVISION tetap dapat diedit meskipun H+2 sudah lewat.
        $isLocked = fn ($record = null, $livewire = null): bool => $isApproved($record, $livewire)
            || app(SessionWorkflowService::class)->isInputClosedForReport(Auth::user(), $resolveReport($record, $livewire));

        // Cabang mode manual (Wedding Photomate, Express Sewa, Express Self Run)
        // memakai input total Jumlah Sesi + Jumlah Lembar
        $isManualBranch = fn (Get $get): bool => app(\App\Services\BranchInputModeService::class)
            ->usesManualSessionInput(null, $get('cabang_id'));

        // Cabang Golio bersumber penuh dari impor CSV Luminash (tanpa input sesi manual).
        $isGolioBranch = fn (Get $get): bool => filled($get('cabang_id'))
            && $get('cabang_id') === LuminashImportService::golioCabangId();

        $isExpressSelfRun = fn (Get $get): bool => static::isExpressSelfRun($get);
        $isExpressSewa = fn (Get $get): bool => static::isExpressSewa($get);
        $isExpressSharingProfit = fn (Get $get): bool => static::isExpressSharingProfit($get);
        $isExpress = fn (Get $get): bool => $isExpressSelfRun($get) || $isExpressSewa($get) || $isExpressSharingProfit($get);

        /** @var Karyawan|null $user */
        $user = Auth::user();
        $isCrew = $user instanceof Karyawan && !app(SessionWorkflowService::class)->isSupervisorOrAdmin($user);

        return $form
            ->schema([
                // Alert Banner if REVISION
                Forms\Components\Placeholder::make('revision_alert')
                    ->hidden(fn ($record) => !($record instanceof SessionReport) || $record->status !== SessionReport::STATUS_REVISION)
                    ->columnSpanFull()
                    ->content(fn ($record) => new \Illuminate\Support\HtmlString('
                        <div class="p-4 bg-rose-50 dark:bg-rose-950/50 border-l-4 border-rose-500 rounded-r-lg">
                            <div class="flex items-center gap-2 text-rose-800 dark:text-rose-200 font-bold text-sm">
                                <svg class="w-5 h-5 text-rose-600" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
                                <span>REVISI DIPERLUKAN</span>
                            </div>
                            <p class="mt-1 text-sm text-rose-700 dark:text-rose-300 font-medium">
                                Catatan Supervisor: ' . e($record?->revision_note ?? 'Silakan periksa kembali data transaksi Anda.') . '
                            </p>
                        </div>
                    ')),

                // Alert Banner if APPROVED (Locked)
                Forms\Components\Placeholder::make('approved_alert')
                    ->hidden(fn ($record) => !($record instanceof SessionReport) || $record->status !== SessionReport::STATUS_APPROVED)
                    ->columnSpanFull()
                    ->content(fn ($record) => new \Illuminate\Support\HtmlString('
                        <div class="p-4 bg-emerald-50 dark:bg-emerald-950/50 border-l-4 border-emerald-500 rounded-r-lg">
                            <div class="flex items-center gap-2 text-emerald-800 dark:text-emerald-200 font-bold text-sm">
                                <svg class="w-5 h-5 text-emerald-600" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path></svg>
                                <span>REKAP SUDAH DISETUJUI (APPROVED)</span>
                            </div>
                            <p class="mt-1 text-sm text-emerald-700 dark:text-emerald-300">
                                Disetujui oleh ' . e($record?->approver?->nama_lengkap ?? 'Supervisor') . ' pada ' . ($record?->approved_at ? $record->approved_at->translatedFormat('d F Y, H:i') : '-') . '. Data ini bersifat tetap (immutable).
                            </p>
                        </div>
                    ')),

                Forms\Components\Section::make('Informasi Rekap')
                    ->description(fn (Get $get) => $isGolioBranch($get)
                        ? 'Rekap Golio dibuat otomatis dari file CSV Luminash: pilih crew yang bertugas, lalu unggah CSV pada panel di bawah form.'
                        : 'Tentukan tanggal event dan pilih crew yang bertugas')
                    ->schema([
                        Forms\Components\DatePicker::make('report_date')
                            ->label('Tanggal Sesi')
                            ->default(now())
                            ->required()
                            ->visible(fn (Get $get): bool => ! $isGolioBranch($get))
                            ->minDate(fn ($record = null) => $isCrew && ! ($record instanceof SessionReport && $record->isRevision())
                                ? SessionReport::earliestInputDate()
                                : null)
                            ->helperText(fn ($record = null) => $isCrew
                                ? ($record instanceof SessionReport && $record->isRevision()
                                    ? 'Status revisi: batas H+2 dikecualikan sampai rekap dikirim ulang ke Supervisor.'
                                    : 'Batas input, edit, dan hapus rekap adalah 2 hari setelah tanggal sesi (pukul 23:59 WIB).')
                                : null)
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->native(false),

                        Forms\Components\Select::make('cabang_id')
                            ->label('Cabang Photomate')
                            ->options(\App\Models\Cabang::orderBy('nama_cabang')->pluck('nama_cabang', 'cabang_id'))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->placeholder('Pilih Cabang (Newspaper Janus / Photomate Express)')
                            ->required()
                            ->validationMessages(['required' => 'Cabang Photomate wajib dipilih.'])
                            ->helperText('⚠️ Wajib pilih cabang agar bonus Newspaper Janus terhitung otomatis!')
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->afterStateUpdated(function (Get $get, Forms\Set $set, ?string $state) {
                                if (! $state) {
                                    $set('invoice_id', null);
                                    return;
                                }
                                $cabang = \App\Models\Cabang::find($state);
                                $name = strtolower($cabang?->nama_cabang ?? '');
                                if (str_contains($name, 'express sharing profit') || str_contains($name, 'sharing profit')) {
                                    $set('invoice_id', null);
                                } else {
                                    $currentInvoiceId = $get('invoice_id');
                                    if ($currentInvoiceId) {
                                        $inv = Invoice::find($currentInvoiceId);
                                        if ($inv) {
                                            $isSelfRun = str_contains($name, 'express self run') || str_contains($name, 'self run');
                                            $isSewa = str_contains($name, 'express sewa');
                                            if ($isSelfRun && ! $inv->isExpressSelfRun()) {
                                                $set('invoice_id', null);
                                            } elseif ($isSewa && ! $inv->isExpressSewa()) {
                                                $set('invoice_id', null);
                                            }
                                        }
                                    }
                                }
                                $isExpressBranch = str_contains($name, 'express') || str_contains($name, 'wedding');
                                if (! $isExpressBranch) {
                                    $set('event_date', null);
                                }
                            }),

                        Forms\Components\Select::make('invoice_id')
                            ->label('Pilih Event')
                            ->placeholder('Pilih Event dari Invoice...')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->visible(fn (Get $get): bool => $isExpressSelfRun($get) || $isExpressSewa($get))
                            ->required(fn (Get $get): bool => $isExpressSelfRun($get) || $isExpressSewa($get))
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->options(function (Get $get, $record = null): array {
                                $cabangId = $get('cabang_id');
                                if (! $cabangId) {
                                    return [];
                                }
                                $cabang = \App\Models\Cabang::find($cabangId);
                                if (! $cabang) {
                                    return [];
                                }
                                $query = Invoice::query()->forCabang($cabang)->orderByDesc('event_date')->orderByDesc('id');
                                if ($record instanceof SessionReport && $record->invoice_id) {
                                    $currentId = $record->invoice_id;
                                    $query->orWhere('id', $currentId);
                                }
                                $invoices = $query->get();
                                $options = [];
                                foreach ($invoices as $inv) {
                                    $dateStr = $inv->event_date ? $inv->event_date->format('d/m/Y') : '-';
                                    $options[$inv->id] = "{$inv->event_name} ({$dateStr})";
                                }
                                return $options;
                            })
                            ->afterStateUpdated(function (Forms\Set $set, ?int $state) {
                                if ($state) {
                                    $inv = Invoice::find($state);
                                    if ($inv) {
                                        $set('event_note', $inv->event_name);
                                        if ($inv->event_date) {
                                            $set('event_date', $inv->event_date->format('Y-m-d'));
                                        }
                                        $matchingEventQuery = \App\Models\Event::query()
                                            ->where('name', $inv->event_name);
                                        if ($inv->event_date) {
                                            $matchingEventQuery->whereDate('date', $inv->event_date->toDateString());
                                        }
                                        $matchingEvent = $matchingEventQuery->first();
                                        if ($matchingEvent) {
                                            $set('event_id', $matchingEvent->id);
                                        } else {
                                            $set('event_id', null);
                                        }
                                    }
                                }
                            })
                            ->rules([
                                fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    $cabangId = $get('cabang_id');
                                    if (! $cabangId) return;
                                    $cabang = \App\Models\Cabang::find($cabangId);
                                    if (! $cabang) return;
                                    $namaCabang = strtolower($cabang->nama_cabang);
                                    $isSelfRun = str_contains($namaCabang, 'express self run') || str_contains($namaCabang, 'self run');
                                    $isSewa = str_contains($namaCabang, 'express sewa');

                                    if ($isSelfRun) {
                                        if (! $value) {
                                            $fail('Pilih Event dari Invoice Express Self Run wajib dipilih.');
                                            return;
                                        }
                                        $inv = Invoice::find($value);
                                        if (! $inv || ! $inv->isExpressSelfRun()) {
                                            $fail('Invoice yang dipilih bukan merupakan invoice Express Self Run yang valid.');
                                        }
                                    } elseif ($isSewa) {
                                        if (! $value) {
                                            $fail('Pilih Event dari Invoice Express Sewa wajib dipilih.');
                                            return;
                                        }
                                        $inv = Invoice::find($value);
                                        if (! $inv || ! $inv->isExpressSewa()) {
                                            $fail('Invoice yang dipilih bukan merupakan invoice Express Sewa yang valid.');
                                        }
                                    }
                                }
                            ])
                            ->helperText(function (Get $get): ?string {
                                $cabangId = $get('cabang_id');
                                if (! $cabangId) return null;
                                $cabang = \App\Models\Cabang::find($cabangId);
                                if (! $cabang) return null;
                                $invoicesCount = Invoice::query()->forCabang($cabang)->count();
                                if ($invoicesCount === 0) {
                                    return '⚠️ Belum ada invoice untuk cabang ini. Pastikan invoice telah dibuat pada menu Invoice terlebih dahulu.';
                                }
                                return 'Pilih invoice event yang sesuai.';
                            })
                            ->columnSpan(['default' => 2, 'md' => 1]),

                        Forms\Components\TextInput::make('event_note')
                            ->label('Nama Event')
                            ->placeholder('Contoh: Event Gathering Telkomsel, Chinese Paradise 14')
                            ->visible(fn (Get $get): bool => $isExpressSharingProfit($get))
                            ->required(fn (Get $get): bool => $isExpressSharingProfit($get))
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->helperText('Input nama event secara manual untuk Express Sharing Profit.')
                            ->rules([
                                fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    $cabangId = $get('cabang_id');
                                    if (! $cabangId) return;
                                    $cabang = \App\Models\Cabang::find($cabangId);
                                    if (! $cabang) return;
                                    $namaCabang = strtolower($cabang->nama_cabang);
                                    if (str_contains($namaCabang, 'express sharing profit') || str_contains($namaCabang, 'sharing profit')) {
                                        if (blank($value)) {
                                            $fail('Nama Event wajib diisi untuk cabang Express Sharing Profit.');
                                        }
                                    }
                                }
                            ])
                            ->columnSpan(['default' => 2, 'md' => 1]),

                        Forms\Components\DatePicker::make('event_date')
                            ->label('Tanggal Event')
                            ->placeholder('Pilih Tanggal Event...')
                            ->native(false)
                            ->visible(fn (Get $get): bool => $isExpress($get))
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->helperText('Tanggal pelaksanaan event (otomatis terisi dari invoice jika dipilih).')
                            ->columnSpan(['default' => 2, 'md' => 1]),

                        Forms\Components\Hidden::make('event_id')
                            ->dehydrated(),

                        Forms\Components\Select::make('crews')
                            ->label('Crew yang Bertugas')
                            ->relationship('crews', 'nama_lengkap')
                            ->options(Karyawan::orderBy('nama_lengkap')->pluck('nama_lengkap', 'karyawan_id'))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required()
                            ->default(fn () => Auth::user() ? [Auth::user()->karyawan_id] : [])
                            ->helperText('Dapat memilih lebih dari 1 crew')
                            ->columnSpanFull()
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire)),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Detail Sesi Foto')
                    ->description(fn (Get $get) => $isManualBranch($get)
                        ? 'Cabang ' . (\App\Models\Cabang::find($get('cabang_id'))?->nama_cabang ?? 'ini') . ': cukup isi total Jumlah Sesi dan Jumlah Lembar.'
                        : 'Input utama adalah nominal harga transaksi, jumlah lembar dihitung otomatis.')
                    ->visible(fn (Get $get): bool => ! $isGolioBranch($get))
                    ->schema([
                        Forms\Components\Repeater::make('transactions')
                            ->relationship('transactions')
                            ->visible(fn (Get $get) => ! $isManualBranch($get))
                            ->schema([
                                Forms\Components\Placeholder::make('row_number')
                                    ->label('Sesi')
                                    ->content(function ($component, Get $get) {
                                        $transactions = $get('../../transactions') ?? [];
                                        $keys = array_keys($transactions);
                                        $currentKey = (string) str($component->getContainer()->getStatePath())->afterLast('.');
                                        $index = array_search($currentKey, $keys);
                                        $no = ($index !== false) ? ($index + 1) : 1;

                                        return new \Illuminate\Support\HtmlString('
                                            <div class="flex items-center h-9">
                                                <span class="inline-flex items-center justify-center min-w-[2.5rem] h-7 px-2.5 rounded-md bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-200 text-xs font-bold border border-gray-200 dark:border-gray-700">
                                                    Sesi ' . $no . '
                                                </span>
                                            </div>
                                        ');
                                    })
                                    ->columnSpan(['default' => 4, 'sm' => 4, 'md' => 1]),

                                Forms\Components\Select::make('payment_method')
                                    ->label('Metode Pembayaran')
                                    ->options([
                                        'CASH' => 'Tunai',
                                        'QRIS' => 'QRIS',
                                    ])
                                    ->default('CASH')
                                    ->required()
                                    ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                                    ->columnSpan(['default' => 8, 'sm' => 8, 'md' => 3]),

                                Forms\Components\TextInput::make('amount')
                                    ->label('Harga / Nominal')
                                    ->rupiah()
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(30000)
                                    ->required()
                                    ->live(debounce: 250)
                                    ->datalist([
                                        30000,
                                        45000,
                                        67500,
                                        70000,
                                        90000,
                                        112500,
                                        135000,
                                        157500,
                                        180000,
                                    ])
                                    ->afterStateUpdated(function (Forms\Set $set, $state) use ($pricingService) {
                                        $amt = RupiahHelper::toFloat($state);
                                        $sessions = $pricingService->calculateSessionsFromPrice($amt);
                                        $set('session_count', $sessions);
                                    })
                                    ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                                    ->columnSpan(['default' => 7, 'sm' => 7, 'md' => 3]),

                                Forms\Components\Placeholder::make('calculated_session_display')
                                    ->label('Jumlah Lembar')
                                    ->content(function (Get $get) use ($pricingService) {
                                        $amt = RupiahHelper::toFloat($get('amount') ?? 0);
                                        if ($amt <= 0 && $get('session_count')) {
                                            $sessions = (int) $get('session_count');
                                        } else {
                                            $sessions = $pricingService->calculateSessionsFromPrice($amt);
                                        }

                                        return new \Illuminate\Support\HtmlString('
                                            <div class="flex items-center h-9">
                                                <span class="inline-flex items-center gap-1 h-7 px-2 rounded-md bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 text-xs font-semibold border border-emerald-200 dark:border-emerald-800 whitespace-nowrap">
                                                    <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                                    ' . $sessions . ' Lembar
                                                </span>
                                            </div>
                                        ');
                                    })
                                    ->columnSpan(['default' => 5, 'sm' => 5, 'md' => 2]),

                                Forms\Components\Hidden::make('session_count')
                                    ->default(1)
                                    ->dehydrated(),

                                Forms\Components\TextInput::make('notes')
                                    ->label('Catatan (Opsional)')
                                    ->placeholder('Misal: cetak ulang, promo...')
                                    ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                                    ->columnSpan(['default' => 12, 'sm' => 12, 'md' => 3]),
                            ])
                            ->columns(['default' => 12, 'md' => 12])
                            ->itemLabel(function (array $state) use ($pricingService): ?string {
                                $amt = RupiahHelper::toFloat($state['amount'] ?? 30000);
                                $method = strtoupper($state['payment_method'] ?? 'CASH');
                                $methodLabel = $method === 'QRIS' ? 'QRIS' : 'Tunai';
                                $sheets = $pricingService->calculateSessionsFromPrice($amt);
                                return "{$methodLabel} · " . RupiahHelper::format($amt) . " ({$sheets} Lembar)";
                            })
                            ->collapsible()
                            ->collapseAllAction(fn (\Filament\Forms\Components\Actions\Action $action) => $action->label('Ciutkan Semua')->icon('heroicon-m-chevron-up-down'))
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('+ Tambah Sesi')
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->reorderable(false),

                        Forms\Components\TextInput::make('wedding_total_sessions')
                            ->label('Jumlah Sesi')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->required(fn (Get $get) => $isManualBranch($get))
                            ->visible(fn (Get $get) => $isManualBranch($get))
                            ->helperText('Total sesi pemotretan. Contoh: 150.')
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        Forms\Components\TextInput::make('wedding_total_sheets')
                            ->label('Jumlah Lembar')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->required(fn (Get $get) => $isManualBranch($get))
                            ->visible(fn (Get $get) => $isManualBranch($get))
                            ->helperText('Total lembar foto. Contoh: 300.')
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire))
                            ->columnSpan(['default' => 12, 'md' => 6]),
                    ]),

                Forms\Components\Section::make('Upload Evidence (Opsional)')
                    ->description('Lampirkan foto, screenshot, atau dokumen pendukung. Tidak wajib diisi.')
                    ->icon('heroicon-m-paper-clip')
                    ->visible(fn (Get $get): bool => ! $isGolioBranch($get))
                    ->schema([
                        Forms\Components\FileUpload::make('evidence_files')
                            ->label('Evidence')
                            ->multiple()
                            ->reorderable()
                            ->appendFiles()
                            ->maxFiles(10)
                            ->maxSize(5120)
                            ->disk('public')
                            ->directory('session-reports/evidence')
                            ->visibility('public')
                            ->acceptedFileTypes([
                                'image/jpeg',
                                'image/png',
                                'image/webp',
                                'image/gif',
                                'application/pdf',
                                'application/msword',
                                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            ])
                            ->downloadable()
                            ->openable()
                            ->helperText('JPG/PNG/WEBP, PDF, DOC/DOCX, XLS/XLSX. Maks 5 MB per file, maksimal 10 file.')
                            ->columnSpanFull()
                            ->disabled(fn ($record, $livewire = null) => $isLocked($record, $livewire)),
                    ]),

                Forms\Components\Section::make('Ringkasan Kalkulasi Otomatis')
                    ->description('Dihitung otomatis realtime berdasarkan harga transaksi yang diinput.')
                    ->icon('heroicon-m-calculator')
                    ->visible(fn (Get $get) => ! $isManualBranch($get) && ! $isGolioBranch($get))
                    ->schema([
                        Forms\Components\Placeholder::make('live_summary')
                            ->hiddenLabel()
                            ->columnSpanFull()
                            ->content(fn (Get $get) => view('filament.resources.session-reports.live-summary', ['get' => $get])),
                    ]),
            ]);
    }

    protected static function isCrewUser(): bool
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();

        return $user instanceof Karyawan
            && ! app(SessionWorkflowService::class)->isSupervisorOrAdmin($user);
    }

    public static function table(Table $table): Table
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();
        $isCrew = static::isCrewUser();

        return $table
            ->modifyQueryUsing(function (Builder $query) use ($user, $isCrew) {
                // If regular crew, only show reports where user is submitter OR in crews
                if ($isCrew && $user instanceof Karyawan) {
                    $query->where(function ($q) use ($user) {
                        $q->where('submitted_by', $user->karyawan_id)
                            ->orWhereHas('crews', function ($c) use ($user) {
                                $c->where('karyawan.karyawan_id', $user->karyawan_id);
                            });
                    });
                }
            })
            ->recordClasses(fn (SessionReport $record): ?string => (static::isCrewUser() && $record->isRevision())
                ? 'pm-revision-row'
                : null)
            ->columns([
                Tables\Columns\TextColumn::make('report_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('report_number')
                    ->label('No Rekap')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->color(fn (SessionReport $record): string => (static::isCrewUser() && $record->isRevision()) ? 'danger' : 'primary')
                    ->icon(fn (SessionReport $record): ?string => (static::isCrewUser() && $record->isRevision()) ? 'heroicon-m-exclamation-triangle' : null)
                    ->iconColor('danger')
                    ->description(fn (SessionReport $record): ?string => (static::isCrewUser() && $record->isRevision() && filled($record->revision_note))
                        ? 'Revisi: ' . Str::limit($record->revision_note, 60)
                        : null)
                    ->copyable(),

                Tables\Columns\TextColumn::make('crews.nama_lengkap')
                    ->label('Crew')
                    ->badge()
                    ->separator(', ')
                    ->limitList(2)
                    ->searchable(),

                Tables\Columns\TextColumn::make('cabang.nama_cabang')
                    ->label('Cabang')
                    ->badge()
                    ->color('gray')
                    ->placeholder('-')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('total_transactions')
                    ->label('Total Sesi')
                    ->formatStateUsing(fn ($state) => number_format((int) $state, 0, ',', '.') . ' sesi')
                    ->alignCenter()
                    ->badge()
                    ->color('info')
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_sessions')
                    ->label('Total Lembar')
                    ->formatStateUsing(fn ($state) => number_format((int) $state, 0, ',', '.') . ' lembar')
                    ->alignCenter()
                    ->badge()
                    ->color(fn (SessionReport $record): string => $record->needs_manual_sheet_verification ? 'warning' : 'gray')
                    ->description(fn (SessionReport $record): ?string => $record->needs_manual_sheet_verification ? 'Perlu verifikasi manual' : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_cash_amount')
                    ->label('Total Tunai')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_qris_amount')
                    ->label('Total QRIS')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('grand_total_amount')
                    ->label('Grand Total')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('bonus_amount')
                    ->label('Bonus Crew')
                    ->getStateUsing(function (SessionReport $record): string {
                        if (!$record->isNewspaperJanus()) {
                            return '-';
                        }
                        $bonus = (int) $record->bonus_amount;
                        $crewCount = $record->crews->count();
                        if ($bonus > 0) {
                            $perCrew = $crewCount > 0 ? (int) round($bonus / $crewCount) : 0;
                            return RupiahHelper::format($bonus) . ($crewCount > 0 ? ' (@ ' . RupiahHelper::format($perCrew) . ')' : '');
                        }
                        return RupiahHelper::format(0) . ' (Target > 30 sesi)';
                    })
                    ->badge()
                    ->color(function (string $state, SessionReport $record): string {
                        if ($state === '-') {
                            return 'gray';
                        }
                        return (int) $record->bonus_amount >= BranchBonusService::TOTAL_BONUS_AMOUNT ? 'success' : 'warning';
                    })
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->icon(fn (SessionReport $record): ?string => (static::isCrewUser() && $record->isRevision()) ? 'heroicon-m-exclamation-triangle' : null)
                    ->color(fn (SessionReport $record): string => $record->status_color)
                    ->formatStateUsing(fn (SessionReport $record): string => (static::isCrewUser() && $record->isRevision())
                        ? 'Perlu Revisi'
                        : $record->status_label)
                    ->extraAttributes(fn (SessionReport $record): array => (static::isCrewUser() && $record->isRevision())
                        ? ['class' => 'pm-revision-status-badge']
                        : [])
                    ->tooltip(fn (SessionReport $record): ?string => $record->isRevision() && filled($record->revision_note)
                        ? 'Catatan Supervisor: ' . $record->revision_note
                        : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('input_deadline')
                    ->label('Batas Input')
                    ->visible($isCrew)
                    ->badge()
                    ->state(fn (SessionReport $record): string => $record->isRevision()
                        ? 'Dikecualikan'
                        : ($record->isPastInputDeadline() ? 'Ditutup' : 'Terbuka'))
                    ->color(fn (SessionReport $record): string => $record->isRevision()
                        ? 'warning'
                        : ($record->isPastInputDeadline() ? 'danger' : 'success'))
                    ->description(fn (SessionReport $record): string => $record->isRevision()
                        ? 'Revisi: batas H+2 tidak berlaku sampai dikirim ulang'
                        : 's/d ' . ($record->inputDeadlineDescription() ?? '-'))
                    ->tooltip('Batas input, edit, dan hapus rekap untuk role Karyawan'),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Last Updated')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('report_date', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('cabang_id')
                    ->label('Cabang')
                    ->options(\App\Models\Cabang::pluck('nama_cabang', 'cabang_id')),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        SessionReport::STATUS_DRAFT => 'Draft',
                        SessionReport::STATUS_WAITING_APPROVAL => 'Waiting Approval',
                        SessionReport::STATUS_REVISION => 'Revision',
                        SessionReport::STATUS_APPROVED => 'Approved',
                    ]),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->button()
                    ->size('xs')
                    ->icon('heroicon-m-pencil-square')
                    ->color(fn (SessionReport $record): string => $record->isRevision() ? 'primary' : 'gray')
                    ->visible(fn (SessionReport $record) => in_array($record->status, [SessionReport::STATUS_DRAFT, SessionReport::STATUS_REVISION])
                        && ! app(SessionWorkflowService::class)->isInputClosedForReport(Auth::user(), $record)),

                Tables\Actions\Action::make('submit_rekap')
                    ->label(fn (SessionReport $record) => $record->status === SessionReport::STATUS_REVISION ? 'Submit Ulang' : 'Submit')
                    ->button()
                    ->size('xs')
                    ->icon('heroicon-m-paper-airplane')
                    ->color('warning')
                    ->visible(fn (SessionReport $record) => in_array($record->status, [SessionReport::STATUS_DRAFT, SessionReport::STATUS_REVISION])
                        && ! app(SessionWorkflowService::class)->isInputClosedForReport(Auth::user(), $record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (SessionReport $record) => $record->status === SessionReport::STATUS_REVISION ? 'Submit Ulang Rekap Sesi?' : 'Submit Rekap Sesi?')
                    ->modalDescription('Rekap sesi akan dikirimkan ke Supervisor untuk diperiksa. Pastikan semua data transaksi sudah benar.')
                    ->modalSubmitActionLabel('Ya, Submit')
                    ->action(function (SessionReport $record, $livewire): void {
                        try {
                            app(SessionWorkflowService::class)->submit($record, Auth::user());

                            $livewire->dispatch('databaseNotificationsSent');
                            $livewire->dispatch('session-report-revision-updated');

                            Notification::make()
                                ->title('Rekap sesi berhasil dikirim dan menunggu approval Supervisor.')
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Gagal mengirim rekap')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\Action::make('review_detail')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('secondary')
                    ->modalHeading(fn (SessionReport $record) => 'Detail Rekap Sesi #' . $record->report_number)
                    ->modalWidth('4xl')
                    ->modalContent(fn (SessionReport $record) => view('filament.resources.session-reports.review-modal', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Tables\Actions\DeleteAction::make()
                    ->visible(fn (SessionReport $record) => ($record->status === SessionReport::STATUS_DRAFT || (bool) Auth::user()?->isSuperAdmin())
                        && !app(SessionWorkflowService::class)->isInputClosed(Auth::user(), $record->report_date)),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => (bool) Auth::user()?->isSuperAdmin()),
                ]),
            ]);
    }

    public static function isExpressSelfRun(Get|string|null $cabang): bool
    {
        $cabangId = $cabang instanceof Get ? $cabang('cabang_id') : $cabang;
        if (! $cabangId) return false;
        $c = \App\Models\Cabang::find($cabangId);
        $name = strtolower($c?->nama_cabang ?? '');
        return str_contains($name, 'express self run') || str_contains($name, 'self run');
    }

    public static function isExpressSewa(Get|string|null $cabang): bool
    {
        $cabangId = $cabang instanceof Get ? $cabang('cabang_id') : $cabang;
        if (! $cabangId) return false;
        $c = \App\Models\Cabang::find($cabangId);
        $name = strtolower($c?->nama_cabang ?? '');
        return str_contains($name, 'express sewa');
    }

    public static function isExpressSharingProfit(Get|string|null $cabang): bool
    {
        $cabangId = $cabang instanceof Get ? $cabang('cabang_id') : $cabang;
        if (! $cabangId) return false;
        $c = \App\Models\Cabang::find($cabangId);
        $name = strtolower($c?->nama_cabang ?? '');
        return str_contains($name, 'express sharing profit') || str_contains($name, 'sharing profit');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSessionReports::route('/'),
            'create' => Pages\CreateSessionReport::route('/create'),
            'edit' => Pages\EditSessionReport::route('/{record}/edit'),
            'view' => Pages\ViewSessionReport::route('/{record}'),
        ];
    }
}
