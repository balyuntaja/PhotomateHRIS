<?php

namespace App\Filament\Pages;

use App\Filament\Resources\FinancialTransactionResource;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Services\KeuanganService;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KeuanganReport extends Page implements HasForms, HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Jurnal Umum';

    protected static ?string $navigationGroup = 'Keuangan';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Laporan Keuangan';

    protected static ?string $slug = 'keuangan-laporan';

    protected static string $view = 'filament.pages.keuangan-report';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user?->isSuperAdmin() || ($user?->can('view_keuangan_report') ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill([
            'periode' => KeuanganService::DEFAULT_PRESET,
            'account_id' => null,
            'transaction_type' => KeuanganService::TRANSACTION_TYPE_ALL,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('periode')
                    ->label('Periode')
                    ->options(fn (): array => app(KeuanganService::class)->periodOptions())
                    ->default(KeuanganService::DEFAULT_PRESET)
                    ->selectablePlaceholder(false)
                    ->live(),

                Forms\Components\DatePicker::make('dari')
                    ->label('Dari Tanggal')
                    ->visible(fn (Get $get): bool => $get('periode') === KeuanganService::PRESET_CUSTOM)
                    ->required(fn (Get $get): bool => $get('periode') === KeuanganService::PRESET_CUSTOM)
                    ->live(),

                Forms\Components\DatePicker::make('sampai')
                    ->label('Sampai Tanggal')
                    ->visible(fn (Get $get): bool => $get('periode') === KeuanganService::PRESET_CUSTOM)
                    ->required(fn (Get $get): bool => $get('periode') === KeuanganService::PRESET_CUSTOM)
                    ->live(),

                Forms\Components\Select::make('account_id')
                    ->label('Akun')
                    ->options(fn (): array => FinancialAccount::query()
                        ->orderBy('sort_order')
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->placeholder('Semua Akun')
                    ->live(),

                Forms\Components\Select::make('transaction_type')
                    ->label('Jenis Transaksi')
                    ->options(fn (): array => app(KeuanganService::class)->transactionTypeOptions())
                    ->default(KeuanganService::TRANSACTION_TYPE_ALL)
                    ->selectablePlaceholder(false)
                    ->live(),
            ])
            ->statePath('data')
            ->columns(['default' => 1, 'md' => 3]);
    }

    /**
     * @return array{period: array{preset: string, start: \Illuminate\Support\Carbon, end: \Illuminate\Support\Carbon, label: string}, accountId: ?int, accountName: string, transactionType: ?string, transactionTypeLabel: string}
     */
    protected function resolveReportFilters(): array
    {
        $service = app(KeuanganService::class);

        $period = $service->resolvePeriod(
            $this->data['periode'] ?? null,
            $this->data['dari'] ?? null,
            $this->data['sampai'] ?? null,
        );

        $requestedAccountId = $this->data['account_id'] ?? null;
        $accountId = is_scalar($requestedAccountId) && filled($requestedAccountId)
            ? FinancialAccount::query()->whereKey($requestedAccountId)->value('id')
            : null;

        $requestedTransactionType = is_scalar($this->data['transaction_type'] ?? null)
            ? (string) $this->data['transaction_type']
            : null;
        $transactionType = $service->normalizeTransactionType($requestedTransactionType);

        return [
            'period' => $period,
            'accountId' => $accountId,
            'accountName' => $accountId
                ? (FinancialAccount::find($accountId)?->name ?? 'Semua Akun')
                : 'Semua Akun',
            'transactionType' => $transactionType,
            'transactionTypeLabel' => $service->transactionTypeLabel($transactionType),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reportData(): array
    {
        $filters = $this->resolveReportFilters();

        return [
            'period' => $filters['period'],
            'accountId' => $filters['accountId'],
            'accountName' => $filters['accountName'],
            'transactionType' => $filters['transactionType'],
            'transactionTypeLabel' => $filters['transactionTypeLabel'],
            'summary' => app(KeuanganService::class)->summary(
                $filters['period']['start'],
                $filters['period']['end'],
                null,
                $filters['accountId'],
                $filters['transactionType'],
            ),
        ];
    }

    public function updatedData(): void
    {
        $this->resetPage();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Rincian Transaksi')
            ->query(fn (): Builder => $this->transactionsQuery())
            ->columns([
                TextColumn::make('transaction_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('transaction_date', $direction)
                        ->orderBy('created_at', $direction)
                        ->orderBy('id', $direction)),

                TextColumn::make('transaction_type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => FinancialTransaction::TYPE_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => $state === FinancialTransaction::TYPE_INCOME ? 'success' : 'danger'),

                TextColumn::make('account.name')
                    ->label('Akun')
                    ->placeholder('Tanpa Akun'),

                TextColumn::make('parentCategory.name')
                    ->label('Kategori Utama')
                    ->placeholder('Belum dipetakan'),

                TextColumn::make('category.name')
                    ->label('Sub Kategori')
                    ->placeholder('-'),

                TextColumn::make('description')
                    ->label('Deskripsi')
                    ->placeholder('-')
                    ->limit(50)
                    ->tooltip(fn (FinancialTransaction $record): ?string => $record->description)
                    ->url(fn (FinancialTransaction $record): ?string => FinancialTransactionResource::invoiceUrl($record))
                    ->openUrlInNewTab(),

                TextColumn::make('payment_method_label')
                    ->label('Metode Pembayaran')
                    ->placeholder('-'),

                TextColumn::make('amount')
                    ->label('Nominal')
                    ->formatStateUsing(fn (FinancialTransaction $record): string => $record->signed_formatted_amount)
                    ->color(fn (FinancialTransaction $record): string => $record->is_income ? 'success' : 'danger')
                    ->weight('semibold')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('recording_info_name')
                    ->label('Dibayarkan / Disubmit Oleh'),
            ])
            ->defaultSort('transaction_date', 'desc')
            ->emptyStateHeading('Belum ada transaksi pada periode ini.')
            ->emptyStateDescription('Ubah periode, akun, atau jenis transaksi pada filter di atas untuk melihat transaksi lainnya.')
            ->emptyStateIcon('heroicon-o-wallet');
    }

    protected function transactionsQuery(): Builder
    {
        $filters = $this->resolveReportFilters();

        return app(KeuanganService::class)
            ->baseQuery(
                $filters['period']['start'],
                $filters['period']['end'],
                null,
                $filters['accountId'],
                $filters['transactionType'],
            )
            ->with(['category', 'parentCategory', 'account', 'paymentMethod', 'submitter', 'creator', 'cabang']);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('export')
                ->label('Export CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->visible(fn (): bool => Auth::user()?->isSuperAdmin() || (Auth::user()?->can('export_keuangan_report') ?? false))
                ->action(function (): StreamedResponse {
                    $report = $this->reportData();

                    $service = app(KeuanganService::class);

                    $records = $service
                        ->transactionsForExport(
                            $report['period']['start'],
                            $report['period']['end'],
                            null,
                            $report['accountId'],
                            $report['transactionType'],
                        )
                        ->get();

                    $filename = 'laporan-keuangan-photomate-'
                        .$report['period']['start']->format('Ymd').'-'
                        .$report['period']['end']->format('Ymd').'.csv';

                    return response()->streamDownload(function () use ($records, $service): void {
                        $handle = fopen('php://output', 'w');

                        fwrite($handle, "\xEF\xBB\xBF");

                        fputcsv($handle, KeuanganService::EXPORT_HEADERS);

                        foreach ($records as $record) {
                            fputcsv($handle, $service->exportRow($record));
                        }

                        fclose($handle);
                    }, $filename, [
                        'Content-Type' => 'text/csv; charset=UTF-8',
                        'Content-Disposition' => "attachment; filename=\"$filename\"",
                    ]);
                }),

            Actions\Action::make('cetak')
                ->label('Cetak PDF')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->visible(fn (): bool => Auth::user()?->isSuperAdmin() || (Auth::user()?->can('print_keuangan_report') ?? false))
                ->modalHeading('Pilih Format Cetak PDF')
                ->modalWidth('xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->modalContent(fn () => view('filament.pages.actions.keuangan-cetak-pdf-modal', [
                    'paramsDetail' => $this->pdfQueryParams('detail'),
                    'paramsLabaRugi' => $this->pdfQueryParams('laba_rugi'),
                ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfQueryParams(string $format): array
    {
        return [
            'format' => $format,
            'periode' => $this->data['periode'] ?? KeuanganService::DEFAULT_PRESET,
            'dari' => $this->data['dari'] ?? null,
            'sampai' => $this->data['sampai'] ?? null,
            'account_id' => $this->data['account_id'] ?? null,
            'transaction_type' => $this->data['transaction_type'] ?? KeuanganService::TRANSACTION_TYPE_ALL,
        ];
    }
}
