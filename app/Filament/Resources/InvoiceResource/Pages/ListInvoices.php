<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ScheduleResource;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\Schedule;
use App\Services\InvoiceScheduleSyncService;
use App\Services\InvoiceSummaryService;
use App\Utils\RupiahHelper;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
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

        $detail = app(InvoiceSummaryService::class)->getUpcomingEventByKey($eventKey);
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

    /**
     * Ambil seluruh data ringkasan untuk dashboard halaman Invoices secara efisien.
     *
     * @return array<string, mixed>
     */
    public function getDashboardViewData(): array
    {
        $service = app(InvoiceSummaryService::class);
        $today = $service->today();
        $endWindow = $today->copy()->addDays(InvoiceSummaryService::UPCOMING_DAYS);

        $upcomingEvents = $service->getUpcomingEvents($today);
        $paymentSummaryCards = $service->getPaymentStatusSummary();

        $selectedStatusCard = null;
        $statusModalInvoices = collect();

        if ($this->selectedPaymentStatus !== null) {
            $selectedStatusCard = collect($paymentSummaryCards)
                ->firstWhere('status', $this->selectedPaymentStatus);

            $statusModalInvoices = $service->getInvoicesByStatus(
                $this->selectedPaymentStatus,
                $this->statusModalSearch,
                $today,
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
            'upcomingPreviewLimit' => self::UPCOMING_PREVIEW_LIMIT,
            'showAllUpcomingEvents' => $this->showAllUpcomingEvents,
            'upcomingWindowLabel' => InvoiceSummaryService::formatEventDateRange($today, $endWindow),
            'paymentSummaryCards' => $paymentSummaryCards,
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
