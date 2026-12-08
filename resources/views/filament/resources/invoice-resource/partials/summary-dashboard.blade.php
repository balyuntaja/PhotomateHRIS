@php
    /**
     * @var \Illuminate\Support\Collection<int, array<string, mixed>> $upcomingEvents
     * @var int $upcomingPreviewLimit
     * @var bool $showAllUpcomingEvents
     * @var array<int, array<string, mixed>> $paymentSummaryCards
     * @var string $upcomingWindowLabel
     * @var string|null $selectedPaymentStatus
     * @var \Illuminate\Support\Collection<int, array<string, mixed>> $statusModalInvoices
     * @var array<string, mixed>|null $selectedStatusCard
     * @var array<string, mixed>|null $selectedUpcomingEvent
     * @var \App\Models\Invoice|null $scheduleTargetInvoice
     * @var array<int, string> $compatibleExistingSchedules
     * @var bool $canViewSchedule
     * @var bool $canManageSchedule
     * @var bool $canCreateSchedule
     */

    $statusBadgeClasses = static function (?string $status): string {
        return match ($status) {
            'Belum Dibayar' => 'bg-orange-50 text-orange-700 ring-1 ring-inset ring-orange-600/20 dark:bg-orange-500/15 dark:text-orange-300 dark:ring-orange-400/25',
            'Sebagian Dibayar' => 'bg-blue-50 text-blue-700 ring-1 ring-inset ring-blue-600/20 dark:bg-blue-500/15 dark:text-blue-300 dark:ring-blue-400/25',
            'Lunas' => 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20 dark:bg-emerald-500/15 dark:text-emerald-300 dark:ring-emerald-400/25',
            'Draft' => 'bg-gray-100 text-gray-600 ring-1 ring-inset ring-gray-500/15 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-600/30',
            'Dibatalkan' => 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20 dark:bg-rose-500/15 dark:text-rose-300 dark:ring-rose-400/25',
            default => 'bg-gray-100 text-gray-600 ring-1 ring-inset ring-gray-500/15 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-600/30',
        };
    };

    $serviceTheme = static function (?string $expressType): array {
        return match ($expressType) {
            \App\Models\Schedule::EXPRESS_SELF_RUN => [
                'card' => 'border-l-4 border-l-indigo-500 border-gray-200/90 hover:border-indigo-300 hover:bg-indigo-50/20 dark:border-gray-800 dark:border-l-indigo-500 dark:hover:border-indigo-500/60 dark:hover:bg-indigo-950/15',
                'badge' => 'bg-indigo-50 text-indigo-700 ring-1 ring-inset ring-indigo-600/20 dark:bg-indigo-500/15 dark:text-indigo-300 dark:ring-indigo-400/25',
                'icon' => 'heroicon-m-cpu-chip',
                'dateIcon' => 'text-indigo-500 dark:text-indigo-400',
                'dateText' => 'text-indigo-700 dark:text-indigo-300',
                'titleHover' => 'hover:text-indigo-600 dark:hover:text-indigo-400',
                'amountText' => 'text-indigo-700 dark:text-indigo-300',
            ],
            \App\Models\Schedule::EXPRESS_SEWA => [
                'card' => 'border-l-4 border-l-sky-500 border-gray-200/90 hover:border-sky-300 hover:bg-sky-50/20 dark:border-gray-800 dark:border-l-sky-500 dark:hover:border-sky-500/60 dark:hover:bg-sky-950/15',
                'badge' => 'bg-sky-50 text-sky-700 ring-1 ring-inset ring-sky-600/20 dark:bg-sky-500/15 dark:text-sky-300 dark:ring-sky-400/25',
                'icon' => 'heroicon-m-camera',
                'dateIcon' => 'text-sky-500 dark:text-sky-400',
                'dateText' => 'text-sky-700 dark:text-sky-300',
                'titleHover' => 'hover:text-sky-600 dark:hover:text-sky-400',
                'amountText' => 'text-sky-700 dark:text-sky-300',
            ],
            \App\Models\Schedule::EXPRESS_SHARING_PROFIT => [
                'card' => 'border-l-4 border-l-purple-500 border-gray-200/90 hover:border-purple-300 hover:bg-purple-50/20 dark:border-gray-800 dark:border-l-purple-500 dark:hover:border-purple-500/60 dark:hover:bg-purple-950/15',
                'badge' => 'bg-purple-50 text-purple-700 ring-1 ring-inset ring-purple-600/20 dark:bg-purple-500/15 dark:text-purple-300 dark:ring-purple-400/25',
                'icon' => 'heroicon-m-chart-pie',
                'dateIcon' => 'text-purple-500 dark:text-purple-400',
                'dateText' => 'text-purple-700 dark:text-purple-300',
                'titleHover' => 'hover:text-purple-600 dark:hover:text-purple-400',
                'amountText' => 'text-purple-700 dark:text-purple-300',
            ],
            default => [
                'card' => 'border-l-4 border-l-slate-400 border-gray-200/90 hover:border-primary-300 hover:bg-primary-50/20 dark:border-gray-800 dark:border-l-slate-500 dark:hover:border-primary-500/50 dark:hover:bg-gray-800/70',
                'badge' => 'bg-slate-100 text-slate-700 ring-1 ring-inset ring-slate-500/20 dark:bg-slate-700/40 dark:text-slate-300 dark:ring-slate-500/30',
                'icon' => 'heroicon-m-calendar-days',
                'dateIcon' => 'text-primary-500 dark:text-primary-400',
                'dateText' => 'text-primary-700 dark:text-primary-300',
                'titleHover' => 'hover:text-primary-600 dark:hover:text-primary-400',
                'amountText' => 'text-primary-700 dark:text-white',
            ],
        };
    };

    $previewLimit = $upcomingPreviewLimit ?? 6;
    $isExpanded = $showAllUpcomingEvents ?? false;
    $totalUpcomingCount = $upcomingEvents->count();
    $hasMoreUpcomingEvents = $totalUpcomingCount > $previewLimit;
    $visibleUpcomingEvents = ($hasMoreUpcomingEvents && ! $isExpanded)
        ? $upcomingEvents->take($previewLimit)
        : $upcomingEvents;
@endphp

