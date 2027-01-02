@php
    use App\Filament\Pages\KeuanganInputTransaksi;
    use App\Models\FinancialTransaction;
    use App\Utils\RupiahHelper;
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Pemilih Mode Input: Input Satuan vs Input Massal --}}
        <div class="flex flex-col gap-3 rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 sm:flex-row sm:items-center sm:justify-between">
            <div class="inline-flex flex-wrap items-center gap-2" role="tablist" aria-label="Mode Input Transaksi">
                <x-filament::button
                    type="button"
                    size="sm"
                    icon="heroicon-o-document-text"
                    :color="$mode === KeuanganInputTransaksi::MODE_SINGLE ? 'primary' : 'gray'"
                    :outlined="$mode !== KeuanganInputTransaksi::MODE_SINGLE"
                    wire:click="switchMode('single')"
                    data-mode-switch="single"
                >
                    Input Satuan
                </x-filament::button>

                <x-filament::button
                    type="button"
                    size="sm"
                    icon="heroicon-o-table-cells"
                    :color="$mode === KeuanganInputTransaksi::MODE_BULK ? 'primary' : 'gray'"
                    :outlined="$mode !== KeuanganInputTransaksi::MODE_BULK"
                    wire:click="switchMode('bulk')"
                    data-mode-switch="bulk"
                >
                    Input Massal
                    @if (count($bulkRows) > 0)
                        <span class="ms-1 inline-flex items-center rounded-full bg-white/20 px-1.5 py-0.5 text-[11px] font-semibold">
                            {{ count($bulkRows) }}
                        </span>
                    @endif
                </x-filament::button>
            </div>

            <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                @if ($mode === KeuanganInputTransaksi::MODE_SINGLE)
                    <span>Mode detail 1 transaksi per simpan · periode otomatis mengikuti tanggal transaksi.</span>
                @else
                    <span>Mode tabel cepat untuk 20–30 transaksi sekaligus dalam 1 batch atomik.</span>
                @endif
            </div>
        </div>

        @if ($mode === KeuanganInputTransaksi::MODE_SINGLE)
            {{-- MODE 1: INPUT SATUAN (EXISTING FORM MINUS MANUAL PERIODE) --}}
            <x-filament-panels::form id="form" wire:submit="simpan">
                {{ $this->form }}

                <x-filament-panels::form.actions
                    :actions="$this->getCachedFormActions()"
                    :full-width="$this->hasFullWidthFormActions()"
                />
            </x-filament-panels::form>
        @else
            {{-- MODE 2: INPUT MASSAL (TABEL DINAMIS NON-PAGINATED) --}}
            @php
                $accounts = $this->accounts;
                $parentCategories = $this->parentCategories;
                $subCategoryMap = $this->subCategoriesByTypeAndParent;
                $parties = $this->parties;
                $stats = $this->bulkStats;
            @endphp

            <div
                class="space-y-6"
                x-data="{
                    focusRow(rowKey) {
                        this.$nextTick(() => {
                            const row = this.$root.querySelector(`[data-bulk-row-key='${rowKey}']`);
                            if (!row) return;
                            const target = row.querySelector('[data-bulk-focus-start], select, input');
                            if (target) target.focus();
                        });
                    },
                    focusNextCell(el) {
                        const row = el.closest('[data-bulk-row-index]');
                        if (!row) return;
                        const inputs = Array.from(row.querySelectorAll('[data-bulk-cell-input]'))
                            .filter((node) => !node.disabled && node.offsetParent !== null);
                        const currentIndex = inputs.indexOf(el);
                        if (currentIndex >= 0 && currentIndex < inputs.length - 1) {
                            inputs[currentIndex + 1].focus();
                        }
                    },
                    handleShortcutAdd(event) {
                        const active = document.activeElement;
                        const row = active ? active.closest('[data-bulk-row-index]') : null;
                        const rowIndex = row ? Number(row.getAttribute('data-bulk-row-index')) : null;
                        this.$wire.addBulkRow(1, Number.isInteger(rowIndex) ? rowIndex : null);
                    },
                    handleShortcutDuplicate(event) {
                        const active = document.activeElement;
                        const row = active ? active.closest('[data-bulk-row-index]') : null;
                        if (!row) return;
                        const rowIndex = Number(row.getAttribute('data-bulk-row-index'));
                        if (Number.isInteger(rowIndex)) {
                            this.$wire.duplicateBulkRow(rowIndex);
                        }
                    },
                }"
                @bulk-row-added.window="focusRow($event.detail.rowKey)"
                @keydown.ctrl.enter.prevent="handleShortcutAdd($event)"
                @keydown.meta.enter.prevent="handleShortcutAdd($event)"
                @keydown.alt.d.prevent="handleShortcutDuplicate($event)"
            >
                {{-- Header Batch: Akun & Default Jenis --}}
                <x-filament::section>
                    <x-slot name="heading">
                        1. Pengaturan Batch (Default Akun)
                    </x-slot>

                    <x-slot name="description">
                        Pilih Akun untuk diterapkan ke seluruh baris pada batch ini. Tanggal transaksi diatur langsung pada masing-masing baris.
                    </x-slot>

                    <x-slot name="headerEnd">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-50 px-3 py-1 text-xs font-semibold text-primary-700 ring-1 ring-inset ring-primary-600/20 dark:bg-primary-950/60 dark:text-primary-300 dark:ring-primary-400/30">
                            <x-filament::icon icon="heroicon-m-calendar-days" class="h-3.5 w-3.5" />
                            Periode Otomatis: {{ $stats['period_summary_label'] }}
                        </span>
                    </x-slot>

                    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
                        {{-- Pilihan Akun --}}
                        <div class="lg:col-span-8">
                            <label class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">
                                Akun / Cabang <span class="text-danger-600">*</span>
                            </label>

                            <div class="flex flex-wrap gap-2">
                                @forelse ($accounts as $account)
                                    @php
                                        $isSelectedAccount = (int) $bulkAccountId === (int) $account->id;
                                    @endphp
                                    <button
                                        type="button"
                                        wire:click="$set('bulkAccountId', {{ $account->id }})"
                                        @class([
                                            'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 text-sm font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600',
                                            'bg-primary-600 text-white shadow-sm ring-1 ring-primary-600' => $isSelectedAccount,
                                            'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-white/15 dark:hover:bg-gray-700' => ! $isSelectedAccount,
                                        ])
                                    >
                                        <x-filament::icon icon="heroicon-o-building-storefront" class="h-4 w-4" />
                                        {{ $account->name }}
                                    </button>
                                @empty
                                    <span class="text-xs text-danger-600">Tidak ada akun aktif yang tersedia.</span>
                                @endforelse
                            </div>

                            @if (isset($bulkHeaderErrors['account_id']))
                                <p class="mt-1.5 text-xs font-medium text-danger-600 dark:text-danger-400">
                                    {{ $bulkHeaderErrors['account_id'] }}
                                </p>
                            @endif
                        </div>

                        {{-- Default Jenis Baris Baru --}}
                        <div class="lg:col-span-4">
                            <label class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">
                                Default Jenis Baris Baru
                            </label>

                            <div class="grid grid-cols-2 gap-2">
                                @foreach (FinancialTransaction::TYPE_LABELS as $typeKey => $typeLabel)
                                    @php
                                        $isDefaultType = $bulkDefaultTransactionType === $typeKey;
                                    @endphp
                                    <button
                                        type="button"
                                        wire:click="$set('bulkDefaultTransactionType', '{{ $typeKey }}')"
                                        @class([
                                            'inline-flex items-center justify-center gap-1 rounded-lg px-2.5 py-2 text-xs font-semibold transition ring-1',
                                            'bg-success-600 text-white ring-success-600' => $isDefaultType && $typeKey === FinancialTransaction::TYPE_INCOME,
                                            'bg-danger-600 text-white ring-danger-600' => $isDefaultType && $typeKey === FinancialTransaction::TYPE_EXPENSE,
                                            'bg-white text-gray-700 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-white/15' => ! $isDefaultType,
                                        ])
                                    >
                                        {{ $typeLabel }}
                                    </button>
                                @endforeach
                            </div>

                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                Baris baru mewarisi jenis baris sebelumnya.
                            </p>
                        </div>
                    </div>
                </x-filament::section>

                {{-- Tabel Dinamis Transaksi --}}
                <x-filament::section>
                    <x-slot name="heading">
                        2. Daftar Baris Transaksi
                    </x-slot>

                    <x-slot name="description">
                        <span class="inline-flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                            <span><kbd class="rounded border border-gray-300 bg-gray-100 px-1 py-0.5 font-mono text-[11px] dark:border-white/20 dark:bg-gray-800">Tab</kbd> pindah kolom</span>
                            <span><kbd class="rounded border border-gray-300 bg-gray-100 px-1 py-0.5 font-mono text-[11px] dark:border-white/20 dark:bg-gray-800">Enter</kbd> di Deskripsi / <kbd class="rounded border border-gray-300 bg-gray-100 px-1 py-0.5 font-mono text-[11px] dark:border-white/20 dark:bg-gray-800">Ctrl+Enter</kbd> tambah baris</span>
                            <span><kbd class="rounded border border-gray-300 bg-gray-100 px-1 py-0.5 font-mono text-[11px] dark:border-white/20 dark:bg-gray-800">Alt+D</kbd> duplikat baris</span>
                        </span>
                    </x-slot>

                    <x-slot name="headerEnd">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                {{ $stats['total_rows'] }} Baris
                            </span>

                            <span class="inline-flex items-center gap-1 rounded-full bg-success-50 px-2.5 py-1 text-xs font-semibold text-success-700 ring-1 ring-inset ring-success-600/20 dark:bg-success-950/60 dark:text-success-300">
                                {{ $stats['ready_count'] }} Siap
                            </span>

                            @if ($stats['incomplete_count'] > 0)
                                <span class="inline-flex items-center gap-1 rounded-full bg-warning-50 px-2.5 py-1 text-xs font-semibold text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-950/60 dark:text-warning-300">
                                    {{ $stats['incomplete_count'] }} Belum Lengkap
                                </span>
                            @endif

                            @if ($stats['error_count'] > 0)
                                <span class="inline-flex items-center gap-1 rounded-full bg-danger-50 px-2.5 py-1 text-xs font-semibold text-danger-700 ring-1 ring-inset ring-danger-600/20 dark:bg-danger-950/60 dark:text-danger-300">
                                    {{ $stats['error_count'] }} Error
                                </span>
                            @endif

                            <x-filament::button
                                type="button"
                                size="sm"
                                color="gray"
                                icon="heroicon-o-plus"
                                wire:click="addBulkRow(1)"
                            >
                                Tambah Baris
                            </x-filament::button>

                            <x-filament::button
                                type="button"
                                size="sm"
                                color="gray"
                                icon="heroicon-o-squares-plus"
                                wire:click="addBulkRow(5)"
                            >
                                + 5 Baris
                            </x-filament::button>
                        </div>
                    </x-slot>

                    @if (isset($bulkHeaderErrors['rows']))
                        <div class="mb-4 rounded-lg border border-danger-300 bg-danger-50 px-3 py-2 text-xs font-medium text-danger-700 dark:border-danger-800 dark:bg-danger-950/50 dark:text-danger-300">
                            {{ $bulkHeaderErrors['rows'] }}
                        </div>
                    @endif

                    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                        <table class="min-w-[1280px] w-full divide-y divide-gray-200 text-left text-xs dark:divide-white/10">
                            <thead class="bg-gray-50 text-[11px] font-semibold uppercase tracking-wide text-gray-600 dark:bg-gray-800/80 dark:text-gray-300">
                                <tr>
                                    <th class="w-20 whitespace-nowrap px-2.5 py-2.5"># / Status</th>
                                    <th class="w-36 min-w-[144px] whitespace-nowrap px-2 py-2.5">Tanggal Transaksi</th>
                                    <th class="w-32 px-2 py-2.5">Jenis Transaksi</th>
                                    <th class="w-40 px-2 py-2.5">Kategori Utama</th>
                                    <th class="w-40 px-2 py-2.5">Sub Kategori</th>
                                    <th class="w-36 px-2 py-2.5">Nominal</th>
                                    <th class="w-44 px-2 py-2.5">Diterima / Dibayar Oleh</th>
                                    <th class="w-40 px-2 py-2.5">Status Pembayaran</th>
                                    <th class="min-w-[170px] px-2 py-2.5">Deskripsi</th>
                                    <th class="w-32 px-2 py-2.5">Bukti</th>
                                    <th class="w-20 px-2 py-2.5 text-center">Aksi</th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                                @foreach ($bulkRows as $index => $row)
                                    @php
                                        $rowKey = (string) ($row['key'] ?? $index);
                                        $rowType = (string) ($row['transaction_type'] ?? FinancialTransaction::TYPE_INCOME);
                                        $rowParentId = filled($row['parent_category_id'] ?? null) ? (int) $row['parent_category_id'] : null;
                                        $subOptions = $rowParentId ? ($subCategoryMap[$rowType][$rowParentId] ?? []) : [];
                                        $rowStatus = $stats['row_statuses'][$index] ?? 'incomplete';
                                        $missingFields = $stats['row_missing_fields'][$index] ?? [];
                                        $rowPeriodLabel = $stats['row_periods'][$index] ?? '-';
                                        $rowErrors = $bulkRowErrors[$index] ?? [];
                                        $isUtang = ($row['payment_status'] ?? FinancialTransaction::PAYMENT_STATUS_LUNAS) === FinancialTransaction::PAYMENT_STATUS_UTANG;
                                        $uploadedFile = $bulkUploads[$rowKey] ?? null;
                                    @endphp

                                    <tr
                                        wire:key="bulk-row-{{ $rowKey }}"
                                        data-bulk-row-key="{{ $rowKey }}"
                                        data-bulk-row-index="{{ $index }}"
                                        @class([
                                            'align-top transition-colors',
                                            'bg-danger-50/40 dark:bg-danger-950/15' => $rowStatus === 'error',
                                            'bg-amber-50/30 dark:bg-amber-950/10' => $rowStatus === 'incomplete',
                                            'bg-white dark:bg-gray-900' => $rowStatus === 'ready',
                                        ])
                                    >
                                        {{-- # / Indikator Kesiapan --}}
                                        <td class="px-2.5 py-2.5">
                                            <div class="flex flex-col gap-1">
                                                <div class="flex items-center gap-1.5">
                                                    <span class="font-semibold text-gray-700 dark:text-gray-200">{{ $index + 1 }}</span>

                                                    @if ($rowStatus === 'ready')
                                                        <span
                                                            class="inline-flex items-center gap-0.5 rounded-full bg-success-50 px-1.5 py-0.5 text-[10px] font-semibold text-success-700 ring-1 ring-inset ring-success-600/20 dark:bg-success-950/60 dark:text-success-300"
                                                            title="Baris siap disimpan"
                                                        >
                                                            <x-filament::icon icon="heroicon-m-check" class="h-3 w-3" />
                                                            Siap
                                                        </span>
                                                    @elseif ($rowStatus === 'error')
                                                        <span
                                                            class="inline-flex items-center gap-0.5 rounded-full bg-danger-50 px-1.5 py-0.5 text-[10px] font-semibold text-danger-700 ring-1 ring-inset ring-danger-600/20 dark:bg-danger-950/60 dark:text-danger-300"
                                                            title="{{ implode('; ', $rowErrors) }}"
                                                        >
                                                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3 w-3" />
                                                            Error
                                                        </span>
                                                    @else
                                                        <span
                                                            class="inline-flex items-center gap-0.5 rounded-full bg-warning-50 px-1.5 py-0.5 text-[10px] font-semibold text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-950/60 dark:text-warning-300"
                                                            title="Belum lengkap: {{ implode(', ', $missingFields) }}"
                                                        >
                                                            <x-filament::icon icon="heroicon-m-clock" class="h-3 w-3" />
                                                            {{ count($missingFields) }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>

                                        {{-- Tanggal Transaksi --}}
                                        <td class="px-2 py-2">
                                            <div class="space-y-1">
                                                <input
                                                    data-bulk-cell-input
                                                    data-bulk-focus-start
                                                    type="date"
                                                    aria-label="Tanggal transaksi baris {{ $index + 1 }}"
                                                    wire:model.live="bulkRows.{{ $index }}.transaction_date"
                                                    @keydown.enter.prevent="if (!$event.ctrlKey && !$event.metaKey) { focusNextCell($el); }"
                                                    @class([
                                                        'block w-full rounded-lg border bg-white px-2 py-1.5 text-xs text-gray-900 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                        'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['transaction_date']),
                                                        'border-gray-300 dark:border-white/15' => ! isset($rowErrors['transaction_date']),
                                                    ])
                                                >
                                                <div class="text-[10px] leading-tight text-gray-500 dark:text-gray-400">
                                                    Periode: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $rowPeriodLabel }}</span>
                                                </div>
                                            </div>
                                        </td>

                                        {{-- Jenis Transaksi --}}
                                        <td class="px-2 py-2">
                                            <select
                                                data-bulk-cell-input
                                                wire:model.live="bulkRows.{{ $index }}.transaction_type"
                                                aria-label="Jenis transaksi baris {{ $index + 1 }}"
                                                @class([
                                                    'block w-full rounded-lg border px-2 py-1.5 text-xs font-semibold shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600',
                                                    'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['transaction_type']),
                                                    'border-success-300 bg-success-50/70 text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-300' => ! isset($rowErrors['transaction_type']) && $rowType === FinancialTransaction::TYPE_INCOME,
                                                    'border-danger-300 bg-danger-50/70 text-danger-800 dark:border-danger-700 dark:bg-danger-950/40 dark:text-danger-300' => ! isset($rowErrors['transaction_type']) && $rowType === FinancialTransaction::TYPE_EXPENSE,
                                                ])
                                            >
                                                @foreach (FinancialTransaction::TYPE_LABELS as $typeKey => $typeLabel)
                                                    <option value="{{ $typeKey }}">{{ $typeLabel }}</option>
                                                @endforeach
                                            </select>
                                        </td>

                                        {{-- Kategori Utama --}}
                                        <td class="px-2 py-2">
                                            <select
                                                data-bulk-cell-input
                                                wire:model.live="bulkRows.{{ $index }}.parent_category_id"
                                                aria-label="Kategori utama baris {{ $index + 1 }}"
                                                @class([
                                                    'block w-full rounded-lg border bg-white px-2 py-1.5 text-xs text-gray-900 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                    'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['parent_category_id']),
                                                    'border-gray-300 dark:border-white/15' => ! isset($rowErrors['parent_category_id']),
                                                ])
                                            >
                                                <option value="">-- Kategori Utama --</option>
                                                @foreach ($parentCategories as $parent)
                                                    <option value="{{ $parent->id }}">{{ $parent->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>

                                        {{-- Sub Kategori --}}
                                        <td class="px-2 py-2">
                                            <select
                                                data-bulk-cell-input
                                                wire:model.live="bulkRows.{{ $index }}.category_id"
                                                aria-label="Sub kategori baris {{ $index + 1 }}"
                                                @disabled(blank($rowParentId) || $subOptions === [])
                                                @class([
                                                    'block w-full rounded-lg border bg-white px-2 py-1.5 text-xs text-gray-900 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-400 dark:bg-gray-800 dark:text-white dark:disabled:bg-gray-800/50 dark:disabled:text-gray-500',
                                                    'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['category_id']),
                                                    'border-gray-300 dark:border-white/15' => ! isset($rowErrors['category_id']),
                                                ])
                                            >
                                                @if (blank($rowParentId))
                                                    <option value="">Pilih kategori dahulu</option>
                                                @elseif ($subOptions === [])
                                                    <option value="">Tidak ada sub</option>
                                                @else
                                                    <option value="">-- Opsional --</option>
                                                    @foreach ($subOptions as $subId => $subName)
                                                        <option value="{{ $subId }}">{{ $subName }}</option>
                                                    @endforeach
                                                @endif
                                            </select>
                                        </td>

                                        {{-- Nominal --}}
                                        <td class="px-2 py-2">
                                            <div @class([
                                                'flex items-center overflow-hidden rounded-lg border bg-white shadow-sm focus-within:border-primary-600 focus-within:ring-1 focus-within:ring-primary-600 dark:bg-gray-800',
                                                'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['amount']),
                                                'border-gray-300 dark:border-white/15' => ! isset($rowErrors['amount']),
                                            ])>
                                                <span class="select-none bg-gray-50 px-2 py-1.5 text-[11px] font-medium text-gray-500 dark:bg-gray-700/60 dark:text-gray-400">
                                                    Rp
                                                </span>
                                                <input
                                                    data-bulk-cell-input
                                                    type="text"
                                                    inputmode="numeric"
                                                    placeholder="0"
                                                    aria-label="Nominal baris {{ $index + 1 }}"
                                                    x-data
                                                    x-mask:dynamic="$money($input, ',', '.', 0)"
                                                    wire:model.live.debounce.250ms="bulkRows.{{ $index }}.amount"
                                                    @keydown.enter.prevent="focusNextCell($el)"
                                                    class="block w-full border-0 bg-transparent px-2 py-1.5 text-right text-xs font-medium tabular-nums text-gray-900 focus:outline-none focus:ring-0 dark:text-white"
                                                >
                                            </div>
                                        </td>

                                        {{-- Diterima / Dibayarkan Oleh + Quick Create --}}
                                        <td class="px-2 py-2">
                                            <div class="flex items-center gap-1">
                                                <select
                                                    data-bulk-cell-input
                                                    wire:model.live="bulkRows.{{ $index }}.party_id"
                                                    aria-label="Pihak baris {{ $index + 1 }}"
                                                    @class([
                                                        'block w-full min-w-0 flex-1 rounded-lg border bg-white px-2 py-1.5 text-xs text-gray-900 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                        'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['party_id']),
                                                        'border-gray-300 dark:border-white/15' => ! isset($rowErrors['party_id']),
                                                    ])
                                                >
                                                    <option value="">
                                                        {{ $rowType === FinancialTransaction::TYPE_INCOME ? '-- Diterima Oleh --' : '-- Dibayarkan Oleh --' }}
                                                    </option>
                                                    @foreach ($parties as $partyId => $partyName)
                                                        <option value="{{ $partyId }}">{{ $partyName }}</option>
                                                    @endforeach
                                                </select>

                                                <button
                                                    type="button"
                                                    wire:click="mountAction('createBulkParty', { rowIndex: {{ $index }} })"
                                                    title="Tambah pihak baru"
                                                    aria-label="Tambah pihak baru untuk baris {{ $index + 1 }}"
                                                    class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 shadow-sm transition hover:bg-gray-50 hover:text-primary-600 dark:border-white/15 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700"
                                                >
                                                    <x-filament::icon icon="heroicon-m-plus" class="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </td>

                                        {{-- Status Pembayaran + Detail Utang Kondisional --}}
                                        <td class="px-2 py-2">
                                            <div class="space-y-1.5">
                                                <select
                                                    data-bulk-cell-input
                                                    wire:model.live="bulkRows.{{ $index }}.payment_status"
                                                    aria-label="Status pembayaran baris {{ $index + 1 }}"
                                                    @class([
                                                        'block w-full rounded-lg border px-2 py-1.5 text-xs font-semibold shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600',
                                                        'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['payment_status']),
                                                        'border-warning-400 bg-warning-50 text-warning-800 dark:border-warning-600 dark:bg-warning-950/40 dark:text-warning-300' => ! isset($rowErrors['payment_status']) && $isUtang,
                                                        'border-gray-300 bg-white text-gray-900 dark:border-white/15 dark:bg-gray-800 dark:text-white' => ! isset($rowErrors['payment_status']) && ! $isUtang,
                                                    ])
                                                >
                                                    @foreach (FinancialTransaction::PAYMENT_STATUS_LABELS as $statusKey => $statusLabel)
                                                        <option value="{{ $statusKey }}">{{ $statusLabel }}</option>
                                                    @endforeach
                                                </select>

                                                @if ($isUtang)
                                                    <input
                                                        data-bulk-cell-input
                                                        type="date"
                                                        aria-label="Jatuh tempo baris {{ $index + 1 }}"
                                                        title="Jatuh Tempo"
                                                        wire:model.live="bulkRows.{{ $index }}.due_date"
                                                        @keydown.enter.prevent="focusNextCell($el)"
                                                        @class([
                                                            'block w-full rounded-md border bg-white px-2 py-1 text-[11px] text-gray-900 focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                            'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['due_date']),
                                                            'border-gray-300 dark:border-white/15' => ! isset($rowErrors['due_date']),
                                                        ])
                                                    >

                                                    <input
                                                        data-bulk-cell-input
                                                        type="text"
                                                        maxlength="150"
                                                        placeholder="Pihak / Kepada *"
                                                        aria-label="Pihak kepada baris {{ $index + 1 }}"
                                                        wire:model.live.debounce.250ms="bulkRows.{{ $index }}.counterparty"
                                                        @keydown.enter.prevent="focusNextCell($el)"
                                                        @class([
                                                            'block w-full rounded-md border bg-white px-2 py-1 text-[11px] text-gray-900 focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                            'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['counterparty']),
                                                            'border-gray-300 dark:border-white/15' => ! isset($rowErrors['counterparty']),
                                                        ])
                                                    >
                                                @endif
                                            </div>
                                        </td>

                                        {{-- Deskripsi --}}
                                        <td class="px-2 py-2">
                                            <input
                                                data-bulk-cell-input
                                                type="text"
                                                maxlength="500"
                                                placeholder="Opsional (Enter = baris baru)"
                                                aria-label="Deskripsi baris {{ $index + 1 }}"
                                                wire:model.live.debounce.250ms="bulkRows.{{ $index }}.description"
                                                @keydown.enter.prevent="if (!$event.ctrlKey && !$event.metaKey) { $wire.addBulkRow(1, {{ $index }}); }"
                                                @class([
                                                    'block w-full rounded-lg border bg-white px-2 py-1.5 text-xs text-gray-900 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-1 focus:ring-primary-600 dark:bg-gray-800 dark:text-white',
                                                    'border-danger-500 ring-1 ring-danger-500' => isset($rowErrors['description']),
                                                    'border-gray-300 dark:border-white/15' => ! isset($rowErrors['description']),
                                                ])
                                            >
                                        </td>

                                        {{-- Bukti Per Transaksi (Compact Upload) --}}
                                        <td class="px-2 py-2">
                                            @if ($uploadedFile)
                                                <div class="flex items-center justify-between gap-1 rounded-md border border-success-300 bg-success-50 px-2 py-1 text-[11px] text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-300">
                                                    <span class="max-w-[90px] truncate font-medium" title="{{ method_exists($uploadedFile, 'getClientOriginalName') ? $uploadedFile->getClientOriginalName() : 'Terlampir' }}">
                                                        {{ method_exists($uploadedFile, 'getClientOriginalName') ? $uploadedFile->getClientOriginalName() : 'Terlampir' }}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        wire:click="removeBulkUpload('{{ $rowKey }}')"
                                                        title="Hapus lampiran"
                                                        aria-label="Hapus lampiran baris {{ $index + 1 }}"
                                                        class="text-success-700 hover:text-danger-600 dark:text-success-300"
                                                    >
                                                        <x-filament::icon icon="heroicon-m-x-mark" class="h-3.5 w-3.5" />
                                                    </button>
                                                </div>
                                            @else
                                                <label class="inline-flex w-full cursor-pointer items-center justify-center gap-1 rounded-lg border border-dashed border-gray-300 bg-gray-50/70 px-2 py-1.5 text-[11px] font-medium text-gray-600 transition hover:border-primary-500 hover:text-primary-600 dark:border-white/20 dark:bg-gray-800/60 dark:text-gray-300">
                                                    <x-filament::icon icon="heroicon-o-paper-clip" class="h-3.5 w-3.5 shrink-0" />
                                                    <span wire:loading.remove wire:target="bulkUploads.{{ $rowKey }}">Lampirkan</span>
                                                    <span wire:loading wire:target="bulkUploads.{{ $rowKey }}">Unggah...</span>
                                                    <input
                                                        type="file"
                                                        class="sr-only"
                                                        accept="image/jpeg,image/png,image/webp,application/pdf"
                                                        wire:model="bulkUploads.{{ $rowKey }}"
                                                    >
                                                </label>
                                            @endif
                                        </td>

                                        {{-- Aksi Baris: Duplikat & Hapus --}}
                                        <td class="px-2 py-2">
                                            <div class="flex items-center justify-center gap-1">
                                                <button
                                                    type="button"
                                                    wire:click="duplicateBulkRow({{ $index }})"
                                                    title="Duplikat baris (Alt+D)"
                                                    aria-label="Duplikat baris {{ $index + 1 }}"
                                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-gray-200 bg-white text-gray-600 transition hover:bg-primary-50 hover:text-primary-600 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-primary-950/40"
                                                >
                                                    <x-filament::icon icon="heroicon-o-document-duplicate" class="h-3.5 w-3.5" />
                                                </button>

                                                <button
                                                    type="button"
                                                    wire:click="removeBulkRow({{ $index }})"
                                                    title="Hapus baris"
                                                    aria-label="Hapus baris {{ $index + 1 }}"
                                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-gray-200 bg-white text-gray-500 transition hover:bg-danger-50 hover:text-danger-600 dark:border-white/10 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-danger-950/40"
                                                >
                                                    <x-filament::icon icon="heroicon-o-trash" class="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>

                                    @if ($rowErrors !== [])
                                        <tr wire:key="bulk-row-err-{{ $rowKey }}" class="bg-danger-50/70 dark:bg-danger-950/25">
                                            <td colspan="11" class="px-3 py-1.5 text-[11px] font-medium text-danger-700 dark:text-danger-300">
                                                <span class="font-semibold">Baris {{ $index + 1 }}:</span>
                                                {{ implode(' · ', $rowErrors) }}
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button
                                type="button"
                                size="sm"
                                color="gray"
                                icon="heroicon-o-plus"
                                wire:click="addBulkRow(1)"
                            >
                                Tambah Baris
                            </x-filament::button>

                            <x-filament::button
                                type="button"
                                size="sm"
                                color="gray"
                                icon="heroicon-o-squares-plus"
                                wire:click="addBulkRow(5)"
                            >
                                + 5 Baris
                            </x-filament::button>
                        </div>

                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Setiap baris disimpan sebagai transaksi terpisah. Tidak ada penyimpanan parsial jika terjadi kegagalan.
                        </p>
                    </div>
                </x-filament::section>

                {{-- Ringkasan Real-Time & Tombol Simpan Massal --}}
                <x-filament::section>
                    <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                        <div class="grid flex-1 grid-cols-2 gap-3 sm:grid-cols-4">
                            <div class="rounded-lg bg-gray-50 px-3.5 py-2.5 ring-1 ring-gray-200 dark:bg-gray-800/70 dark:ring-white/10">
                                <div class="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    Jumlah Transaksi
                                </div>
                                <div class="mt-0.5 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                    {{ $stats['total_rows'] }}
                                </div>
                                <div class="text-[11px] text-gray-500 dark:text-gray-400">
                                    {{ $stats['ready_count'] }} siap · {{ $stats['incomplete_count'] }} belum lengkap
                                </div>
                            </div>

                            <div class="rounded-lg bg-success-50/70 px-3.5 py-2.5 ring-1 ring-success-200 dark:bg-success-950/30 dark:ring-success-800/50">
                                <div class="text-[11px] font-medium uppercase tracking-wide text-success-700 dark:text-success-400">
                                    Total Pemasukan
                                </div>
                                <div class="mt-0.5 text-lg font-bold tabular-nums text-success-700 dark:text-success-300">
                                    {{ RupiahHelper::format($stats['income_total']) }}
                                </div>
                                <div class="text-[11px] text-success-600/80 dark:text-success-400/80">
                                    {{ $stats['income_count'] }} baris
                                </div>
                            </div>

                            <div class="rounded-lg bg-danger-50/70 px-3.5 py-2.5 ring-1 ring-danger-200 dark:bg-danger-950/30 dark:ring-danger-800/50">
                                <div class="text-[11px] font-medium uppercase tracking-wide text-danger-700 dark:text-danger-400">
                                    Total Pengeluaran
                                </div>
                                <div class="mt-0.5 text-lg font-bold tabular-nums text-danger-700 dark:text-danger-300">
                                    {{ RupiahHelper::format($stats['expense_total']) }}
                                </div>
                                <div class="text-[11px] text-danger-600/80 dark:text-danger-400/80">
                                    {{ $stats['expense_count'] }} baris
                                </div>
                            </div>

                            <div class="rounded-lg bg-primary-50/70 px-3.5 py-2.5 ring-1 ring-primary-200 dark:bg-primary-950/30 dark:ring-primary-800/50">
                                <div class="text-[11px] font-medium uppercase tracking-wide text-primary-700 dark:text-primary-300">
                                    Selisih Bersih
                                </div>
                                <div @class([
                                    'mt-0.5 text-lg font-bold tabular-nums',
                                    'text-success-700 dark:text-success-300' => $stats['net_total'] >= 0,
                                    'text-danger-700 dark:text-danger-300' => $stats['net_total'] < 0,
                                ])>
                                    {{ $stats['net_total'] >= 0 ? '+' : '' }}{{ RupiahHelper::format($stats['net_total']) }}
                                </div>
                                <div class="text-[11px] text-primary-600/80 dark:text-primary-300/80">
                                    {{ $stats['utang_count'] > 0 ? $stats['utang_count'].' utang' : 'Semua Lunas' }}
                                </div>
                            </div>
                        </div>

                        <div class="flex shrink-0 flex-col items-stretch gap-2 sm:flex-row sm:items-center">
                            <x-filament::button
                                type="button"
                                size="lg"
                                color="primary"
                                icon="heroicon-o-check-circle"
                                wire:click="prepareBulkSave"
                                wire:loading.attr="disabled"
                                wire:target="prepareBulkSave,simpanMassal"
                            >
                                Simpan Semua Transaksi ({{ $stats['total_rows'] }})
                            </x-filament::button>
                        </div>
                    </div>
                </x-filament::section>

                {{-- Modal Ringkasan Pra-Simpan --}}
                @if ($showBulkConfirmModal)
                    <div
                        class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/60 p-4 backdrop-blur-sm"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="bulk-confirm-title"
                    >
                        <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h3 id="bulk-confirm-title" class="text-base font-bold text-gray-950 dark:text-white">
                                        Ringkasan Sebelum Penyimpanan
                                    </h3>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Pastikan ringkasan batch di bawah ini sudah benar sebelum disimpan ke jurnal keuangan.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    wire:click="cancelBulkConfirm"
                                    aria-label="Tutup ringkasan"
                                    class="rounded-lg p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-800"
                                >
                                    <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                                </button>
                            </div>

                            <dl class="mt-4 divide-y divide-gray-100 rounded-xl border border-gray-200 bg-gray-50/70 px-4 text-sm dark:divide-white/10 dark:border-white/10 dark:bg-gray-800/60">
                                <div class="flex items-center justify-between py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Akun</dt>
                                    <dd class="font-semibold text-gray-950 dark:text-white">{{ $bulkPreviewSummary['account_name'] ?? '-' }}</dd>
                                </div>
                                <div class="flex items-center justify-between gap-4 py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Tanggal &amp; Periode</dt>
                                    <dd class="text-right font-semibold text-gray-950 dark:text-white">
                                        @if (($bulkPreviewSummary['unique_dates_count'] ?? 0) > 1)
                                            {{ $bulkPreviewSummary['min_date'] ?? '-' }} s/d {{ $bulkPreviewSummary['max_date'] ?? '-' }}
                                            <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">
                                                {{ $bulkPreviewSummary['unique_dates_count'] }} tanggal · {{ $bulkPreviewSummary['period_label'] ?? '-' }}
                                            </span>
                                        @else
                                            {{ $bulkPreviewSummary['transaction_date'] ?? '-' }} ({{ $bulkPreviewSummary['period_label'] ?? '-' }})
                                        @endif
                                    </dd>
                                </div>
                                <div class="flex items-center justify-between py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Jumlah Transaksi</dt>
                                    <dd class="font-semibold text-gray-950 dark:text-white">
                                        {{ $bulkPreviewSummary['total_rows'] ?? 0 }} transaksi
                                        ({{ $bulkPreviewSummary['lunas_count'] ?? 0 }} Lunas, {{ $bulkPreviewSummary['utang_count'] ?? 0 }} Utang)
                                    </dd>
                                </div>
                                <div class="flex items-center justify-between py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Total Pemasukan ({{ $bulkPreviewSummary['income_count'] ?? 0 }})</dt>
                                    <dd class="font-bold text-success-600 dark:text-success-400">
                                        {{ RupiahHelper::format($bulkPreviewSummary['income_total'] ?? 0) }}
                                    </dd>
                                </div>
                                <div class="flex items-center justify-between py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Total Pengeluaran ({{ $bulkPreviewSummary['expense_count'] ?? 0 }})</dt>
                                    <dd class="font-bold text-danger-600 dark:text-danger-400">
                                        {{ RupiahHelper::format($bulkPreviewSummary['expense_total'] ?? 0) }}
                                    </dd>
                                </div>
                                <div class="flex items-center justify-between py-2.5">
                                    <dt class="text-gray-500 dark:text-gray-400">Bukti Terlampir</dt>
                                    <dd class="font-semibold text-gray-950 dark:text-white">
                                        {{ $bulkPreviewSummary['attachments_count'] ?? 0 }} berkas
                                    </dd>
                                </div>
                            </dl>

                            <p class="mt-3 rounded-lg bg-primary-50 px-3 py-2 text-xs text-primary-800 dark:bg-primary-950/50 dark:text-primary-200">
                                Setiap baris akan disimpan sebagai record terpisah dalam 1 DB transaction atomik serta tercatat pada audit log dan laporan keuangan existing.
                            </p>

                            <div class="mt-5 flex items-center justify-end gap-2">
                                <x-filament::button
                                    type="button"
                                    color="gray"
                                    wire:click="cancelBulkConfirm"
                                >
                                    Kembali Edit
                                </x-filament::button>

                                <x-filament::button
                                    type="button"
                                    color="primary"
                                    icon="heroicon-o-check"
                                    wire:click="simpanMassal"
                                    wire:loading.attr="disabled"
                                    wire:target="simpanMassal"
                                >
                                    Konfirmasi &amp; Simpan ({{ $bulkPreviewSummary['total_rows'] ?? 0 }})
                                </x-filament::button>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
