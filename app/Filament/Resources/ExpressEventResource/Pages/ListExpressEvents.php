<?php

namespace App\Filament\Resources\ExpressEventResource\Pages;

use App\Filament\Resources\ExpressEventResource;
use App\Filament\Resources\ExpressEventResource\Widgets\ExpressEventStatsOverview;
use App\Models\BoothSessionHpp;
use App\Models\BoothSessionHppSetting;
use App\Models\ExpressEvent;
use App\Services\BoothHppService;
use App\Services\ExpressEventSyncService;
use App\Services\HppDashboardService;
use App\Services\HppBulkActionService;
use App\Utils\RupiahHelper;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;

class ListExpressEvents extends ListRecords
{
    protected static string $resource = ExpressEventResource::class;

    protected static string $view = 'filament.resources.express-events.pages.list-hpp';

    public ?string $activeTab = 'all'; // all, express, janus, golio

    public int $filterYear;
    public int $filterMonth;

    // Modal state for Setting Tariff
    public bool $isTariffModalOpen = false;
    public ?int $modalHppId = null;
    public ?string $modalRecapNumber = null;
    public ?int $modalSheets = null;
    public ?float $modalRate = null;

    // Modal state for Reopening HPP
    public bool $isReopenModalOpen = false;
    public ?int $reopenHppId = null;
    public string $reopenReason = '';

    // Modal state for Setting Standard Rate
    public bool $isStandardRateModalOpen = false;
    public string $modalBoothType = 'Janus';
    public ?float $modalStandardRate = null;
    public bool $applyToUnconfirmed = true;

    /** @var array<int, string> */
    public array $selectedHppRecords = [];
    public string $bulkActionChoice = '';
    public ?string $activeBulkAction = null;
    public string $bulkActionReason = '';
    public string $bulkActionNotes = '';
    public bool $bulkUpdateNotes = false;
    public int $allPage = 1;
    public int $janusPage = 1;
    public int $golioPage = 1;
    private const HPP_PAGE_SIZE = 25;

    protected $queryString = [
        'activeTab' => ['except' => 'all'],
    ];

    public function mount(): void
    {
        parent::mount();

        $this->filterYear = (int) now()->year;
        $this->filterMonth = (int) now()->month;

        // Auto sync approved recaps for Express, Janus, and Golio on load
        try {
            app(ExpressEventSyncService::class)->syncAllApprovedRecaps(auth()->user());
            app(BoothHppService::class)->syncApprovedRecaps();
        } catch (\Throwable $e) {
            // Graceful ignore during testing / migration
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Buat Event Baru')
                ->icon('heroicon-o-plus')
                ->visible(fn () => $this->activeTab === 'express'),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            ExpressEventStatsOverview::class,
        ];
    }

    public function getStartDate(): Carbon
    {
        return Carbon::createFromDate($this->filterYear, $this->filterMonth, 1)->startOfMonth();
    }

    public function getEndDate(): Carbon
    {
        return $this->getStartDate()->copy()->endOfMonth();
    }

    // ==========================================
    // Tab & Filter Handlers
    // ==========================================

    public function setTab(string $tab): void
    {
        if (! in_array($tab, ['all', 'express', 'janus', 'golio'], true)) {
            return;
        }
        $this->activeTab = $tab;
    }

    /** @return array<int, string> */
    public function getVisibleHppKeys(): array
    {
        if ($this->activeTab === 'janus') {
            return $this->janusRecords->map(fn (BoothSessionHpp $record): string => "booth:{$record->id}")->all();
        }
        if ($this->activeTab === 'golio') {
            return $this->golioRecords->map(fn (BoothSessionHpp $record): string => "booth:{$record->id}")->all();
        }
        if ($this->activeTab === 'all') {
            return $this->consolidatedRecords->map(function (array $item): string {
                return isset($item['hpp_id']) ? "booth:{$item['hpp_id']}" : "express:{$item['event_id']}";
            })->all();
        }

        return [];
    }

