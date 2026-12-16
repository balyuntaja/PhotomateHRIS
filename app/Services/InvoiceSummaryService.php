<?php

namespace App\Services;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\ExpressEvent;
use App\Models\Invoice;
use App\Models\Schedule;
use App\Models\SessionReport;
use App\Models\SessionReportCompensation;
use App\Utils\MonthHelper;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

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
     * Daftar event dari modul Invoice dan CMS Schedules untuk periode bulanan yang dipilih
     * (berdasarkan Tanggal Acara / start_date dan timezone Asia/Jakarta).
     * Jika $year atau $month bernilai null (mode Semua Periode), seluruh event aktif dikembalikan.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getPeriodEvents(
        ?int $year = null,
        ?int $month = null,
        ?CarbonInterface $reference = null,
    ): Collection {
        $today = $this->today($reference);

        if ($year !== null && $month !== null) {
            [$startOfMonth, $endOfMonth] = $this->resolveMonthDateBounds($year, $month);

            return $this->collectEventCards(
                $today,
                $startOfMonth->toDateString(),
                $endOfMonth->toDateString(),
                matchOverlap: false,
                sortUpcomingFirst: false,
            );
        }

        return $this->collectEventCards(
            $today,
            null,
            null,
            matchOverlap: false,
            sortUpcomingFirst: true,
        );
    }

    /**
     * Ambil satu item detail event pada periode yang dipilih berdasarkan event_key.
     *
     * @return array<string, mixed>|null
     */
    public function getPeriodEventByKey(
        string $eventKey,
        ?int $year = null,
        ?int $month = null,
        ?CarbonInterface $reference = null,
    ): ?array {
        return $this->getPeriodEvents($year, $month, $reference)->firstWhere('event_key', $eventKey);
    }

    /**
     * Daftar event dari modul Invoice dan CMS Schedules yang berlangsung dalam rentang 30 hari ke depan
     * berdasarkan timezone Asia/Jakarta.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getUpcomingEvents(?CarbonInterface $reference = null): Collection
    {
        $today = $this->today($reference);
        $todayStr = $today->toDateString();
        $endWindowStr = $today->copy()->addDays(self::UPCOMING_DAYS)->toDateString();

        return $this->collectEventCards(
            $today,
            $todayStr,
            $endWindowStr,
            matchOverlap: true,
            sortUpcomingFirst: false,
        );
    }

    /**
     * Ambil satu item detail Event 30 Hari ke Depan berdasarkan event_key.
     *
     * @return array<string, mixed>|null
     */
    public function getUpcomingEventByKey(string $eventKey, ?CarbonInterface $reference = null): ?array
    {
        return $this->getUpcomingEvents($reference)->firstWhere('event_key', $eventKey);
    }

    /**
     * Kumpulkan kartu event dari modul Invoice dan CMS Schedules tanpa duplikasi.
     * - Invoice berstatus Draft dan Dibatalkan tidak ditampilkan.
     * - Pasangan Invoice <-> Schedule ditampilkan satu kali tanpa duplikasi.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function collectEventCards(
        Carbon $today,
        ?string $windowStart,
        ?string $windowEnd,
        bool $matchOverlap,
        bool $sortUpcomingFirst,
    ): Collection {
        $hasScheduleIntegration = Schema::hasTable('schedules') && Schema::hasColumn('schedules', 'invoice_id');

        $invoiceRelations = ['cabang', 'invoiceItems', 'sessionReports.cabang', 'sessionReports.compensation', 'expressEvents'];
        if ($hasScheduleIntegration) {
            $invoiceRelations[] = 'schedule.cabang';
        }

        $invoiceQuery = Invoice::query()
            ->with($invoiceRelations)
            ->whereNotNull('event_date')
            ->whereNotIn('status', [self::STATUS_DRAFT, self::STATUS_CANCELLED]);

        if ($windowStart !== null && $windowEnd !== null) {
            if ($matchOverlap) {
                $invoiceQuery
                    ->whereDate('event_date', '<=', $windowEnd)
                    ->where(function (Builder $query) use ($windowStart): void {
                        $query->whereDate('event_date', '>=', $windowStart)
                            ->orWhere(function (Builder $multiDay) use ($windowStart): void {
                                $multiDay->whereNotNull('event_end_date')
                                    ->whereDate('event_end_date', '>=', $windowStart);
                            });
                    });
            } else {
                $invoiceQuery
                    ->whereDate('event_date', '>=', $windowStart)
                    ->whereDate('event_date', '<=', $windowEnd);
            }
        }

        $invoices = $invoiceQuery->get();

        $items = collect();
        $emittedInvoiceIds = [];
        $emittedScheduleIds = [];

        foreach ($invoices as $invoice) {
            $schedule = ($hasScheduleIntegration && $invoice->schedule && $invoice->schedule->is_active)
                ? $invoice->schedule
                : null;

            $effectiveStart = $schedule?->start_date ?? $invoice->event_date;
            $effectiveEnd = $schedule?->end_date ?? $invoice->event_end_date;

            if (! $this->matchesEventWindow($effectiveStart, $effectiveEnd, $windowStart, $windowEnd, $matchOverlap)) {
                continue;
            }

            $emittedInvoiceIds[] = (int) $invoice->id;
            if ($schedule !== null) {
                $emittedScheduleIds[] = (int) $schedule->id;
            }

            $items->push($this->buildUpcomingEventCard($today, $invoice, $schedule));
        }

        if ($hasScheduleIntegration) {
            $extraSchedulesQuery = Schedule::query()
                ->active()
                ->with(['cabang', 'invoice.cabang', 'invoice.invoiceItems', 'invoice.sessionReports.cabang', 'invoice.sessionReports.compensation', 'invoice.expressEvents'])
                ->whereNotNull('start_date')
                ->when($emittedScheduleIds !== [], fn (Builder $q) => $q->whereNotIn('id', $emittedScheduleIds));

            if ($windowStart !== null && $windowEnd !== null) {
                if ($matchOverlap) {
                    $extraSchedulesQuery
                        ->whereDate('start_date', '<=', $windowEnd)
                        ->where('end_date', '>=', $windowStart);
                } else {
                    $extraSchedulesQuery
                        ->whereDate('start_date', '>=', $windowStart)
                        ->whereDate('start_date', '<=', $windowEnd);
                }
            }

            $extraSchedules = $extraSchedulesQuery->get();
            $matchingReportsByKey = $this->preloadSharingProfitSessionReports($extraSchedules);

            foreach ($extraSchedules as $schedule) {
                $linkedInvoice = $schedule->invoice;

                // Jangan tampilkan jadwal jika invoice terhubung masih Draft / Dibatalkan
                if ($linkedInvoice !== null) {
                    if (! $linkedInvoice->canBeScheduled()) {
                        continue;
                    }
                    if (in_array((int) $linkedInvoice->id, $emittedInvoiceIds, true)) {
                        continue;
                    }
                    $emittedInvoiceIds[] = (int) $linkedInvoice->id;
                }

                $emittedScheduleIds[] = (int) $schedule->id;
                $matchingReport = $linkedInvoice === null
                    ? $this->matchSharingProfitReportForSchedule($schedule, $matchingReportsByKey)
                    : null;

                $items->push($this->buildUpcomingEventCard($today, $linkedInvoice, $schedule, $matchingReport));
            }
        }

        $todayStr = $today->toDateString();

        return $items
            ->sort(function (array $a, array $b) use ($sortUpcomingFirst, $todayStr): int {
                if ($sortUpcomingFirst) {
                    $aUpcoming = (string) $a['sort_end_date'] >= $todayStr;
                    $bUpcoming = (string) $b['sort_end_date'] >= $todayStr;

                    if ($aUpcoming !== $bUpcoming) {
                        return $aUpcoming ? -1 : 1;
                    }

                    if (! $aUpcoming && ! $bUpcoming) {
                        $cmpStartDesc = strcmp((string) $b['sort_start_date'], (string) $a['sort_start_date']);
                        if ($cmpStartDesc !== 0) {
                            return $cmpStartDesc;
                        }

                        $cmpEndDesc = strcmp((string) $b['sort_end_date'], (string) $a['sort_end_date']);
                        if ($cmpEndDesc !== 0) {
                            return $cmpEndDesc;
                        }

                        return ($b['id'] <=> $a['id']);
                    }
                }

                $cmpStart = strcmp((string) $a['sort_start_date'], (string) $b['sort_start_date']);
                if ($cmpStart !== 0) {
                    return $cmpStart;
                }

                $cmpEnd = strcmp((string) $a['sort_end_date'], (string) $b['sort_end_date']);
                if ($cmpEnd !== 0) {
                    return $cmpEnd;
                }

                return ($a['id'] <=> $b['id']);
            })
            ->values();
    }

    /**
     * Daftar schedule CMS aktif yang belum terhubung ke invoice manapun
     * dan kompatibel dengan jenis layanan Express pada invoice target.
     *
     * @return array<int, string>
     */
    public function getCompatibleUnlinkedScheduleOptions(Invoice $invoice): array
    {
        if (! Schema::hasTable('schedules') || ! Schema::hasColumn('schedules', 'invoice_id')) {
            return [];
        }

        $invoiceType = $invoice->hasExplicitExpressBranch() ? $invoice->resolveExpressServiceType() : null;

        return Schedule::query()
            ->whereNull('invoice_id')
            ->where('is_active', true)
            ->when($invoiceType !== null, function (Builder $query) use ($invoiceType): void {
                $query->where(function (Builder $sub) use ($invoiceType): void {
                    $sub->where('express_service_type', $invoiceType)
                        ->orWhereNull('express_service_type');
                });
            })
            ->orderBy('start_date', 'asc')
            ->get()
            ->mapWithKeys(function (Schedule $schedule): array {
                $range = self::formatEventDateRange($schedule->start_date, $schedule->end_date);
                $typeLabel = $schedule->service_type_label;

                return [
                    $schedule->id => "{$schedule->title} ({$range} · {$typeLabel})",
                ];
            })
            ->all();
    }

    private function matchesEventWindow(
        ?CarbonInterface $startDate,
        ?CarbonInterface $endDate,
        ?string $windowStart,
        ?string $windowEnd,
        bool $matchOverlap,
    ): bool {
        if (! $startDate) {
            return false;
        }

        if ($windowStart === null || $windowEnd === null) {
            return true;
        }

        if ($matchOverlap) {
            return $this->isDateRangeWithinWindow($startDate, $endDate, $windowStart, $windowEnd);
        }

        $startStr = $startDate->format('Y-m-d');

        return $startStr >= $windowStart && $startStr <= $windowEnd;
    }

    private function isDateRangeWithinWindow(
        ?CarbonInterface $startDate,
        ?CarbonInterface $endDate,
        string $todayStr,
        string $endWindowStr,
    ): bool {
        if (! $startDate) {
            return false;
        }

        $startStr = $startDate->format('Y-m-d');
        $endStr = ($endDate && $endDate->format('Y-m-d') > $startStr)
            ? $endDate->format('Y-m-d')
            : $startStr;

        return $startStr <= $endWindowStr && $endStr >= $todayStr;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUpcomingEventCard(
        Carbon $today,
        ?Invoice $invoice,
        ?Schedule $schedule,
        ?SessionReport $matchedSharingProfitReport = null,
    ): array {
        $rawStart = $schedule?->start_date ?? $invoice?->event_date;
        $rawEnd = $schedule?->end_date ?? $invoice?->event_end_date;

        $start = Carbon::parse($rawStart->toDateString(), self::TIMEZONE)->startOfDay();
        $end = $rawEnd && $rawEnd->gt($rawStart)
            ? Carbon::parse($rawEnd->toDateString(), self::TIMEZONE)->startOfDay()
            : $start->copy();

        $daysUntil = (int) $today->diffInDays($start, false);
        $isPast = $end->lt($today);

        if ($start->lt($today) && $end->gte($today)) {
            $relativeLabel = 'Sedang berlangsung';
            $isUrgent = true;
        } elseif ($isPast) {
            $relativeLabel = 'Selesai';
            $isUrgent = false;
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

        $amounts = $invoice ? $this->resolvePaymentAmounts($invoice) : [
            'total' => 0,
            'paid_amount' => 0,
            'remaining_amount' => 0,
        ];

        $dateBadge = self::formatDateBadge($start, $end);
        $expressType = $this->resolveCardExpressType($invoice, $schedule);
        $serviceTypeLabel = $expressType !== null
            ? (Schedule::EXPRESS_SERVICE_OPTIONS[$expressType] ?? 'Express')
            : ($schedule?->service_type_label ?? 'Selain Express');

        $eventName = $schedule?->title ?: (string) ($invoice?->event_name ?? '');
        $clientName = (string) ($invoice?->client_name ?: ($schedule?->client_name ?: ''));
        $eventLocation = (string) ($schedule?->event_location ?: ($invoice?->event_location ?: ''));
        $personInCharge = (string) ($schedule?->person_in_charge ?: ($invoice?->person_in_charge ?: ''));

        $sharingProfitInfo = $this->resolveSharingProfitInfo(
            $expressType,
            $invoice,
            $schedule,
            $amounts,
            $matchedSharingProfitReport
        );

        $eventKey = $invoice !== null
            ? 'inv-'.$invoice->id
            : 'sch-'.$schedule->id;

        $hasSchedule = $schedule !== null && (bool) $schedule->is_active;

        return [
            'event_key' => $eventKey,
            'id' => $invoice !== null ? (int) $invoice->id : (int) $schedule->id,
            'invoice_id' => $invoice ? (int) $invoice->id : null,
            'schedule_id' => $schedule ? (int) $schedule->id : null,
            'has_invoice' => $invoice !== null,
            'has_schedule' => $hasSchedule,
            'invoice_number' => $invoice?->invoice_number ?? $schedule?->invoice_number,
            'event_name' => $eventName,
            'client_name' => $clientName,
            'event_location' => $eventLocation,
            'person_in_charge' => $personInCharge,
            'service_category' => $expressType !== null ? Schedule::CATEGORY_EXPRESS : ($schedule?->service_category ?? Schedule::CATEGORY_NON_EXPRESS),
            'express_service_type' => $expressType,
            'service_type_label' => $serviceTypeLabel,
            'event_date_label' => self::formatEventDateRange($start, $end),
            'compact_date_label' => self::formatCompactEventDateRange($start, $end),
            'sort_start_date' => $start->toDateString(),
            'sort_end_date' => $end->toDateString(),
            'date_badge' => $dateBadge,
            'relative_day_label' => $relativeLabel,
            'is_urgent' => $isUrgent,
            'is_past' => $isPast,
            'total' => $amounts['total'],
            'formatted_total' => $invoice !== null ? RupiahHelper::format($amounts['total']) : null,
            'paid_amount' => $amounts['paid_amount'],
            'formatted_paid_amount' => $invoice !== null ? RupiahHelper::format($amounts['paid_amount']) : null,
            'remaining_amount' => $amounts['remaining_amount'],
            'formatted_remaining_amount' => $invoice !== null ? RupiahHelper::format($amounts['remaining_amount']) : null,
            'status' => $invoice?->status,
            'sharing_profit_info' => $sharingProfitInfo,
            'used_slots' => $schedule?->used,
            'capacity_slots' => $schedule?->capacity,
            'sync_status_label' => $schedule?->sync_status_label,
            'detail_url' => $invoice !== null
                ? $this->resolveDetailUrl((int) $invoice->id)
                : $this->resolveScheduleUrl((int) $schedule->id),
            'invoice_url' => $invoice !== null ? $this->resolveDetailUrl((int) $invoice->id) : null,
            'schedule_url' => $schedule !== null ? $this->resolveScheduleUrl((int) $schedule->id) : null,
            'create_schedule_url' => ($invoice !== null && ! $hasSchedule)
                ? ScheduleResource::getUrl('create', ['invoice_id' => $invoice->id])
                : null,
        ];
    }

    private function resolveCardExpressType(?Invoice $invoice, ?Schedule $schedule): ?string
    {
        if ($invoice !== null && $invoice->hasExplicitExpressBranch()) {
            return $invoice->resolveExpressServiceType();
        }

        if ($schedule !== null && $schedule->isExpress() && filled($schedule->express_service_type)) {
            return $schedule->express_service_type;
        }

        if ($invoice !== null) {
            return $invoice->resolveExpressServiceType();
        }

        return null;
    }

    /**
     * @param  array{total: int, paid_amount: int, remaining_amount: int}  $amounts
     * @return array{revenue_amount: int|null, formatted_revenue: string|null, revenue_label: string|null, agreement_info: string|null, has_info: bool}
     */
    private function resolveSharingProfitInfo(
        ?string $expressType,
        ?Invoice $invoice,
        ?Schedule $schedule,
        array $amounts,
        ?SessionReport $matchedReport = null,
    ): array {
        if ($expressType !== Schedule::EXPRESS_SHARING_PROFIT) {
            return [
                'revenue_amount' => null,
                'formatted_revenue' => null,
                'revenue_label' => null,
                'agreement_info' => null,
                'has_info' => false,
            ];
        }

        $revenueAmount = null;
        $revenueLabel = null;
        $agreementParts = [];

        if (filled($schedule?->agreement_info)) {
            $agreementParts[] = trim((string) $schedule->agreement_info);
        }

        $report = $matchedReport;
        if ($report === null && $invoice !== null) {
            $report = $invoice->sessionReports
                ->sortByDesc(fn (SessionReport $r): int => $r->status === SessionReport::STATUS_APPROVED ? 1 : 0)
                ->first();
        }

        if ($report !== null) {
            if ((int) $report->grand_total_amount > 0) {
                $revenueAmount = (int) $report->grand_total_amount;
                $revenueLabel = 'Pendapatan Rekap';
            }

            $comp = $report->compensation;
            if ($comp instanceof SessionReportCompensation) {
                if ($comp->min_revenue !== null) {
                    $agreementParts[] = 'Min. Omzet '.RupiahHelper::format($comp->min_revenue);
                }
                if ($comp->hasObligation() && (int) $comp->agreed_compensation_amount > 0) {
                    $agreementParts[] = 'Kesepakatan Ganti Rugi '.RupiahHelper::format($comp->agreed_compensation_amount);
                }
                if (filled($comp->agreement_notes)) {
                    $agreementParts[] = trim((string) $comp->agreement_notes);
                }
            }
        }

        if ($revenueAmount === null && $invoice !== null && $invoice->expressEvents->isNotEmpty()) {
            $eventRevenue = (int) $invoice->expressEvents->sum(fn (ExpressEvent $e): int => (int) $e->effective_revenue);
            if ($eventRevenue > 0) {
                $revenueAmount = $eventRevenue;
                $revenueLabel = 'Pendapatan Event';
            }
        }

        if ($revenueAmount === null && $schedule?->agreed_revenue !== null) {
            $revenueAmount = (int) $schedule->agreed_revenue;
            $revenueLabel = 'Estimasi / Kesepakatan';
        }

        if ($revenueAmount === null && $invoice !== null) {
            $revenueAmount = $amounts['total'];
            $revenueLabel = 'Total Invoice';
        }

        $agreementInfo = $agreementParts !== [] ? implode(' · ', array_unique($agreementParts)) : null;

        return [
            'revenue_amount' => $revenueAmount,
            'formatted_revenue' => $revenueAmount !== null ? RupiahHelper::format($revenueAmount) : null,
            'revenue_label' => $revenueLabel,
            'agreement_info' => $agreementInfo,
            'has_info' => $revenueAmount !== null || $agreementInfo !== null,
        ];
    }

    /**
     * Batch-fetch rekap sesi Express Sharing Profit yang beririsan dengan jadwal tanpa invoice
     * untuk menghindari query N+1.
     *
     * @param  Collection<int, Schedule>  $schedules
     * @return Collection<string, SessionReport>
     */
    private function preloadSharingProfitSessionReports(Collection $schedules): Collection
    {
        $unlinkedSharingSchedules = $schedules->filter(
            fn (Schedule $s): bool => $s->invoice_id === null && $s->express_service_type === Schedule::EXPRESS_SHARING_PROFIT
        );

        if ($unlinkedSharingSchedules->isEmpty()) {
            return collect();
        }

        $dates = $unlinkedSharingSchedules
            ->map(fn (Schedule $s): ?string => $s->start_date?->toDateString())
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($dates === []) {
            return collect();
        }

        $minDate = min($dates);
        $maxDate = max($dates);

        $reports = SessionReport::query()
            ->with(['cabang', 'compensation'])
            ->whereHas('cabang', fn (Builder $q) => $q->whereRaw('LOWER(nama_cabang) LIKE ?', ['%sharing profit%']))
            ->where(function (Builder $q) use ($minDate, $maxDate): void {
                $q->where(function (Builder $byEventDate) use ($minDate, $maxDate): void {
                    $byEventDate->whereDate('event_date', '>=', $minDate)
                        ->whereDate('event_date', '<=', $maxDate);
                })->orWhere(function (Builder $byReportDate) use ($minDate, $maxDate): void {
                    $byReportDate->whereNull('event_date')
                        ->whereDate('report_date', '>=', $minDate)
                        ->whereDate('report_date', '<=', $maxDate);
                });
            })
            ->orderByDesc('id')
            ->get();

        $map = collect();
        foreach ($reports as $report) {
            $date = ($report->event_date ?? $report->report_date)?->toDateString();
            $name = strtolower(trim((string) $report->event_note));
            if ($date !== null && $name !== '') {
                $key = $date.'|'.$name;
                if (! $map->has($key)) {
                    $map->put($key, $report);
                }
            }
        }

        return $map;
    }

    /**
     * @param  Collection<string, SessionReport>  $reportsByKey
     */
    private function matchSharingProfitReportForSchedule(Schedule $schedule, Collection $reportsByKey): ?SessionReport
    {
        if ($schedule->express_service_type !== Schedule::EXPRESS_SHARING_PROFIT || $reportsByKey->isEmpty()) {
            return null;
        }

        $date = $schedule->start_date?->toDateString();
        $title = strtolower(trim((string) $schedule->title));
        if ($date === null || $title === '') {
            return null;
        }

        return $reportsByKey->get($date.'|'.$title);
    }

    private function resolveScheduleUrl(int $scheduleId): string
    {
        return ScheduleResource::getUrl('edit', ['record' => $scheduleId]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveMonthDateBounds(int $year, int $month): array
    {
        $safeYear = max(1, $year);
        $safeMonth = max(1, min(12, $month));
        $startOfMonth = Carbon::create($safeYear, $safeMonth, 1, 0, 0, 0, self::TIMEZONE)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return [$startOfMonth, $endOfMonth];
    }

    /**
     * Terapkan filter periode bulanan berdasarkan Tanggal Acara (`event_date`).
     * Jika $year atau $month bernilai null (mode Semua Periode), query tidak dibatasi tanggal.
     */
    public function applyInvoicePeriodFilter(
        Builder $query,
        ?int $year = null,
        ?int $month = null
    ): Builder {
        if ($year === null || $month === null) {
            return $query;
        }

        [$startOfMonth, $endOfMonth] = $this->resolveMonthDateBounds($year, $month);

        return $query
            ->whereDate('event_date', '>=', $startOfMonth->toDateString())
            ->whereDate('event_date', '<=', $endOfMonth->toDateString());
    }

    /**
     * Daftar tahun yang tersedia dari Tanggal Acara pada database (plus tahun berjalan).
     *
     * @return array<int, int>
     */
    public function getAvailableInvoiceYears(?CarbonInterface $reference = null): array
    {
        $currentYear = (int) $this->today($reference)->year;

        $invoiceDates = Invoice::query()
            ->whereNotNull('event_date')
            ->select('event_date')
            ->distinct()
            ->pluck('event_date');

        $years = $this->extractYearsFromDates($invoiceDates);

        if (Schema::hasTable('schedules')) {
            $scheduleDates = Schedule::query()
                ->active()
                ->whereNotNull('start_date')
                ->select('start_date')
                ->distinct()
                ->pluck('start_date');

            $years = $years->merge($this->extractYearsFromDates($scheduleDates));
        }

        $sortedYears = $years
            ->push($currentYear)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $options = [];
        foreach ($sortedYears as $year) {
            $options[(int) $year] = (int) $year;
        }

        return $options;
    }

    /**
     * @param  Collection<int, mixed>  $dates
     * @return Collection<int, int>
     */
    private function extractYearsFromDates(Collection $dates): Collection
    {
        return $dates
            ->map(function (mixed $date): ?int {
                if ($date instanceof CarbonInterface) {
                    return (int) $date->year;
                }

                if (is_string($date) && preg_match('/^(\d{4})/', $date, $matches) === 1) {
                    return (int) $matches[1];
                }

                return null;
            })
            ->filter(fn (?int $year): bool => $year !== null && $year > 0);
    }

    /**
     * Label periode aktif untuk UI ringkasan invoice.
     */
    public function formatSummaryPeriodLabel(?int $year = null, ?int $month = null): string
    {
        if ($year === null || $month === null) {
            return 'Semua Periode';
        }

        return MonthHelper::formatPeriod(max(1, min(12, $month)), $year);
    }

    /**
     * Rentang tanggal lengkap untuk periode bulanan yang dipilih (atau "Semua Periode").
     */
    public function formatPeriodDateRange(?int $year = null, ?int $month = null): string
    {
        if ($year === null || $month === null) {
            return 'Semua Periode';
        }

        [$startOfMonth, $endOfMonth] = $this->resolveMonthDateBounds($year, $month);

        return self::formatEventDateRange($startOfMonth, $endOfMonth);
    }

    /**
     * Rentang tanggal ringkas untuk periode bulanan yang dipilih (atau "Semua Periode").
     */
    public function formatCompactPeriodDateRange(?int $year = null, ?int $month = null): string
    {
        if ($year === null || $month === null) {
            return 'Semua Periode';
        }

        [$startOfMonth, $endOfMonth] = $this->resolveMonthDateBounds($year, $month);

        return self::formatCompactEventDateRange($startOfMonth, $endOfMonth);
    }

    /**
     * Ringkasan 3 kartu status pembayaran (Belum Dibayar, Sebagian Dibayar, Lunas)
     * menggunakan satu query agregat database sesuai periode Tanggal Acara yang dipilih.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPaymentStatusSummary(?int $year = null, ?int $month = null): array
    {
        $query = $this->applyInvoicePeriodFilter(Invoice::query(), $year, $month);

        $rows = $query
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
        ?CarbonInterface $reference = null,
        ?int $year = null,
        ?int $month = null
    ): Collection {
        if (! in_array($status, self::SUMMARY_STATUSES, true)) {
            return collect();
        }

        $today = $this->today($reference);
        $todayStr = $today->toDateString();

        $query = $this->applyInvoicePeriodFilter(Invoice::query(), $year, $month);

        $invoices = $query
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
     */
    public static function formatEventDateRange(?CarbonInterface $startDate, ?CarbonInterface $endDate = null): string
    {
        return self::formatDateRangeInternal(
            $startDate,
            $endDate,
            static fn (CarbonInterface $date): string => MonthHelper::getMonthName((int) $date->month),
            padDay: false,
        );
    }

    /**
     * Format tanggal acara ringkas (contoh: "08 Des 2026", "29–31 Okt 2026")
     * untuk tampilan kartu agenda event di menu Invoices.
     */
    public static function formatCompactEventDateRange(?CarbonInterface $startDate, ?CarbonInterface $endDate = null): string
    {
        return self::formatDateRangeInternal(
            $startDate,
            $endDate,
            static fn (CarbonInterface $date): string => self::SHORT_MONTH_NAMES[(int) $date->month] ?? '',
            padDay: true,
        );
    }

    private static function formatDateRangeInternal(
        ?CarbonInterface $startDate,
        ?CarbonInterface $endDate,
        callable $monthResolver,
        bool $padDay,
    ): string {
        if (! $startDate) {
            return '-';
        }

        $formatDay = static fn (CarbonInterface $date): string => $padDay
            ? str_pad((string) $date->day, 2, '0', STR_PAD_LEFT)
            : (string) $date->day;

        $startMonth = $monthResolver($startDate);

        if (! $endDate || $endDate->format('Y-m-d') <= $startDate->format('Y-m-d')) {
            return $formatDay($startDate).' '.$startMonth.' '.$startDate->year;
        }

        $endMonth = $monthResolver($endDate);

        if ((int) $startDate->year === (int) $endDate->year && (int) $startDate->month === (int) $endDate->month) {
            return $formatDay($startDate).'–'.$formatDay($endDate).' '.$startMonth.' '.$startDate->year;
        }

        if ((int) $startDate->year === (int) $endDate->year) {
            return $formatDay($startDate).' '.$startMonth.' – '.$formatDay($endDate).' '.$endMonth.' '.$endDate->year;
        }

        return $formatDay($startDate).' '.$startMonth.' '.$startDate->year
            .' – '
            .$formatDay($endDate).' '.$endMonth.' '.$endDate->year;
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