<div class="space-y-5" data-testid="invoice-summary-dashboard">
    {{-- A. Section: Event 30 Hari ke Depan (Compact Event Cards) --}}
    <section
        aria-labelledby="upcoming-events-heading"
        class="rounded-2xl border border-gray-200/80 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900"
    >
        {{-- Header Section (Ringkas) --}}
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-2.5 sm:px-5 dark:border-gray-800">
            <div class="flex items-center gap-2.5">
                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-inset ring-primary-200/70 dark:bg-primary-500/15 dark:text-primary-300 dark:ring-primary-500/30">
                    <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
                </div>

                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <h2 id="upcoming-events-heading" class="text-sm font-semibold tracking-tight text-gray-900 sm:text-base dark:text-white">
                            Event 30 Hari ke Depan
                        </h2>
                        <span class="inline-flex items-center rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700 ring-1 ring-inset ring-primary-600/15 dark:bg-primary-500/15 dark:text-primary-300 dark:ring-primary-400/25">
                            {{ $totalUpcomingCount }} Event
                        </span>
                    </div>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">
                        Periode {{ $upcomingWindowLabel }} · Terintegrasi dengan CMS Schedules
                    </p>
                </div>
            </div>

            {{-- Legenda Ringkas Jenis Layanan --}}
            <div class="flex flex-wrap items-center gap-1 text-[10.5px] font-medium">
                <span class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2 py-0.5 text-indigo-700 ring-1 ring-inset ring-indigo-600/20 dark:bg-indigo-500/15 dark:text-indigo-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-indigo-500"></span>
                    Express Self Run
                </span>
                <span class="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-sky-700 ring-1 ring-inset ring-sky-600/20 dark:bg-sky-500/15 dark:text-sky-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-sky-500"></span>
                    Express Sewa
                </span>
                <span class="inline-flex items-center gap-1 rounded-full bg-purple-50 px-2 py-0.5 text-purple-700 ring-1 ring-inset ring-purple-600/20 dark:bg-purple-500/15 dark:text-purple-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-purple-500"></span>
                    Express Sharing Profit
                </span>
            </div>
        </div>

        @if ($upcomingEvents->isEmpty())
            <div class="flex flex-col items-center justify-center px-4 py-6 text-center sm:px-5">
                <div class="mb-2 flex h-9 w-9 items-center justify-center rounded-xl bg-gray-50 text-gray-400 ring-1 ring-inset ring-gray-200/70 dark:bg-gray-800/80 dark:text-gray-500 dark:ring-gray-700/60">
                    <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
                </div>
                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                    Tidak ada event dalam 30 hari ke depan
                </p>
                <p class="mt-0.5 max-w-md text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                    Belum ada jadwal acara aktif pada rentang {{ $upcomingWindowLabel }} dari modul Invoice maupun CMS Schedules.
                </p>
            </div>
        @else
            <div class="p-3 sm:p-4">
                <div
                    data-testid="upcoming-events-grid"
                    class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3"
                >
                    @foreach ($visibleUpcomingEvents as $event)
                        @php
                            $theme = $serviceTheme($event['express_service_type'] ?? null);
                            $isSharingProfit = ($event['express_service_type'] ?? null) === \App\Models\Schedule::EXPRESS_SHARING_PROFIT;
                            $sharingInfo = $event['sharing_profit_info'] ?? ['has_info' => false];
                        @endphp

                        <article
                            x-data
                            x-on:click="if (!$event.target.closest('a, button')) $wire.openEventDetailModal('{{ $event['event_key'] }}')"
                            data-upcoming-event="{{ $event['invoice_number'] ?? $event['event_key'] }}"
                            data-service-type="{{ $event['express_service_type'] ?? 'non_express' }}"
                            data-schedule-status="{{ $event['has_schedule'] ? 'scheduled' : 'unscheduled' }}"
                            class="group relative flex cursor-pointer flex-col justify-between rounded-xl border bg-white p-3 shadow-sm transition-all duration-150 hover:shadow-md dark:bg-gray-900 {{ $theme['card'] }}"
                        >
                            <div class="min-w-0">
                                {{-- Baris 1: Jenis Layanan, Status Jadwal CMS, & Waktu Menuju Event --}}
                                <div class="flex flex-wrap items-center justify-between gap-1">
                                    <div class="flex min-w-0 flex-wrap items-center gap-1">
                                        <span class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap {{ $theme['badge'] }}">
                                            <x-filament::icon :icon="$theme['icon']" class="h-2.5 w-2.5 shrink-0" />
                                            <span>{{ $event['service_type_label'] }}</span>
                                        </span>

                                        @if ($event['has_schedule'])
                                            <span class="inline-flex items-center gap-0.5 rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-emerald-700 ring-1 ring-inset ring-emerald-600/20 dark:bg-emerald-500/15 dark:text-emerald-300">
                                                <x-filament::icon icon="heroicon-m-check-circle" class="h-2.5 w-2.5 shrink-0" />
                                                <span>Terjadwal di CMS</span>
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-0.5 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-amber-700 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-300">
                                                <x-filament::icon icon="heroicon-m-clock" class="h-2.5 w-2.5 shrink-0" />
                                                <span>Belum Terjadwal</span>
                                            </span>
                                        @endif
                                    </div>

                                    <span @class([
                                        'inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap',
                                        'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-300 dark:ring-amber-400/25' => $event['is_urgent'],
                                        'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' => ! $event['is_urgent'],
                                    ])>
                                        {{ $event['relative_day_label'] }}
                                    </span>
                                </div>

                                {{-- Baris 2: Tanggal Acara --}}
                                <div class="mt-1.5 flex items-center gap-1 text-[11px] font-semibold {{ $theme['dateText'] }}">
                                    <x-filament::icon icon="heroicon-m-calendar" class="h-3 w-3 shrink-0 {{ $theme['dateIcon'] }}" />
                                    <span class="truncate">{{ $event['event_date_label'] }}</span>
                                </div>

                                {{-- Baris 3: Nama Event, Client Name, & Invoice Number --}}
                                <div class="mt-1 min-w-0">
                                    <button
                                        type="button"
                                        wire:click="openEventDetailModal('{{ $event['event_key'] }}')"
                                        title="{{ $event['event_name'] }}"
                                        class="line-clamp-2 w-full cursor-pointer text-left text-[13.5px] leading-snug font-bold tracking-tight break-words text-gray-900 transition-colors duration-150 focus:outline-none dark:text-white {{ $theme['titleHover'] }}"
                                    >
                                        {{ $event['event_name'] }}
                                    </button>

                                    <div class="mt-0.5 flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                        <span class="max-w-full truncate font-medium text-gray-700 dark:text-gray-300">
                                            {{ filled($event['client_name']) ? $event['client_name'] : ($isSharingProfit ? 'Mitra Sharing Profit' : '-') }}
                                        </span>

                                        <span class="text-gray-300 dark:text-gray-600">·</span>

                                        @if (filled($event['invoice_number']))
                                            <span class="max-w-full truncate font-mono text-[10.5px] text-gray-400 dark:text-gray-500">
                                                {{ $event['invoice_number'] }}
                                            </span>
                                        @elseif ($isSharingProfit)
                                            <span class="truncate text-[10.5px] italic text-purple-600/80 dark:text-purple-400/80">
                                                Jadwal Non-Invoice
                                            </span>
                                        @else
                                            <span class="truncate text-[10.5px] text-gray-400 dark:text-gray-500">
                                                Jadwal CMS
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                {{-- Info Pendapatan / Kesepakatan Khusus Express Sharing Profit (Jika Tersedia) --}}
                                @if ($isSharingProfit && ($sharingInfo['has_info'] ?? false))
                                    <div class="mt-1.5 rounded-md border border-purple-200/70 bg-purple-50/50 px-2 py-1 text-[10.5px] leading-tight text-purple-900 dark:border-purple-700/40 dark:bg-purple-950/30 dark:text-purple-200">
                                        @if (filled($sharingInfo['formatted_revenue'] ?? null) && ! $event['has_invoice'])
                                            <p class="truncate font-semibold">
                                                {{ $sharingInfo['revenue_label'] }}: {{ $sharingInfo['formatted_revenue'] }}
                                            </p>
                                        @endif
                                        @if (filled($sharingInfo['agreement_info'] ?? null))
                                            <p class="line-clamp-1 text-[10.5px] text-purple-700 dark:text-purple-300" title="{{ $sharingInfo['agreement_info'] }}">
                                                {{ $sharingInfo['agreement_info'] }}
                                            </p>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            <div class="mt-2 space-y-1.5 border-t border-gray-100 pt-1.5 dark:border-gray-800">
                                {{-- Baris 4: Status Pembayaran & Total Invoice --}}
                                <div class="flex items-center justify-between gap-2">
                                    @if ($event['has_invoice'] && filled($event['status']))
                                        <span class="inline-flex shrink-0 items-center rounded px-1.5 py-0.5 text-[10.5px] font-medium whitespace-nowrap {{ $statusBadgeClasses($event['status']) }}">
                                            {{ $event['status'] }}
                                        </span>
                                    @elseif ($isSharingProfit)
                                        <span class="inline-flex shrink-0 items-center rounded bg-purple-50 px-1.5 py-0.5 text-[10.5px] font-medium whitespace-nowrap text-purple-700 ring-1 ring-inset ring-purple-600/20 dark:bg-purple-500/15 dark:text-purple-300">
                                            Sharing Profit
                                        </span>
                                    @else
                                        <span class="inline-flex shrink-0 items-center rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-medium whitespace-nowrap text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                            Jadwal CMS
                                        </span>
                                    @endif

                                    <div class="flex min-w-0 items-center">
                                        @if ($event['has_invoice'] && filled($event['formatted_total']))
                                            <span class="truncate text-[13px] font-bold tabular-nums {{ $theme['amountText'] }}">
                                                {{ $event['formatted_total'] }}
                                            </span>
                                        @elseif ($isSharingProfit && filled($sharingInfo['formatted_revenue'] ?? null))
                                            <span class="truncate text-[13px] font-bold tabular-nums {{ $theme['amountText'] }}">
                                                {{ $sharingInfo['formatted_revenue'] }}
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                {{-- Baris 5: Action Detail, Invoice, & Schedule / Buat Schedule --}}
                                <div class="flex flex-wrap items-center justify-between gap-1 border-t border-gray-100/80 pt-1.5 text-[10.5px] font-semibold dark:border-gray-800/80">
                                    <button
                                        type="button"
                                        wire:click="openEventDetailModal('{{ $event['event_key'] }}')"
                                        title="Lihat detail event"
                                        class="inline-flex cursor-pointer items-center gap-1 rounded-md bg-gray-100 px-2 py-0.5 whitespace-nowrap text-gray-700 transition hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                                    >
                                        <x-filament::icon icon="heroicon-m-eye" class="h-3 w-3 shrink-0" />
                                        <span>Detail</span>
                                    </button>

                                    <div class="flex flex-wrap items-center justify-end gap-1">
                                        @if ($event['has_invoice'] && filled($event['invoice_url']))
                                            <a
                                                href="{{ $event['invoice_url'] }}"
                                                title="Buka invoice terkait"
                                                class="inline-flex items-center gap-1 rounded-md bg-primary-50 px-2 py-0.5 whitespace-nowrap text-primary-700 transition hover:bg-primary-100 dark:bg-primary-500/15 dark:text-primary-300 dark:hover:bg-primary-500/25"
                                            >
                                                <x-filament::icon icon="heroicon-m-document-text" class="h-3 w-3 shrink-0" />
                                                <span>Invoice</span>
                                            </a>
                                        @endif

                                        @if ($event['has_schedule'] && filled($event['schedule_url']) && ($canViewSchedule ?? false))
                                            <a
                                                href="{{ $event['schedule_url'] }}"
                                                title="Buka schedule CMS terkait"
                                                class="inline-flex items-center gap-1 rounded-md bg-emerald-50 px-2 py-0.5 whitespace-nowrap text-emerald-700 transition hover:bg-emerald-100 dark:bg-emerald-500/15 dark:text-emerald-300 dark:hover:bg-emerald-500/25"
                                            >
                                                <x-filament::icon icon="heroicon-m-calendar" class="h-3 w-3 shrink-0" />
                                                <span>Schedule</span>
                                            </a>
                                        @elseif (! $event['has_schedule'] && $event['has_invoice'] && ($canManageSchedule ?? false))
                                            <button
                                                type="button"
                                                wire:click="openScheduleLinkModal({{ $event['invoice_id'] }})"
                                                title="Buat atau hubungkan schedule CMS"
                                                class="inline-flex cursor-pointer items-center gap-1 rounded-md bg-amber-50 px-2 py-0.5 whitespace-nowrap text-amber-800 ring-1 ring-inset ring-amber-600/20 transition hover:bg-amber-100 dark:bg-amber-500/15 dark:text-amber-300"
                                            >
                                                <x-filament::icon icon="heroicon-m-plus-circle" class="h-3 w-3 shrink-0" />
                                                <span>Buat Schedule</span>
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                {{-- Tombol Lihat Semua Event jika jumlah event melebihi batas tampilan awal (6) --}}
                @if ($hasMoreUpcomingEvents)
                    <div class="mt-3 flex justify-center">
                        <button
                            type="button"
                            wire:click="toggleUpcomingEvents"
                            data-testid="toggle-upcoming-events"
                            class="inline-flex w-full cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-gray-200/80 bg-gray-50/90 px-3.5 py-1.5 text-xs font-semibold text-primary-700 transition-colors duration-150 hover:border-primary-200 hover:bg-primary-50/50 hover:text-primary-800 sm:w-auto dark:border-gray-700/70 dark:bg-gray-800/60 dark:text-gray-200 dark:hover:bg-gray-800 dark:hover:text-white"
                        >
                            @if ($isExpanded)
                                <span>Sembunyikan Daftar Event</span>
                                <x-filament::icon icon="heroicon-m-chevron-up" class="h-3.5 w-3.5" />
                            @else
                                <span>Lihat Semua Event ({{ $totalUpcomingCount }})</span>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="h-3.5 w-3.5" />
                            @endif
                        </button>
                    </div>
                @endif
            </div>
        @endif
    </section>

    {{-- B. Section: Filter Periode Bulanan & Ringkasan Status Pembayaran --}}
    <section aria-label="Ringkasan Status Pembayaran" class="space-y-3">
        {{-- Filter Periode Bulanan (Berdasarkan Tanggal Invoice) --}}
        <div
            data-testid="invoice-summary-period-bar"
            class="flex flex-col gap-2.5 rounded-2xl border border-gray-200/90 bg-white px-4 py-2.5 shadow-sm sm:flex-row sm:items-center sm:justify-between dark:border-gray-800 dark:bg-gray-900"
        >
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-1.5 text-xs font-semibold text-gray-800 dark:text-gray-100">
                    <x-filament::icon icon="heroicon-m-funnel" class="h-4 w-4 text-primary-600 dark:text-primary-400" />
                    <span>Ringkasan Invoice</span>
                </div>

                <span
                    data-testid="active-summary-period-badge"
                    class="inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11px] font-semibold {{ $showAllPeriods ? 'border-indigo-200 bg-indigo-50 text-indigo-700 dark:border-indigo-700/60 dark:bg-indigo-950/40 dark:text-indigo-300' : 'border-primary-200 bg-primary-50 text-primary-700 dark:border-primary-700/60 dark:bg-primary-950/40 dark:text-primary-300' }}"
                >
                    <x-filament::icon icon="heroicon-m-calendar-days" class="h-3.5 w-3.5 shrink-0" />
                    <span>Periode: {{ $activeSummaryPeriodLabel }}</span>
                </span>

                <span class="hidden text-[11px] text-gray-400 lg:inline dark:text-gray-500">
                    Berdasarkan Tanggal Invoice · Sinkron dengan tabel
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label for="invoice-summary-month" class="sr-only">Filter Bulan Invoice</label>
                <select
                    id="invoice-summary-month"
                    wire:model.live="summaryMonth"
                    data-testid="summary-month-select"
                    aria-label="Filter Bulan Invoice"
                    class="h-8 rounded-lg border border-gray-300 bg-white py-1 pr-7 pl-2.5 text-xs font-medium text-gray-800 shadow-xs transition-colors focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100 {{ $showAllPeriods ? 'opacity-65' : '' }}"
                >
                    @foreach ($monthOptions as $monthNumber => $monthLabel)
                        <option value="{{ $monthNumber }}">{{ $monthLabel }}</option>
                    @endforeach
                </select>

                <label for="invoice-summary-year" class="sr-only">Filter Tahun Invoice</label>
                <select
                    id="invoice-summary-year"
                    wire:model.live="summaryYear"
                    data-testid="summary-year-select"
                    aria-label="Filter Tahun Invoice"
                    class="h-8 rounded-lg border border-gray-300 bg-white py-1 pr-7 pl-2.5 text-xs font-medium text-gray-800 shadow-xs transition-colors focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100 {{ $showAllPeriods ? 'opacity-65' : '' }}"
                >
                    @foreach ($availableYears as $yearOption)
                        <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                    @endforeach
                </select>

                <button
                    type="button"
                    wire:click="setAllPeriods"
                    data-testid="summary-all-periods-btn"
                    class="inline-flex h-8 cursor-pointer items-center gap-1 rounded-lg border px-2.5 text-xs font-semibold transition-colors {{ $showAllPeriods ? 'border-primary-600 bg-primary-600 text-white shadow-xs dark:border-primary-500 dark:bg-primary-500' : 'border-gray-300 bg-gray-50 text-gray-700 hover:border-primary-300 hover:bg-primary-50/60 hover:text-primary-700 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' }}"
                >
                    <span>Semua Periode</span>
                </button>

                @if (! $isCurrentPeriod)
                    <button
                        type="button"
                        wire:click="selectCurrentPeriod"
                        data-testid="summary-current-period-btn"
                        class="inline-flex h-8 cursor-pointer items-center gap-1 rounded-lg border border-gray-200 bg-white px-2.5 text-xs font-medium text-gray-600 transition-colors hover:border-gray-300 hover:bg-gray-50 hover:text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-gray-800"
                    >
                        <span>Bulan Ini</span>
                    </button>
                @endif
            </div>
        </div>

        {{-- 3 Kartu Summary Status Pembayaran --}}
        <div class="grid grid-cols-1 gap-3.5 md:grid-cols-3">
        @foreach ($paymentSummaryCards as $card)
            @php
                $cardStyles = match ($card['theme']) {
                    'orange' => [
                        'wrapper' => 'border-l-4 border-l-orange-500 border-gray-200 hover:border-orange-300 hover:bg-orange-50/30 focus-visible:ring-orange-500 dark:border-gray-800 dark:border-l-orange-500 dark:hover:border-orange-500/60 dark:hover:bg-orange-950/15',
                        'iconBox' => 'bg-orange-100 text-orange-600 dark:bg-orange-500/20 dark:text-orange-400',
                        'icon' => 'heroicon-m-clock',
                        'pill' => 'text-orange-700 dark:text-orange-300',
                        'cta' => 'text-orange-600 group-hover:text-orange-700 dark:text-orange-400 dark:group-hover:text-orange-300',
                    ],
                    'blue' => [
                        'wrapper' => 'border-l-4 border-l-blue-500 border-gray-200 hover:border-blue-300 hover:bg-blue-50/30 focus-visible:ring-blue-500 dark:border-gray-800 dark:border-l-blue-500 dark:hover:border-blue-500/60 dark:hover:bg-blue-950/15',
                        'iconBox' => 'bg-blue-100 text-blue-600 dark:bg-blue-500/20 dark:text-blue-400',
                        'icon' => 'heroicon-m-banknotes',
                        'pill' => 'text-blue-700 dark:text-blue-300',
                        'cta' => 'text-blue-600 group-hover:text-blue-700 dark:text-blue-400 dark:group-hover:text-blue-300',
                    ],
                    default => [
                        'wrapper' => 'border-l-4 border-l-emerald-500 border-gray-200 hover:border-emerald-300 hover:bg-emerald-50/30 focus-visible:ring-emerald-500 dark:border-gray-800 dark:border-l-emerald-500 dark:hover:border-emerald-500/60 dark:hover:bg-emerald-950/15',
                        'iconBox' => 'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/20 dark:text-emerald-400',
                        'icon' => 'heroicon-m-check-badge',
                        'pill' => 'text-emerald-700 dark:text-emerald-300',
                        'cta' => 'text-emerald-600 group-hover:text-emerald-700 dark:text-emerald-400 dark:group-hover:text-emerald-300',
                    ],
                };
            @endphp

            <button
                type="button"
                wire:click="openStatusModal('{{ $card['status'] }}')"
                data-status-card="{{ $card['status'] }}"
                class="group relative flex w-full cursor-pointer flex-col justify-between rounded-2xl border bg-white p-4 text-left shadow-sm transition-all duration-150 hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus-visible:ring-2 dark:bg-gray-900 {{ $cardStyles['wrapper'] }}"
            >
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide {{ $cardStyles['pill'] }}">
                            {{ $card['label'] }}
                        </p>
                        <div class="mt-1.5 flex items-baseline gap-1.5">
                            <span class="text-2xl font-extrabold tracking-tight tabular-nums text-gray-900 sm:text-3xl dark:text-white">
                                {{ number_format($card['count'], 0, ',', '.') }}
                            </span>
                            <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                Invoice
                            </span>
                        </div>
                    </div>

                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl {{ $cardStyles['iconBox'] }}">
                        <x-filament::icon :icon="$cardStyles['icon']" class="h-5 w-5" />
                    </div>
                </div>

                <div class="mt-3 flex items-end justify-between gap-2 border-t border-gray-100 pt-2.5 dark:border-gray-800">
                    <div class="min-w-0">
                        <p class="truncate text-xs font-semibold tabular-nums text-gray-700 dark:text-gray-200">
                            Total: {{ $card['formatted_total_amount'] }}
                        </p>
                        @if ($card['status'] === 'Sebagian Dibayar' && $card['remaining_amount'] > 0)
                            <p class="truncate text-[11px] tabular-nums text-gray-500 dark:text-gray-400">
                                Sisa tagihan: {{ $card['formatted_remaining_amount'] }}
                            </p>
                        @endif
                    </div>

                    <span class="inline-flex shrink-0 items-center gap-1 text-xs font-semibold {{ $cardStyles['cta'] }}">
                        <span>Lihat daftar</span>
                        <x-filament::icon
                            icon="heroicon-m-arrow-right"
                            class="h-3.5 w-3.5 transition-transform duration-150 group-hover:translate-x-0.5"
                        />
                    </span>
                </div>
            </button>
        @endforeach
        </div>
    </section>

    {{-- C. Modal Daftar Invoice Berdasarkan Status Pembayaran --}}
    @if ($selectedPaymentStatus !== null)
        @php
            $modalHeaderAccent = match ($selectedPaymentStatus) {
                'Belum Dibayar' => 'border-b-orange-500/30',
                'Sebagian Dibayar' => 'border-b-blue-500/30',
                default => 'border-b-emerald-500/30',
            };
        @endphp

        <div
            x-data
            x-on:keydown.escape.window="$wire.closeStatusModal()"
            wire:click.self="closeStatusModal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="status-modal-title"
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4 backdrop-blur-sm"
        >
            <div class="flex max-h-[88vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900">
                {{-- Header Modal --}}
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 sm:px-6 dark:border-gray-800 {{ $modalHeaderAccent }}">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <h3 id="status-modal-title" class="text-base font-bold text-gray-900 sm:text-lg dark:text-white">
                                Daftar Event — {{ $selectedPaymentStatus }}
                            </h3>
                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusBadgeClasses($selectedPaymentStatus) }}">
                                {{ $selectedStatusCard['count'] ?? $statusModalInvoices->count() }} Invoice
                            </span>
                            <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 text-[11px] font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                {{ $activeSummaryPeriodLabel }}
                            </span>
                        </div>

                        @if ($selectedStatusCard)
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                Total Nilai Invoice: <span class="font-semibold text-gray-800 dark:text-gray-200">{{ $selectedStatusCard['formatted_total_amount'] }}</span>
                                @if ($selectedPaymentStatus === 'Sebagian Dibayar')
                                    · Sudah Dibayar: <span class="font-semibold text-blue-600 dark:text-blue-400">{{ $selectedStatusCard['formatted_paid_amount'] }}</span>
                                    · Sisa Pembayaran: <span class="font-semibold text-orange-600 dark:text-orange-400">{{ $selectedStatusCard['formatted_remaining_amount'] }}</span>
                                @elseif ($selectedPaymentStatus === 'Belum Dibayar')
                                    · Sisa Pembayaran: <span class="font-semibold text-orange-600 dark:text-orange-400">{{ $selectedStatusCard['formatted_remaining_amount'] }}</span>
                                @endif
                            </p>
                        @endif
                    </div>

                    <button
                        type="button"
                        wire:click="closeStatusModal"
                        aria-label="Tutup modal"
                        class="rounded-lg p-1.5 text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                    >
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                {{-- Pencarian Cepat di Dalam Modal --}}
                <div class="border-b border-gray-100 bg-gray-50/70 px-5 py-3 sm:px-6 dark:border-gray-800 dark:bg-gray-800/40">
                    <div class="relative">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                            <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-4 w-4" />
                        </div>
                        <input
                            type="text"
                            wire:model.live.debounce.250ms="statusModalSearch"
                            placeholder="Cari nama event, nama klien, atau nomor invoice..."
                            class="w-full rounded-xl border border-gray-300 bg-white py-2 pr-3 pl-9 text-xs text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-primary-500 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white dark:placeholder-gray-500"
                        />
                    </div>
                </div>

                {{-- Daftar Invoice --}}
                <div class="flex-1 divide-y divide-gray-100 overflow-y-auto px-5 py-2 sm:px-6 dark:divide-gray-800">
                    @if ($statusModalInvoices->isEmpty())
                        <div class="py-10 text-center">
                            <div class="mx-auto mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-gray-800">
                                <x-filament::icon icon="heroicon-o-document-text" class="h-5 w-5" />
                            </div>
                            <p class="text-sm font-semibold text-gray-900 dark:text-white">
                                Tidak ada invoice pada daftar ini
                            </p>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                Belum ditemukan invoice dengan status "{{ $selectedPaymentStatus }}"{{ filled($this->statusModalSearch ?? '') ? ' yang cocok dengan pencarian Anda' : '' }}.
                            </p>
                        </div>
                    @else
                        @foreach ($statusModalInvoices as $item)
                            <div class="py-3.5 first:pt-3 last:pb-3" data-modal-invoice="{{ $item['invoice_number'] }}">
                                <div class="flex flex-col gap-3 rounded-xl border border-gray-200/80 bg-white p-3.5 transition-colors hover:border-primary-300 hover:bg-gray-50/60 sm:flex-row sm:items-center sm:justify-between sm:p-4 dark:border-gray-800 dark:bg-gray-900/60 dark:hover:border-primary-700 dark:hover:bg-gray-800/50">
                                    {{-- Informasi Event & Klien (Klik untuk buka detail invoice) --}}
                                    <a href="{{ $item['detail_url'] }}" class="group min-w-0 flex-1 focus:outline-none">
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <span class="text-sm font-bold text-gray-900 group-hover:text-primary-600 sm:text-[15px] dark:text-white dark:group-hover:text-primary-400">
                                                {{ $item['event_name'] }}
                                            </span>
                                            <span class="text-gray-400 dark:text-gray-500">—</span>
                                            <span class="text-xs font-semibold text-primary-700 sm:text-sm dark:text-primary-300">
                                                {{ $item['event_date_label'] }}
                                            </span>
                                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $statusBadgeClasses($item['status']) }}">
                                                {{ $item['status'] }}
                                            </span>
                                        </div>

                                        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-gray-300">
                                            <span class="font-mono font-semibold text-gray-800 dark:text-gray-200">
                                                {{ $item['invoice_number'] }}
                                            </span>
                                            <span class="text-gray-300 dark:text-gray-600">•</span>
                                            <span>
                                                Klien: <strong class="font-medium text-gray-800 dark:text-gray-200">{{ $item['client_name'] }}</strong>
                                            </span>
                                        </div>

                                        <div class="mt-2 grid grid-cols-1 gap-1.5 text-xs sm:grid-cols-3 sm:gap-3">
                                            <div class="rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-gray-800/80">
                                                <span class="text-gray-500 dark:text-gray-400">Total Invoice:</span>
                                                <span class="ml-1 font-bold tabular-nums text-gray-900 dark:text-white">
                                                    {{ $item['formatted_total'] }}
                                                </span>
                                            </div>

                                            <div class="rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-gray-800/80">
                                                <span class="text-gray-500 dark:text-gray-400">Sudah Dibayar:</span>
                                                <span @class([
                                                    'ml-1 font-bold tabular-nums',
                                                    'text-emerald-600 dark:text-emerald-400' => $item['has_paid_amount'],
                                                    'text-gray-500 dark:text-gray-400' => ! $item['has_paid_amount'],
                                                ])>
                                                    {{ $item['has_paid_amount'] ? $item['formatted_paid_amount'] : 'Rp 0' }}
                                                </span>
                                            </div>

                                            <div class="rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-gray-800/80">
                                                <span class="text-gray-500 dark:text-gray-400">Sisa Pembayaran:</span>
                                                <span @class([
                                                    'ml-1 font-bold tabular-nums',
                                                    'text-orange-600 dark:text-orange-400' => $item['remaining_amount'] > 0,
                                                    'text-emerald-600 dark:text-emerald-400' => $item['remaining_amount'] === 0,
                                                ])>
                                                    {{ $item['formatted_remaining_amount'] }}
                                                </span>
                                            </div>
                                        </div>
                                    </a>

                                    {{-- Tombol Aksi Detail Invoice --}}
                                    <div class="flex shrink-0 items-center justify-end gap-2 sm:flex-col sm:items-end">
                                        <a
                                            href="{{ $item['detail_url'] }}"
                                            class="pm-btn pm-btn-primary pm-btn-xs inline-flex items-center gap-1.5 whitespace-nowrap"
                                        >
                                            <span>Buka Detail</span>
                                            <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="h-3.5 w-3.5" />
                                        </a>

                                        <a
                                            href="{{ $item['pdf_url'] }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-primary-600 dark:text-gray-400 dark:hover:text-primary-400"
                                        >
                                            <x-filament::icon icon="heroicon-m-document-arrow-down" class="h-3.5 w-3.5" />
                                            <span>PDF</span>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    @endif
                </div>

                {{-- Footer Modal --}}
                <div class="flex items-center justify-between border-t border-gray-200 bg-gray-50/70 px-5 py-3 sm:px-6 dark:border-gray-800 dark:bg-gray-800/40">
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Klik salah satu item atau tombol <strong>Buka Detail</strong> untuk membuka halaman detail invoice.
                    </p>
                    <button
                        type="button"
                        wire:click="closeStatusModal"
                        class="pm-btn pm-btn-secondary pm-btn-xs"
                    >
                        Tutup
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- D. Modal Detail Event (Gabungan Data Invoice & Schedule CMS) --}}
    @if ($selectedUpcomingEvent !== null)
        @php
            $detailTheme = $serviceTheme($selectedUpcomingEvent['express_service_type'] ?? null);
            $detailSharing = $selectedUpcomingEvent['sharing_profit_info'] ?? ['has_info' => false];
        @endphp

        <div
            x-data
            x-on:keydown.escape.window="$wire.closeEventDetailModal()"
            wire:click.self="closeEventDetailModal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="event-detail-modal-title"
            data-testid="event-detail-modal"
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4 backdrop-blur-sm"
        >
            <div class="flex max-h-[88vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 sm:px-6 dark:border-gray-800">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center gap-1 rounded-md px-2.5 py-0.5 text-xs font-semibold {{ $detailTheme['badge'] }}">
                                <x-filament::icon :icon="$detailTheme['icon']" class="h-3.5 w-3.5" />
                                <span>{{ $selectedUpcomingEvent['service_type_label'] }}</span>
                            </span>

                            @if ($selectedUpcomingEvent['has_schedule'])
                                <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20 dark:bg-emerald-500/15 dark:text-emerald-300">
                                    <x-filament::icon icon="heroicon-m-check-circle" class="h-3.5 w-3.5" />
                                    <span>Sudah Memiliki Schedule CMS</span>
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-300">
                                    <x-filament::icon icon="heroicon-m-clock" class="h-3.5 w-3.5" />
                                    <span>Belum Memiliki Schedule CMS</span>
                                </span>
                            @endif
                        </div>

                        <h3 id="event-detail-modal-title" class="mt-2 text-lg font-bold text-gray-900 dark:text-white">
                            {{ $selectedUpcomingEvent['event_name'] }}
                        </h3>
                        <p class="mt-0.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                            {{ $selectedUpcomingEvent['event_date_label'] }} · {{ $selectedUpcomingEvent['relative_day_label'] }}
                        </p>
                    </div>

                    <button
                        type="button"
                        wire:click="closeEventDetailModal"
                        aria-label="Tutup detail event"
                        class="rounded-lg p-1.5 text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                    >
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4 sm:px-6">
                    {{-- Informasi Event --}}
                    <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200/80 bg-gray-50/60 p-3.5 text-xs sm:grid-cols-2 dark:border-gray-800 dark:bg-gray-800/40">
                        <div>
                            <p class="text-gray-500 dark:text-gray-400">Nama Klien / Mitra</p>
                            <p class="mt-0.5 font-semibold text-gray-900 dark:text-white">
                                {{ filled($selectedUpcomingEvent['client_name']) ? $selectedUpcomingEvent['client_name'] : '-' }}
                            </p>
                        </div>
                        <div>
                            <p class="text-gray-500 dark:text-gray-400">Person in Charge (PIC)</p>
                            <p class="mt-0.5 font-semibold text-gray-900 dark:text-white">
                                {{ filled($selectedUpcomingEvent['person_in_charge']) ? $selectedUpcomingEvent['person_in_charge'] : '-' }}
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <p class="text-gray-500 dark:text-gray-400">Lokasi Event</p>
                            <p class="mt-0.5 font-semibold text-gray-900 dark:text-white">
                                {{ filled($selectedUpcomingEvent['event_location']) ? $selectedUpcomingEvent['event_location'] : '-' }}
                            </p>
                        </div>
                    </div>

                    {{-- Informasi Komersial Invoice --}}
                    @if ($selectedUpcomingEvent['has_invoice'])
                        <div class="rounded-xl border border-gray-200/80 bg-white p-3.5 text-xs dark:border-gray-800 dark:bg-gray-900/60">
                            <div class="flex items-center justify-between gap-2 border-b border-gray-100 pb-2 dark:border-gray-800">
                                <span class="font-semibold text-gray-800 dark:text-gray-200">
                                    Informasi Komersial (Invoice)
                                </span>
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-medium {{ $statusBadgeClasses($selectedUpcomingEvent['status']) }}">
                                    {{ $selectedUpcomingEvent['status'] }}
                                </span>
                            </div>

                            <div class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <div>
                                    <p class="text-gray-500 dark:text-gray-400">Nomor Invoice</p>
                                    <p class="mt-0.5 font-mono font-semibold text-gray-900 dark:text-white">
                                        {{ $selectedUpcomingEvent['invoice_number'] }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-gray-500 dark:text-gray-400">Total Invoice</p>
                                    <p class="mt-0.5 font-bold tabular-nums text-gray-900 dark:text-white">
                                        {{ $selectedUpcomingEvent['formatted_total'] }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-gray-500 dark:text-gray-400">Sisa Tagihan</p>
                                    <p class="mt-0.5 font-bold tabular-nums text-gray-900 dark:text-white">
                                        {{ $selectedUpcomingEvent['formatted_remaining_amount'] }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- Informasi Sharing Profit jika tersedia --}}
                    @if (($selectedUpcomingEvent['express_service_type'] ?? null) === \App\Models\Schedule::EXPRESS_SHARING_PROFIT && ($detailSharing['has_info'] ?? false))
                        <div class="rounded-xl border border-purple-200 bg-purple-50/50 p-3.5 text-xs dark:border-purple-700/40 dark:bg-purple-950/30">
                            <p class="font-semibold text-purple-900 dark:text-purple-200">
                                Informasi Pendapatan & Kesepakatan Sharing Profit
                            </p>
                            @if (filled($detailSharing['formatted_revenue'] ?? null))
                                <p class="mt-1 font-bold text-purple-800 dark:text-purple-300">
                                    {{ $detailSharing['revenue_label'] }}: {{ $detailSharing['formatted_revenue'] }}
                                </p>
                            @endif
                            @if (filled($detailSharing['agreement_info'] ?? null))
                                <p class="mt-1 text-purple-700 dark:text-purple-300">
                                    {{ $detailSharing['agreement_info'] }}
                                </p>
                            @endif
                        </div>
                    @endif

                    {{-- Informasi Jadwal CMS --}}
                    <div class="rounded-xl border border-gray-200/80 bg-white p-3.5 text-xs dark:border-gray-800 dark:bg-gray-900/60">
                        <p class="font-semibold text-gray-800 dark:text-gray-200">
                            Status Jadwal Operasional CMS
                        </p>

                        @if ($selectedUpcomingEvent['has_schedule'])
                            <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div>
                                    <p class="text-gray-500 dark:text-gray-400">Slot Terpakai / Kapasitas</p>
                                    <p class="mt-0.5 font-semibold text-gray-900 dark:text-white">
                                        {{ $selectedUpcomingEvent['used_slots'] }} / {{ $selectedUpcomingEvent['capacity_slots'] }} slot
                                    </p>
                                </div>
                                <div>
                                    <p class="text-gray-500 dark:text-gray-400">Status Sinkronisasi</p>
                                    <p class="mt-0.5 font-semibold text-emerald-700 dark:text-emerald-400">
                                        {{ $selectedUpcomingEvent['sync_status_label'] ?? 'Aktif' }}
                                    </p>
                                </div>
                            </div>
                        @else
                            <p class="mt-1 text-gray-500 dark:text-gray-400">
                                Event ini belum terhubung dengan jadwal di menu CMS Schedules. Anda dapat membuat atau menghubungkan schedule tanpa membuat invoice duplikat.
                            </p>
                        @endif
                    </div>
                </div>

                {{-- Footer Aksi Detail Event --}}
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-gray-50/70 px-5 py-3 sm:px-6 dark:border-gray-800 dark:bg-gray-800/40">
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($selectedUpcomingEvent['has_invoice'] && filled($selectedUpcomingEvent['invoice_url']))
                            <a
                                href="{{ $selectedUpcomingEvent['invoice_url'] }}"
                                class="pm-btn pm-btn-primary pm-btn-xs inline-flex items-center gap-1.5"
                            >
                                <x-filament::icon icon="heroicon-m-document-text" class="h-3.5 w-3.5" />
                                <span>Buka Invoice</span>
                            </a>
                        @endif

                        @if ($selectedUpcomingEvent['has_schedule'] && filled($selectedUpcomingEvent['schedule_url']) && ($canViewSchedule ?? false))
                            <a
                                href="{{ $selectedUpcomingEvent['schedule_url'] }}"
                                class="pm-btn pm-btn-success pm-btn-xs inline-flex items-center gap-1.5"
                            >
                                <x-filament::icon icon="heroicon-m-calendar" class="h-3.5 w-3.5" />
                                <span>Buka Schedule CMS</span>
                            </a>
                        @elseif (! $selectedUpcomingEvent['has_schedule'] && $selectedUpcomingEvent['has_invoice'] && ($canManageSchedule ?? false))
                            <button
                                type="button"
                                wire:click="openScheduleLinkModal({{ $selectedUpcomingEvent['invoice_id'] }})"
                                class="pm-btn pm-btn-warning pm-btn-xs inline-flex items-center gap-1.5"
                            >
                                <x-filament::icon icon="heroicon-m-plus-circle" class="h-3.5 w-3.5" />
                                <span>Buat / Hubungkan Schedule</span>
                            </button>
                        @endif
                    </div>

                    <button
                        type="button"
                        wire:click="closeEventDetailModal"
                        class="pm-btn pm-btn-secondary pm-btn-xs"
                    >
                        Tutup
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- E. Modal Buat / Hubungkan Schedule CMS dari Invoice --}}
    @if ($scheduleTargetInvoice !== null)
        @php
            $hasExplicitBranch = $scheduleTargetInvoice->hasExplicitExpressBranch();
            $targetExpressType = $scheduleTargetInvoice->resolveExpressServiceType();
            $targetExpressLabel = $scheduleTargetInvoice->express_type_label;
            $targetDateRange = \App\Services\InvoiceSummaryService::formatEventDateRange(
                $scheduleTargetInvoice->event_date,
                $scheduleTargetInvoice->event_end_date
            );
        @endphp

        <div
            x-data
            x-on:keydown.escape.window="$wire.closeScheduleLinkModal()"
            wire:click.self="closeScheduleLinkModal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="schedule-link-modal-title"
            data-testid="schedule-link-modal"
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4 backdrop-blur-sm"
        >
            <div class="flex max-h-[88vh] w-full max-w-xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4 sm:px-6 dark:border-gray-800">
                    <div>
                        <h3 id="schedule-link-modal-title" class="text-base font-bold text-gray-900 sm:text-lg dark:text-white">
                            Hubungkan Event ke CMS Schedules
                        </h3>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            Data acara disinkronkan langsung dari Invoice {{ $scheduleTargetInvoice->invoice_number }} tanpa membuat invoice baru.
                        </p>
                    </div>

                    <button
                        type="button"
                        wire:click="closeScheduleLinkModal"
                        aria-label="Tutup modal schedule"
                        class="rounded-lg p-1.5 text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                    >
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4 sm:px-6">
                    {{-- Ringkasan Otomatis dari Invoice --}}
                    <div class="rounded-xl border border-primary-200/70 bg-primary-50/40 p-3.5 text-xs dark:border-primary-700/40 dark:bg-primary-950/20">
                        <p class="font-semibold text-primary-900 dark:text-primary-200">
                            {{ $scheduleTargetInvoice->event_name }}
                        </p>
                        <div class="mt-1.5 grid grid-cols-1 gap-1.5 text-gray-700 sm:grid-cols-2 dark:text-gray-300">
                            <p>Invoice: <strong class="font-mono">{{ $scheduleTargetInvoice->invoice_number }}</strong></p>
                            <p>Klien: <strong>{{ $scheduleTargetInvoice->client_name }}</strong></p>
                            <p>Tanggal: <strong>{{ $targetDateRange }}</strong></p>
                            <p>Layanan: <strong>{{ $targetExpressLabel }}</strong></p>
                            <p>Lokasi: <strong>{{ $scheduleTargetInvoice->event_location }}</strong></p>
                            <p>PIC: <strong>{{ $scheduleTargetInvoice->person_in_charge }}</strong></p>
                        </div>
                    </div>

                    @if ($compatibleExistingSchedules !== [])
                        <div class="grid grid-cols-2 gap-2 text-xs font-semibold">
                            @if ($canCreateSchedule ?? false)
                                <button
                                    type="button"
                                    wire:click="$set('scheduleLinkMode', 'create')"
                                    @class([
                                        'rounded-xl border px-3 py-2 text-center transition',
                                        'border-primary-600 bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-200' => $this->scheduleLinkMode === 'create',
                                        'border-gray-200 bg-white text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300' => $this->scheduleLinkMode !== 'create',
                                    ])
                                >
                                    Buat Schedule Baru
                                </button>
                            @endif
                            <button
                                type="button"
                                wire:click="$set('scheduleLinkMode', 'link')"
                                @class([
                                    'rounded-xl border px-3 py-2 text-center transition',
                                    'border-primary-600 bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-200' => $this->scheduleLinkMode === 'link',
                                    'border-gray-200 bg-white text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300' => $this->scheduleLinkMode !== 'link',
                                ])
                            >
                                Hubungkan Schedule Ada
                            </button>
                        </div>
                    @endif

                    @if ($this->scheduleLinkMode === 'link' && $compatibleExistingSchedules !== [])
                        <div class="space-y-1.5 text-xs">
                            <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                Pilih Schedule CMS yang Sudah Ada
                            </label>
                            <select
                                wire:model="scheduleLinkExistingId"
                                class="w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                            >
                                <option value="">-- Pilih Schedule CMS --</option>
                                @foreach ($compatibleExistingSchedules as $schId => $schLabel)
                                    <option value="{{ $schId }}">{{ $schLabel }}</option>
                                @endforeach
                            </select>
                            @error('scheduleLinkExistingId')
                                <p class="text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <div class="grid grid-cols-1 gap-3 text-xs sm:grid-cols-2">
                            @if (! $hasExplicitBranch && $scheduleTargetInvoice->isExpressRelevant())
                                <div class="sm:col-span-2">
                                    <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                        Jenis Layanan Express
                                    </label>
                                    <select
                                        wire:model.live="scheduleFormExpressType"
                                        class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                    >
                                        @foreach (\App\Models\Schedule::EXPRESS_SERVICE_OPTIONS as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error('scheduleFormExpressType')
                                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif

                            <div>
                                <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                    Slot / Device Terpakai
                                </label>
                                <input
                                    type="number"
                                    min="1"
                                    wire:model="scheduleFormUsed"
                                    class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                />
                                @error('scheduleFormUsed')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                    Kapasitas Slot Maksimal
                                </label>
                                <input
                                    type="number"
                                    min="1"
                                    wire:model="scheduleFormCapacity"
                                    class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                />
                                @error('scheduleFormCapacity')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>

                            @if (($this->scheduleFormExpressType ?? $targetExpressType) === \App\Models\Schedule::EXPRESS_SHARING_PROFIT)
                                <div class="sm:col-span-2">
                                    <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                        Informasi Kesepakatan / Bagi Hasil (Opsional)
                                    </label>
                                    <textarea
                                        rows="2"
                                        wire:model="scheduleFormAgreementInfo"
                                        placeholder="Contoh: Bagi hasil 70:30 atau minimum garansi"
                                        class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                    ></textarea>
                                </div>
                            @endif

                            <div class="sm:col-span-2">
                                <label class="block font-semibold text-gray-700 dark:text-gray-200">
                                    Catatan Jadwal (Opsional)
                                </label>
                                <textarea
                                    rows="2"
                                    wire:model="scheduleFormNotes"
                                    placeholder="Catatan operasional tambahan untuk CMS Schedules..."
                                    class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                ></textarea>
                            </div>
                        </div>
                    @endif
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-200 bg-gray-50/70 px-5 py-3 sm:px-6 dark:border-gray-800 dark:bg-gray-800/40">
                    <a
                        href="{{ \App\Filament\Resources\ScheduleResource::getUrl('create', ['invoice_id' => $scheduleTargetInvoice->id]) }}"
                        class="text-xs font-medium text-primary-700 hover:underline dark:text-primary-300"
                    >
                        Buka di Form CMS Lengkap →
                    </a>

                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            wire:click="closeScheduleLinkModal"
                            class="pm-btn pm-btn-secondary pm-btn-xs"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            wire:click="saveScheduleLink"
                            class="pm-btn pm-btn-primary pm-btn-xs"
                        >
                            Simpan Schedule CMS
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