    /** @return array<int, string> */
    public function getCurrentPageHppKeys(): array
    {
        if ($this->activeTab === 'janus') {
            return $this->janusPageRecords->map(fn (BoothSessionHpp $record): string => "booth:{$record->id}")->all();
        }
        if ($this->activeTab === 'golio') {
            return $this->golioPageRecords->map(fn (BoothSessionHpp $record): string => "booth:{$record->id}")->all();
        }
        if ($this->activeTab === 'all') {
            return $this->consolidatedPageRecords->map(fn (array $item): string => isset($item['hpp_id']) ? "booth:{$item['hpp_id']}" : "express:{$item['event_id']}")->all();
        }
        return [];
    }

    public function selectAllVisibleHpp(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        $this->selectedHppRecords = array_values(array_unique(array_merge($this->selectedHppRecords, $this->getVisibleHppKeys())));
    }

    public function toggleSelectAllVisibleHpp(): void
    {
        $visible = $this->getVisibleHppKeys();
        if ($visible !== [] && count(array_intersect($visible, $this->selectedHppRecords)) === count($visible)) {
            $this->selectedHppRecords = array_values(array_diff($this->selectedHppRecords, $visible));
            return;
        }
        $this->selectAllVisibleHpp();
    }

    public function toggleSelectCurrentPageHpp(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        $pageKeys = $this->getCurrentPageHppKeys();
        if ($pageKeys !== [] && count(array_intersect($pageKeys, $this->selectedHppRecords)) === count($pageKeys)) {
            $this->selectedHppRecords = array_values(array_diff($this->selectedHppRecords, $pageKeys));
            return;
        }
        $this->selectedHppRecords = array_values(array_unique(array_merge($this->selectedHppRecords, $pageKeys)));
    }

    public function changeHppPage(string $list, int $page): void
    {
        $maxPage = match ($list) {
            'all' => max(1, (int) ceil($this->consolidatedRecords->count() / self::HPP_PAGE_SIZE)),
            'janus' => max(1, (int) ceil($this->janusRecords->count() / self::HPP_PAGE_SIZE)),
            'golio' => max(1, (int) ceil($this->golioRecords->count() / self::HPP_PAGE_SIZE)),
            default => 1,
        };
        $property = match ($list) {
            'all' => 'allPage',
            'janus' => 'janusPage',
            'golio' => 'golioPage',
            default => null,
        };
        if ($property !== null) {
            $this->{$property} = min($maxPage, max(1, $page));
        }
    }

    public function selectedHppSummary(): string
    {
        $labels = [];
        foreach (array_slice($this->selectedHppRecords, 0, 10) as $key) {
            if (! preg_match('/^(booth|express):(\d+)$/', $key, $matches)) {
                continue;
            }
            $labels[] = $matches[1] === 'booth'
                ? (BoothSessionHpp::with('sessionReport')->find((int) $matches[2])?->sessionReport?->report_number ?? "Rekap #{$matches[2]}")
                : (ExpressEvent::find((int) $matches[2])?->event_name ?? "Event #{$matches[2]}");
        }
        $remaining = max(0, count($this->selectedHppRecords) - count($labels));

        return count($this->selectedHppRecords) . ' event dipilih: ' . implode(', ', $labels) . ($remaining > 0 ? " dan {$remaining} lainnya." : '.');
    }

    public function deselectAllHpp(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        $this->selectedHppRecords = [];
    }

    public function selectAllExpressRecords(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        abort_unless($this->activeTab === 'express', 403, 'Pilih tab Express untuk memilih event Express.');
        $this->selectedTableRecords = $this->getAllSelectableTableRecordKeys();
    }

    public function toggleHppSelection(string $key): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        abort_unless(in_array($key, $this->getVisibleHppKeys(), true), 403, 'Event tidak berada pada daftar yang sedang ditampilkan.');

