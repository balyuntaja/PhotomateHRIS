<?php

namespace App\Livewire;

use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Services\PricingService;
use App\Services\SessionAuditCorrectionService;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class SessionReportAuditCorrection extends Component implements HasForms
{
    use InteractsWithForms;

    public int $reportId;

    public bool $isEditing = false;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(int $reportId): void
    {
        $this->reportId = $reportId;
        $this->fillFormFromReport();
    }

    #[On('session-report-updated')]
    public function refreshCorrectionHistory(): void
    {
        $this->fillFormFromReport();
    }

    public static function usesTransactionPriceCorrection(?SessionReport $report): bool
    {
        return $report !== null
            && $report->usesTransactionAuditPriceCorrection()
            && $report->transactions()->exists();
    }

    public static function usesJanusTransactionCorrection(?SessionReport $report): bool
    {
        return static::usesTransactionPriceCorrection($report);
    }

    public static function formSchema(?SessionReport $report = null): array
    {
        $usesTransactionPricing = static::usesTransactionPriceCorrection($report);
        $isExpressSharingProfit = $report !== null && $report->isExpressSharingProfit();
        $isNewspaperJanus = $report !== null && $report->isNewspaperJanus() && ! $isExpressSharingProfit;
        $isSummaryOnlyExpressSharing = $isExpressSharingProfit && ! $usesTransactionPricing;
        $branchLabel = $isExpressSharingProfit ? 'Express Sharing Profit' : 'Newspaper Janus';

        $schema = [
            Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 3,
            ])
                ->schema([
                    Forms\Components\TextInput::make('report_number')
                        ->label('Nomor Rekap Sesi')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\DatePicker::make('new_report_date')
                        ->label('Tanggal Sesi')
                        ->required()
                        ->native(false)
                        ->displayFormat('d M Y')
                        ->format('Y-m-d')
                        ->rules(['required', 'date'])
                        ->live(),

                    Forms\Components\TextInput::make('cabang_name_display')
                        ->label('Cabang')
                        ->disabled()
                        ->dehydrated(false),
                ]),

            Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 2,
            ])
                ->schema([
                    Forms\Components\TextInput::make('current_total_sessions')
                        ->label('Total Sesi Saat Ini')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\TextInput::make('current_total_sheets')
                        ->label('Total Lembar Saat Ini')
                        ->disabled()
                        ->dehydrated(false),
                ]),
        ];

        if ($usesTransactionPricing) {
            $noticeHtml = $isExpressSharingProfit
                ? '<div class="rounded-lg border border-sky-300 bg-sky-50 px-3.5 py-2.5 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200">'
                    . '<strong>Mode Koreksi Express Sharing Profit:</strong> Anda dapat mengubah <strong>Lembar Sesudah</strong> maupun <strong>Nominal Sesudah</strong> pada setiap transaksi secara langsung. Jika jumlah lembar diubah, nominal estimasi akan diisi otomatis sesuai aturan harga reguler dan tetap dapat disesuaikan secara manual. Total Sesi tidak ikut berubah kecuali dikoreksi pada kolom Total Sesi di bawah.'
                    . '</div>'
                : '<div class="rounded-lg border border-sky-300 bg-sky-50 px-3.5 py-2.5 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200">'
                    . '<strong>Aturan Harga Newspaper Janus Aktif:</strong> Nominal setiap transaksi dihitung otomatis berdasarkan jumlah lembar sesudah koreksi sesuai aturan harga reguler (0 lembar = Rp 0, 1 lembar = Rp 30.000, 2 lembar = Rp 45.000, 3 lembar = Rp 67.500, +Rp 22.500 per lembar berikutnya). Anda dapat menghapus sesi yang tidak valid dengan tombol hapus (ikon tempat sampah); Total Sesi dan Total Lembar akan dihitung ulang berdasarkan transaksi yang tersisa.'
                    . '</div>';

            $schema[] = Forms\Components\Placeholder::make('janus_pricing_notice')
                ->hiddenLabel()
                ->content(new HtmlString($noticeHtml))
                ->columnSpanFull();

            $minSheets = $isNewspaperJanus ? 0 : 1;

            $repeaterSchema = [
                Forms\Components\Hidden::make('session_transaction_id'),
                Forms\Components\Hidden::make('payment_method'),
                Forms\Components\Hidden::make('old_amount'),
            ];

            if (! $isExpressSharingProfit) {
                $repeaterSchema[] = Forms\Components\Hidden::make('new_amount');
            }

            $repeaterSchema = array_merge($repeaterSchema, [
                Forms\Components\TextInput::make('tx_number')
                    ->label('No. Transaksi')
                    ->disabled()
                    ->dehydrated(false)
                    ->columnSpan(['default' => 6, 'md' => 2]),

                Forms\Components\TextInput::make('payment_method_label')
                    ->label('Metode Pembayaran')
                    ->disabled()
                    ->dehydrated(false)
                    ->columnSpan(['default' => 6, 'md' => 2]),

                Forms\Components\TextInput::make('old_sheets')
                    ->label('Lembar Awal')
                    ->disabled()
                    ->dehydrated(false)
                    ->columnSpan(['default' => 6, 'md' => 2]),

                Forms\Components\TextInput::make('old_amount_display')
                    ->label('Nominal Awal')
                    ->disabled()
                    ->dehydrated(false)
                    ->columnSpan(['default' => 6, 'md' => 2]),

                Forms\Components\TextInput::make('new_sheets')
                    ->label('Lembar Sesudah')
                    ->numeric()
                    ->integer()
                    ->minValue($minSheets)
                    ->required()
                    ->rules(['required', 'integer', "min:{$minSheets}"])
                    ->live()
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($report, $isExpressSharingProfit): void {
                        $sheets = is_numeric($state) ? (int) $state : 0;
                        if ($sheets >= 1) {
                            $effectiveDate = $get('../../new_report_date') ?? $report?->report_date;
                            $price = app(PricingService::class)->calculateSessionPrice($sheets, $effectiveDate);
                            $set('new_amount', $isExpressSharingProfit ? RupiahHelper::number($price) : $price);
                            $set('new_amount_display', RupiahHelper::format($price));
                        } else {
                            $set('new_amount', $isExpressSharingProfit ? '0' : 0);
                            $set('new_amount_display', 'Rp 0');
                        }
                    })
                    ->columnSpan(['default' => 6, 'md' => 2]),

                $isExpressSharingProfit
                    ? Forms\Components\TextInput::make('new_amount')
                        ->label('Nominal Sesudah')
                        ->rupiah()
                        ->required()
                        ->rule(static fn (): \Closure => static::nonNegativeRupiahRule())
                        ->live(onBlur: true)
                        ->columnSpan(['default' => 6, 'md' => 2])
                    : Forms\Components\TextInput::make('new_amount_display')
                        ->label('Nominal Otomatis')
                        ->disabled()
                        ->dehydrated(false)
                        ->columnSpan(['default' => 6, 'md' => 2]),
            ]);

            $repeater = Forms\Components\Repeater::make('transaction_corrections')
                ->label("Detail Transaksi {$branchLabel} (Koreksi per Transaksi)")
                ->addable(false)
                ->deletable($isNewspaperJanus)
                ->reorderable(false)
                ->columns(12)
                ->schema($repeaterSchema)
                ->live()
                ->columnSpanFull();

            if ($isNewspaperJanus) {
                $repeater
                    ->minItems(0)
                    ->itemLabel(function (array $state): ?string {
                        $txNumber = (string) ($state['tx_number'] ?? '');
                        $method = (string) ($state['payment_method_label'] ?? '');
                        if ($txNumber === '' && $method === '') {
                            return null;
                        }

                        return trim("Transaksi {$txNumber} · {$method}", ' ·');
                    })
                    ->deleteAction(function (Forms\Components\Actions\Action $action) use ($report): Forms\Components\Actions\Action {
                        return $action
                            ->label('Hapus Sesi')
                            ->tooltip('Hapus Sesi')
                            ->icon('heroicon-m-trash')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading('Hapus Sesi Transaksi?')
                            ->modalDescription(function (array $arguments, Forms\Components\Repeater $component) use ($report): string {
                                $items = $component->getState() ?? [];
                                $item = $items[$arguments['item']] ?? [];
                                $txNumber = (string) ($item['tx_number'] ?? '');
                                $method = (string) ($item['payment_method_label'] ?? '');
                                $resolved = static::resolvePreviewRow(
                                    $item,
                                    $report,
                                    false,
                                    app(PricingService::class),
                                );

                                return sprintf(
                                    'Apakah Anda yakin ingin menghapus Transaksi %s (%s · %d lembar · %s) dari daftar koreksi? Total Sesi, Total Lembar, dan nominal akan dihitung ulang berdasarkan transaksi yang tersisa setelah Anda menekan Simpan Koreksi.',
                                    $txNumber,
                                    $method,
                                    $resolved['sheets'],
                                    RupiahHelper::format($resolved['amount']),
                                );
                            })
                            ->modalSubmitActionLabel('Ya, Hapus Sesi')
                            ->modalCancelActionLabel('Batal')
                            ->action(function (array $arguments, Forms\Components\Repeater $component, Set $set): void {
                                $items = $component->getState() ?? [];
                                unset($items[$arguments['item']]);

                                $component->state($items);
                                $set('new_total_sessions', count($items));
                                $component->callAfterStateUpdated();
                            });
                    });
            }

            $schema[] = $repeater;

            if ($isNewspaperJanus) {
                $schema[] = Forms\Components\Placeholder::make('janus_empty_transactions_notice')
                    ->hiddenLabel()
                    ->visible(fn (Get $get): bool => count(is_array($get('transaction_corrections')) ? $get('transaction_corrections') : []) === 0)
                    ->content(new HtmlString(
                        '<div class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">'
                        . 'Semua transaksi pada daftar koreksi telah dihapus (<strong>0 sesi tersisa</strong>). Tekan <strong>Simpan Koreksi</strong> untuk menerapkan perubahan ke rekap, atau <strong>Batal</strong> untuk membatalkan.'
                        . '</div>'
                    ))
                    ->columnSpanFull();
            }

            $schema[] = Forms\Components\Placeholder::make('janus_summary_preview')
                ->label('Ringkasan Perubahan (Sebelum vs Sesudah)')
                ->content(function (Get $get) use ($report, $isExpressSharingProfit): HtmlString {
                    $rows = is_array($get('transaction_corrections')) ? $get('transaction_corrections') : [];
                    $pricingService = app(PricingService::class);
                    $dateRow = static::datePreviewRow($report, $get('new_report_date'));

                    $oldSessions = $report ? $report->totalSessionCount() : 0;
                    $oldSheets = $report ? $report->totalSheetCount() : 0;
                    $oldCash = $report ? (int) $report->total_cash_amount : 0;
                    $oldQris = $report ? (int) $report->total_qris_amount : 0;
                    $oldGrand = $report ? (int) $report->grand_total_amount : 0;

                    $newSessions = is_numeric($get('new_total_sessions')) ? (int) $get('new_total_sessions') : $oldSessions;
                    $newSheets = 0;
                    $newCash = 0;
                    $newQris = 0;

                    foreach ($rows as $row) {
                        $resolved = static::resolvePreviewRow($row, $report, $isExpressSharingProfit, $pricingService);
                        $rowSheets = $resolved['sheets'];
                        $rowAmount = $resolved['amount'];

                        $newSheets += $rowSheets;
                        if (strtoupper((string) ($row['payment_method'] ?? '')) === 'QRIS') {
                            $newQris += $rowAmount;
                        } else {
                            $newCash += $rowAmount;
                        }
                    }

                    $newGrand = $newCash + $newQris;
                    $compAmount = ($report && $report->isExpressSharingProfit()) ? $report->validCompensationAmount() : 0;
                    $compRow = $compAmount > 0
                        ? '<tr><td class="px-3 py-1.5 font-medium">Ganti Rugi (Tetap)</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($compAmount)) . '</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($compAmount)) . '</td></tr>'
                          . '<tr class="bg-emerald-50/70 dark:bg-emerald-950/30"><td class="px-3 py-1.5 font-bold">Total Pendapatan Event</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($oldGrand + $compAmount)) . '</td><td class="px-3 py-1.5 text-right font-bold text-emerald-700 dark:text-emerald-300">' . e(RupiahHelper::format($newGrand + $compAmount)) . '</td></tr>'
                        : '';

                    return new HtmlString(
                        '<div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">'
                        . '<table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-xs">'
                        . '<thead class="bg-gray-50 dark:bg-gray-800 font-semibold text-gray-600 dark:text-gray-300">'
                        . '<tr><th class="px-3 py-2 text-left">Keterangan</th><th class="px-3 py-2 text-right">Sebelum</th><th class="px-3 py-2 text-right">Sesudah</th></tr>'
                        . '</thead>'
                        . '<tbody class="divide-y divide-gray-200 dark:divide-gray-800">'
                        . $dateRow
                        . '<tr><td class="px-3 py-1.5 font-medium">Total Sesi</td><td class="px-3 py-1.5 text-right">' . number_format($oldSessions) . '</td><td class="px-3 py-1.5 text-right font-bold text-sky-600 dark:text-sky-400">' . number_format($newSessions) . '</td></tr>'
                        . '<tr><td class="px-3 py-1.5 font-medium">Total Lembar</td><td class="px-3 py-1.5 text-right">' . number_format($oldSheets) . '</td><td class="px-3 py-1.5 text-right font-bold text-primary-600 dark:text-primary-400">' . number_format($newSheets) . '</td></tr>'
                        . '<tr><td class="px-3 py-1.5 font-medium">Total Tunai</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($oldCash)) . '</td><td class="px-3 py-1.5 text-right font-bold text-emerald-600 dark:text-emerald-400">' . e(RupiahHelper::format($newCash)) . '</td></tr>'
                        . '<tr><td class="px-3 py-1.5 font-medium">Total QRIS</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($oldQris)) . '</td><td class="px-3 py-1.5 text-right font-bold text-primary-600 dark:text-primary-400">' . e(RupiahHelper::format($newQris)) . '</td></tr>'
                        . '<tr class="bg-gray-50/70 dark:bg-gray-800/40"><td class="px-3 py-1.5 font-bold">Grand Total</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($oldGrand)) . '</td><td class="px-3 py-1.5 text-right font-bold text-gray-900 dark:text-white">' . e(RupiahHelper::format($newGrand)) . '</td></tr>'
                        . $compRow
                        . '</tbody></table></div>'
                    );
                })
                ->columnSpanFull();

            $schema[] = Forms\Components\TextInput::make('new_total_sessions')
                ->label('Total Sesi Setelah Koreksi')
                ->helperText('Otomatis mengikuti total sesi saat ini kecuali Anda ingin mengoreksi jumlah sesi secara terpisah.')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->required()
                ->live()
                ->rules(['required', 'integer', 'min:0']);
        } else {
            $schema[] = Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 2,
            ])
                ->schema([
                    Forms\Components\TextInput::make('new_total_sessions')
                        ->label('Total Sesi Setelah Koreksi')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required()
                        ->rules(['required', 'integer', 'min:0']),

                    Forms\Components\TextInput::make('new_total_sheets')
                        ->label('Total Lembar Setelah Koreksi')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required()
                        ->rules(['required', 'integer', 'min:0']),
                ]);

            if ($isSummaryOnlyExpressSharing) {
                $schema[] = Forms\Components\Grid::make([
                    'default' => 1,
                    'sm' => 2,
                ])
                    ->schema([
                        Forms\Components\TextInput::make('new_cash_amount')
                            ->label('Total Tunai Setelah Koreksi')
                            ->rupiah()
                            ->required()
                            ->rule(static fn (): \Closure => static::nonNegativeRupiahRule())
                            ->live(onBlur: true),

                        Forms\Components\TextInput::make('new_qris_amount')
                            ->label('Total QRIS Setelah Koreksi')
                            ->rupiah()
                            ->required()
                            ->rule(static fn (): \Closure => static::nonNegativeRupiahRule())
                            ->live(onBlur: true),
                    ]);

                $schema[] = Forms\Components\Placeholder::make('express_summary_preview')
                    ->label('Ringkasan Nominal (Sebelum vs Sesudah)')
                    ->content(function (Get $get) use ($report): HtmlString {
                        $oldCash = $report ? (int) $report->total_cash_amount : 0;
                        $oldQris = $report ? (int) $report->total_qris_amount : 0;
                        $oldGrand = $report ? (int) $report->grand_total_amount : 0;

                        $newCash = max(0, static::parseNominalInput($get('new_cash_amount') ?? $oldCash));
                        $newQris = max(0, static::parseNominalInput($get('new_qris_amount') ?? $oldQris));
                        $newGrand = $newCash + $newQris;
                        $compAmount = $report ? $report->validCompensationAmount() : 0;
                        $dateRow = static::datePreviewRow($report, $get('new_report_date'));

                        $compRow = $compAmount > 0
                            ? '<tr><td class="px-3 py-1.5 font-medium">Ganti Rugi (Tetap)</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($compAmount)) . '</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($compAmount)) . '</td></tr>'
                              . '<tr class="bg-emerald-50/70 dark:bg-emerald-950/30"><td class="px-3 py-1.5 font-bold">Total Pendapatan Event</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($oldGrand + $compAmount)) . '</td><td class="px-3 py-1.5 text-right font-bold text-emerald-700 dark:text-emerald-300">' . e(RupiahHelper::format($newGrand + $compAmount)) . '</td></tr>'
                            : '';

                        return new HtmlString(
                            '<div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">'
                            . '<table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-xs">'
                            . '<thead class="bg-gray-50 dark:bg-gray-800 font-semibold text-gray-600 dark:text-gray-300">'
                            . '<tr><th class="px-3 py-2 text-left">Keterangan</th><th class="px-3 py-2 text-right">Sebelum</th><th class="px-3 py-2 text-right">Sesudah</th></tr>'
                            . '</thead>'
                            . '<tbody class="divide-y divide-gray-200 dark:divide-gray-800">'
                            . $dateRow
                            . '<tr><td class="px-3 py-1.5 font-medium">Total Tunai</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($oldCash)) . '</td><td class="px-3 py-1.5 text-right font-bold text-emerald-600 dark:text-emerald-400">' . e(RupiahHelper::format($newCash)) . '</td></tr>'
                            . '<tr><td class="px-3 py-1.5 font-medium">Total QRIS</td><td class="px-3 py-1.5 text-right">' . e(RupiahHelper::format($oldQris)) . '</td><td class="px-3 py-1.5 text-right font-bold text-primary-600 dark:text-primary-400">' . e(RupiahHelper::format($newQris)) . '</td></tr>'
                            . '<tr class="bg-gray-50/70 dark:bg-gray-800/40"><td class="px-3 py-1.5 font-bold">Grand Total</td><td class="px-3 py-1.5 text-right font-semibold">' . e(RupiahHelper::format($oldGrand)) . '</td><td class="px-3 py-1.5 text-right font-bold text-gray-900 dark:text-white">' . e(RupiahHelper::format($newGrand)) . '</td></tr>'
                            . $compRow
                            . '</tbody></table></div>'
                        );
                    })
                    ->columnSpanFull();
            }
        }

        $schema[] = Forms\Components\Textarea::make('reason')
            ->label('Alasan Koreksi')
            ->placeholder('Tuliskan alasan hasil audit operasional (wajib diisi)...')
            ->rows(2)
            ->required()
            ->maxLength(1000)
            ->rules(['required', 'string', 'max:1000'])
            ->columnSpanFull();

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public static function initialFormState(?SessionReport $report): array
    {
        $currentSessions = $report ? $report->totalSessionCount() : 0;
        $currentSheets = $report ? $report->totalSheetCount() : 0;

        $state = [
            'report_number' => $report?->report_number ?? '-',
            'new_report_date' => $report?->report_date?->format('Y-m-d'),
            'cabang_name_display' => $report?->cabang?->nama_cabang ?? '-',
            'current_total_sessions' => $currentSessions,
            'current_total_sheets' => $currentSheets,
            'new_total_sessions' => $currentSessions,
            'new_total_sheets' => $currentSheets,
            'reason' => '',
        ];

        if (static::usesJanusTransactionCorrection($report)) {
            $transactions = $report->transactions()->orderBy('id')->get();
            $rows = [];
            foreach ($transactions->values() as $idx => $trx) {
                $sheets = (int) $trx->session_count;
                $amount = (int) $trx->amount;
                $rows[] = [
                    'session_transaction_id' => $trx->id,
                    'tx_number' => '#' . ($idx + 1),
                    'payment_method' => (string) $trx->payment_method,
                    'payment_method_label' => (string) $trx->payment_method_label,
                    'old_sheets' => $sheets,
                    'old_amount' => $amount,
                    'old_amount_display' => RupiahHelper::format($amount),
                    'new_sheets' => $sheets,
                    'new_amount' => $amount,
                    'new_amount_display' => RupiahHelper::format($amount),
                ];
            }
            $state['transaction_corrections'] = $rows;
        } elseif ($report !== null && $report->isExpressSharingProfit()) {
            $state['new_cash_amount'] = (int) $report->total_cash_amount;
            $state['new_qris_amount'] = (int) $report->total_qris_amount;
        }

        return $state;
    }

    /**
     * Baris pratinjau perubahan Tanggal Sesi jika berbeda dari tanggal awal rekap.
     */
    protected static function datePreviewRow(?SessionReport $report, mixed $newReportDateRaw): string
    {
        $oldReportDate = $report?->report_date;
        $oldFormatted = $oldReportDate?->translatedFormat('d M Y') ?? '-';

        try {
            $newFormatted = filled($newReportDateRaw)
                ? Carbon::parse($newReportDateRaw)->translatedFormat('d M Y')
                : $oldFormatted;
        } catch (\Throwable) {
            return '';
        }

        if ($oldFormatted === $newFormatted) {
            return '';
        }

        return '<tr><td class="px-3 py-1.5 font-medium">Tanggal Sesi</td><td class="px-3 py-1.5 text-right">'
            . e($oldFormatted)
            . '</td><td class="px-3 py-1.5 text-right font-bold text-amber-600 dark:text-amber-400">'
            . e($newFormatted)
            . '</td></tr>';
    }

    /**
     * Hitung lembar & nominal pratinjau untuk satu baris transaksi di form koreksi audit.
     *
     * @param  array<string, mixed>  $row
     * @return array{sheets: int, amount: int}
     */
    protected static function resolvePreviewRow(
        array $row,
        ?SessionReport $report,
        bool $isExpressSharingProfit,
        PricingService $pricingService,
    ): array {
        $oldSheets = (int) ($row['old_sheets'] ?? 0);
        $oldAmount = (int) ($row['old_amount'] ?? 0);
        $sheets = is_numeric($row['new_sheets'] ?? null) ? max(0, (int) $row['new_sheets']) : $oldSheets;

        if ($isExpressSharingProfit) {
            $amount = max(0, static::parseNominalInput($row['new_amount'] ?? $oldAmount));
        } elseif ($sheets === 0) {
            $amount = 0;
        } elseif ($sheets === $oldSheets) {
            $amount = $oldAmount;
        } else {
            $amount = $pricingService->calculateSessionPrice($sheets, $report?->report_date);
        }

        return [
            'sheets' => $sheets,
            'amount' => $amount,
        ];
    }

    public static function nonNegativeRupiahRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (is_int($value) || is_float($value)) {
                if ($value < 0) {
                    $fail('Nominal tidak boleh bernilai negatif.');
                }

                return;
            }

            $rawString = trim((string) $value);
            if ($rawString === '' || str_starts_with($rawString, '-') || ! preg_match('/\d/', $rawString)) {
                $fail('Nominal harus berupa angka bulat nonnegatif (>= 0).');

                return;
            }

            if (static::parseNominalInput($rawString) < 0) {
                $fail('Nominal tidak boleh bernilai negatif.');
            }
        };
    }

    public static function parseNominalInput(mixed $raw): int
    {
        if (is_int($raw) || is_float($raw)) {
            return (int) round((float) $raw);
        }

        $rawString = trim((string) $raw);
        if ($rawString === '') {
            return 0;
        }

        if (str_starts_with($rawString, '-')) {
            return -abs(RupiahHelper::toInt(ltrim($rawString, '-')));
        }

        return RupiahHelper::toInt($rawString);
    }

    /**
     * Ekstrak map [session_transaction_id => new_sheets/new_amount], total lembar,
     * nominal ringkasan, dan daftar ID transaksi yang dihapus dari form state.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     sheets: int,
     *     transaction_sheets: array<int, int>,
     *     transaction_amounts: array<int, int>,
     *     cash_amount: ?int,
     *     qris_amount: ?int,
     *     deleted_transaction_ids: array<int, int>,
     *     new_report_date: ?string
     * }
     */
    public static function extractSubmissionPayload(?SessionReport $report, array $data): array
    {
        $newReportDate = filled($data['new_report_date'] ?? null)
            ? Carbon::parse($data['new_report_date'])->toDateString()
            : null;
        $transactionSheets = [];
        $transactionAmounts = [];
        $deletedTransactionIds = [];
        $rows = is_array($data['transaction_corrections'] ?? null) ? $data['transaction_corrections'] : [];
        $hasTxCorrectionsKey = array_key_exists('transaction_corrections', $data);

        if (static::usesTransactionPriceCorrection($report) && ($rows !== [] || $hasTxCorrectionsKey)) {
            $sumSheets = 0;
            $isExpressSharingProfit = $report !== null && $report->isExpressSharingProfit();
            $remainingTxIds = [];

            foreach ($rows as $row) {
                $txId = (int) ($row['session_transaction_id'] ?? 0);
                $sheets = (int) ($row['new_sheets'] ?? 0);
                if ($txId > 0) {
                    $remainingTxIds[] = $txId;
                    $transactionSheets[$txId] = $sheets;
                    if ($isExpressSharingProfit && array_key_exists('new_amount', $row) && $row['new_amount'] !== null && $row['new_amount'] !== '') {
                        $transactionAmounts[$txId] = static::parseNominalInput($row['new_amount']);
                    }
                }
                $sumSheets += max(0, $sheets);
            }

            if (! $isExpressSharingProfit && $report !== null && $hasTxCorrectionsKey) {
                $existingTxIds = $report->transactions()
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $deletedTransactionIds = array_values(array_diff($existingTxIds, $remainingTxIds));
            }

            return [
                'sheets' => $sumSheets,
                'transaction_sheets' => $transactionSheets,
                'transaction_amounts' => $transactionAmounts,
                'cash_amount' => null,
                'qris_amount' => null,
                'deleted_transaction_ids' => $deletedTransactionIds,
                'new_report_date' => $newReportDate,
            ];
        }

        $cashAmount = null;
        $qrisAmount = null;
        if ($report !== null && $report->isExpressSharingProfit()) {
            if (array_key_exists('new_cash_amount', $data) && $data['new_cash_amount'] !== null && $data['new_cash_amount'] !== '') {
                $cashAmount = static::parseNominalInput($data['new_cash_amount']);
            }
            if (array_key_exists('new_qris_amount', $data) && $data['new_qris_amount'] !== null && $data['new_qris_amount'] !== '') {
                $qrisAmount = static::parseNominalInput($data['new_qris_amount']);
            }
        }

        return [
            'sheets' => (int) ($data['new_total_sheets'] ?? 0),
            'transaction_sheets' => [],
            'transaction_amounts' => [],
            'cash_amount' => $cashAmount,
            'qris_amount' => $qrisAmount,
            'deleted_transaction_ids' => [],
            'new_report_date' => $newReportDate,
        ];
    }

    public function form(Form $form): Form
    {
        $report = SessionReport::with(['cabang', 'transactions'])->find($this->reportId);

        return $form
            ->schema(static::formSchema($report))
            ->statePath('data');
    }

    public function openEdit(): void
    {
        $report = SessionReport::with(['cabang', 'transactions'])->findOrFail($this->reportId);

        if (! $this->authorizeAuditCorrection($report, 'Hanya Admin atau Super Admin yang dapat melakukan koreksi audit total sesi dan lembar.')) {
            return;
        }

        $this->resetErrorBag();
        $this->fillFormFromReport($report);
        $this->isEditing = true;
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->fillFormFromReport();
        $this->isEditing = false;
    }

    public function save(): void
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();
        $report = SessionReport::with(['cabang', 'transactions'])->findOrFail($this->reportId);

        if (! $user instanceof Karyawan || ! $this->authorizeAuditCorrection($report, 'Hanya Admin atau Super Admin yang dapat menyimpan koreksi audit total sesi dan lembar.')) {
            return;
        }

        $state = $this->form->getState();
        $payload = static::extractSubmissionPayload($report, $state);

        try {
            $updated = app(SessionAuditCorrectionService::class)->correctTotals(
                $report,
                $user,
                (int) ($state['new_total_sessions'] ?? 0),
                $payload['sheets'],
                (string) ($state['reason'] ?? ''),
                $payload['transaction_sheets'],
                $payload['transaction_amounts'],
                $payload['cash_amount'],
                $payload['qris_amount'],
                $payload['deleted_transaction_ids'],
                $payload['new_report_date'],
            );

            $this->isEditing = false;
            $this->fillFormFromReport($updated);

            Notification::make()
                ->title('Koreksi audit berhasil disimpan.')
                ->body(sprintf(
                    'Rekap %s (%s) diperbarui menjadi %d sesi dan %d lembar.',
                    $updated->report_number,
                    $updated->report_date?->translatedFormat('d M Y') ?? '-',
                    $updated->totalSessionCount(),
                    $updated->totalSheetCount(),
                ))
                ->success()
                ->send();

            $this->dispatch('$refresh');
            $this->dispatch('session-report-updated');
        } catch (AuthorizationException $e) {
            $this->isEditing = false;

            Notification::make()
                ->title('Akses ditolak')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('data.' . $field, implode(' ', $messages));
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal menyimpan koreksi audit.')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function authorizeAuditCorrection(SessionReport $report, string $deniedMessage): bool
    {
        $user = Auth::user();

        if (! $user instanceof Karyawan || Gate::forUser($user)->denies('correctAuditTotals', $report)) {
            $this->isEditing = false;

            Notification::make()
                ->title('Akses ditolak')
                ->body($deniedMessage)
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    protected function fillFormFromReport(?SessionReport $report = null): void
    {
        $report ??= SessionReport::with(['cabang', 'transactions'])->find($this->reportId);

        $this->form->fill(static::initialFormState($report));
    }

    public function render()
    {
        $report = SessionReport::with(['cabang', 'auditCorrections.corrector'])->find($this->reportId);
        $user = Auth::user();
        $canCorrect = $report && $user instanceof Karyawan && Gate::forUser($user)->allows('correctAuditTotals', $report);

        return view('livewire.session-report-audit-correction', [
            'report' => $report,
            'canCorrect' => $canCorrect,
            'corrections' => $report?->auditCorrections ?? collect(),
        ]);
    }
}
