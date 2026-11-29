@php
    /**
     * @var \Illuminate\Support\Collection<int, array<string, mixed>> $upcomingEvents
     * @var array<int, array<string, mixed>> $paymentSummaryCards
     * @var string $upcomingWindowLabel
     * @var string|null $selectedPaymentStatus
     * @var \Illuminate\Support\Collection<int, array<string, mixed>> $statusModalInvoices
     * @var array<string, mixed>|null $selectedStatusCard
     */

    $statusBadgeClasses = static function (string $status): string {
        return match ($status) {
            'Belum Dibayar' => 'bg-orange-50 text-orange-700 ring-1 ring-inset ring-orange-600/25 dark:bg-orange-500/15 dark:text-orange-300 dark:ring-orange-400/30',
            'Sebagian Dibayar' => 'bg-blue-50 text-blue-700 ring-1 ring-inset ring-blue-600/25 dark:bg-blue-500/15 dark:text-blue-300 dark:ring-blue-400/30',
            'Lunas' => 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/25 dark:bg-emerald-500/15 dark:text-emerald-300 dark:ring-emerald-400/30',
            'Dibatalkan' => 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/25 dark:bg-rose-500/15 dark:text-rose-300 dark:ring-rose-400/30',
            default => 'bg-gray-100 text-gray-700 ring-1 ring-inset ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-600/30',
        };
    };
@endphp

<div class="space-y-4" data-testid="invoice-summary-dashboard">
    {{-- A. Section: Event 30 Hari ke Depan --}}
    <section
        aria-labelledby="upcoming-events-heading"
        class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900"
    >
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-5 dark:border-gray-800">
            <div class="flex items-center gap-2.5">
                <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-950/70 dark:text-primary-300">
                    <x-filament::icon icon="heroicon-m-calendar-days" class="h-4 w-4" />
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 id="upcoming-events-heading" class="text-sm font-semibold text-gray-900 sm:text-base dark:text-white">
                            Event 30 Hari ke Depan
                        </h2>
                        <span class="inline-flex items-center rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-semibold text-primary-700 dark:bg-primary-900/50 dark:text-primary-300">
                            {{ $upcomingEvents->count() }} Event
                        </span>
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Periode {{ $upcomingWindowLabel }} (WIB) · Diurutkan dari jadwal terdekat
                    </p>
                </div>
            </div>
        </div>

        @if ($upcomingEvents->isEmpty())
            <div class="flex flex-col items-center justify-center px-4 py-6 text-center sm:px-6">
                <div class="mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-gray-800 dark:text-gray-500">
                    <x-filament::icon icon="heroicon-o-calendar" class="h-5 w-5" />
                </div>
                <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                    Tidak ada event dalam 30 hari ke depan
                </p>
                <p class="mt-0.5 max-w-md text-xs text-gray-500 dark:text-gray-400">
                    Belum ada jadwal acara pada rentang {{ $upcomingWindowLabel }} berdasarkan Tanggal Acara di modul Invoice.
                </p>
            </div>
        @else
            <div class="max-h-64 divide-y divide-gray-100 overflow-y-auto dark:divide-gray-800">
                @foreach ($upcomingEvents as $event)
                    <a
                        href="{{ $event['detail_url'] }}"
                        class="group flex flex-col gap-2 px-4 py-3 transition-colors hover:bg-gray-50/80 sm:flex-row sm:items-center sm:justify-between sm:gap-4 sm:px-5 dark:hover:bg-gray-800/50"
                    >
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="truncate text-sm font-bold text-gray-900 group-hover:text-primary-600 sm:text-[15px] dark:text-white dark:group-hover:text-primary-400">
                                    {{ $event['event_name'] }}
                                </span>
                                <span @class([
                                    'inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-medium',
                                    'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-300 dark:ring-amber-400/30' => $event['is_urgent'],
                                    'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' => ! $event['is_urgent'],
                                ])>
                                    {{ $event['relative_day_label'] }}
                                </span>
                            </div>

                            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-gray-300">
                                <span class="inline-flex items-center gap-1 font-medium text-gray-800 dark:text-gray-200">
                                    <x-filament::icon icon="heroicon-m-calendar" class="h-3.5 w-3.5 text-primary-500 dark:text-primary-400" />
                                    {{ $event['event_date_label'] }}
                                </span>
                                <span class="hidden text-gray-300 sm:inline dark:text-gray-600">•</span>
                                <span class="inline-flex items-center gap-1">
                                    <x-filament::icon icon="heroicon-m-user" class="h-3.5 w-3.5 text-gray-400" />
                                    {{ $event['client_name'] }}
                                </span>
                                <span class="hidden text-gray-300 sm:inline dark:text-gray-600">•</span>
                                <span class="font-mono text-[11px] font-medium text-gray-500 dark:text-gray-400">
                                    {{ $event['invoice_number'] }}
                                </span>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center justify-between gap-3 sm:justify-end">
                            <div class="text-left sm:text-right">
                                <div class="text-sm font-bold tabular-nums text-gray-900 dark:text-white">
                                    {{ $event['formatted_total'] }}
                                </div>
                            </div>

                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusBadgeClasses($event['status']) }}">
                                {{ $event['status'] }}
                            </span>

                            <x-filament::icon
                                icon="heroicon-m-chevron-right"
                                class="hidden h-4 w-4 text-gray-400 transition-transform group-hover:translate-x-0.5 group-hover:text-primary-600 sm:block dark:group-hover:text-primary-400"
                            />
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    {{-- B. Section: Ringkasan Status Pembayaran (3 Kartu Sejajar & Interaktif) --}}
    <section aria-label="Ringkasan Status Pembayaran" class="grid grid-cols-1 gap-3.5 md:grid-cols-3">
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
</div>
