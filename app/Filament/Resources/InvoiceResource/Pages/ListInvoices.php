<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Schedule;
use App\Services\InvoiceScheduleSyncService;
use App\Services\InvoiceSummaryService;
use App\Utils\MonthHelper;
use App\Utils\RupiahHelper;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class ListInvoices extends ListRecords
{
    public const UPCOMING_PREVIEW_LIMIT = 6;

    protected static string $resource = InvoiceResource::class;

    protected static string $view = 'filament.resources.invoice-resource.pages.list-invoices';

    public ?string $selectedPaymentStatus = null;

    public string $statusModalSearch = '';

    public bool $showAllUpcomingEvents = false;

    public ?string $selectedUpcomingEventKey = null;

    public ?int $scheduleTargetInvoiceId = null;

    public string $scheduleLinkMode = 'create';

    public ?int $scheduleLinkExistingId = null;

    public int $scheduleFormUsed = 1;

    public int $scheduleFormCapacity = 2;

    public ?string $scheduleFormExpressType = null;

    public ?string $scheduleFormAgreedRevenue = null;

    public ?string $scheduleFormAgreementInfo = null;

    public ?string $scheduleFormNotes = null;

    public bool $showAllPeriods = false;

    public ?int $summaryMonth = null;

    public ?int $summaryYear = null;

    public string $upcomingServiceFilter = 'all';

    public function mount(): void
    {
        parent::mount();

        $today = app(InvoiceSummaryService::class)->today();
        $this->summaryMonth ??= (int) $today->month;
        $this->summaryYear ??= (int) $today->year;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function toggleUpcomingEvents(): void
    {
        $this->authorizeInvoiceAccess();

        $this->showAllUpcomingEvents = ! $this->showAllUpcomingEvents;
    }

    public function setUpcomingServiceFilter(string $filter): void
    {
        $this->authorizeInvoiceAccess();

        $allowed = [
            'all',
            Schedule::EXPRESS_SELF_RUN,
            Schedule::EXPRESS_SEWA,
            Schedule::EXPRESS_SHARING_PROFIT,
            'non_express',
        ];

        $this->upcomingServiceFilter = in_array($filter, $allowed, true) ? $filter : 'all';
        $this->showAllUpcomingEvents = false;
    }

    public function updatedSummaryMonth(mixed $value): void
    {
        $this->authorizeInvoiceAccess();

        $month = (int) $value;
        if ($month >= 1 && $month <= 12) {
            $this->summaryMonth = $month;
        }

        $this->showAllPeriods = false;
        $this->resetPeriodViewState();
    }

    public function updatedSummaryYear(mixed $value): void
    {
        $this->authorizeInvoiceAccess();

        $year = (int) $value;
        if ($year > 0) {
            $this->summaryYear = $year;
        }

        $this->showAllPeriods = false;
        $this->resetPeriodViewState();
    }

    public function updatedShowAllPeriods(): void
    {
        $this->authorizeInvoiceAccess();

        $this->resetPeriodViewState();
    }

    public function setAllPeriods(): void
    {
        $this->authorizeInvoiceAccess();

        $this->showAllPeriods = true;
        $this->resetPeriodViewState();
    }

    public function selectCurrentPeriod(): void
    {
        $this->authorizeInvoiceAccess();

        $today = app(InvoiceSummaryService::class)->today();
        $this->summaryMonth = (int) $today->month;
        $this->summaryYear = (int) $today->year;
        $this->showAllPeriods = false;
        $this->resetPeriodViewState();
    }

    private function resetPeriodViewState(): void
    {
        $this->showAllUpcomingEvents = false;
        $this->selectedUpcomingEventKey = null;
        $this->resetPage();
    }

    public function openStatusModal(string $status): void
    {
        $this->authorizeInvoiceAccess();

        if (! in_array($status, InvoiceSummaryService::SUMMARY_STATUSES, true)) {
            return;
        }

        $this->selectedPaymentStatus = $status;
        $this->statusModalSearch = '';
    }

    public function closeStatusModal(): void
    {
        $this->selectedPaymentStatus = null;
        $this->statusModalSearch = '';
    }

    public function openEventDetailModal(string $eventKey): void
    {
        $this->authorizeInvoiceAccess();

        [$periodYear, $periodMonth] = $this->resolvedSummaryPeriod();
        $detail = app(InvoiceSummaryService::class)->getPeriodEventByKey($eventKey, $periodYear, $periodMonth);
        if ($detail === null) {
            return;
        }

        if ($detail['invoice_id'] !== null) {
            $invoice = Invoice::find($detail['invoice_id']);
            if ($invoice instanceof Invoice) {
                abort_unless(InvoiceResource::canView($invoice), 403);
            }
        }

        $this->selectedUpcomingEventKey = $eventKey;
    }

    public function closeEventDetailModal(): void
    {
        $this->selectedUpcomingEventKey = null;
    }

    public function openScheduleLinkModal(int $invoiceId): void
    {
        $this->authorizeInvoiceAccess();

        $invoice = Invoice::with(['cabang', 'invoiceItems', 'schedule'])->findOrFail($invoiceId);
        abort_unless(InvoiceResource::canView($invoice), 403);
        $this->authorizeScheduleManagement();

        if (! $invoice->canBeScheduled()) {
            Notification::make()
                ->title('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.')
                ->warning()
                ->send();

            return;
        }

        $syncService = app(InvoiceScheduleSyncService::class);
        $defaultUsed = $syncService->resolveDefaultUsedSlots($invoice);

        $this->selectedUpcomingEventKey = null;
        $this->scheduleTargetInvoiceId = (int) $invoice->id;
        $this->scheduleLinkMode = 'create';
        $this->scheduleLinkExistingId = null;
        $this->scheduleFormUsed = $defaultUsed;
        $this->scheduleFormCapacity = max(2, $defaultUsed);
        $this->scheduleFormExpressType = $invoice->resolveExpressServiceType();
        $this->scheduleFormAgreedRevenue = null;
        $this->scheduleFormAgreementInfo = null;
        $this->scheduleFormNotes = null;
        $this->resetValidation();
    }

    public function closeScheduleLinkModal(): void
    {
        $this->scheduleTargetInvoiceId = null;
        $this->scheduleLinkMode = 'create';
        $this->scheduleLinkExistingId = null;
        $this->scheduleFormAgreedRevenue = null;
        $this->scheduleFormAgreementInfo = null;
        $this->scheduleFormNotes = null;
        $this->resetValidation();
    }

    public function saveScheduleLink(): void
    {
        $this->authorizeInvoiceAccess();

        if ($this->scheduleTargetInvoiceId === null) {
            return;
        }

        $invoice = Invoice::with(['cabang', 'invoiceItems', 'schedule'])->findOrFail($this->scheduleTargetInvoiceId);
        abort_unless(InvoiceResource::canView($invoice), 403);

        $user = Auth::user();
        abort_unless($user instanceof Karyawan, 403);

        if ($this->scheduleLinkMode === 'link') {
            $this->validate([
                'scheduleLinkExistingId' => ['required', 'integer', 'exists:schedules,id'],
            ], [
                'scheduleLinkExistingId.required' => 'Pilih jadwal CMS yang akan dihubungkan.',
            ]);

            $targetSchedule = Schedule::findOrFail((int) $this->scheduleLinkExistingId);
            abort_unless(Gate::forUser($user)->allows('update', $targetSchedule), 403);
        } else {
            abort_unless(Gate::forUser($user)->allows('create', Schedule::class), 403);

            $rules = [
                'scheduleFormUsed' => ['required', 'integer', 'min:1'],
                'scheduleFormCapacity' => ['required', 'integer', 'min:1'],
            ];

            if (! $invoice->hasExplicitExpressBranch() && $invoice->isExpressRelevant()) {
                $rules['scheduleFormExpressType'] = ['required', 'in:' . implode(',', array_keys(Schedule::EXPRESS_SERVICE_OPTIONS))];
            }

            $this->validate($rules);
        }

        try {
            $options = [];
            if ($this->scheduleLinkMode === 'link') {
                $options['existing_schedule_id'] = (int) $this->scheduleLinkExistingId;
            } else {
                $options['used'] = (int) $this->scheduleFormUsed;
                $options['capacity'] = (int) $this->scheduleFormCapacity;
                $options['notes'] = $this->scheduleFormNotes;

                if ($invoice->hasExplicitExpressBranch()) {
                    $options['express_service_type'] = $invoice->resolveExpressServiceType();
                } elseif (filled($this->scheduleFormExpressType)) {
                    $options['express_service_type'] = $this->scheduleFormExpressType;
                }

                if (($options['express_service_type'] ?? null) === Schedule::EXPRESS_SHARING_PROFIT) {
                    $options['agreed_revenue'] = filled($this->scheduleFormAgreedRevenue)
                        ? RupiahHelper::toInt($this->scheduleFormAgreedRevenue)
                        : null;
                    $options['agreement_info'] = $this->scheduleFormAgreementInfo;
                }
            }

            $schedule = app(InvoiceScheduleSyncService::class)->createOrLinkFromInvoice($invoice, $options);

            $this->closeScheduleLinkModal();

            Notification::make()
                ->title('Jadwal CMS berhasil terhubung')
                ->body("Event \"{$schedule->title}\" kini terhubung dengan jadwal operasional CMS.")
                ->success()
                ->send();
        } catch (RuntimeException $e) {
            Notification::make()
                ->title('Gagal menghubungkan jadwal CMS')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function authorizeInvoiceAccess(): void
    {
        abort_unless(static::getResource()::canAccess(), 403);
    }

    private function authorizeScheduleManagement(): void
    {
        $user = Auth::user();
        abort_unless(
            $user instanceof Karyawan
                && (Gate::forUser($user)->allows('create', Schedule::class)
                    || Gate::forUser($user)->allows('updateAny', Schedule::class)
                    || $user->can('update_schedule')),
            403,
            'Anda tidak memiliki izin untuk mengelola jadwal CMS.'
        );
    }

    protected function getTableQuery(): ?Builder
    {
        $query = parent::getTableQuery();
        if (! $query instanceof Builder) {
            return null;
        }

        [$periodYear, $periodMonth] = $this->resolvedSummaryPeriod();

        return app(InvoiceSummaryService::class)->applyInvoicePeriodFilter(
            $query,
            $periodYear,
            $periodMonth,
        );
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    protected function resolvedSummaryPeriod(): array
    {
        if ($this->showAllPeriods) {
            return [null, null];
        }

        $today = app(InvoiceSummaryService::class)->today();
        $year = ($this->summaryYear !== null && $this->summaryYear > 0)
            ? (int) $this->summaryYear
            : (int) $today->year;
        $month = ($this->summaryMonth !== null && $this->summaryMonth >= 1 && $this->summaryMonth <= 12)
            ? (int) $this->summaryMonth
            : (int) $today->month;

        return [$year, $month];
    }

    /**
     * Ambil seluruh data ringkasan untuk dashboard halaman Invoices secara efisien.
     *
     * @return array<string, mixed>
     */
    public function getDashboardViewData(): array
    {
        $service = app(InvoiceSummaryService::class);
        $today = $service->today();

        [$periodYear, $periodMonth] = $this->resolvedSummaryPeriod();
        $availableYears = $service->getAvailableInvoiceYears($today);
        if ($periodYear !== null && ! array_key_exists($periodYear, $availableYears)) {
            $availableYears[$periodYear] = $periodYear;
            krsort($availableYears);
        }

        $upcomingEvents = $service->getPeriodEvents($periodYear, $periodMonth, $today);
        $hasNonExpressUpcoming = $upcomingEvents->whereNull('express_service_type')->isNotEmpty();
        $effectiveServiceFilter = ($this->upcomingServiceFilter === 'non_express' && ! $hasNonExpressUpcoming)
            ? 'all'
            : $this->upcomingServiceFilter;

        $filteredUpcomingEvents = match ($effectiveServiceFilter) {
            Schedule::EXPRESS_SELF_RUN,
            Schedule::EXPRESS_SEWA,
            Schedule::EXPRESS_SHARING_PROFIT => $upcomingEvents->where('express_service_type', $effectiveServiceFilter)->values(),
            'non_express' => $upcomingEvents->whereNull('express_service_type')->values(),
            default => $upcomingEvents,
        };
        $paymentSummaryCards = $service->getPaymentStatusSummary($periodYear, $periodMonth);

        $selectedStatusCard = null;
        $statusModalInvoices = collect();

        if ($this->selectedPaymentStatus !== null) {
            $selectedStatusCard = collect($paymentSummaryCards)
                ->firstWhere('status', $this->selectedPaymentStatus);

            $statusModalInvoices = $service->getInvoicesByStatus(
                $this->selectedPaymentStatus,
                $this->statusModalSearch,
                $today,
                $periodYear,
                $periodMonth,
            );
        }

        $selectedUpcomingEvent = $this->selectedUpcomingEventKey !== null
            ? $upcomingEvents->firstWhere('event_key', $this->selectedUpcomingEventKey)
            : null;

        $scheduleTargetInvoice = null;
        $compatibleExistingSchedules = [];
        if ($this->scheduleTargetInvoiceId !== null) {
            $scheduleTargetInvoice = Invoice::with(['cabang', 'invoiceItems', 'schedule'])->find($this->scheduleTargetInvoiceId);
            if ($scheduleTargetInvoice instanceof Invoice) {
                $compatibleExistingSchedules = $service->getCompatibleUnlinkedScheduleOptions($scheduleTargetInvoice);
            }
        }

        $user = Auth::user();
        $canViewSchedule = $user instanceof Karyawan
            && ScheduleResource::canAccess()
            && Gate::forUser($user)->allows('viewAny', Schedule::class);
        $canCreateSchedule = $user instanceof Karyawan
            && Gate::forUser($user)->allows('create', Schedule::class);
        $canUpdateSchedule = $user instanceof Karyawan
            && ($user->isAdminOrSuperAdmin() || $user->can('update_schedule'));

        return [
            'upcomingEvents' => $upcomingEvents,
            'filteredUpcomingEvents' => $filteredUpcomingEvents,
            'upcomingServiceFilter' => $effectiveServiceFilter,
            'hasNonExpressUpcoming' => $hasNonExpressUpcoming,
            'upcomingPreviewLimit' => self::UPCOMING_PREVIEW_LIMIT,
            'showAllUpcomingEvents' => $this->showAllUpcomingEvents,
            'upcomingWindowLabel' => $service->formatPeriodDateRange($periodYear, $periodMonth),
            'upcomingCompactWindowLabel' => $service->formatCompactPeriodDateRange($periodYear, $periodMonth),
            'paymentSummaryCards' => $paymentSummaryCards,
            'monthOptions' => MonthHelper::getMonthOptions(),
            'availableYears' => $availableYears,
            'summaryMonth' => $periodMonth ?? (int) $today->month,
            'summaryYear' => $periodYear ?? (int) $today->year,
            'showAllPeriods' => $this->showAllPeriods,
            'isCurrentPeriod' => ! $this->showAllPeriods
                && $periodYear === (int) $today->year
                && $periodMonth === (int) $today->month,
            'activeSummaryPeriodLabel' => $service->formatSummaryPeriodLabel($periodYear, $periodMonth),
            'selectedPaymentStatus' => $this->selectedPaymentStatus,
            'selectedStatusCard' => $selectedStatusCard,
            'statusModalInvoices' => $statusModalInvoices,
            'selectedUpcomingEvent' => $selectedUpcomingEvent,
            'scheduleTargetInvoice' => $scheduleTargetInvoice,
            'compatibleExistingSchedules' => $compatibleExistingSchedules,
            'canViewSchedule' => $canViewSchedule,
            'canManageSchedule' => $canCreateSchedule || $canUpdateSchedule,
            'canCreateSchedule' => $canCreateSchedule,
        ];
    }
}