        if (in_array($key, $this->selectedHppRecords, true)) {
            $this->selectedHppRecords = array_values(array_diff($this->selectedHppRecords, [$key]));
        } else {
            $this->selectedHppRecords[] = $key;
        }
    }

    public function openSelectedBulkAction(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        abort_if($this->selectedHppRecords === [], 422, 'Pilih minimal satu event HPP terlebih dahulu.');
        abort_unless(in_array($this->bulkActionChoice, ['reopen', 'fix', 'edit', 'delete'], true), 422, 'Pilih Bulk Action yang tersedia.');

        $this->activeBulkAction = $this->bulkActionChoice;
        $this->bulkActionReason = '';
        $this->bulkActionNotes = '';
        $this->bulkUpdateNotes = false;
    }

    public function closeSelectedBulkAction(): void
    {
        $this->activeBulkAction = null;
        $this->bulkActionReason = '';
        $this->bulkActionNotes = '';
        $this->bulkUpdateNotes = false;
    }

    public function executeSelectedBulkAction(): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403);
        if (! $this->activeBulkAction || $this->selectedHppRecords === []) {
            return;
        }

        try {
            $result = app(HppBulkActionService::class)->run(
                $this->activeBulkAction,
                $this->selectedHppRecords,
                auth()->user(),
                [
                    'reason' => $this->bulkActionReason,
                    'update_notes' => $this->bulkUpdateNotes,
                    'notes' => $this->bulkActionNotes,
                ]
            );
            $successCount = count($result['success']);
            $failedCount = count($result['failed']);
            $successNames = collect($result['success'])->take(4)->pluck('label')->implode(', ');
            $failureDetails = collect($result['failed'])->take(4)
                ->map(fn (array $item): string => "{$item['label']}: {$item['reason']}")
                ->implode(' | ');
            $details = ($successCount > 0 ? "Berhasil: {$successNames}" : '')
                . ($successCount > 4 ? ' dan lainnya.' : '')
                . ($failureDetails !== '' ? " Gagal/dilewati: {$failureDetails}" : '')
                . ($failedCount > 4 ? ' dan lainnya.' : '');

            Notification::make()
                ->title('Bulk Action HPP Selesai')
                ->body("Berhasil: {$successCount}; gagal/dilewati: {$failedCount}. {$details}")
                ->color($failedCount > 0 ? 'warning' : 'success')
                ->send();

            $this->selectedHppRecords = [];
            $this->bulkActionChoice = '';
            $this->closeSelectedBulkAction();
        } catch (\Throwable $exception) {
            Notification::make()->title('Bulk Action Gagal')->body($exception->getMessage())->danger()->send();
        }
    }

    public function updatedFilterMonth(): void
    {
        // Triggers re-render with new date range
        $this->allPage = $this->janusPage = $this->golioPage = 1;
    }

    public function updatedFilterYear(): void
    {
        // Triggers re-render with new date range
        $this->allPage = $this->janusPage = $this->golioPage = 1;
    }

    public function syncRecaps(): void
    {
        $expressStats = app(ExpressEventSyncService::class)->syncAllApprovedRecaps(auth()->user());
        $boothStats = app(BoothHppService::class)->syncApprovedRecaps();

        $expressUpdated = $expressStats['events_updated'];
        $extraNotes = [];
        if (($expressStats['events_consolidated'] ?? 0) > 0) {
            $extraNotes[] = "{$expressStats['events_consolidated']} duplikat historis dikonsolidasikan";
        }
        if (($expressStats['flagged_for_verification'] ?? 0) > 0) {
            $extraNotes[] = "{$expressStats['flagged_for_verification']} event perlu verifikasi admin";
        }
        $extraText = $extraNotes !== [] ? ' (' . implode(', ', $extraNotes) . ').' : '.';

        Notification::make()
            ->title('Sinkronisasi Selesai')
            ->body(
                "Express: {$expressStats['events_created']} event baru, {$expressStats['recaps_attached']} rekap digabungkan, {$expressUpdated} diperbarui{$extraText} "
                . "Booth Janus & Golio: {$boothStats['created']} rekap baru dan {$boothStats['updated']} diperbarui."
            )
            ->success()
            ->send();
    }

    // ==========================================
    // Data Properties for Janus & Golio
    // ==========================================

    public function getJanusRecordsProperty(): Collection
    {
        return BoothSessionHpp::query()
            ->forBooth(BoothSessionHpp::BOOTH_JANUS)
            ->inPeriod($this->getStartDate(), $this->getEndDate())
            ->with(['sessionReport', 'cabang', 'latestReopenAuditLog'])
            ->orderByDesc('report_date')
            ->get();
    }

    public function getGolioRecordsProperty(): Collection
    {
        return BoothSessionHpp::query()
            ->forBooth(BoothSessionHpp::BOOTH_GOLIO)
            ->inPeriod($this->getStartDate(), $this->getEndDate())
            ->with(['sessionReport', 'cabang', 'latestReopenAuditLog'])
            ->orderByDesc('report_date')
            ->get();
    }

    public function getConsolidatedRecordsProperty(): Collection
    {
        $start = $this->getStartDate()->toDateString();
        $end = $this->getEndDate()->toDateString();

        $items = collect();

        // 1. Express Events
        $expressEvents = ExpressEvent::query()
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('start_date', [$start, $end])
                  ->orWhereBetween('end_date', [$start, $end]);
            })
            ->with(['hppSnapshots', 'recaps.sessionReport', 'latestReopenAuditLog'])
            ->get();

        foreach ($expressEvents as $ev) {
            $latestHpp = $ev->hppSnapshots->sortByDesc('version')->first();
            $items->push([
                'type' => 'Express',
                'title' => $ev->event_name,
                'date' => $ev->period_range_label,
                'sheets' => $latestHpp ? (int) $latestHpp->total_sheets : $ev->total_allocated_sheets,
                'rate' => $ev->hpp_rate_per_sheet !== null ? RupiahHelper::format($ev->hpp_rate_per_sheet) : '-',
                'total_hpp' => $latestHpp ? RupiahHelper::format($latestHpp->total_hpp) : '-',
                'status' => $ev->completeness_status_label,
                'hpp_display_status' => $this->displayHppStatus($ev->hpp_status, $ev->latestReopenAuditLog?->action),
                'status_color' => $ev->completeness_status_color,
                'raw_status' => $ev->hpp_status,
                'event_id' => $ev->id,
            ]);
        }

        // 2. Janus Records
        $janusRecords = BoothSessionHpp::query()
            ->forBooth(BoothSessionHpp::BOOTH_JANUS)
            ->inPeriod($this->getStartDate(), $this->getEndDate())
            ->with(['sessionReport', 'latestReopenAuditLog'])
            ->get();

        foreach ($janusRecords as $jr) {
            $items->push([
                'type' => 'Janus',
                'title' => $jr->sessionReport?->report_number ?? "SR-{$jr->session_report_id}",
                'date' => $jr->report_date ? $jr->report_date->format('d M Y') : '-',
                'sheets' => $jr->total_sheets,
                'rate' => $jr->formatted_rate,
                'total_hpp' => $jr->isConfirmed() ? $jr->formatted_total_hpp : '-',
                'status' => $jr->status_label,
                'hpp_display_status' => $this->displayHppStatus($jr->status, $jr->latestReopenAuditLog?->action),
                'status_color' => $jr->status_badge_color,
                'raw_status' => $jr->status,
                'hpp_id' => $jr->id,
            ]);
        }

        // 3. Golio Records
        $golioRecords = BoothSessionHpp::query()
            ->forBooth(BoothSessionHpp::BOOTH_GOLIO)
            ->inPeriod($this->getStartDate(), $this->getEndDate())
            ->with(['sessionReport', 'latestReopenAuditLog'])
            ->get();

        foreach ($golioRecords as $gr) {
            $items->push([
                'type' => 'Golio',
                'title' => $gr->sessionReport?->report_number ?? "SR-{$gr->session_report_id}",
                'date' => $gr->report_date ? $gr->report_date->format('d M Y') : '-',
                'sheets' => $gr->total_sheets,
                'rate' => $gr->formatted_rate,
                'total_hpp' => $gr->isConfirmed() ? $gr->formatted_total_hpp : '-',
                'status' => $gr->status_label,
                'hpp_display_status' => $this->displayHppStatus($gr->status, $gr->latestReopenAuditLog?->action),
                'status_color' => $gr->status_badge_color,
                'raw_status' => $gr->status,
                'hpp_id' => $gr->id,
            ]);
        }

        return $items;
    }

    public function getConsolidatedSummaryProperty(): array
    {
        return app(HppDashboardService::class)->getSummary($this->getStartDate(), $this->getEndDate());
    }

    public function getJanusPageRecordsProperty(): Collection
    {
        return $this->janusRecords->forPage($this->janusPage, self::HPP_PAGE_SIZE)->values();
    }

    public function getGolioPageRecordsProperty(): Collection
    {
        return $this->golioRecords->forPage($this->golioPage, self::HPP_PAGE_SIZE)->values();
    }

    public function getConsolidatedPageRecordsProperty(): Collection
    {
        return $this->consolidatedRecords->forPage($this->allPage, self::HPP_PAGE_SIZE)->values();
    }

    private function displayHppStatus(string $status, ?string $latestReopenAuditAction): string
    {
        if ($latestReopenAuditAction !== null
            && in_array($status, [BoothSessionHpp::STATUS_CALCULATED, ExpressEvent::HPP_CALCULATED], true)) {
            return 'Reopened';
        }

        return in_array($status, [BoothSessionHpp::STATUS_CONFIRMED, BoothSessionHpp::STATUS_POSTED, ExpressEvent::HPP_CONFIRMED, ExpressEvent::HPP_POSTED], true)
            ? 'Fixed'
            : 'Open';
    }

    public function getStandardRatesProperty(): array
    {
        $settings = BoothSessionHppSetting::all()->keyBy('booth_type');

        return [
            'Janus' => (float) ($settings['Janus']->default_rate_per_sheet ?? 2500),
            'Golio' => (float) ($settings['Golio']->default_rate_per_sheet ?? 3000),
        ];
    }

    // ==========================================
    // Actions: Set Tariff Modal
    // ==========================================

    public function openTariffModal(int $id): void
    {
        $record = BoothSessionHpp::findOrFail($id);

        $this->modalHppId = $record->id;
        $this->modalRecapNumber = $record->sessionReport?->report_number ?? "SR-{$record->session_report_id}";
        $this->modalSheets = $record->total_sheets;
        $this->modalRate = $record->hpp_rate_per_sheet !== null ? (float) $record->hpp_rate_per_sheet : null;
        $this->isTariffModalOpen = true;
    }

    public function closeTariffModal(): void
    {
        $this->isTariffModalOpen = false;
        $this->modalHppId = null;
        $this->modalRate = null;
    }

    public function saveTariff(): void
    {
        if ($this->modalHppId === null || $this->modalRate === null || $this->modalRate < 0) {
            Notification::make()
                ->title('Tarif Tidak Valid')
                ->body('Tarif per lembar harus diisi dan tidak boleh negatif.')
                ->danger()
                ->send();
            return;
        }

        $record = BoothSessionHpp::findOrFail($this->modalHppId);
        $service = app(BoothHppService::class);
        $service->setTariff($record, (float) $this->modalRate, auth()->user());

        $this->closeTariffModal();

        Notification::make()
            ->title('Tarif Berhasil Disimpan')
            ->body("Tarif Rp " . number_format($this->modalRate, 0, ',', '.') . " per lembar berhasil diterapkan.")
            ->success()
            ->send();
    }

    // ==========================================
    // Actions: Confirm
    // ==========================================

    public function confirmBoothHpp(int $id): void
    {
        $record = BoothSessionHpp::findOrFail($id);
        $service = app(BoothHppService::class);

        try {
            $service->confirmHpp($record, auth()->user());

            Notification::make()
                ->title('HPP Berhasil Dikonfirmasi')
                ->body("HPP rekap {$record->sessionReport?->report_number} sebesar " . RupiahHelper::format($record->total_hpp) . " telah disetujui.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal Konfirmasi')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    // ==========================================
    // Actions: Reopen Modal
    // ==========================================

    public function openReopenModal(int $id): void
    {
        $this->reopenHppId = $id;
        $this->reopenReason = '';
        $this->isReopenModalOpen = true;
    }

    public function closeReopenModal(): void
    {
        $this->isReopenModalOpen = false;
        $this->reopenHppId = null;
        $this->reopenReason = '';
    }

    public function submitReopen(): void
    {
        if (trim($this->reopenReason) === '') {
            Notification::make()
                ->title('Alasan Wajib Diisi')
                ->body('Harap masukkan alasan pembukaan kembali HPP.')
                ->warning()
                ->send();
            return;
        }

        $record = BoothSessionHpp::findOrFail($this->reopenHppId);
        $service = app(BoothHppService::class);

        try {
            $service->reopenHpp($record, $this->reopenReason, auth()->user());

            $this->closeReopenModal();

            Notification::make()
                ->title('HPP Berhasil Dibuka Kembali')
                ->body("Status HPP telah dikembalikan ke draft. Jurnal transaksi sebelumnya telah dibalikkan jika ada.")
                ->info()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal Membuka HPP')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    // ==========================================
    // Actions: Standard Rate Modal
    // ==========================================

    public function openStandardRateModal(string $boothType): void
    {
        $this->modalBoothType = $boothType;
        $this->modalStandardRate = $this->standardRates[$boothType] ?? 0;
        $this->applyToUnconfirmed = true;
        $this->isStandardRateModalOpen = true;
    }

    public function closeStandardRateModal(): void
    {
        $this->isStandardRateModalOpen = false;
    }

    public function saveStandardRate(): void
    {
        if ($this->modalStandardRate === null || $this->modalStandardRate < 0) {
            Notification::make()
                ->title('Tarif Tidak Valid')
                ->body('Tarif standar tidak boleh negatif.')
                ->danger()
                ->send();
            return;
        }

        $service = app(BoothHppService::class);
        $service->setStandardRate(
            $this->modalBoothType,
            (float) $this->modalStandardRate,
            $this->applyToUnconfirmed,
            auth()->user()
        );

        $this->closeStandardRateModal();

        Notification::make()
            ->title("Tarif Standar {$this->modalBoothType} Disimpan")
            ->body("Tarif standar diperbarui menjadi Rp " . number_format($this->modalStandardRate, 0, ',', '.') . " per lembar.")
            ->success()
            ->send();
    }

    // ==========================================
    // Bulk Actions
    // ==========================================

    public function bulkConfirmBooth(string $boothType): void
    {
        abort_unless(auth()->user()?->isAdminOrSuperAdmin(), 403, 'Konfirmasi massal HPP hanya dapat dilakukan Admin atau Super Admin.');
        abort_unless(in_array($boothType, [BoothSessionHpp::BOOTH_JANUS, BoothSessionHpp::BOOTH_GOLIO], true), 422, 'Jenis booth tidak valid.');
        $service = app(BoothHppService::class);
        $count = $service->bulkConfirm($boothType, $this->getStartDate(), $this->getEndDate(), auth()->user());

        Notification::make()
            ->title("Konfirmasi Massal {$boothType} Selesai")
            ->body("Berhasil mengonfirmasi {$count} rekap sesi {$boothType}.")
            ->success()
            ->send();
    }
}
