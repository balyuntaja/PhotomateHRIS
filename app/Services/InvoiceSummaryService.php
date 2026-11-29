<?php

namespace App\Services;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Utils\MonthHelper;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class InvoiceSummaryService
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const UPCOMING_DAYS = 30;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_UNPAID = 'Belum Dibayar';

    public const STATUS_PARTIAL = 'Sebagian Dibayar';

    public const STATUS_PAID = 'Lunas';

    public const STATUS_CANCELLED = 'Dibatalkan';

    /**
     * Singkatan nama bulan Bahasa Indonesia untuk komponen Date Badge agenda.
     *
     * @var array<int, string>
     */
    private const SHORT_MONTH_NAMES = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    /**
     * Tiga kategori status pembayaran aktual yang dipantau pada kartu ringkasan
     * (Invoice Draft dan Dibatalkan tidak dimasukkan).
     *
     * @var array<int, string>
     */
    public const SUMMARY_STATUSES = [
        self::STATUS_UNPAID,
        self::STATUS_PARTIAL,
        self::STATUS_PAID,
    ];

    /**
     * Tanggal hari ini (00:00:00) menggunakan timezone Asia/Jakarta.
     */
    public function today(?CarbonInterface $reference = null): Carbon
    {
        return ($reference ? Carbon::instance($reference) : Carbon::now())
            ->setTimezone(self::TIMEZONE)
            ->startOfDay();
    }

    /**
     * Daftar event dari modul Invoice yang berlangsung dalam rentang 30 hari ke depan
     * berdasarkan timezone Asia/Jakarta:
     * - Event yang sudah lewat (tanggal selesai < hari ini) tidak ditampilkan.
     * - Event multi-hari ditampilkan satu kali dengan seluruh rentang tanggalnya.
     * - Diurutkan berdasarkan tanggal acara paling dekat.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getUpcomingEvents(?CarbonInterface $reference = null): Collection
    {
        $today = $this->today($reference);
        $todayStr = $today->toDateString();
        $endWindowStr = $today->copy()->addDays(self::UPCOMING_DAYS)->toDateString();

        $invoices = Invoice::query()
            ->select([
                'id',
                'invoice_number',
                'client_name',
                'event_name',
                'event_location',
                'event_date',
                'event_end_date',
                'total',
                'down_payment',
                'status',
            ])
            ->whereNotNull('event_date')
            ->where('status', '!=', self::STATUS_CANCELLED)
            ->whereDate('event_date', '<=', $endWindowStr)
            ->where(function (Builder $query) use ($todayStr): void {
                $query->whereDate('event_date', '>=', $todayStr)
                    ->orWhere(function (Builder $multiDay) use ($todayStr): void {
                        $multiDay->whereNotNull('event_end_date')
                            ->whereDate('event_end_date', '>=', $todayStr);
                    });
            })
            ->orderBy('event_date', 'asc')
            ->orderBy('event_end_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return $invoices->map(function (Invoice $invoice) use ($today): array {
            $start = Carbon::parse($invoice->event_date->toDateString(), self::TIMEZONE)->startOfDay();
            $end = $invoice->event_end_date && $invoice->event_end_date->gt($invoice->event_date)
                ? Carbon::parse($invoice->event_end_date->toDateString(), self::TIMEZONE)->startOfDay()
                : $start->copy();

            $daysUntil = (int) $today->diffInDays($start, false);

            if ($start->lt($today) && $end->gte($today)) {
                $relativeLabel = 'Sedang berlangsung';
                $isUrgent = true;
            } elseif ($daysUntil === 0) {
                $relativeLabel = 'Hari ini';
                $isUrgent = true;
            } elseif ($daysUntil === 1) {
                $relativeLabel = 'Besok';
                $isUrgent = true;
            } else {
                $relativeLabel = $daysUntil.' hari lagi';
                $isUrgent = $daysUntil <= 3;
            }

            $amounts = $this->resolvePaymentAmounts($invoice);
            $dateBadge = self::formatDateBadge($invoice->event_date, $invoice->event_end_date);

            return [
                'id' => (int) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'event_name' => (string) $invoice->event_name,
                'client_name' => (string) $invoice->client_name,
                'event_location' => (string) ($invoice->event_location ?? ''),
                'event_date_label' => self::formatEventDateRange($invoice->event_date, $invoice->event_end_date),
                'date_badge' => $dateBadge,
                'relative_day_label' => $relativeLabel,
                'is_urgent' => $isUrgent,
                'total' => $amounts['total'],
                'formatted_total' => RupiahHelper::format($amounts['total']),
                'paid_amount' => $amounts['paid_amount'],
                'remaining_amount' => $amounts['remaining_amount'],
                'status' => (string) $invoice->status,
                'detail_url' => $this->resolveDetailUrl((int) $invoice->id),
            ];
        });
    }

    /**
     * Ringkasan jumlah dan nilai seluruh invoice berdasarkan 3 status pembayaran utama
     * menggunakan satu query agregasi (tanpa query berulang per kartu).
     * Invoice berstatus Draft maupun Dibatalkan tidak dihitung.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPaymentStatusSummary(): array
    {
        $rows = Invoice::query()
            ->selectRaw(
                'status, '.
                'COUNT(*) as invoice_count, '.
                'COALESCE(SUM(total), 0) as total_amount, '.
                'COALESCE(SUM(CASE '.
                    'WHEN COALESCE(down_payment, 0) <= 0 THEN 0 '.
                    'WHEN COALESCE(down_payment, 0) > COALESCE(total, 0) THEN COALESCE(total, 0) '.
                    'ELSE COALESCE(down_payment, 0) '.
                'END), 0) as paid_dp_amount'
            )
            ->whereIn('status', self::SUMMARY_STATUSES)
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $configs = [
            self::STATUS_UNPAID => [
                'theme' => 'orange',
                'description' => 'Menunggu pembayaran dari klien',
            ],
            self::STATUS_PARTIAL => [
                'theme' => 'blue',
                'description' => 'DP sudah masuk, menunggu pelunasan',
            ],
            self::STATUS_PAID => [
                'theme' => 'green',
                'description' => 'Pembayaran telah lunas sepenuhnya',
            ],
        ];

        $cards = [];

        foreach ($configs as $status => $meta) {
            $row = $rows->get($status);
            $count = (int) ($row->invoice_count ?? 0);
            $totalAmount = max(0, (int) round((float) ($row->total_amount ?? 0)));
            $paidDpAmount = max(0, (int) round((float) ($row->paid_dp_amount ?? 0)));

            if ($status === self::STATUS_PAID) {
                $paidAmount = $totalAmount;
                $remainingAmount = 0;
            } elseif ($status === self::STATUS_PARTIAL) {
                $paidAmount = min($totalAmount, $paidDpAmount);
                $remainingAmount = max(0, $totalAmount - $paidAmount);
            } else {
                $paidAmount = 0;
                $remainingAmount = $totalAmount;
            }

            $cards[] = [
                'status' => $status,
                'label' => $status,
                'theme' => $meta['theme'],
                'description' => $meta['description'],
                'count' => $count,
                'total_amount' => $totalAmount,
                'formatted_total_amount' => RupiahHelper::format($totalAmount),
                'paid_amount' => $paidAmount,
                'formatted_paid_amount' => RupiahHelper::format($paidAmount),
                'remaining_amount' => $remainingAmount,
                'formatted_remaining_amount' => RupiahHelper::format($remainingAmount),
            ];
        }

        return $cards;
    }

    /**
     * Daftar lengkap invoice untuk status pembayaran yang dipilih pada modal detail.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getInvoicesByStatus(
        string $status,
        ?string $search = null,
        ?CarbonInterface $reference = null
    ): Collection {
        if (! in_array($status, self::SUMMARY_STATUSES, true)) {
            return collect();
        }

        $today = $this->today($reference);
        $todayStr = $today->toDateString();

        $invoices = Invoice::query()
            ->select([
                'id',
                'invoice_number',
                'client_name',
                'event_name',
                'event_date',
                'event_end_date',
                'invoice_date',
                'total',
                'down_payment',
                'status',
            ])
            ->where('status', $status)
            ->when(filled($search), function (Builder $query) use ($search): void {
                $term = '%'.trim((string) $search).'%';
                $query->where(function (Builder $sub) use ($term): void {
                    $sub->where('invoice_number', 'like', $term)
                        ->orWhere('event_name', 'like', $term)
                        ->orWhere('client_name', 'like', $term);
                });
            })
            ->get();

        // Urutkan event yang belum lewat (paling dekat dulu), diikuti event lampau (terbaru dulu)
        $sorted = $invoices->sort(function (Invoice $a, Invoice $b) use ($todayStr): int {
            $aEnd = ($a->event_end_date && $a->event_date && $a->event_end_date->gt($a->event_date))
                ? $a->event_end_date->toDateString()
                : $a->event_date?->toDateString();
            $bEnd = ($b->event_end_date && $b->event_date && $b->event_end_date->gt($b->event_date))
                ? $b->event_end_date->toDateString()
                : $b->event_date?->toDateString();

            $aUpcoming = $aEnd !== null && $aEnd >= $todayStr;
            $bUpcoming = $bEnd !== null && $bEnd >= $todayStr;

            if ($aUpcoming !== $bUpcoming) {
                return $aUpcoming ? -1 : 1;
            }

            if ($aUpcoming && $bUpcoming) {
                $cmp = strcmp((string) $a->event_date?->toDateString(), (string) $b->event_date?->toDateString());

                return $cmp !== 0 ? $cmp : ($a->id <=> $b->id);
            }

            $aDate = $a->event_date?->toDateString() ?? $a->invoice_date?->toDateString() ?? '';
            $bDate = $b->event_date?->toDateString() ?? $b->invoice_date?->toDateString() ?? '';
            $cmp = strcmp($bDate, $aDate);

            return $cmp !== 0 ? $cmp : ($b->id <=> $a->id);
        })->values();

        return $sorted->map(function (Invoice $invoice): array {
            $amounts = $this->resolvePaymentAmounts($invoice);

            return [
                'id' => (int) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'event_name' => (string) $invoice->event_name,
                'client_name' => (string) $invoice->client_name,
                'event_date_label' => self::formatEventDateRange($invoice->event_date, $invoice->event_end_date),
                'total' => $amounts['total'],
                'formatted_total' => RupiahHelper::format($amounts['total']),
                'paid_amount' => $amounts['paid_amount'],
                'formatted_paid_amount' => RupiahHelper::format($amounts['paid_amount']),
                'has_paid_amount' => $amounts['paid_amount'] > 0,
                'remaining_amount' => $amounts['remaining_amount'],
                'formatted_remaining_amount' => RupiahHelper::format($amounts['remaining_amount']),
                'status' => (string) $invoice->status,
                'detail_url' => $this->resolveDetailUrl((int) $invoice->id),
                'pdf_url' => route('invoice.pdf', $invoice->id),
            ];
        });
    }

    /**
     * Format tanggal atau rentang tanggal acara dalam Bahasa Indonesia.
     * Contoh:
     * - 1 hari: "10 Oktober 2026"
     * - Multi-hari bulan & tahun sama: "29–31 Oktober 2026"
     * - Multi-hari beda bulan, tahun sama: "30 Oktober – 2 November 2026"
     * - Multi-hari beda tahun: "30 Desember 2026 – 2 Januari 2027"
     */
    public static function formatEventDateRange(?CarbonInterface $startDate, ?CarbonInterface $endDate = null): string
    {
        if (! $startDate) {
            return '-';
        }

        $startMonth = MonthHelper::getMonthName((int) $startDate->month);

        if (! $endDate || $endDate->format('Y-m-d') <= $startDate->format('Y-m-d')) {
            return $startDate->day.' '.$startMonth.' '.$startDate->year;
        }

        $endMonth = MonthHelper::getMonthName((int) $endDate->month);

        if ((int) $startDate->year === (int) $endDate->year && (int) $startDate->month === (int) $endDate->month) {
            return $startDate->day.'–'.$endDate->day.' '.$startMonth.' '.$startDate->year;
        }

        if ((int) $startDate->year === (int) $endDate->year) {
            return $startDate->day.' '.$startMonth.' – '.$endDate->day.' '.$endMonth.' '.$endDate->year;
        }

        return $startDate->day.' '.$startMonth.' '.$startDate->year
            .' – '
            .$endDate->day.' '.$endMonth.' '.$endDate->year;
    }

    /**
     * Data presentasi Date Badge berbentuk kotak tanggal untuk agenda event.
     *
     * @return array{month_label: string, day_label: string, is_multi_day: bool}
     */
    public static function formatDateBadge(?CarbonInterface $startDate, ?CarbonInterface $endDate = null): array
    {
        if (! $startDate) {
            return [
                'month_label' => '-',
                'day_label' => '-',
                'is_multi_day' => false,
            ];
        }

        $startMonth = self::SHORT_MONTH_NAMES[(int) $startDate->month] ?? '';

        if (! $endDate || $endDate->format('Y-m-d') <= $startDate->format('Y-m-d')) {
            return [
                'month_label' => $startMonth,
                'day_label' => (string) $startDate->day,
                'is_multi_day' => false,
            ];
        }

        $endMonth = self::SHORT_MONTH_NAMES[(int) $endDate->month] ?? '';
        $sameMonth = (int) $startDate->year === (int) $endDate->year
            && (int) $startDate->month === (int) $endDate->month;

        return [
            'month_label' => $sameMonth ? $startMonth : ($startMonth.'–'.$endMonth),
            'day_label' => $startDate->day.'–'.$endDate->day,
            'is_multi_day' => true,
        ];
    }

    /**
     * Hitung total nilai invoice, nominal yang sudah dibayar, dan sisa pembayaran
     * secara konsisten sesuai status pembayaran modul Invoice.
     *
     * @return array{total: int, paid_amount: int, remaining_amount: int}
     */
    public function resolvePaymentAmounts(Invoice $invoice): array
    {
        $total = max(0, (int) round((float) ($invoice->total ?? 0)));
        $rawDp = max(0, (int) round((float) ($invoice->down_payment ?? 0)));

        if ($invoice->status === self::STATUS_PAID) {
            return [
                'total' => $total,
                'paid_amount' => $total,
                'remaining_amount' => 0,
            ];
        }

        if ($invoice->status === self::STATUS_PARTIAL) {
            $paid = min($total, $rawDp);

            return [
                'total' => $total,
                'paid_amount' => $paid,
                'remaining_amount' => max(0, $total - $paid),
            ];
        }

        return [
            'total' => $total,
            'paid_amount' => 0,
            'remaining_amount' => $total,
        ];
    }

    private function resolveDetailUrl(int $invoiceId): string
    {
        return InvoiceResource::getUrl('edit', ['record' => $invoiceId]);
    }
}
