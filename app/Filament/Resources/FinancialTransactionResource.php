<?php

namespace App\Filament\Resources;

use App\Exceptions\BulkEditValidationException;
use App\Filament\Forms\Components\EvidenceUpload;
use App\Filament\Resources\FinancialTransactionResource\Pages;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Services\ExpressRekapService;
use App\Services\FinancialTransactionBulkEditService;
use App\Services\InvoiceFinancialService;
use App\Services\KeuanganService;
use App\Services\LuminashImportService;
use App\Services\LuminashRekapService;
use App\Services\SessionCompensationFinancialService;
use App\Utils\RupiahHelper;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Exceptions\Halt;
use Filament\Support\RawJs;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

class FinancialTransactionResource extends Resource
{
    protected static ?string $model = FinancialTransaction::class;

    protected static ?string $navigationIcon = 'heroicon-o-wallet';

    protected static ?string $navigationLabel = 'Transaksi';

    protected static ?string $modelLabel = 'Transaksi';

    protected static ?string $pluralModelLabel = 'Transaksi';

    protected static ?string $navigationGroup = 'Keuangan';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'keuangan-transaksi';

    public static function shouldRegisterNavigation(): bool
    {
        $user = Auth::user();

        return $user?->isSuperAdmin() || ($user?->can('view_any_keuangan_transaction') ?? false);
    }

    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user?->isSuperAdmin() || ($user?->can('view_any_keuangan_transaction') ?? false);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['category', 'parentCategory', 'account', 'party', 'paymentMethod', 'creator', 'submitter', 'cabang']);
    }

    public static function sourceLabel(?string $state): string
    {
        return match ($state) {
            LuminashImportService::SOURCE => LuminashImportService::SOURCE_LABEL,
            InvoiceFinancialService::SOURCE => 'Invoice',
            SessionCompensationFinancialService::SOURCE => 'Ganti Rugi',
            default => 'Manual',
        };
    }

    public static function sourceColor(?string $state): string
    {
        return match ($state) {
            LuminashImportService::SOURCE => 'info',
            InvoiceFinancialService::SOURCE => 'primary',
            SessionCompensationFinancialService::SOURCE => 'warning',
            default => 'gray',
        };
    }

    /**
     * Tautan ke detail invoice untuk transaksi hasil integrasi invoice,
     * hanya bila pengguna berhak membuka menu Invoice.
     */
    public static function invoiceUrl(FinancialTransaction $record): ?string
    {
        if ($record->source_type !== InvoiceFinancialService::SOURCE || blank($record->source_id)) {
            return null;
        }

        if (! InvoiceResource::canAccess()) {
            return null;
        }

        return InvoiceResource::getUrl('edit', ['record' => $record->source_id]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Detail Transaksi')
                ->schema([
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
                        ->live()
                        ->extraAttributes(['class' => 'pm-segmented-toggle'])
                        ->afterStateUpdated(function (Set $set): void {
                            $set('parent_category_id', null);
                            $set('category_id', null);
                        })
                        ->columnSpanFull(),

                    self::amountInput(),

                    self::parentCategoryInput(),

                    self::categoryInput(),

                    Forms\Components\DatePicker::make('transaction_date')
                        ->label('Tanggal Transaksi')
                        ->default(now())
                        ->required()
                        ->validationMessages(['required' => 'Tanggal transaksi wajib diisi.']),

                    Forms\Components\Select::make('account_id')
                        ->label('Akun')
                        ->options(fn (): array => FinancialAccount::query()
                            ->orderBy('sort_order')
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->required()
                        ->exists('financial_accounts', 'id')
                        ->validationMessages([
                            'required' => 'Akun wajib dipilih.',
                            'exists' => 'Akun tidak valid.',
                        ]),

                    Forms\Components\TextInput::make('recording_info_name')
                        ->label('Dibayarkan / Disubmit Oleh')
                        ->placeholder('Nama pihak pembayar / penerima / submitter')
                        ->maxLength(100)
                        ->datalist(fn (): array => array_values(array_unique(array_filter(array_merge(
                            FinancialParty::query()->active()->orderBy('name')->pluck('name')->all(),
                            Karyawan::query()->orderBy('nama_lengkap')->pluck('nama_lengkap')->all()
                        ))))),

                    Forms\Components\Textarea::make('description')
                        ->label('Deskripsi')
                        ->maxLength(500)
                        ->rows(2)
                        ->placeholder('Opsional, contoh: Pembelian tinta printer Janus')
                        ->columnSpanFull(),

                    Forms\Components\Hidden::make('evidence_path'),

                    EvidenceUpload::make('evidence_upload')
                        ->storedPath(fn (Get $get): ?string => $get('evidence_path')),
                ])
                ->columns(2),
        ]);
    }

    public static function amountInput(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('amount')
            ->label('Nominal')
            ->rupiah()
            ->numeric()
            ->required()
            ->minValue(1)
            ->validationMessages([
                'required' => 'Nominal wajib diisi.',
                'numeric' => 'Nominal harus berupa angka.',
                'min' => 'Nominal harus lebih dari Rp0.',
            ]);
    }

    public static function parentCategoryInput(): Forms\Components\Select
    {
        return Forms\Components\Select::make('parent_category_id')
            ->label('Kategori Utama')
            ->options(function (Get $get): array {
                $selectedParentId = $get('parent_category_id');

                return FinancialParentCategory::query()
                    ->where(function (Builder $query) use ($selectedParentId): void {
                        $query->where('is_active', true);

                        if (filled($selectedParentId)) {
                            $query->orWhere('id', $selectedParentId);
                        }
                    })
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all();
            })
            ->searchable()
            ->required()
            ->live()
            ->exists('financial_parent_categories', 'id')
            ->afterStateUpdated(fn (Set $set) => $set('category_id', null))
            ->validationMessages([
                'required' => 'Kategori utama wajib dipilih.',
                'exists' => 'Kategori utama tidak valid.',
            ]);
    }

    public static function categoryInput(): Forms\Components\Select
    {
        return Forms\Components\Select::make('category_id')
            ->label('Sub Kategori')
            ->options(function (Get $get): array {
                $parentId = $get('parent_category_id');
                $type = $get('transaction_type') ?: FinancialTransaction::TYPE_INCOME;

                if (blank($parentId)) {
                    return [];
                }

                $selectedCategoryId = $get('category_id');

                return FinancialCategory::query()
                    ->where('parent_category_id', $parentId)
                    ->ofType($type)
                    ->where(function (Builder $query) use ($selectedCategoryId): void {
                        $query->where('is_active', true);

                        if (filled($selectedCategoryId)) {
                            $query->orWhere('id', $selectedCategoryId);
                        }
                    })
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all();
            })
            ->searchable()
            ->disabled(fn (Get $get): bool => blank($get('parent_category_id')))
            ->helperText('Opsional. Pilih sub kategori jika transaksi perlu dirinci.')
            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                if (blank($value)) {
                    return;
                }

                $parentId = $get('parent_category_id');
                $type = $get('transaction_type') ?: FinancialTransaction::TYPE_INCOME;

                $valid = FinancialCategory::query()
                    ->whereKey($value)
                    ->where('parent_category_id', $parentId)
                    ->ofType($type)
                    ->exists();

                if (! $valid) {
                    $fail('Sub kategori tidak sesuai dengan kategori utama dan jenis transaksi.');
                }
            });
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Detail Transaksi')
                ->schema([
                    Infolists\Components\TextEntry::make('transaction_type')
                        ->label('Jenis Transaksi')
                        ->badge()
                        ->formatStateUsing(fn (string $state): string => FinancialTransaction::TYPE_LABELS[$state] ?? $state)
                        ->color(fn (string $state): string => $state === FinancialTransaction::TYPE_INCOME ? 'success' : 'danger'),

                    Infolists\Components\TextEntry::make('signed_formatted_amount')
                        ->label('Nominal')
                        ->weight('bold')
                        ->color(fn (FinancialTransaction $record): string => $record->is_income ? 'success' : 'danger'),

                    Infolists\Components\TextEntry::make('parentCategory.name')
                        ->label('Kategori Utama')
                        ->placeholder('Belum dipetakan'),

                    Infolists\Components\TextEntry::make('category.name')
                        ->label('Sub Kategori')
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('transaction_date_label')
                        ->label('Tanggal'),

                    Infolists\Components\TextEntry::make('account.name')
                        ->label('Akun')
                        ->placeholder('Tanpa Akun'),

                    Infolists\Components\TextEntry::make('period_label')
                        ->label('Periode'),

                    Infolists\Components\TextEntry::make('payment_status_label')
                        ->label('Status Pembayaran')
                        ->badge()
                        ->color(fn (FinancialTransaction $record): string => $record->is_utang ? 'warning' : 'success'),

                    Infolists\Components\TextEntry::make('source_type')
                        ->label('Sumber')
                        ->badge()
                        ->formatStateUsing(self::sourceLabel(...))
                        ->color(self::sourceColor(...)),

                    Infolists\Components\TextEntry::make('source_id')
                        ->label(fn (FinancialTransaction $record): string => $record->source_type === InvoiceFinancialService::SOURCE
                            ? 'Referensi Invoice'
                            : 'Order ID Sumber')
                        ->placeholder('-')
                        ->visible(fn (FinancialTransaction $record): bool => filled($record->source_id)),

                    Infolists\Components\TextEntry::make('party.name')
                        ->label(fn (FinancialTransaction $record): string => $record->party_label)
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('due_date')
                        ->label('Jatuh Tempo')
                        ->date('d M Y')
                        ->placeholder('-')
                        ->visible(fn (FinancialTransaction $record): bool => $record->is_utang),

                    Infolists\Components\TextEntry::make('counterparty')
                        ->label('Pihak / Kepada')
                        ->placeholder('-')
                        ->visible(fn (FinancialTransaction $record): bool => $record->is_utang),

                    Infolists\Components\TextEntry::make('description')
                        ->label('Deskripsi')
                        ->placeholder('-')
                        ->columnSpanFull(),

                    Infolists\Components\ImageEntry::make('evidence_path')
                        ->label('Bukti Transaksi')
                        ->disk('public')
                        ->height(220)
                        ->visible(fn (FinancialTransaction $record): bool => $record->evidence_is_image)
                        ->columnSpanFull(),

                    Infolists\Components\TextEntry::make('evidence_url')
                        ->label('Bukti Transaksi (PDF)')
                        ->formatStateUsing(fn (): string => 'Lihat Bukti')
                        ->url(fn (FinancialTransaction $record): ?string => $record->evidence_url)
                        ->openUrlInNewTab()
                        ->visible(fn (FinancialTransaction $record): bool => filled($record->evidence_path) && ! $record->evidence_is_image)
                        ->columnSpanFull(),
                ])
                ->columns(2),

            Infolists\Components\Section::make('Informasi Pencatatan')
                ->schema([
                    Infolists\Components\TextEntry::make('recording_info_name')
                        ->label(fn (FinancialTransaction $record): string => $record->recording_info_label),

                    Infolists\Components\TextEntry::make('creator.nama_lengkap')
                        ->label('Dibuat Oleh')
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('updater.nama_lengkap')
                        ->label('Terakhir Diubah Oleh')
                        ->placeholder('-'),

                    Infolists\Components\TextEntry::make('created_at_label')
                        ->label('Dibuat Pada'),

                    Infolists\Components\TextEntry::make('updated_at_label')
                        ->label('Terakhir Diubah'),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('transaction_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('transaction_type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => FinancialTransaction::TYPE_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => $state === FinancialTransaction::TYPE_INCOME ? 'success' : 'danger'),

                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => FinancialTransaction::PAYMENT_STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => $state === FinancialTransaction::PAYMENT_STATUS_UTANG ? 'warning' : 'success')
                    ->sortable(),

                Tables\Columns\TextColumn::make('account.name')
                    ->label('Akun')
                    ->searchable()
                    ->placeholder('Tanpa Akun')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('parentCategory.name')
                    ->label('Kategori Utama')
                    ->placeholder('Belum dipetakan')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('category.name')
                    ->label('Sub Kategori')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('description')
                    ->label('Deskripsi')
                    ->searchable()
                    ->limit(40)
                    ->placeholder('-')
                    ->tooltip(fn (FinancialTransaction $record): ?string => $record->description)
                    ->url(fn (FinancialTransaction $record): ?string => self::invoiceUrl($record))
                    ->openUrlInNewTab(),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Nominal')
                    ->formatStateUsing(fn (FinancialTransaction $record): string => $record->signed_formatted_amount)
                    ->color(fn (FinancialTransaction $record): string => $record->is_income ? 'success' : 'danger')
                    ->weight('semibold')
                    ->alignEnd()
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('source_type')
                    ->label('Sumber')
                    ->badge()
                    ->formatStateUsing(self::sourceLabel(...))
                    ->color(self::sourceColor(...)),

                Tables\Columns\TextColumn::make('recording_info_name')
                    ->label('Dibayarkan / Disubmit Oleh')
                    ->toggleable(),

                Tables\Columns\IconColumn::make('evidence_path')
                    ->label('Bukti')
                    ->icon(fn (?string $state): string => filled($state) ? 'heroicon-o-paper-clip' : 'heroicon-o-x-mark')
                    ->color(fn (?string $state): string => filled($state) ? 'info' : 'gray')
                    ->tooltip(fn (?string $state): ?string => filled($state) ? 'Ada bukti transaksi' : 'Tanpa bukti')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('creator.nama_lengkap')
                    ->label('Dibuat Oleh')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('transaction_date', 'desc')
            ->filters([
                self::periodFilter(),

                Tables\Filters\SelectFilter::make('transaction_type')
                    ->label('Jenis')
                    ->options(FinancialTransaction::TYPE_LABELS),

                Tables\Filters\SelectFilter::make('payment_status')
                    ->label('Status Pembayaran')
                    ->options(FinancialTransaction::PAYMENT_STATUS_LABELS),

                Tables\Filters\SelectFilter::make('account_id')
                    ->label('Akun')
                    ->relationship('account', 'name')
                    ->searchable()
                    ->preload(),

                Tables\Filters\SelectFilter::make('parent_category_id')
                    ->label('Kategori Utama')
                    ->options(fn (): array => FinancialParentCategory::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->where('parent_category_id', $data['value'])
                    )),

                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Sub Kategori')
                    ->relationship('category', 'name')
                    ->searchable()
                    ->preload(),

                Tables\Filters\TrashedFilter::make()
                    ->label('Data Terhapus'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Detail')
                    ->modalHeading('Detail Transaksi')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Tables\Actions\Action::make('rincian')
                    ->label('Lihat Rincian')
                    ->icon('heroicon-o-list-bullet')
                    ->color('info')
                    ->visible(fn (FinancialTransaction $record): bool => app(LuminashRekapService::class)->isRekap($record)
                        || app(ExpressRekapService::class)->isRekap($record))
                    ->modalHeading(fn (FinancialTransaction $record): string => app(ExpressRekapService::class)->isRekap($record)
                        ? 'Rincian Rekap Photomate Express'
                        : 'Rincian Rekap Pendapatan Booth Luminash')
                    ->modalWidth('2xl')
                    ->modalContent(function (FinancialTransaction $record) {
                        if (app(ExpressRekapService::class)->isRekap($record)) {
                            $detail = app(ExpressRekapService::class)->detailRows($record);

                            return view(
                                'filament.resources.financial-transaction-resource.express-rekap-detail',
                                [
                                    'rekap' => $record,
                                    'report' => $detail['report'],
                                    'rows' => $detail['rows'],
                                    'total' => $detail['total'],
                                ]
                            );
                        }

                        return view(
                            'filament.resources.financial-transaction-resource.rekap-detail',
                            [
                                'rekap' => $record,
                                'components' => app(LuminashRekapService::class)->constituents($record),
                            ]
                        );
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Tables\Actions\Action::make('riwayat')
                    ->label('Riwayat')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading('Riwayat Perubahan Transaksi')
                    ->modalWidth('2xl')
                    ->modalContent(fn (FinancialTransaction $record) => view(
                        'filament.resources.financial-transaction-resource.audit-timeline',
                        ['logs' => $record->auditLogs()->with('user')->orderByDesc('created_at')->get()]
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Tables\Actions\EditAction::make()
                    ->label('Edit')
                    ->hidden(fn (FinancialTransaction $record): bool => app(ExpressRekapService::class)->isRekap($record)
                        || $record->source_type === SessionCompensationFinancialService::SOURCE)
                    ->modalHeading('Edit Transaksi')
                    ->modalSubmitActionLabel('Simpan Perubahan')
                    ->mutateRecordDataUsing(function (array $data, FinancialTransaction $record): array {
                        $data['parent_category_id'] = $record->parent_category_id
                            ?? $record->category?->parent_category_id;

                        $infoName = $record->recording_info_name;
                        $data['recording_info_name'] = ($infoName !== '-') ? $infoName : null;

                        return $data;
                    })
                    ->mutateFormDataUsing(function (array $data, FinancialTransaction $record): array {
                        $upload = $data['evidence_upload'] ?? null;

                        unset($data['evidence_upload']);

                        if (filled($upload)) {
                            $data['evidence_path'] = is_array($upload) ? reset($upload) : $upload;
                        }

                        if (array_key_exists('recording_info_name', $data)) {
                            $rawName = $data['recording_info_name'];
                            unset($data['recording_info_name']);

                            $name = filled($rawName) ? trim((string) $rawName) : null;

                            if ($record->is_manual) {
                                if ($name !== null) {
                                    $party = FinancialParty::firstOrCreate(
                                        ['name' => $name],
                                        ['type' => FinancialParty::TYPE_OTHER, 'is_active' => true]
                                    );
                                    $data['party_id'] = $party->id;
                                } else {
                                    $data['party_id'] = null;
                                }
                            } else {
                                if ($name !== null) {
                                    $karyawan = Karyawan::where('nama_lengkap', $name)->first();
                                    $data['submitted_by'] = $karyawan?->karyawan_id;
                                    $data['submitted_by_name'] = $name;
                                } else {
                                    $data['submitted_by'] = null;
                                    $data['submitted_by_name'] = '';
                                }
                            }
                        }

                        return $data;
                    })
                    ->successNotificationTitle('Transaksi berhasil diperbarui.'),

                Tables\Actions\DeleteAction::make()
                    ->label('Hapus')
                    ->hidden(fn (FinancialTransaction $record): bool => $record->source_type === SessionCompensationFinancialService::SOURCE)
                    ->modalHeading('Hapus transaksi ini?')
                    ->modalDescription('Transaksi yang dihapus tidak akan muncul dalam laporan.')
                    ->modalSubmitActionLabel('Hapus')
                    ->successNotificationTitle('Transaksi berhasil dihapus.'),

                Tables\Actions\RestoreAction::make()
                    ->label('Pulihkan')
                    ->successNotificationTitle('Transaksi berhasil dipulihkan.'),
            ])
            ->bulkActions([
                self::bulkEditAction(),
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->label('Hapus Terpilih'),
                ])->label('Aksi Lainnya'),
            ])
            ->emptyStateHeading('Belum ada transaksi')
            ->emptyStateDescription('Mulai catat pemasukan dan pengeluaran Photomate di sini.')
            ->emptyStateIcon('heroicon-o-wallet');
    }

    public static function bulkEditAction(): Tables\Actions\BulkAction
    {
        return Tables\Actions\BulkAction::make('bulk_edit')
            ->label('Bulk Edit')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->visible(function (): bool {
                $user = Auth::user();

                return $user instanceof Karyawan
                    && Gate::forUser($user)->allows('bulkUpdate', FinancialTransaction::class);
            })
            ->authorize('bulkUpdate')
            ->modalHeading('Bulk Edit Transaksi Keuangan')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Konfirmasi & Simpan')
            ->modalCancelActionLabel('Batal')
            ->deselectRecordsAfterCompletion()
            ->steps([
                Forms\Components\Wizard\Step::make('Pilih Perubahan')
                    ->description('Pilih hanya field yang ingin diubah secara massal.')
                    ->schema([
                        Forms\Components\Placeholder::make('bulk_edit_header')
                            ->hiddenLabel()
                            ->content(function ($livewire) {
                                $records = $livewire instanceof Tables\Contracts\HasTable
                                    ? $livewire->getSelectedTableRecords()
                                    : collect();

                                $summary = app(FinancialTransactionBulkEditService::class)->buildSummary($records, []);

                                return view('filament.resources.financial-transaction-resource.bulk-edit-header', [
                                    'selectedCount' => $summary['selected_count'],
                                    'ineligible' => $summary['ineligible'],
                                ]);
                            })
                            ->columnSpanFull(),

                        Forms\Components\Select::make('account_id')
                            ->label('Akun')
                            ->placeholder('Tidak berubah')
                            ->options(fn (): array => FinancialAccount::query()
                                ->active()
                                ->orderBy('sort_order')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->live()
                            ->hint(fn (Get $get): ?string => filled($get('account_id')) ? 'Akan Diubah' : null)
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get): ?string => filled($get('account_id')) ? 'heroicon-m-pencil-square' : null)
                            ->helperText('Kosongkan agar akun transaksi tidak berubah.'),

                        Forms\Components\Select::make('transaction_type')
                            ->label('Jenis Transaksi')
                            ->placeholder('Tidak berubah')
                            ->options(FinancialTransaction::TYPE_LABELS)
                            ->live()
                            ->afterStateUpdated(function (Set $set): void {
                                $set('parent_category_id', null);
                                $set('category_id', null);
                            })
                            ->hint(fn (Get $get): ?string => filled($get('transaction_type')) ? 'Akan Diubah' : null)
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get): ?string => filled($get('transaction_type')) ? 'heroicon-m-pencil-square' : null)
                            ->helperText('Kosongkan agar jenis transaksi tidak berubah.'),

                        Forms\Components\Select::make('parent_category_id')
                            ->label('Kategori Utama')
                            ->placeholder('Tidak berubah')
                            ->options(fn (Get $get): array => app(FinancialTransactionBulkEditService::class)->parentCategoryOptions(
                                filled($get('transaction_type')) ? (string) $get('transaction_type') : null
                            ))
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('category_id', null))
                            ->hint(fn (Get $get): ?string => filled($get('parent_category_id')) ? 'Akan Diubah' : null)
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get): ?string => filled($get('parent_category_id')) ? 'heroicon-m-pencil-square' : null)
                            ->helperText('Mengubah kategori utama akan memvalidasi kesesuaian subkategori.'),

                        Forms\Components\Select::make('category_id')
                            ->label('Subkategori')
                            ->placeholder('Tidak berubah')
                            ->options(function (Get $get, $livewire): array {
                                $records = $livewire instanceof Tables\Contracts\HasTable
                                    ? $livewire->getSelectedTableRecords()
                                    : collect();

                                return app(FinancialTransactionBulkEditService::class)->subcategoryOptions(
                                    filled($get('parent_category_id')) ? (int) $get('parent_category_id') : null,
                                    filled($get('transaction_type')) ? (string) $get('transaction_type') : null,
                                    $records
                                );
                            })
                            ->disabled(function (Get $get, $livewire): bool {
                                if (filled($get('parent_category_id'))) {
                                    return false;
                                }

                                $records = $livewire instanceof Tables\Contracts\HasTable
                                    ? $livewire->getSelectedTableRecords()
                                    : collect();

                                return app(FinancialTransactionBulkEditService::class)->commonParentCategoryId($records) === null;
                            })
                            ->searchable()
                            ->live()
                            ->hint(fn (Get $get): ?string => filled($get('category_id')) ? 'Akan Diubah' : null)
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get): ?string => filled($get('category_id')) ? 'heroicon-m-pencil-square' : null)
                            ->helperText(function (Get $get, $livewire): string {
                                if (filled($get('parent_category_id'))) {
                                    return 'Menyesuaikan kategori utama yang dipilih.';
                                }

                                $records = $livewire instanceof Tables\Contracts\HasTable
                                    ? $livewire->getSelectedTableRecords()
                                    : collect();

                                return app(FinancialTransactionBulkEditService::class)->commonParentCategoryId($records) !== null
                                    ? 'Menyesuaikan kategori utama transaksi terpilih.'
                                    : 'Pilih Kategori Utama terlebih dahulu agar opsi subkategori sesuai.';
                            }),

                        Forms\Components\Select::make('payment_status')
                            ->label('Status Pembayaran')
                            ->placeholder('Tidak berubah')
                            ->options(FinancialTransaction::PAYMENT_STATUS_LABELS)
                            ->live()
                            ->hint(fn (Get $get): ?string => filled($get('payment_status')) ? 'Akan Diubah' : null)
                            ->hintColor('warning')
                            ->hintIcon(fn (Get $get): ?string => filled($get('payment_status')) ? 'heroicon-m-pencil-square' : null)
                            ->helperText('Kosongkan agar status pembayaran tidak berubah.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->afterValidation(function (Get $get, $livewire): void {
                        $records = $livewire instanceof Tables\Contracts\HasTable
                            ? $livewire->getSelectedTableRecords()
                            : collect();

                        $input = [
                            'account_id' => $get('account_id'),
                            'transaction_type' => $get('transaction_type'),
                            'parent_category_id' => $get('parent_category_id'),
                            'category_id' => $get('category_id'),
                            'payment_status' => $get('payment_status'),
                        ];

                        $validation = app(FinancialTransactionBulkEditService::class)->validateBatch(
                            $records,
                            $input,
                            Auth::user()
                        );

                        if ($validation['valid']) {
                            return;
                        }

                        $message = $validation['message'] ?? 'Validasi Bulk Edit gagal.';
                        $field = $validation['field'] ?? 'account_id';

                        if (is_object($livewire) && method_exists($livewire, 'addError')) {
                            $livewire->addError("mountedTableBulkActionData.{$field}", $message);
                        }

                        Notification::make()
                            ->danger()
                            ->title('Periksa Kembali Pilihan Perubahan')
                            ->body($message)
                            ->send();

                        throw new Halt;
                    }),

                Forms\Components\Wizard\Step::make('Konfirmasi Perubahan')
                    ->description('Tinjau ringkasan sebelum perubahan diterapkan ke database.')
                    ->schema([
                        Forms\Components\Placeholder::make('bulk_edit_summary')
                            ->hiddenLabel()
                            ->content(function (Get $get, $livewire) {
                                $records = $livewire instanceof Tables\Contracts\HasTable
                                    ? $livewire->getSelectedTableRecords()
                                    : collect();

                                $summary = app(FinancialTransactionBulkEditService::class)->buildSummary($records, [
                                    'account_id' => $get('account_id'),
                                    'transaction_type' => $get('transaction_type'),
                                    'parent_category_id' => $get('parent_category_id'),
                                    'category_id' => $get('category_id'),
                                    'payment_status' => $get('payment_status'),
                                ]);

                                return view('filament.resources.financial-transaction-resource.bulk-edit-summary', [
                                    'summary' => $summary,
                                ]);
                            })
                            ->columnSpanFull(),
                    ]),
            ])
            ->modifyWizardUsing(fn (Forms\Components\Wizard $wizard): Forms\Components\Wizard => $wizard
                ->nextAction(fn (Forms\Components\Actions\Action $action) => $action->label('Tinjau Perubahan'))
                ->previousAction(fn (Forms\Components\Actions\Action $action) => $action->label('Kembali')))
            ->action(function (EloquentCollection $records, array $data, Tables\Actions\BulkAction $action, $livewire): void {
                try {
                    $result = app(FinancialTransactionBulkEditService::class)->apply(
                        $records,
                        $data,
                        Auth::user()
                    );
                } catch (AuthorizationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Akses Ditolak')
                        ->body($exception->getMessage())
                        ->send();

                    $action->halt(true);

                    return;
                } catch (BulkEditValidationException $exception) {
                    $errorField = $exception->field() ?? 'account_id';
                    if (is_object($livewire) && method_exists($livewire, 'addError')) {
                        $livewire->addError("mountedTableBulkActionData.{$errorField}", $exception->getMessage());
                    }

                    Notification::make()
                        ->danger()
                        ->title('Bulk Edit Dibatalkan')
                        ->body($exception->getMessage())
                        ->persistent()
                        ->send();

                    $action->halt(true);

                    return;
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->danger()
                        ->title('Bulk Edit Gagal Disimpan')
                        ->body('Terjadi kesalahan saat menyimpan perubahan. Seluruh transaksi dibatalkan secara atomik.')
                        ->send();

                    $action->halt(true);

                    return;
                }

                $updatedCount = (int) ($result['updated_count'] ?? 0);
                $unchangedCount = (int) ($result['unchanged_count'] ?? 0);

                if ($updatedCount === 0) {
                    Notification::make()
                        ->info()
                        ->title('Tidak Ada Perubahan Data')
                        ->body("Seluruh {$unchangedCount} transaksi terpilih sudah memiliki nilai yang sama.")
                        ->send();

                    return;
                }

                $body = $unchangedCount > 0
                    ? "{$updatedCount} transaksi berhasil diperbarui ({$unchangedCount} transaksi sudah sesuai)."
                    : "{$updatedCount} transaksi berhasil diperbarui.";

                Notification::make()
                    ->success()
                    ->title('Bulk Edit Berhasil')
                    ->body($body)
                    ->send();
            });
    }

    public static function periodFilter(): Tables\Filters\Filter
    {
        return Tables\Filters\Filter::make('periode')
            ->label('Periode')
            ->form([
                Forms\Components\Select::make('preset')
                    ->label('Periode')
                    ->options(fn (): array => app(KeuanganService::class)->periodOptions())
                    ->default(KeuanganService::DEFAULT_PRESET)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->columnSpanFull(),

                Forms\Components\DatePicker::make('dari')
                    ->label('Dari Tanggal')
                    ->visible(fn (Get $get): bool => $get('preset') === KeuanganService::PRESET_CUSTOM)
                    ->required(fn (Get $get): bool => $get('preset') === KeuanganService::PRESET_CUSTOM),

                Forms\Components\DatePicker::make('sampai')
                    ->label('Sampai Tanggal')
                    ->visible(fn (Get $get): bool => $get('preset') === KeuanganService::PRESET_CUSTOM)
                    ->required(fn (Get $get): bool => $get('preset') === KeuanganService::PRESET_CUSTOM),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $period = app(KeuanganService::class)->resolvePeriod(
                    $data['preset'] ?? null,
                    $data['dari'] ?? null,
                    $data['sampai'] ?? null,
                );

                return $query->periode($period['start'], $period['end']);
            })
            ->indicateUsing(function (array $data): array {
                if (blank($data['preset'] ?? null)) {
                    return [];
                }

                $period = app(KeuanganService::class)->resolvePeriod(
                    $data['preset'],
                    $data['dari'] ?? null,
                    $data['sampai'] ?? null,
                );

                return ['periode' => 'Periode: '.$period['label']];
            });
    }

    public static function getPages(): array
    {
        // Hanya halaman index: tanpa halaman create/edit/view, Filament otomatis
        // membuka form/infolist di modal (pencatatan cepat tanpa pindah halaman).
        return [
            'index' => Pages\ListFinancialTransactions::route('/'),
        ];
    }
}
