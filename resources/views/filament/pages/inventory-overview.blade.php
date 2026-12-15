<x-filament-panels::page>
    @php($summary = $this->getSummaryData())
    @php($attentionItems = $this->getAttentionItems())

    <div class="space-y-8">
        {{-- A. Ringkasan Inventory --}}
        <section id="ringkasan" class="space-y-4">
            <x-filament::section>
                <div class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                    <div class="max-w-2xl">
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">Ringkasan Inventory</h2>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ $summary['cabang_id'] ? 'Menampilkan kondisi cabang terpilih' : 'Menampilkan kondisi seluruh cabang' }}
                            · pilih cabang untuk menyaring ringkasan, persediaan, dan riwayat stok sekaligus.
                        </p>
                    </div>

                    <div class="w-full md:max-w-xs">
                        {{ $this->form }}
                    </div>
                </div>
            </x-filament::section>

            @if ($summary['active_master_items'] === 0)
                <x-filament::section>
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">Belum ada barang</h3>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                Tambahkan master barang terlebih dahulu untuk mulai memantau persediaan.
                            </p>
                        </div>

                        <x-filament::button
                            wire:click="mountAction('tambah_barang')"
                            icon="heroicon-m-plus"
                        >
                            Tambah Barang
                        </x-filament::button>
                    </div>
                </x-filament::section>
            @elseif ($summary['total_items'] === 0)
                <x-filament::section>
                    <div>
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">Belum ada barang pada cabang ini</h3>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            Master barang sudah tersedia, tetapi belum ada yang didaftarkan pada cabang yang dipilih.
                            Gunakan tombol <strong>Daftarkan ke Cabang</strong> pada Daftar Persediaan di bawah untuk menambahkan distribusi cabang.
                        </p>
                    </div>
                </x-filament::section>
            @endif

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="pm-stat-card pm-stat-card--primary">
                    <span class="pm-stat-label">
                        <x-filament::icon icon="heroicon-m-cube" class="h-3.5 w-3.5" />
                        Total Stok Tersedia
                    </span>

                    @if ($summary['stock_by_unit'] === [])
                        <p class="pm-stat-value">0</p>
                    @else
                        <div class="mt-2 space-y-0.5">
                            @foreach ($summary['stock_by_unit'] as $satuan => $total)
                                <p class="pm-stat-value !text-xl">
                                    {{ number_format($total, 0, ',', '.') }}
                                    <span class="text-xs font-medium uppercase tracking-wide text-white/60">{{ $satuan }}</span>
                                </p>
                            @endforeach
                        </div>
                    @endif

                    <p class="pm-stat-meta">
                        {{ $summary['cabang_id'] ? 'Akumulasi cabang terpilih' : 'Akumulasi seluruh cabang' }}
                        · stok lintas barang dipecah per satuan
                    </p>
                    <span class="pm-stat-icon">
                        <x-filament::icon icon="heroicon-o-cube" class="h-4 w-4" />
                    </span>
                </div>

                <div class="pm-stat-card">
                    <span class="pm-stat-label">
                        <x-filament::icon icon="heroicon-m-archive-box" class="h-3.5 w-3.5" />
                        Jenis Barang Aktif
                    </span>
                    <p class="pm-stat-value">{{ number_format($summary['total_items'], 0, ',', '.') }}</p>
                    <p class="pm-stat-meta">Master barang aktif unik pada cakupan filter</p>
                    <span class="pm-stat-icon">
                        <x-filament::icon icon="heroicon-o-archive-box" class="h-4 w-4" />
                    </span>
                </div>

                <div class="pm-stat-card">
                    <span class="pm-stat-label">
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3.5 w-3.5" />
                        Stok Menipis
                    </span>
                    <p class="pm-stat-value text-warning-600 dark:text-warning-400">
                        {{ number_format($summary['low_stock'], 0, ',', '.') }}
                    </p>
                    <p class="pm-stat-meta">Lokasi barang-cabang dengan stok di atas 0 dan pada/di bawah minimum</p>
                    <span class="pm-stat-icon">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-4 w-4" />
                    </span>
                </div>

                <div class="pm-stat-card">
                    <span class="pm-stat-label">
                        <x-filament::icon icon="heroicon-m-x-circle" class="h-3.5 w-3.5" />
                        Stok Habis
                    </span>
                    <p class="pm-stat-value text-danger-600 dark:text-danger-400">
                        {{ number_format($summary['out_of_stock'], 0, ',', '.') }}
                    </p>
                    <p class="pm-stat-meta">Lokasi barang-cabang terdaftar dengan stok 0</p>
                    <span class="pm-stat-icon">
                        <x-filament::icon icon="heroicon-o-x-circle" class="h-4 w-4" />
                    </span>
                </div>
            </div>

            @if ($attentionItems->isNotEmpty())
                <div class="pm-panel">
                    <div class="pm-panel-header">
                        <div>
                            <h3 class="pm-panel-title">Perlu Perhatian Segera</h3>
                            <p class="pm-panel-subtitle">
                                Daftar barang dengan stok habis atau mencapai batas minimum pada cakupan filter saat ini.
                            </p>
                        </div>
                    </div>
                    <div class="pm-panel-body">
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($attentionItems as $stock)
                                <div
                                    wire:key="attention-stock-{{ $stock->inventory_item_id }}-{{ $stock->cabang_id }}"
                                    class="flex items-center justify-between gap-3 rounded-xl border border-gray-200/80 px-3.5 py-2.5 dark:border-white/10"
                                >
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $stock->item?->nama_barang ?? '-' }}
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ $stock->inventory_branch_label }} · Stok: {{ number_format((int) $stock->jumlah, 0, ',', '.') }} {{ $stock->item?->satuan ?? '' }} (Min: {{ number_format((int) $stock->min_stok, 0, ',', '.') }})
                                        </p>
                                    </div>
                                    <x-filament::badge :color="$stock->status_color">
                                        {{ $stock->status_label }}
                                    </x-filament::badge>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
        </section>

        {{-- B. Daftar Persediaan --}}
        <section id="persediaan" class="space-y-3">
            <div class="pm-section-head">
                <div>
                    <h3 class="pm-section-title">Daftar Persediaan</h3>
                    <p class="pm-section-subtitle">
                        Pantau stok per barang dan cabang, kelola informasi barang, batas minimum, serta distribusi cabang.
                    </p>
                </div>
            </div>

            @livewire(\App\Livewire\InventoryStockTable::class, ['initialCabangId' => $this->data['cabang_id'] ?? null])
        </section>

        {{-- C. Riwayat Transaksi Stok --}}
        <section id="riwayat-stok" class="space-y-3">
            <div class="pm-section-head">
                <div>
                    <h3 class="pm-section-title">Riwayat Transaksi Stok</h3>
                    <p class="pm-section-subtitle">
                        Seluruh mutasi barang masuk, barang keluar, penyesuaian, serta sinkronisasi otomatis dari Rekap Sesi.
                        Edit atau penghapusan transaksi manual otomatis menghitung ulang saldo stok.
                    </p>
                </div>
            </div>

            @livewire(\App\Livewire\InventoryTransactionsTable::class, ['initialCabangId' => $this->data['cabang_id'] ?? null])
        </section>
    </div>
</x-filament-panels::page>
