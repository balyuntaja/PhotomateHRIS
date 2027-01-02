<?php

namespace App\Filament\Pages;

use App\Filament\Forms\Components\EvidenceUpload;
use App\Filament\Resources\FinancialTransactionResource;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Services\ManualFinancialTransactionService;
use App\Utils\RupiahHelper;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Pages\Page;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class KeuanganInputTransaksi extends Page implements HasForms
{
    use InteractsWithFormActions;
    use InteractsWithForms;
    use WithFileUploads;

    public const MODE_SINGLE = 'single';

    public const MODE_BULK = 'bulk';

    protected static ?string $navigationIcon = 'heroicon-o-plus-circle';

    protected static ?string $navigationLabel = 'Input Transaksi';

    protected static ?string $navigationGroup = 'Keuangan';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Input Transaksi';

    protected static ?string $slug = 'keuangan-input-transaksi';

    protected static string $view = 'filament.pages.keuangan-input-transaksi';

    /**
     * Mode aktif halaman: Input Satuan ('single') atau Input Massal ('bulk').
     */
    public string $mode = self::MODE_SINGLE;

    /**
     * State form Input Satuan.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Akun default untuk mode Input Massal.
     */
    public ?int $bulkAccountId = null;

    /**
     * Jenis transaksi default ketika menambah baris baru di Input Massal.
     */
    public string $bulkDefaultTransactionType = FinancialTransaction::TYPE_INCOME;

    /**
     * Baris transaksi pada tabel Input Massal.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $bulkRows = [];

    /**
     * Upload bukti transaksi sementara pada Input Massal, di-key dengan UUID/ULID baris.
     *
     * @var array<string, mixed>
     */
    public array $bulkUploads = [];

    /**
     * Pesan error validasi header Input Massal.
     *
     * @var array<string, string>
     */
    public array $bulkHeaderErrors = [];

    /**
     * Pesan error validasi per baris Input Massal.
     *
     * @var array<int, array<string, string>>
     */
    public array $bulkRowErrors = [];

    /**
     * Kontrol visibilitas modal ringkasan pra-simpan Input Massal.
     */
    public bool $showBulkConfirmModal = false;

    /**
     * Ringkasan batch yang sudah lolos validasi sebelum disimpan permanen.
     *
     * @var array<string, mixed>
     */
    public array $bulkPreviewSummary = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user?->isSuperAdmin() || ($user?->can('create_keuangan_transaction') ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill($this->defaultFormState());

        $this->bulkRows = [$this->makeBlankBulkRow()];
    }

    public function getSubheading(): ?string
    {
        return 'Catat transaksi keuangan dengan cepat dan sederhana.';
    }

    public function switchMode(string $mode): void
    {
        if (! in_array($mode, [self::MODE_SINGLE, self::MODE_BULK], true) || $mode === $this->mode) {
            return;
        }

        if ($mode === self::MODE_BULK) {
            if ($this->bulkAccountId === null && filled($this->data['account_id'] ?? null)) {
                $this->bulkAccountId = (int) $this->data['account_id'];
            }

            $inheritedSingleDate = null;
            if (filled($this->data['transaction_date'] ?? null)) {
                $parsedSingleDate = app(ManualFinancialTransactionService::class)
                    ->parseDateValue($this->data['transaction_date']);
                $inheritedSingleDate = $parsedSingleDate?->toDateString();
            }

            if ($this->bulkRows === []) {
                $this->bulkRows = [$this->makeBlankBulkRow(null, $inheritedSingleDate)];
            } elseif (
                $inheritedSingleDate !== null
                && count($this->bulkRows) === 1
                && $this->isBulkRowPristine($this->bulkRows[0])
                && (blank($this->bulkRows[0]['transaction_date'] ?? null) || $this->bulkRows[0]['transaction_date'] === now()->toDateString())
            ) {
                $this->bulkRows[0]['transaction_date'] = $inheritedSingleDate;
            }
        } else {
            if (blank($this->data['account_id'] ?? null) && $this->bulkAccountId !== null) {
                $this->data['account_id'] = $this->bulkAccountId;
            }
        }

        $this->showBulkConfirmModal = false;
        $this->mode = $mode;
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Transaksi Baru')
                    ->description('Periode otomatis mengikuti tanggal transaksi. Akun, tanggal, dan jenis transaksi tetap tersimpan setelah transaksi berhasil disimpan agar input berikutnya lebih cepat.')
                    ->schema([
                        Forms\Components\ToggleButtons::make('account_id')
                            ->label('Akun')
                            ->options(fn (): array => FinancialAccount::query()
                                ->active()
                                ->orderBy('sort_order')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->icons(fn (): array => FinancialAccount::query()
                                ->active()
                                ->pluck('id')
                                ->mapWithKeys(fn ($id): array => [$id => 'heroicon-o-building-storefront'])
                                ->all())
                            ->colors(fn (): array => FinancialAccount::query()
                                ->active()
                                ->pluck('id')
                                ->mapWithKeys(fn ($id): array => [$id => 'primary'])
                                ->all())
                            ->inline()
                            ->required()
                            ->exists('financial_accounts', 'id')
                            ->columnSpanFull()
                            ->extraAttributes(['class' => 'pm-segmented-toggle'])
                            ->validationMessages([
                                'required' => 'Akun wajib dipilih.',
                                'exists' => 'Akun tidak valid.',
                            ]),

                        Forms\Components\DatePicker::make('transaction_date')
                            ->label('Tanggal Transaksi')
                            ->default(now())
                            ->required()
                            ->live()
                            ->helperText(fn (Get $get): string => 'Periode laporan otomatis: '.$this->resolveAutoPeriodLabel($get('transaction_date')))
                            ->validationMessages(['required' => 'Tanggal transaksi wajib diisi.'])
                            ->columnSpanFull(),

                        Forms\Components\ToggleButtons::make('transaction_type')
                            ->label('Jenis Transaksi')
                            ->options(FinancialTransaction::TYPE_LABELS)
                            ->colors([
                                FinancialTransaction::TYPE_INCOME => 'success',
                                FinancialTransaction::TYPE_EXPENSE => 'danger',
                            ])
                            ->icons([
                                FinancialTransaction::TYPE_INCOME => 'heroicon-o-arrow-down-circle',
                                FinancialTransaction::TYPE_EXPENSE => 'heroicon-o-arrow-up-circle',
                            ])
                            ->inline()
                            ->default(FinancialTransaction::TYPE_INCOME)
                            ->required()
                            ->in(array_keys(FinancialTransaction::TYPE_LABELS))
                            ->live()
                            ->extraAttributes(['class' => 'pm-segmented-toggle'])
                            ->afterStateUpdated(function (Set $set): void {
                                $set('parent_category_id', null);
                                $set('category_id', null);
                            })
                            ->validationMessages(['in' => 'Jenis transaksi tidak valid.']),

                        FinancialTransactionResource::parentCategoryInput(),

                        FinancialTransactionResource::categoryInput(),

                        FinancialTransactionResource::amountInput(),

                        Forms\Components\Select::make('party_id')
                            ->label(fn (Get $get): string => $get('transaction_type') === FinancialTransaction::TYPE_INCOME
                                ? 'Diterima Oleh'
                                : 'Dibayarkan Oleh')
                            ->options(fn (): array => FinancialParty::query()
                                ->active()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->required()
                            ->exists('financial_parties', 'id')
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')
                                    ->label('Nama Pihak')
                                    ->required()
                                    ->maxLength(100)
                                    ->validationMessages(['required' => 'Nama pihak wajib diisi.']),

                                Forms\Components\Select::make('type')
                                    ->label('Tipe')
                                    ->options(FinancialParty::TYPE_LABELS)
                                    ->default(FinancialParty::TYPE_OTHER)
                                    ->selectablePlaceholder(false)
                                    ->required(),
                            ])
                            ->createOptionModalHeading('Tambah Pihak')
                            ->createOptionUsing(fn (array $data): int => FinancialParty::create($data)->getKey())
                            ->validationMessages(['required' => 'Pihak pembayar/penerima wajib dipilih.']),

                        Forms\Components\ToggleButtons::make('payment_status')
                            ->label('Status Pembayaran')
                            ->options(FinancialTransaction::PAYMENT_STATUS_LABELS)
                            ->colors([
                                FinancialTransaction::PAYMENT_STATUS_LUNAS => 'success',
                                FinancialTransaction::PAYMENT_STATUS_UTANG => 'orange',
                            ])
                            ->icons([
                                FinancialTransaction::PAYMENT_STATUS_LUNAS => 'heroicon-o-check-circle',
                                FinancialTransaction::PAYMENT_STATUS_UTANG => 'heroicon-o-clock',
                            ])
                            ->inline()
                            ->default(FinancialTransaction::PAYMENT_STATUS_LUNAS)
                            ->required()
                            ->in(array_keys(FinancialTransaction::PAYMENT_STATUS_LABELS))
                            ->live()
                            ->extraAttributes(['class' => 'pm-segmented-toggle'])
                            ->afterStateUpdated(function (Set $set, ?string $state): void {
                                if ($state === FinancialTransaction::PAYMENT_STATUS_UTANG) {
                                    return;
                                }

                                $set('due_date', null);
                                $set('counterparty', null);
                            })
                            ->columnSpanFull(),

                        Forms\Components\DatePicker::make('due_date')
                            ->label('Jatuh Tempo')
                            ->visible(fn (Get $get): bool => $get('payment_status') === FinancialTransaction::PAYMENT_STATUS_UTANG)
                            ->required(fn (Get $get): bool => $get('payment_status') === FinancialTransaction::PAYMENT_STATUS_UTANG)
                            ->validationMessages(['required' => 'Jatuh tempo wajib diisi untuk transaksi utang.']),

                        Forms\Components\TextInput::make('counterparty')
                            ->label('Pihak / Kepada')
                            ->placeholder('Contoh: Supplier ABC')
                            ->maxLength(150)
                            ->visible(fn (Get $get): bool => $get('payment_status') === FinancialTransaction::PAYMENT_STATUS_UTANG)
                            ->required(fn (Get $get): bool => $get('payment_status') === FinancialTransaction::PAYMENT_STATUS_UTANG)
                            ->validationMessages(['required' => 'Pihak/kepada wajib diisi untuk transaksi utang.']),

                        Forms\Components\Textarea::make('description')
                            ->label('Deskripsi')
                            ->maxLength(500)
                            ->rows(2)
                            ->placeholder('Contoh: Pembelian tinta printer Janus')
                            ->helperText('Opsional.')
                            ->columnSpanFull(),

                        Forms\Components\Hidden::make('evidence_path'),

                        EvidenceUpload::make('evidence_upload')
                            ->storedPath(fn (Get $get): ?string => $get('evidence_path')),
                    ])
                    ->columns([
                        'default' => 1,
                        'md' => 2,
                    ]),
            ])
            ->statePath('data');
    }

    public function simpan(): void
    {
        Gate::authorize('create', FinancialTransaction::class);

        $data = $this->form->getState();

        $upload = $data['evidence_upload'] ?? null;
        unset($data['evidence_upload']);

        if (filled($upload)) {
            $data['evidence_path'] = is_array($upload) ? reset($upload) : $upload;
        }

        try {
            $transaction = app(ManualFinancialTransactionService::class)->createSingle($data, Auth::user());
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Transaksi gagal disimpan. Silakan coba lagi.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Transaksi berhasil disimpan.')
            ->body($transaction->type_label.' '.$transaction->formatted_amount.' · '.$transaction->category_label)
            ->success()
            ->send();

        // Akun, tanggal transaksi (penentu periode), dan jenis transaksi dipertahankan untuk input berikutnya.
        $this->form->fill($this->defaultFormState([
            'account_id' => $transaction->account_id,
            'transaction_date' => $transaction->transaction_date?->toDateString() ?? now()->toDateString(),
            'transaction_type' => $transaction->transaction_type,
        ]));

        $this->dispatch('evidence-upload-reset');
    }

    public function addBulkRow(int $count = 1, ?int $afterIndex = null): void
    {
        $count = max(1, min(50, $count));
        $this->showBulkConfirmModal = false;

        $inheritedType = $this->bulkDefaultTransactionType;
        $inheritedDate = now()->toDateString();
        if ($afterIndex !== null && isset($this->bulkRows[$afterIndex])) {
            if (isset($this->bulkRows[$afterIndex]['transaction_type'])) {
                $inheritedType = (string) $this->bulkRows[$afterIndex]['transaction_type'];
            }
            if (filled($this->bulkRows[$afterIndex]['transaction_date'] ?? null)) {
                $inheritedDate = (string) $this->bulkRows[$afterIndex]['transaction_date'];
            }
        } elseif ($this->bulkRows !== []) {
            $lastRow = end($this->bulkRows);
            if (is_array($lastRow)) {
                if (isset($lastRow['transaction_type'])) {
                    $inheritedType = (string) $lastRow['transaction_type'];
                }
                if (filled($lastRow['transaction_date'] ?? null)) {
                    $inheritedDate = (string) $lastRow['transaction_date'];
                }
            }
        }

        $newRows = [];
        for ($i = 0; $i < $count; $i++) {
            $newRows[] = $this->makeBlankBulkRow($inheritedType, $inheritedDate);
        }

        $firstNewKey = $newRows[0]['key'];

        if ($afterIndex !== null && isset($this->bulkRows[$afterIndex])) {
            $errorMapByKey = $this->mapErrorsByRowKey();
            array_splice($this->bulkRows, $afterIndex + 1, 0, $newRows);
            $this->bulkRows = array_values($this->bulkRows);
            $this->restoreErrorsFromRowKeyMap($errorMapByKey);
        } else {
            foreach ($newRows as $newRow) {
                $this->bulkRows[] = $newRow;
            }
            $this->bulkRows = array_values($this->bulkRows);
        }

        unset($this->bulkHeaderErrors['rows']);
        $this->dispatch('bulk-row-added', rowKey: $firstNewKey);
    }

    public function duplicateBulkRow(int $index): void
    {
        if (! isset($this->bulkRows[$index])) {
            return;
        }

        $this->showBulkConfirmModal = false;
        $source = $this->bulkRows[$index];

        $copy = [
            'key' => (string) Str::ulid(),
            'transaction_date' => $source['transaction_date'] ?? null,
            'transaction_type' => $source['transaction_type'] ?? $this->bulkDefaultTransactionType,
            'parent_category_id' => $source['parent_category_id'] ?? null,
            'category_id' => $source['category_id'] ?? null,
            'amount' => $source['amount'] ?? null,
            'party_id' => $source['party_id'] ?? null,
            'payment_status' => $source['payment_status'] ?? FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'due_date' => ($source['payment_status'] ?? null) === FinancialTransaction::PAYMENT_STATUS_UTANG
                ? ($source['due_date'] ?? null)
                : null,
            'counterparty' => ($source['payment_status'] ?? null) === FinancialTransaction::PAYMENT_STATUS_UTANG
                ? ($source['counterparty'] ?? null)
                : null,
            'description' => $source['description'] ?? null,
        ];

        $errorMapByKey = $this->mapErrorsByRowKey();
        array_splice($this->bulkRows, $index + 1, 0, [$copy]);
        $this->bulkRows = array_values($this->bulkRows);
        $this->restoreErrorsFromRowKeyMap($errorMapByKey);

        $this->dispatch('bulk-row-added', rowKey: $copy['key']);
    }

    public function removeBulkRow(int $index): void
    {
        if (! isset($this->bulkRows[$index])) {
            return;
        }

        $this->showBulkConfirmModal = false;
        $removedKey = (string) ($this->bulkRows[$index]['key'] ?? '');

        if ($removedKey !== '') {
            unset($this->bulkUploads[$removedKey]);
        }

        $errorMapByKey = $this->mapErrorsByRowKey();
        if ($removedKey !== '') {
            unset($errorMapByKey[$removedKey]);
        }

        unset($this->bulkRows[$index]);
        $this->bulkRows = array_values($this->bulkRows);

        if ($this->bulkRows === []) {
            $this->bulkRows = [$this->makeBlankBulkRow($this->bulkDefaultTransactionType)];
        }

        $this->restoreErrorsFromRowKeyMap($errorMapByKey);
    }

    public function removeBulkUpload(string $rowKey): void
    {
        unset($this->bulkUploads[$rowKey]);
        $this->resetValidation("bulkUploads.{$rowKey}");

        foreach ($this->bulkRows as $index => $row) {
            if (($row['key'] ?? null) === $rowKey) {
                unset($this->bulkRowErrors[$index]['evidence_upload']);
                if (isset($this->bulkRowErrors[$index]) && $this->bulkRowErrors[$index] === []) {
                    unset($this->bulkRowErrors[$index]);
                }
                break;
            }
        }
    }

    public function updatedBulkAccountId(): void
    {
        unset($this->bulkHeaderErrors['account_id']);
        $this->showBulkConfirmModal = false;
    }

    public function updatedBulkDefaultTransactionType(string $value): void
    {
        if (! array_key_exists($value, FinancialTransaction::TYPE_LABELS)) {
            $this->bulkDefaultTransactionType = FinancialTransaction::TYPE_INCOME;

            return;
        }

        if (count($this->bulkRows) === 1 && $this->isBulkRowPristine($this->bulkRows[0])) {
            $this->bulkRows[0]['transaction_type'] = $value;
        }
    }

    public function updatedBulkRows(mixed $value, ?string $name): void
    {
        $this->showBulkConfirmModal = false;

        if (! filled($name)) {
            return;
        }

        [$rowIndexRaw, $field] = array_pad(explode('.', $name, 2), 2, null);
        if (! is_numeric($rowIndexRaw) || $field === null) {
            return;
        }

        $rowIndex = (int) $rowIndexRaw;
        if (! isset($this->bulkRows[$rowIndex])) {
            return;
        }

        unset($this->bulkRowErrors[$rowIndex][$field]);
        if (isset($this->bulkRowErrors[$rowIndex]) && $this->bulkRowErrors[$rowIndex] === []) {
            unset($this->bulkRowErrors[$rowIndex]);
        }

        if ($field === 'transaction_type') {
            $this->bulkRows[$rowIndex]['category_id'] = null;
            unset($this->bulkRowErrors[$rowIndex]['category_id']);
        } elseif ($field === 'parent_category_id') {
            $this->bulkRows[$rowIndex]['category_id'] = null;
            unset($this->bulkRowErrors[$rowIndex]['category_id']);
        } elseif ($field === 'payment_status' && $value !== FinancialTransaction::PAYMENT_STATUS_UTANG) {
            $this->bulkRows[$rowIndex]['due_date'] = null;
            $this->bulkRows[$rowIndex]['counterparty'] = null;
            unset($this->bulkRowErrors[$rowIndex]['due_date'], $this->bulkRowErrors[$rowIndex]['counterparty']);
        }

        if (isset($this->bulkRowErrors[$rowIndex]) && $this->bulkRowErrors[$rowIndex] === []) {
            unset($this->bulkRowErrors[$rowIndex]);
        }
    }

    public function updatedBulkUploads(mixed $value, ?string $name): void
    {
        if (! filled($name)) {
            return;
        }

        $rowKey = explode('.', $name)[0];
        $rowIndex = $this->findBulkRowIndexByKey($rowKey);

        $validator = Validator::make(
            ['file' => $this->bulkUploads[$rowKey] ?? null],
            ['file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']],
            [
                'file.file' => 'Bukti harus berupa berkas yang valid.',
                'file.mimes' => 'Format bukti harus JPG, PNG, WEBP, atau PDF.',
                'file.max' => 'Ukuran bukti maksimal 5MB.',
            ],
        );

        if ($validator->fails()) {
            unset($this->bulkUploads[$rowKey]);
            if ($rowIndex !== null) {
                $this->bulkRowErrors[$rowIndex]['evidence_upload'] = $validator->errors()->first('file');
            }

            return;
        }

        if ($rowIndex !== null) {
            unset($this->bulkRowErrors[$rowIndex]['evidence_upload']);
            if (isset($this->bulkRowErrors[$rowIndex]) && $this->bulkRowErrors[$rowIndex] === []) {
                unset($this->bulkRowErrors[$rowIndex]);
            }
        }
    }

    public function createBulkPartyAction(): Action
    {
        return Action::make('createBulkParty')
            ->label('Tambah Pihak')
            ->modalHeading('Tambah Pihak')
            ->modalSubmitActionLabel('Simpan Pihak')
            ->modalWidth('md')
            ->form([
                Forms\Components\TextInput::make('name')
                    ->label('Nama Pihak')
                    ->required()
                    ->maxLength(100)
                    ->validationMessages(['required' => 'Nama pihak wajib diisi.']),

                Forms\Components\Select::make('type')
                    ->label('Tipe')
                    ->options(FinancialParty::TYPE_LABELS)
                    ->default(FinancialParty::TYPE_OTHER)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                Gate::authorize('create', FinancialTransaction::class);

                $party = FinancialParty::create($data);
                unset($this->parties);

                $rowIndex = $arguments['rowIndex'] ?? null;
                if (is_numeric($rowIndex) && isset($this->bulkRows[(int) $rowIndex])) {
                    $idx = (int) $rowIndex;
                    $this->bulkRows[$idx]['party_id'] = $party->getKey();
                    unset($this->bulkRowErrors[$idx]['party_id']);
                    if (isset($this->bulkRowErrors[$idx]) && $this->bulkRowErrors[$idx] === []) {
                        unset($this->bulkRowErrors[$idx]);
                    }
                }

                Notification::make()
                    ->title('Pihak baru ditambahkan.')
                    ->body($party->name)
                    ->success()
                    ->send();
            });
    }

    public function prepareBulkSave(): void
    {
        Gate::authorize('create', FinancialTransaction::class);

        $validation = $this->runFullBulkValidation();
        $this->bulkHeaderErrors = $validation['header_errors'];
        $this->bulkRowErrors = $validation['row_errors'];

        if (! $validation['valid']) {
            $this->showBulkConfirmModal = false;

            $errorRowCount = count($this->bulkRowErrors);
            $body = $errorRowCount > 0
                ? "{$errorRowCount} baris masih memiliki isian yang belum lengkap atau tidak valid."
                : ($this->bulkHeaderErrors['account_id']
                    ?? $this->bulkHeaderErrors['rows']
                    ?? 'Lengkapi Pengaturan Batch terlebih dahulu.');

            Notification::make()
                ->title('Periksa kembali isian Input Massal.')
                ->body($body)
                ->danger()
                ->send();

            return;
        }

        $attachmentsCount = 0;
        foreach ($this->bulkRows as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key !== '' && isset($this->bulkUploads[$key]) && $this->bulkUploads[$key] !== null) {
                $attachmentsCount++;
            }
        }

        $this->bulkPreviewSummary = [
            ...$validation['summary'],
            'attachments_count' => $attachmentsCount,
        ];
        $this->showBulkConfirmModal = true;
    }

    public function cancelBulkConfirm(): void
    {
        $this->showBulkConfirmModal = false;
    }

    public function simpanMassal(): void
    {
        Gate::authorize('create', FinancialTransaction::class);

        $validation = $this->runFullBulkValidation();
        $this->bulkHeaderErrors = $validation['header_errors'];
        $this->bulkRowErrors = $validation['row_errors'];

        if (! $validation['valid']) {
            $this->showBulkConfirmModal = false;

            Notification::make()
                ->title('Periksa kembali isian Input Massal.')
                ->body('Beberapa data berubah dan belum valid. Periksa baris yang ditandai merah.')
                ->danger()
                ->send();

            return;
        }

        $rowsToSave = $this->bulkRows;
        $newlyStoredPaths = [];

        try {
            foreach ($rowsToSave as $index => $row) {
                $rowKey = (string) ($row['key'] ?? '');
                $upload = $rowKey !== '' ? ($this->bulkUploads[$rowKey] ?? null) : null;

                if ($upload instanceof TemporaryUploadedFile || $upload instanceof UploadedFile) {
                    $storedPath = $upload->store('keuangan/evidence', 'public');
                    if (is_string($storedPath) && $storedPath !== '') {
                        $rowsToSave[$index]['evidence_path'] = $storedPath;
                        $newlyStoredPaths[] = $storedPath;
                    }
                }
            }

            $created = app(ManualFinancialTransactionService::class)->createBatch(
                $this->bulkAccountId,
                $rowsToSave,
                Auth::user(),
            );
        } catch (\Throwable $exception) {
            if ($newlyStoredPaths !== []) {
                Storage::disk('public')->delete($newlyStoredPaths);
            }

            report($exception);
            $this->showBulkConfirmModal = false;

            Notification::make()
                ->title('Penyimpanan massal gagal. Tidak ada transaksi yang disimpan.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $summary = $validation['summary'];
        Notification::make()
            ->title("{$created->count()} transaksi berhasil disimpan.")
            ->body(sprintf(
                '%s · %s · Pemasukan %s · Pengeluaran %s',
                $summary['account_name'],
                $summary['period_label'],
                RupiahHelper::format($summary['income_total']),
                RupiahHelper::format($summary['expense_total']),
            ))
            ->success()
            ->send();

        $lastSavedRow = end($this->bulkRows);
        $nextDefaultDate = is_array($lastSavedRow) && filled($lastSavedRow['transaction_date'] ?? null)
            ? (string) $lastSavedRow['transaction_date']
            : now()->toDateString();

        // Pertahankan Akun, Tanggal baris terakhir, dan Jenis default setelah batch berhasil disimpan.
        $this->bulkRows = [$this->makeBlankBulkRow($this->bulkDefaultTransactionType, $nextDefaultDate)];
        $this->bulkUploads = [];
        $this->bulkHeaderErrors = [];
        $this->bulkRowErrors = [];
        $this->showBulkConfirmModal = false;
        $this->bulkPreviewSummary = [];
    }

    /**
     * Daftar akun aktif terurut untuk mode Input Massal.
     *
     * @return Collection<int, FinancialAccount>
     */
    #[Computed]
    public function accounts(): Collection
    {
        return FinancialAccount::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Daftar kategori utama aktif (berlaku lintas jenis transaksi).
     *
     * @return Collection<int, FinancialParentCategory>
     */
    #[Computed]
    public function parentCategories(): Collection
    {
        return FinancialParentCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Pemetaan sub kategori aktif berdasarkan [transaction_type][parent_category_id][id => name].
     *
     * @return array<string, array<int, array<int, string>>>
     */
    #[Computed]
    public function subCategoriesByTypeAndParent(): array
    {
        $map = [
            FinancialTransaction::TYPE_INCOME => [],
            FinancialTransaction::TYPE_EXPENSE => [],
        ];

        $categories = FinancialCategory::query()
            ->where('is_active', true)
            ->whereNotNull('parent_category_id')
            ->orderBy('name')
            ->get(['id', 'parent_category_id', 'transaction_type', 'name']);

        foreach ($categories as $category) {
            $type = (string) $category->transaction_type;
            $parentId = (int) $category->parent_category_id;
            $map[$type][$parentId][(int) $category->id] = (string) $category->name;
        }

        return $map;
    }

    /**
     * Daftar pihak penerima/pembayar aktif untuk mode Input Massal.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function parties(): array
    {
        return FinancialParty::query()
            ->active()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Statistik real-time dan indikator kelengkapan baris untuk tabel Input Massal.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function bulkStats(): array
    {
        $incomeTotal = 0;
        $incomeCount = 0;
        $expenseTotal = 0;
        $expenseCount = 0;
        $readyCount = 0;
        $incompleteCount = 0;
        $errorCount = 0;
        $utangCount = 0;
        $rowStatuses = [];
        $rowMissingFields = [];
        $rowPeriods = [];
        $uniquePeriods = [];
        $service = app(ManualFinancialTransactionService::class);

        foreach ($this->bulkRows as $index => $row) {
            $type = (string) ($row['transaction_type'] ?? '');
            $amount = RupiahHelper::toInt($row['amount'] ?? 0);

            if ($type === FinancialTransaction::TYPE_INCOME) {
                $incomeCount++;
                $incomeTotal += max(0, $amount);
            } elseif ($type === FinancialTransaction::TYPE_EXPENSE) {
                $expenseCount++;
                $expenseTotal += max(0, $amount);
            }

            if (($row['payment_status'] ?? null) === FinancialTransaction::PAYMENT_STATUS_UTANG) {
                $utangCount++;
            }

            $parsedDate = $service->parseDateValue($row['transaction_date'] ?? null);
            if ($parsedDate) {
                $period = $service->derivePeriodFromDate($parsedDate);
                $rowPeriods[$index] = $period['label'];
                $uniquePeriods[$parsedDate->format('Y-m')] = $period['label'];
            } else {
                $rowPeriods[$index] = '-';
            }

            $missing = $this->detectMissingFields($row);
            $rowMissingFields[$index] = $missing;

            if (! empty($this->bulkRowErrors[$index])) {
                $rowStatuses[$index] = 'error';
                $errorCount++;
            } elseif ($missing === []) {
                $rowStatuses[$index] = 'ready';
                $readyCount++;
            } else {
                $rowStatuses[$index] = 'incomplete';
                $incompleteCount++;
            }
        }

        ksort($uniquePeriods);
        $periodLabels = array_values($uniquePeriods);
        $periodSummaryLabel = match (true) {
            $periodLabels === [] => '-',
            count($periodLabels) <= 2 => implode(', ', $periodLabels),
            default => count($periodLabels).' periode ('.$periodLabels[0].' – '.end($periodLabels).')',
        };

        return [
            'total_rows' => count($this->bulkRows),
            'ready_count' => $readyCount,
            'incomplete_count' => $incompleteCount,
            'error_count' => $errorCount,
            'income_count' => $incomeCount,
            'income_total' => $incomeTotal,
            'expense_count' => $expenseCount,
            'expense_total' => $expenseTotal,
            'net_total' => $incomeTotal - $expenseTotal,
            'utang_count' => $utangCount,
            'row_statuses' => $rowStatuses,
            'row_missing_fields' => $rowMissingFields,
            'row_periods' => $rowPeriods,
            'period_labels' => $periodLabels,
            'period_summary_label' => $periodSummaryLabel,
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('simpan')
                ->label('Simpan Transaksi')
                ->icon('heroicon-o-check')
                ->submit('simpan'),
        ];
    }

    /**
     * @param  array<string, mixed>  $keep  Nilai yang dipertahankan dari input sebelumnya.
     * @return array<string, mixed>
     */
    protected function defaultFormState(array $keep = []): array
    {
        return [
            'account_id' => null,
            'transaction_date' => now()->toDateString(),
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'parent_category_id' => null,
            'category_id' => null,
            'amount' => null,
            'party_id' => null,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'due_date' => null,
            'counterparty' => null,
            'description' => null,
            'evidence_path' => null,
            'evidence_upload' => null,
            ...$keep,
        ];
    }

    /**
     * Bangun template baris kosong untuk tabel Input Massal.
     *
     * @return array<string, mixed>
     */
    protected function makeBlankBulkRow(?string $transactionType = null, ?string $transactionDate = null): array
    {
        $resolvedType = array_key_exists((string) $transactionType, FinancialTransaction::TYPE_LABELS)
            ? (string) $transactionType
            : $this->bulkDefaultTransactionType;

        $resolvedDate = filled($transactionDate)
            ? (string) $transactionDate
            : now()->toDateString();

        return [
            'key' => (string) Str::ulid(),
            'transaction_date' => $resolvedDate,
            'transaction_type' => $resolvedType,
            'parent_category_id' => null,
            'category_id' => null,
            'amount' => null,
            'party_id' => null,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'due_date' => null,
            'counterparty' => null,
            'description' => null,
        ];
    }

    /**
     * Jalankan validasi lengkap (domain + berkas bukti) sebelum preview atau simpan batch.
     *
     * @return array<string, mixed>
     */
    protected function runFullBulkValidation(): array
    {
        $validation = app(ManualFinancialTransactionService::class)->validateBatch(
            $this->bulkAccountId,
            $this->bulkRows,
        );

        foreach ($this->bulkRows as $index => $row) {
            $rowKey = (string) ($row['key'] ?? '');
            if ($rowKey === '' || ! isset($this->bulkUploads[$rowKey]) || $this->bulkUploads[$rowKey] === null) {
                continue;
            }

            $fileValidator = Validator::make(
                ['file' => $this->bulkUploads[$rowKey]],
                ['file' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']],
                [
                    'file.file' => 'Bukti harus berupa berkas yang valid.',
                    'file.mimes' => 'Format bukti harus JPG, PNG, WEBP, atau PDF.',
                    'file.max' => 'Ukuran bukti maksimal 5MB.',
                ],
            );

            if ($fileValidator->fails()) {
                $validation['row_errors'][$index]['evidence_upload'] = $fileValidator->errors()->first('file');
                $validation['valid'] = false;
            }
        }

        return $validation;
    }

    protected function resolveAutoPeriodLabel(mixed $transactionDate): string
    {
        $service = app(ManualFinancialTransactionService::class);
        $parsed = $service->parseDateValue($transactionDate);
        if (! $parsed) {
            return '-';
        }

        return $service->derivePeriodFromDate($parsed)['label'];
    }

    /**
     * Deteksi field wajib yang masih kosong untuk indikator kesiapan baris.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    protected function detectMissingFields(array $row): array
    {
        $missing = [];

        if (blank($row['transaction_date'] ?? null)) {
            $missing[] = 'Tanggal Transaksi';
        }

        if (! array_key_exists((string) ($row['transaction_type'] ?? ''), FinancialTransaction::TYPE_LABELS)) {
            $missing[] = 'Jenis';
        }

        if (blank($row['parent_category_id'] ?? null)) {
            $missing[] = 'Kategori Utama';
        }

        if (RupiahHelper::toInt($row['amount'] ?? 0) < 1) {
            $missing[] = 'Nominal';
        }

        if (blank($row['party_id'] ?? null)) {
            $missing[] = ($row['transaction_type'] ?? null) === FinancialTransaction::TYPE_INCOME
                ? 'Diterima Oleh'
                : 'Dibayarkan Oleh';
        }

        if (($row['payment_status'] ?? null) === FinancialTransaction::PAYMENT_STATUS_UTANG) {
            if (blank($row['due_date'] ?? null)) {
                $missing[] = 'Jatuh Tempo';
            }

            if (trim((string) ($row['counterparty'] ?? '')) === '') {
                $missing[] = 'Pihak/Kepada';
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function isBulkRowPristine(array $row): bool
    {
        return blank($row['parent_category_id'] ?? null)
            && blank($row['category_id'] ?? null)
            && blank($row['amount'] ?? null)
            && blank($row['party_id'] ?? null)
            && ($row['payment_status'] ?? FinancialTransaction::PAYMENT_STATUS_LUNAS) === FinancialTransaction::PAYMENT_STATUS_LUNAS
            && blank($row['due_date'] ?? null)
            && blank($row['counterparty'] ?? null)
            && blank($row['description'] ?? null);
    }

    /**
     * @return array<string, array<string, string>>
     */
    protected function mapErrorsByRowKey(): array
    {
        $mapped = [];

        foreach ($this->bulkRowErrors as $idx => $errors) {
            $key = $this->bulkRows[$idx]['key'] ?? null;
            if (is_string($key) && $key !== '') {
                $mapped[$key] = $errors;
            }
        }

        return $mapped;
    }

    /**
     * @param  array<string, array<string, string>>  $errorMapByKey
     */
    protected function restoreErrorsFromRowKeyMap(array $errorMapByKey): void
    {
        $reindexed = [];

        foreach ($this->bulkRows as $idx => $row) {
            $key = $row['key'] ?? null;
            if (is_string($key) && isset($errorMapByKey[$key])) {
                $reindexed[$idx] = $errorMapByKey[$key];
            }
        }

        $this->bulkRowErrors = $reindexed;
    }

    protected function findBulkRowIndexByKey(string $rowKey): ?int
    {
        foreach ($this->bulkRows as $idx => $row) {
            if (($row['key'] ?? null) === $rowKey) {
                return $idx;
            }
        }

        return null;
    }
}
