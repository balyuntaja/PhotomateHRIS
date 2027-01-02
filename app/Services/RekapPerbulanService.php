<?php

namespace App\Services;

use App\Models\BoothSessionHpp;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\SessionReport;
use App\Utils\MonthHelper;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RekapPerbulanService
{
    public const BOOTH_JANUS = 'Janus';
    public const BOOTH_GOLIO = 'Golio';
    public const BOOTH_EXPRESS = 'Express';

    public const DEFAULT_BOOTHS = [
        self::BOOTH_JANUS,
        self::BOOTH_GOLIO,
        self::BOOTH_EXPRESS,
    ];

    /**
     * Kategori pengeluaran yang secara akuntansi masuk ke HPP (Biaya Pokok).
     * Jika tidak ditemukan kategori spesifik, beban langsung cabang dihitung sebagai biaya booth.
     */
    public const HPP_PARENT_KEYWORDS = [
        'persediaan',
        'box',
        'hpp',
        'pokok',
        'bahan',
        'produksi',
        'tenant',
        'sharprof',
    ];

    /**
     * Ambil data lengkap Rekap Perbulan untuk bulan dan tahun yang dipilih.
     *
     * @return array<string, mixed>
     */
    public function getReportData(int $year, int $month): array
    {
        $start = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $end = (clone $start)->endOfMonth();

        $monthName = MonthHelper::getMonthName($month);
        $periodLabel = MonthHelper::formatPeriod($month, $year);

        // 1. Data Pendapatan per Booth untuk periode terpilih (konsisten dengan grafik tren 6 bulan)
        $monthlyBoothIncomes = $this->getUnifiedBoothIncomeByMonth($start, $end);
        $incomeData = $monthlyBoothIncomes[$start->format('Y-m')] ?? [
            self::BOOTH_JANUS => 0,
            self::BOOTH_GOLIO => 0,
            self::BOOTH_EXPRESS => 0,
        ];

        // 2. Data Lembar & Sesi dari Rekap Sesi Approved
        $sessionStats = $this->getSessionStats($start, $end);

        // 3. Data Pengeluaran per Kategori Utama dan Cabang (Matrix Expenses)
        $expenseMatrix = $this->getExpenseMatrix($start, $end);

        // 3b. Data Event Express & Alokasi HPP Periode Ini
        $expressEventsData = $this->getExpressEventsData($start, $end);
        $expressEventsData['unified_income'] = (int) ($incomeData[self::BOOTH_EXPRESS] ?? 0);

        // 3c. Data HPP Booth Janus & Golio Periode Ini
        $janusHppData = $this->getBoothHppData(self::BOOTH_JANUS, $start, $end);
        $golioHppData = $this->getBoothHppData(self::BOOTH_GOLIO, $start, $end);

        // 4. Hitung HPP, Nett Profit, Laba Ditahan per Booth
        $boothTable = $this->buildBoothTable($incomeData, $sessionStats, $expenseMatrix, $expressEventsData, $janusHppData, $golioHppData);

        // 5. Data Tabel Utang (dipertahankan untuk kompatibilitas struktur return; tidak dipakai di Summary/UI)
        $utangTable = $this->getUtangTable($start, $end);

        // 6. Summary Keuangan Bulanan (Hutang diambil langsung dari total kategori Hutang pada tabel Expenses)
        $summary = $this->buildSummary(
            $boothTable['total']['income'],
            $boothTable['total']['nett_profit'],
            $expenseMatrix['total_gaji'],
            $boothTable['total']['laba_ditahan'],
            $expenseMatrix['operational_expenses'],
            $expenseMatrix['total_hutang']
        );

        // 7. Visualisasi Charts (Donut & 6-Month Trend)
        $donutChart = $this->buildDonutChartData($boothTable['rows'], $boothTable['total']['income']);
        $trendChart = $this->buildTrendChartData($year, $month);

        return [
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $monthName,
                'label' => $periodLabel,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'summary' => $summary,
            'booth_table' => $boothTable,
            'utang_table' => $utangTable,
            'expense_matrix' => $expenseMatrix,
            'express_events_data' => $expressEventsData,
            'donut_chart' => $donutChart,
            'trend_chart' => $trendChart,
        ];
    }

    /**
     * Petakan nama cabang, nama akun keuangan, subkategori, atau source_type ke booth utama: Janus, Golio, Express, atau lainnya.
     */
    public function resolveBoothName(
        ?string $cabangName,
        ?string $accountName = null,
        ?string $categoryName = null,
        ?string $sourceType = null
    ): string {
        $cabangLower = strtolower(trim((string) $cabangName));
        $accountLower = strtolower(trim((string) $accountName));
        $categoryLower = strtolower(trim((string) $categoryName));

        if (str_contains($cabangLower, 'janus') || str_contains($accountLower, 'janus')) {
            return self::BOOTH_JANUS;
        }

        if (str_contains($cabangLower, 'golio') || str_contains($accountLower, 'golio')) {
            return self::BOOTH_GOLIO;
        }

        if (str_contains($cabangLower, 'express') || str_contains($accountLower, 'express')) {
            return self::BOOTH_EXPRESS;
        }

        if (
            $categoryLower === strtolower(SessionCompensationFinancialService::CATEGORY_NAME)
            || $sourceType === SessionCompensationFinancialService::SOURCE
        ) {
            return self::BOOTH_EXPRESS;
        }

        return filled($cabangName) ? trim((string) $cabangName) : 'Lain-lain';
    }

    /**
     * Ambil query baris transaksi pemasukan tercatat per cabang/akun/subkategori dalam rentang tanggal.
     */
    protected function queryIncomeRowsByDateRange(Carbon $start, Carbon $end): Collection
    {
        return FinancialTransaction::query()
            ->boothIncome()
            ->whereBetween('financial_transactions.transaction_date', [$start->toDateString(), $end->toDateString()])
            ->leftJoin('cabang', 'cabang.cabang_id', '=', 'financial_transactions.cabang_id')
            ->leftJoin('financial_accounts', 'financial_accounts.id', '=', 'financial_transactions.account_id')
            ->leftJoin('financial_categories', 'financial_categories.id', '=', 'financial_transactions.category_id')
            ->select([
                'financial_transactions.amount',
                'financial_transactions.transaction_date',
                'financial_transactions.source_type',
                'financial_transactions.source_id',
                'cabang.nama_cabang as branch_name',
                'financial_accounts.name as account_name',
                'financial_categories.name as category_name',
            ])
            ->get();
    }

    /**
     * Ambil pendapatan tercatat (FinancialTransaction) untuk setiap booth dalam rentang tanggal.
     * Mencakup Pendapatan Booth, Pendapatan Ganti Rugi, Pelunasan Invoice, dan pemasukan terkait lainnya.
     *
     * @return array<string, int>
     */
    public function getBoothIncome(Carbon $start, Carbon $end): array
    {
        $rows = $this->queryIncomeRowsByDateRange($start, $end);

        $incomes = [
            self::BOOTH_JANUS => 0,
            self::BOOTH_GOLIO => 0,
            self::BOOTH_EXPRESS => 0,
        ];

        foreach ($rows as $row) {
            $booth = $this->resolveBoothName(
                $row->branch_name,
                $row->account_name,
                $row->category_name,
                $row->source_type
            );
            $incomes[$booth] = ($incomes[$booth] ?? 0) + (int) $row->amount;
        }

        return $incomes;
    }

    /**
     * Agregasi pendapatan bulanan 3 booth yang konsisten antara Komposisi Pendapatan 3 Booth
     * dan Grafik Tren Pendapatan 3 Booth Dibandingkan tanpa duplikasi antara
     * FinancialTransaction (termasuk Pendapatan Ganti Rugi) dan alokasi ExpressEvent.
     *
     * @return array<string, array<string, int>> Map ['Y-m' => ['Janus' => int, 'Golio' => int, 'Express' => int]]
     */
    public function getUnifiedBoothIncomeByMonth(Carbon $start, Carbon $end): array
    {
        $monthIncomes = [];
        $cursor = $start->copy()->startOfMonth();
        $endMonth = $end->copy()->startOfMonth();

        while ($cursor->lte($endMonth)) {
            $monthIncomes[$cursor->format('Y-m')] = [
                self::BOOTH_JANUS => 0,
                self::BOOTH_GOLIO => 0,
                self::BOOTH_EXPRESS => 0,
            ];
            $cursor->addMonthNoOverflow();
        }

        $txRows = $this->queryIncomeRowsByDateRange($start, $end);

        /** @var array<string, array<int, int>> $expressReportTxByMonth */
        $expressReportTxByMonth = [];
        /** @var array<string, array<int, array{invoice_id: ?int, amount: int}>> $expressInvoiceTxsByMonth */
        $expressInvoiceTxsByMonth = [];

        foreach ($txRows as $row) {
            $ym = $row->transaction_date ? Carbon::parse($row->transaction_date)->format('Y-m') : null;
            if (! $ym || ! isset($monthIncomes[$ym])) {
                continue;
            }

            $amount = (int) $row->amount;
            $booth = $this->resolveBoothName(
                $row->branch_name,
                $row->account_name,
                $row->category_name,
                $row->source_type
            );

            if ($booth !== self::BOOTH_EXPRESS) {
                if (isset($monthIncomes[$ym][$booth])) {
                    $monthIncomes[$ym][$booth] += $amount;
                }

                continue;
            }

            if ($row->source_type === SessionReportFinancialService::SOURCE && filled($row->source_id)) {
                if (preg_match('/^(\d+)/', (string) $row->source_id, $matches)) {
                    $reportId = (int) $matches[1];
                    $expressReportTxByMonth[$ym][$reportId] = ($expressReportTxByMonth[$ym][$reportId] ?? 0) + $amount;

                    continue;
                }
            }

            if ($row->source_type === InvoiceFinancialService::SOURCE && filled($row->source_id) && ctype_digit((string) $row->source_id)) {
                $expressInvoiceTxsByMonth[$ym][] = [
                    'invoice_id' => (int) $row->source_id,
                    'amount' => $amount,
                ];

                continue;
            }

            // Mencakup Pendapatan Ganti Rugi (manual maupun session_compensation_payment) & pemasukan Express lain
            $monthIncomes[$ym][self::BOOTH_EXPRESS] += $amount;
        }

        /** @var array<string, array<int, int>> $allocatedReportRevByMonth */
        $allocatedReportRevByMonth = [];
        $allocatedEventIdsWithRevenue = [];
        $allocatedReportIdsWithRevenue = [];

        if (Schema::hasTable('express_event_recap_allocations')) {
            $allocations = DB::table('express_event_recap_allocations')
                ->join('express_event_recaps', 'express_event_recaps.id', '=', 'express_event_recap_allocations.express_event_recap_id')
                ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
                ->join('session_reports', 'session_reports.id', '=', 'express_event_recaps.session_report_id')
                ->whereNull('express_events.deleted_at')
                ->whereBetween('session_reports.report_date', [$start->toDateString(), $end->toDateString()])
                ->select([
                    'express_events.id as event_id',
                    'express_event_recaps.session_report_id',
                    'express_event_recap_allocations.allocated_revenue',
                    'session_reports.report_date',
                    'session_reports.invoice_id as report_invoice_id',
                ])
                ->get();

            foreach ($allocations as $alloc) {
                $ym = $alloc->report_date ? Carbon::parse($alloc->report_date)->format('Y-m') : null;
                if (! $ym || ! isset($monthIncomes[$ym])) {
                    continue;
                }

                $reportId = (int) $alloc->session_report_id;
                $rev = (int) $alloc->allocated_revenue;

                $allocatedReportRevByMonth[$ym][$reportId] = ($allocatedReportRevByMonth[$ym][$reportId] ?? 0) + $rev;

                if ($rev > 0) {
                    $allocatedEventIdsWithRevenue[(int) $alloc->event_id] = true;
                    $allocatedReportIdsWithRevenue[$reportId] = (int) ($alloc->report_invoice_id ?? 0);
                }
            }
        }

        $coveredInvoiceIds = [];
        if ($allocatedEventIdsWithRevenue !== [] && Schema::hasTable('express_event_invoices')) {
            $coveredInvoiceIds = DB::table('express_event_invoices')
                ->whereIn('express_event_id', array_keys($allocatedEventIdsWithRevenue))
                ->pluck('invoice_id')
                ->map(fn ($id): int => (int) $id)
                ->flip()
                ->all();
        }
        foreach ($allocatedReportIdsWithRevenue as $legacyInvoiceId) {
            if ($legacyInvoiceId > 0) {
                $coveredInvoiceIds[$legacyInvoiceId] = true;
            }
        }

        foreach (array_keys($monthIncomes) as $ym) {
            $hasAllocatedEventsInMonth = ! empty($allocatedReportRevByMonth[$ym]);
            $reportIds = array_values(array_unique(array_merge(
                array_keys($expressReportTxByMonth[$ym] ?? []),
                array_keys($allocatedReportRevByMonth[$ym] ?? []),
            )));

            foreach ($reportIds as $reportId) {
                $txRev = (int) ($expressReportTxByMonth[$ym][$reportId] ?? 0);
                $allocRev = (int) ($allocatedReportRevByMonth[$ym][$reportId] ?? 0);
                $monthIncomes[$ym][self::BOOTH_EXPRESS] += max($txRev, $allocRev);
            }

            if (! $hasAllocatedEventsInMonth) {
                foreach ($expressInvoiceTxsByMonth[$ym] ?? [] as $invTx) {
                    $invId = (int) ($invTx['invoice_id'] ?? 0);
                    if ($invId > 0 && isset($coveredInvoiceIds[$invId])) {
                        continue;
                    }

                    $monthIncomes[$ym][self::BOOTH_EXPRESS] += (int) $invTx['amount'];
                }
            }
        }

        return $monthIncomes;
    }

    /**
     * Hitung total lembar dan sesi dari Rekap Sesi yang sudah berstatus Approved.
     *
     * @return array<string, array{lembar: int, sesi: int}>
     */
    public function getSessionStats(Carbon $start, Carbon $end): array
    {
        $reports = SessionReport::query()
            ->where('status', SessionReport::STATUS_APPROVED)
            ->whereDate('report_date', '>=', $start->toDateString())
            ->whereDate('report_date', '<=', $end->toDateString())
            ->with(['cabang', 'transactions'])
            ->get();

        $inputModeService = app(BranchInputModeService::class);

        $stats = [
            self::BOOTH_JANUS => ['lembar' => 0, 'sesi' => 0],
            self::BOOTH_GOLIO => ['lembar' => 0, 'sesi' => 0],
            self::BOOTH_EXPRESS => ['lembar' => 0, 'sesi' => 0],
        ];

        foreach ($reports as $report) {
            $booth = $this->resolveBoothName($report->cabang?->nama_cabang);

            if (! isset($stats[$booth])) {
                $stats[$booth] = ['lembar' => 0, 'sesi' => 0];
            }

            if ($report->has_audit_correction) {
                $sesi = $report->totalSessionCount();
                $lembar = $report->totalSheetCount();
            } elseif ($report->cabang && $inputModeService->usesManualSessionInput($report->cabang)) {
                $sesi = (int) ($report->wedding_total_sessions ?: $report->total_transactions ?: $report->total_sessions);
                $lembar = (int) ($report->wedding_total_sheets ?: $report->total_sessions);
            } else {
                // Untuk rekap reguler: total_transactions adalah sesi foto, total_sessions adalah lembar cetak
                $sesi = (int) $report->total_transactions;
                $lembar = (int) $report->total_sessions;

                // Fallback bila sesi rekap belum terhitung
                if ($sesi === 0 && $report->transactions->isNotEmpty()) {
                    $sesi = $report->transactions->count();
                }
                if ($lembar === 0 && $report->transactions->isNotEmpty()) {
                    $lembar = (int) $report->transactions->sum('session_count');
                }
            }

            $stats[$booth]['sesi'] += $sesi;
            $stats[$booth]['lembar'] += $lembar;
        }

        return $stats;
    }

    /**
     * Ambil matriks pengeluaran per kategori utama dan cabang.
     *
     * @return array{
     *     categories: array<string>,
     *     booths: array<string>,
     *     matrix: array<string, array<string, int>>,
     *     column_totals: array<string, int>,
     *     grand_total: int,
     *     total_gaji: int,
     *     total_hutang: int,
     *     operational_expenses: int,
     *     hpp_by_booth: array<string, int>
     * }
     */
    public function getExpenseMatrix(Carbon $start, Carbon $end): array
    {
        // 1. Ambil seluruh kategori utama pengeluaran aktif dari database
        $parentCategories = FinancialParentCategory::query()
            ->where('is_active', true)
            ->where('name', '!=', FinancialParentCategory::NAME_INCOME)
            ->orderBy('id')
            ->pluck('name')
            ->all();

        // Standard categories fallback bila database belum memiliki seeder lengkap
        $defaultCategories = [
            'Box',
            'Transportasi',
            'Pengadaan Peralatan',
            'Gaji',
            'Persediaan',
            'Konsumsi',
            'Langganan',
            'Tenant/Sharprof',
            'RnD',
        ];

        $allCategories = array_values(array_unique(array_merge($parentCategories, $defaultCategories)));
        if (! in_array('Lain-lain', $allCategories, true)) {
            $allCategories[] = 'Lain-lain';
        }

        $booths = self::DEFAULT_BOOTHS;

        // Inisialisasi matriks
        $matrix = [];
        foreach ($allCategories as $cat) {
            $matrix[$cat] = [];
            foreach ($booths as $b) {
                $matrix[$cat][$b] = 0;
            }
            $matrix[$cat]['total'] = 0;
        }

        $columnTotals = array_fill_keys($booths, 0);
        $columnTotals['total'] = 0;

        // 2. Query transaksi pengeluaran
        $expenses = FinancialTransaction::query()
            ->where('financial_transactions.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            // Catatan HPP legacy berasal dari proses posting biaya produksi, bukan pembelian aktual.
            // Writer HPP telah dinonaktifkan; keluarkan sumber lama dari tabel Expenses.
            ->where(function ($query): void {
                $query->whereNull('financial_transactions.source_type')
                    ->orWhereNotIn('financial_transactions.source_type', ['booth_session_hpp', 'express_event_hpp']);
            })
            ->whereBetween('financial_transactions.transaction_date', [$start->toDateString(), $end->toDateString()])
            ->leftJoin('cabang', 'cabang.cabang_id', '=', 'financial_transactions.cabang_id')
            ->leftJoin('financial_accounts', 'financial_accounts.id', '=', 'financial_transactions.account_id')
            ->leftJoin('financial_parent_categories as direct_parent', 'direct_parent.id', '=', 'financial_transactions.parent_category_id')
            ->leftJoin('financial_categories', 'financial_categories.id', '=', 'financial_transactions.category_id')
            ->leftJoin('financial_parent_categories as cat_parent', 'cat_parent.id', '=', 'financial_categories.parent_category_id')
            ->selectRaw("
                financial_transactions.amount,
                COALESCE(direct_parent.name, cat_parent.name, 'Lain-lain') as parent_name,
                cabang.nama_cabang as branch_name,
                financial_accounts.name as account_name
            ")
            ->get();

        $totalGaji = 0;
        $totalHutang = 0;
        $hppByBooth = array_fill_keys($booths, 0);

        foreach ($expenses as $expense) {
            $cat = trim((string) $expense->parent_name);
            $booth = $this->resolveBoothName($expense->branch_name, $expense->account_name);
            $amt = (int) $expense->amount;

            if (! isset($matrix[$cat])) {
                $matrix[$cat] = array_fill_keys($booths, 0);
                $matrix[$cat]['total'] = 0;
                $allCategories[] = $cat;
            }

            if (! isset($matrix[$cat][$booth])) {
                $matrix[$cat][$booth] = 0;
            }

            $matrix[$cat][$booth] += $amt;
            $matrix[$cat]['total'] += $amt;

            $columnTotals[$booth] = ($columnTotals[$booth] ?? 0) + $amt;
            $columnTotals['total'] += $amt;

            if (strtolower($cat) === 'gaji') {
                $totalGaji += $amt;
            }

            if (strtolower($cat) === 'hutang') {
                $totalHutang += $amt;
            }

            // Identifikasi apakah kategori ini merupakan HPP booth
            if ($this->isHppCategory($cat)) {
                $hppByBooth[$booth] = ($hppByBooth[$booth] ?? 0) + $amt;
            }
        }

        // Jika belum ada pengeluaran HPP spesifik yang diinput per kategori HPP,
        // gunakan seluruh beban booth sebagai HPP booth agar perhitungan laba rugi tetap seimbang
        foreach ($booths as $b) {
            if ($hppByBooth[$b] === 0 && ($columnTotals[$b] ?? 0) > 0) {
                $hppByBooth[$b] = $columnTotals[$b];
            }
        }

        $grandTotal = $columnTotals['total'];
        $operationalExpenses = max(0, $grandTotal - $totalGaji);

        return [
            'categories' => $allCategories,
            'booths' => $booths,
            'matrix' => $matrix,
            'column_totals' => $columnTotals,
            'grand_total' => $grandTotal,
            'total_gaji' => $totalGaji,
            'total_hutang' => $totalHutang,
            'operational_expenses' => $operationalExpenses,
            'hpp_by_booth' => $hppByBooth,
        ];
    }

    /**
     * Cek apakah nama kategori merupakan bagian dari HPP.
     */
    protected function isHppCategory(string $categoryName): bool
    {
        $normalized = strtolower(trim($categoryName));
        foreach (self::HPP_PARENT_KEYWORDS as $keyword) {
            if (str_contains($normalized, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Susun baris tabel Income Per Booth beserta HPP, Nett Profit, Lembar, Sesi, dan Laba Ditahan.
     *
     * @param array<string, int> $incomeData
     * @param array<string, array{lembar: int, sesi: int}> $sessionStats
     * @param array<string, mixed> $expenseMatrix
     * @param array<string, mixed>|null $expressEventsData
     * @param array<string, mixed>|null $janusHppData
     * @param array<string, mixed>|null $golioHppData
     * @return array{rows: array<string, array<string, mixed>>, total: array<string, mixed>, express_events?: array<int, array<string, mixed>>}
     */
    public function buildBoothTable(
        array $incomeData,
        array $sessionStats,
        array $expenseMatrix,
        ?array $expressEventsData = null,
        ?array $janusHppData = null,
        ?array $golioHppData = null
    ): array {
        $booths = self::DEFAULT_BOOTHS;
        $rows = [];

        $totalIncome = 0;
        $totalHpp = 0;
        $totalNettProfit = 0;
        $totalLembar = 0;
        $totalSesi = 0;
        $totalLabaDitahan = 0;

        foreach ($booths as $booth) {
            $income = (int) ($incomeData[$booth] ?? 0);
            $hpp = (int) ($expenseMatrix['hpp_by_booth'][$booth] ?? 0);
            $lembar = (int) ($sessionStats[$booth]['lembar'] ?? 0);
            $sesi = (int) ($sessionStats[$booth]['sesi'] ?? 0);
            $isPending = false;

            // Jika booth Express memiliki data alokasi event pada periode ini, gunakan data event Express
            if ($booth === self::BOOTH_EXPRESS) {
                if ($expressEventsData && ($expressEventsData['has_events'] ?? false)) {
                    $income = array_key_exists('unified_income', $expressEventsData)
                        ? (int) $expressEventsData['unified_income']
                        : (int) $expressEventsData['income'];
                    $lembar = (int) $expressEventsData['sheets'];
                    $sesi = (int) $expressEventsData['sessions'];
                    $hpp = (int) $expressEventsData['hpp'];
                    $isPending = (bool) ($expressEventsData['has_pending'] ?? false);

                    $totalExpressLembar = (int) ($sessionStats[$booth]['lembar'] ?? 0);
                    if ($totalExpressLembar > $lembar) {
                        $isPending = true;
                    }
                } elseif ($expressEventsData !== null) {
                    // Ketika modul Event Express aktif namun belum ada event yang dibuat/dialokasikan pada periode ini
                    $hpp = 0;
                    $isPending = ($income > 0 || $lembar > 0);
                } else {
                    $hpp = (int) ($expenseMatrix['hpp_by_booth'][$booth] ?? 0);
                }
            } elseif ($booth === self::BOOTH_JANUS) {
                if ($janusHppData && ($janusHppData['has_data'] ?? false)) {
                    $hpp = (int) $janusHppData['hpp'];
                    $isPending = (bool) ($janusHppData['has_pending'] ?? false);
                    if ($lembar > (int) ($janusHppData['sheets'] ?? 0)) {
                        $isPending = true;
                    }
                } elseif ($janusHppData !== null) {
                    $hpp = 0;
                    $isPending = ($income > 0 || $lembar > 0);
                } else {
                    $hpp = (int) ($expenseMatrix['hpp_by_booth'][$booth] ?? 0);
                }
            } elseif ($booth === self::BOOTH_GOLIO) {
                if ($golioHppData && ($golioHppData['has_data'] ?? false)) {
                    $hpp = (int) $golioHppData['hpp'];
                    $isPending = (bool) ($golioHppData['has_pending'] ?? false);
                    if ($lembar > (int) ($golioHppData['sheets'] ?? 0)) {
                        $isPending = true;
                    }
                } elseif ($golioHppData !== null) {
                    $hpp = 0;
                    $isPending = ($income > 0 || $lembar > 0);
                } else {
                    $hpp = (int) ($expenseMatrix['hpp_by_booth'][$booth] ?? 0);
                }
            }

            $nettProfit = $income - $hpp;

            $hppPct = $income > 0 ? round(($hpp / $income) * 100, 2) : 0.0;
            $nettProfitPct = $income > 0 ? round(($nettProfit / $income) * 100, 2) : 0.0;

            // Rate Laba Ditahan: 25% untuk Janus & Golio, 30% untuk Express (Sharing Profit)
            $labaDitahanRate = ($booth === self::BOOTH_EXPRESS) ? 0.30 : 0.25;
            $labaDitahan = $nettProfit > 0 ? (int) round($nettProfit * $labaDitahanRate) : 0;

            $rows[$booth] = [
                'booth' => $booth,
                'income' => $income,
                'hpp' => $hpp,
                'hpp_percentage' => $hppPct,
                'nett_profit' => $nettProfit,
                'nett_profit_percentage' => $nettProfitPct,
                'total_lembar' => $lembar,
                'total_sesi' => $sesi,
                'laba_ditahan' => $labaDitahan,
                'is_pending' => $isPending,
                'hpp_pending' => $isPending,
            ];

            $totalIncome += $income;
            $totalHpp += $hpp;
            $totalNettProfit += $nettProfit;
            $totalLembar += $lembar;
            $totalSesi += $sesi;
            $totalLabaDitahan += $labaDitahan;
        }

        $totalHppPct = $totalIncome > 0 ? round(($totalHpp / $totalIncome) * 100, 2) : 0.0;
        $totalNettProfitPct = $totalIncome > 0 ? round(($totalNettProfit / $totalIncome) * 100, 2) : 0.0;

        $total = [
            'booth' => 'TOTAL',
            'income' => $totalIncome,
            'hpp' => $totalHpp,
            'hpp_percentage' => $totalHppPct,
            'nett_profit' => $totalNettProfit,
            'nett_profit_percentage' => $totalNettProfitPct,
            'total_lembar' => $totalLembar,
            'total_sesi' => $totalSesi,
            'laba_ditahan' => $totalLabaDitahan,
        ];

        return [
            'rows' => $rows,
            'total' => $total,
            'express_events' => $expressEventsData['events'] ?? [],
        ];
    }

    /**
     * Ambil data alokasi dan HPP event Express untuk rentang tanggal rekap sesi operasional.
     *
     * @return array{
     *     has_events: bool,
     *     income: int,
     *     sessions: int,
     *     sheets: int,
     *     hpp: int,
     *     has_pending: bool,
     *     events: array<int, array<string, mixed>>
     * }
     */
    public function getExpressEventsData(Carbon $start, Carbon $end): array
    {
        if (! Schema::hasTable('express_event_recap_allocations')) {
            return [
                'has_events' => false,
                'income' => 0,
                'sessions' => 0,
                'sheets' => 0,
                'hpp' => 0,
                'has_pending' => false,
                'events' => [],
            ];
        }

        $allocations = DB::table('express_event_recap_allocations')
            ->join('express_event_recaps', 'express_event_recaps.id', '=', 'express_event_recap_allocations.express_event_recap_id')
            ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
            ->join('session_reports', 'session_reports.id', '=', 'express_event_recaps.session_report_id')
            ->whereNull('express_events.deleted_at')
            ->whereBetween('session_reports.report_date', [$start->toDateString(), $end->toDateString()])
            ->select(
                'express_events.id as event_id',
                'express_events.event_name',
                'express_events.start_date',
                'express_events.end_date',
                'express_events.hpp_rate_per_sheet',
                'express_events.hpp_status',
                'express_events.reconciliation_status',
                'express_event_recap_allocations.allocated_sessions',
                'express_event_recap_allocations.allocated_sheets',
                'express_event_recap_allocations.allocated_revenue',
                'session_reports.report_date'
            )
            ->get();

        if ($allocations->isEmpty()) {
            return [
                'has_events' => false,
                'income' => 0,
                'sessions' => 0,
                'sheets' => 0,
                'hpp' => 0,
                'has_pending' => false,
                'events' => [],
            ];
        }

        $eventsMap = [];
        $totalIncome = 0;
        $totalSessions = 0;
        $totalSheets = 0;
        $totalHpp = 0;
        $hasPending = false;

        foreach ($allocations as $row) {
            $eventId = (int) $row->event_id;
            $s = (int) $row->allocated_sessions;
            $l = (int) $row->allocated_sheets;
            $r = (int) $row->allocated_revenue;

            $totalIncome += $r;
            $totalSessions += $s;
            $totalSheets += $l;

            if (! isset($eventsMap[$eventId])) {
                $isConfirmed = in_array($row->hpp_status, [ExpressEvent::HPP_CONFIRMED, ExpressEvent::HPP_POSTED], true);
                $isPending = ! $isConfirmed || $row->hpp_rate_per_sheet === null;
                if ($isPending) {
                    $hasPending = true;
                }

                $eventsMap[$eventId] = [
                    'id' => $eventId,
                    'event_name' => $row->event_name,
                    'start_date' => $row->start_date,
                    'end_date' => $row->end_date,
                    'hpp_rate_per_sheet' => $row->hpp_rate_per_sheet !== null ? (int) $row->hpp_rate_per_sheet : null,
                    'hpp_status' => $row->hpp_status,
                    'reconciliation_status' => $row->reconciliation_status,
                    'is_confirmed' => $isConfirmed,
                    'is_pending' => $isPending,
                    'sessions' => 0,
                    'sheets' => 0,
                    'revenue' => 0,
                    'hpp' => null,
                    'gross_profit' => null,
                ];
            }

            $eventsMap[$eventId]['sessions'] += $s;
            $eventsMap[$eventId]['sheets'] += $l;
            $eventsMap[$eventId]['revenue'] += $r;
        }

        foreach ($eventsMap as $eId => $eData) {
            if ($eData['is_confirmed'] && $eData['hpp_rate_per_sheet'] !== null) {
                $eHpp = (int) ($eData['sheets'] * $eData['hpp_rate_per_sheet']);
                $eventsMap[$eId]['hpp'] = $eHpp;
                $eventsMap[$eId]['gross_profit'] = $eData['revenue'] - $eHpp;
                $totalHpp += $eHpp;
            }
        }

        return [
            'has_events' => true,
            'income' => $totalIncome,
            'sessions' => $totalSessions,
            'sheets' => $totalSheets,
            'hpp' => $totalHpp,
            'has_pending' => $hasPending,
            'events' => array_values($eventsMap),
        ];
    }

    /**
     * Ambil data HPP booth per lembar (Janus / Golio) dari tabel booth_session_hpp untuk rentang tanggal operasional.
     *
     * @return array{has_data: bool, hpp: int, has_pending: bool, sheets: int, sessions: int}
     */
    public function getBoothHppData(string $boothType, Carbon $start, Carbon $end): array
    {
        if (! Schema::hasTable('booth_session_hpp')) {
            return [
                'has_data' => false,
                'hpp' => 0,
                'has_pending' => false,
                'sheets' => 0,
                'sessions' => 0,
            ];
        }

        $records = DB::table('booth_session_hpp')
            ->whereNull('deleted_at')
            ->where('booth_type', $boothType)
            ->whereDate('report_date', '>=', $start->toDateString())
            ->whereDate('report_date', '<=', $end->toDateString())
            ->get();

        if ($records->isEmpty()) {
            return [
                'has_data' => false,
                'hpp' => 0,
                'has_pending' => false,
                'sheets' => 0,
                'sessions' => 0,
            ];
        }

        $totalHpp = 0;
        $hasPending = false;
        $totalSheets = 0;
        $totalSessions = 0;

        foreach ($records as $record) {
            $totalSheets += (int) $record->total_sheets;
            $totalSessions += (int) $record->total_sessions;

            $isConfirmed = in_array($record->status, [BoothSessionHpp::STATUS_CONFIRMED, BoothSessionHpp::STATUS_POSTED], true);
            if ($isConfirmed) {
                $totalHpp += (int) $record->total_hpp;
            } else {
                $hasPending = true;
            }
        }

        return [
            'has_data' => true,
            'hpp' => $totalHpp,
            'has_pending' => $hasPending,
            'sheets' => $totalSheets,
            'sessions' => $totalSessions,
        ];
    }

    /**
     * Ambil data kewajiban utang dari pencatatan keuangan.
     *
     * @return array{rows: array<int, array<string, mixed>>, total_perbulan: int, total_utang: int}
     */
    public function getUtangTable(Carbon $start, Carbon $end): array
    {
        $transactions = FinancialTransaction::query()
            ->where('payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->where(function ($q) use ($start, $end) {
                $q->whereNull('due_date')
                    ->orWhere('due_date', '>=', $start->toDateString());
            })
            ->where('transaction_date', '<=', $end->toDateString())
            ->orderBy('due_date')
            ->get();

        $rows = [];
        $totalPerbulan = 0;
        $totalUtangSum = 0;

        foreach ($transactions as $tx) {
            $keterangan = $tx->description ?: ($tx->counterparty ?: ('Utang #' . $tx->id));

            // Hitung sisa waktu dalam bulan
            if ($tx->due_date) {
                $dueCarbon = Carbon::parse($tx->due_date);
                if ($dueCarbon->isPast() && ! $dueCarbon->isSameMonth($end)) {
                    $sisaWaktu = 1;
                } else {
                    $sisaWaktu = max(1, (int) ceil($end->floatDiffInMonths($dueCarbon, false)));
                }
            } else {
                $sisaWaktu = 1;
            }

            $totalUtang = (int) $tx->amount;
            $perbulan = (int) round($totalUtang / max(1, $sisaWaktu));

            $rows[] = [
                'id' => $tx->id,
                'keterangan' => $keterangan,
                'sisa_waktu' => $sisaWaktu,
                'total_utang' => $totalUtang,
                'perbulan' => $perbulan,
            ];

            $totalPerbulan += $perbulan;
            $totalUtangSum += $totalUtang;
        }

        return [
            'rows' => $rows,
            'total_perbulan' => $totalPerbulan,
            'total_utang' => $totalUtangSum,
        ];
    }

    /**
     * Bangun Summary Keuangan Bulanan dengan persentase relatif terhadap Total Income.
     *
     * @return array<int, array{key: string, keterangan: string, nominal: int, persentase: float, tone: string}>
     */
    public function buildSummary(
        int $income,
        int $nettProfit,
        int $gaji,
        int $labaDitahan,
        int $expenses,
        int $utang
    ): array {
        $calcPct = fn (int $val): float => $income > 0 ? round(($val / $income) * 100, 2) : 0.0;

        return [
            [
                'key' => 'income',
                'keterangan' => 'Income',
                'nominal' => $income,
                'persentase' => $income > 0 ? 100.0 : 0.0,
                'tone' => 'success', // hijau
            ],
            [
                'key' => 'nett_profit',
                'keterangan' => 'Nett Profit',
                'nominal' => $nettProfit,
                'persentase' => $calcPct($nettProfit),
                'tone' => 'success', // hijau
            ],
            [
                'key' => 'gaji',
                'keterangan' => 'Gaji',
                'nominal' => $gaji,
                'persentase' => $calcPct($gaji),
                'tone' => 'warning', // kuning
            ],
            [
                'key' => 'laba_ditahan',
                'keterangan' => 'Laba Ditahan',
                'nominal' => $labaDitahan,
                'persentase' => $calcPct($labaDitahan),
                'tone' => 'warning', // kuning
            ],
            [
                'key' => 'expenses',
                'keterangan' => 'Expenses',
                'nominal' => $expenses,
                'persentase' => $calcPct($expenses),
                'tone' => 'danger', // merah
            ],
            [
                'key' => 'utang',
                'keterangan' => 'Hutang',
                'nominal' => $utang,
                'persentase' => $calcPct($utang),
                'tone' => 'warning', // kuning
            ],
        ];
    }

    /**
     * Siapkan data Donut Chart (Komposisi Pendapatan 3 Booth).
     *
     * @param array<string, array<string, mixed>> $boothRows
     * @return array{labels: array<string>, series: array<int>, percentages: array<float>, colors: array<string>, total: int}
     */
    public function buildDonutChartData(array $boothRows, int $totalIncome): array
    {
        $colors = [
            self::BOOTH_JANUS => '#3b82f6', // Biru
            self::BOOTH_GOLIO => '#f59e0b', // Oranye / Amber
            self::BOOTH_EXPRESS => '#8b5cf6', // Ungu / Violet
        ];

        $labels = [];
        $series = [];
        $percentages = [];
        $chartColors = [];

        foreach ($boothRows as $booth => $data) {
            $amt = (int) $data['income'];
            $pct = $totalIncome > 0 ? round(($amt / $totalIncome) * 100, 1) : 0.0;

            $labels[] = $booth;
            $series[] = $amt;
            $percentages[] = $pct;
            $chartColors[] = $colors[$booth] ?? '#64748b';
        }

        return [
            'labels' => $labels,
            'series' => $series,
            'percentages' => $percentages,
            'colors' => $chartColors,
            'total' => $totalIncome,
        ];
    }

    /**
     * Siapkan data Line Chart Perbandingan Pendapatan Booth (6 Bulan Terakhir).
     *
     * @return array{labels: array<string>, datasets: array<int, array<string, mixed>>}
     */
    public function buildTrendChartData(int $year, int $month): array
    {
        $months = collect(range(5, 0))
            ->map(fn (int $offset): Carbon => Carbon::createFromDate($year, $month, 1)->subMonthsNoOverflow($offset));

        $start = $months->first()->copy()->startOfMonth();
        $end = Carbon::createFromDate($year, $month, 1)->endOfMonth();

        $monthKeys = $months->map(fn (Carbon $m) => $m->format('Y-m'))->all();
        $monthLabels = $months->map(fn (Carbon $m) => MonthHelper::formatPeriod((int) $m->month, (int) $m->year))->all();

        $monthlyIncomes = $this->getUnifiedBoothIncomeByMonth($start, $end);

        $boothSeries = [
            self::BOOTH_JANUS => [],
            self::BOOTH_GOLIO => [],
            self::BOOTH_EXPRESS => [],
        ];

        foreach ($monthKeys as $key) {
            $boothSeries[self::BOOTH_JANUS][] = (int) ($monthlyIncomes[$key][self::BOOTH_JANUS] ?? 0);
            $boothSeries[self::BOOTH_GOLIO][] = (int) ($monthlyIncomes[$key][self::BOOTH_GOLIO] ?? 0);
            $boothSeries[self::BOOTH_EXPRESS][] = (int) ($monthlyIncomes[$key][self::BOOTH_EXPRESS] ?? 0);
        }

        $datasets = [
            [
                'label' => self::BOOTH_JANUS,
                'data' => $boothSeries[self::BOOTH_JANUS],
                'borderColor' => '#3b82f6',
                'backgroundColor' => 'rgba(59, 130, 246, 0.1)',
                'tension' => 0.3,
            ],
            [
                'label' => self::BOOTH_GOLIO,
                'data' => $boothSeries[self::BOOTH_GOLIO],
                'borderColor' => '#f59e0b',
                'backgroundColor' => 'rgba(245, 158, 11, 0.1)',
                'tension' => 0.3,
            ],
            [
                'label' => self::BOOTH_EXPRESS,
                'data' => $boothSeries[self::BOOTH_EXPRESS],
                'borderColor' => '#8b5cf6',
                'backgroundColor' => 'rgba(139, 92, 246, 0.1)',
                'tension' => 0.3,
            ],
        ];

        return [
            'labels' => $monthLabels,
            'datasets' => $datasets,
        ];
    }

    /**
     * Ambil daftar opsi tahun yang tersedia untuk filter.
     *
     * @return array<int, int>
     */
    public function getAvailableYears(): array
    {
        $currentYear = (int) now()->year;

        $earliestTx = FinancialTransaction::query()
            ->min('transaction_date');

        $startYear = $earliestTx ? (int) Carbon::parse($earliestTx)->year : ($currentYear - 2);
        $startYear = min($startYear, $currentYear - 1);
        $endYear = $currentYear + 1;

        $years = [];
        for ($y = $endYear; $y >= $startYear; $y--) {
            $years[$y] = $y;
        }

        return $years;
    }
}
