<div>
@if ($visible && $report && $summary)
<div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 sm:p-5 shadow-sm space-y-4">
    {{-- Header Section --}}
    <div class="flex flex-wrap items-start justify-between gap-3 pb-3 border-b border-gray-200 dark:border-gray-800">
        <div>
            <h3 class="text-sm sm:text-base font-bold text-gray-900 dark:text-gray-100">
                Pendapatan Event
            </h3>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                Ringkasan pendapatan booth dan pembayaran ganti rugi pihak kedua untuk Express Sharing Profit.
            </p>
        </div>

        @if ($canRecordPayment && ! $showPaymentForm)
            <x-filament::button
                size="xs"
                color="primary"
                icon="heroicon-m-plus"
                wire:click="openPaymentForm"
                type="button"
            >
                + Tambah Pembayaran
            </x-filament::button>
        @endif
    </div>

    {{-- Ringkasan Pendapatan Event --}}
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px;">
        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Pendapatan Booth</span>
            <div class="text-sm sm:text-base font-bold font-mono text-gray-900 dark:text-gray-100 mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['booth_revenue']) }}
            </div>
            <span class="text-[11px] text-gray-400 dark:text-gray-500 block mt-0.5">
                Cash {{ \App\Utils\RupiahHelper::format($summary['cash_revenue']) }} · QRIS {{ \App\Utils\RupiahHelper::format($summary['qris_revenue']) }}
            </span>
        </div>

        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Total Ganti Rugi</span>
            <div class="text-sm sm:text-base font-bold font-mono text-amber-600 dark:text-amber-400 mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['total_compensation']) }}
            </div>
            <span class="text-[11px] text-gray-400 dark:text-gray-500 block mt-0.5">
                {{ $summary['valid_payment_count'] }} pembayaran tercatat
            </span>
        </div>

        <div class="p-3 rounded-xl bg-primary-50 dark:bg-primary-950/40 border border-primary-200 dark:border-primary-800/60">
            <span class="text-xs font-medium text-primary-700 dark:text-primary-300 block">Total Pendapatan</span>
            <div class="text-sm sm:text-base font-bold font-mono text-primary-700 dark:text-primary-300 mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['total_event_revenue']) }}
            </div>
            <span class="text-[11px] text-primary-600/80 dark:text-primary-400/80 block mt-0.5">
                Pendapatan Booth + Total Ganti Rugi
            </span>
        </div>
    </div>

    {{-- Form Tambah / Koreksi Pembayaran (Admin & Super Admin Only) --}}
    @if ($showPaymentForm && (($editingPaymentId === null && $canRecordPayment) || ($editingPaymentId !== null && $canCorrectPayment)))
        <form wire:submit="savePayment" class="p-4 rounded-xl bg-gray-50 dark:bg-gray-800/70 border border-primary-200 dark:border-primary-800 space-y-4">
            <div class="flex items-center justify-between gap-2 pb-2 border-b border-gray-200 dark:border-gray-700">
                <span class="text-xs font-bold uppercase tracking-wider text-primary-700 dark:text-primary-300">
                    {{ $editingPaymentId !== null ? 'Koreksi Pembayaran Ganti Rugi' : 'Tambah Pembayaran Ganti Rugi' }}
                </span>
            </div>

            {{ $this->paymentForm }}

            <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200 dark:border-gray-700">
                <x-filament::button
                    size="xs"
                    color="gray"
                    outlined
                    wire:click="cancelPaymentForm"
                    type="button"
                >
                    Batal
                </x-filament::button>

                <x-filament::button
                    size="xs"
                    color="primary"
                    icon="heroicon-m-check"
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="savePayment"
                >
                    <span wire:loading.remove wire:target="savePayment">
                        {{ $editingPaymentId !== null ? 'Simpan Koreksi' : 'Simpan Pembayaran' }}
                    </span>
                    <span wire:loading wire:target="savePayment">Menyimpan...</span>
                </x-filament::button>
            </div>
        </form>
    @endif

    {{-- Bagian Pembayaran Ganti Rugi & Riwayat --}}
    <div>
        <div class="flex items-center justify-between gap-2 mb-2 flex-wrap">
            <h4 class="text-xs uppercase tracking-wider font-bold text-gray-500 dark:text-gray-400">
                Pembayaran Ganti Rugi ({{ $payments->count() }})
            </h4>
            @if ($auditLogs->isNotEmpty())
                <button
                    type="button"
                    wire:click="toggleAuditLogs"
                    class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400"
                >
                    {{ $showAuditLogs ? 'Sembunyikan Audit Log' : 'Lihat Audit Log (' . $auditLogs->count() . ')' }}
                </button>
            @endif
        </div>

        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-left text-xs">
                <thead class="bg-gray-50 dark:bg-gray-800 font-semibold text-gray-600 dark:text-gray-300">
                    <tr>
                        <th class="px-3 py-2.5 whitespace-nowrap">Tanggal</th>
                        <th class="px-3 py-2.5 text-right whitespace-nowrap">Nominal</th>
                        <th class="px-3 py-2.5 whitespace-nowrap">Metode</th>
                        <th class="px-3 py-2.5 whitespace-nowrap">Dibayarkan Oleh</th>
                        <th class="px-3 py-2.5 whitespace-nowrap">Dicatat Oleh</th>
                        <th class="px-3 py-2.5">Catatan</th>
                        <th class="px-3 py-2.5 whitespace-nowrap">Bukti</th>
                        @if ($canCorrectPayment)
                            <th class="px-3 py-2.5 text-right whitespace-nowrap">Aksi</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-800 bg-white dark:bg-gray-900">
                    @forelse ($payments as $payment)
                        <tr class="{{ $payment->isVoid() ? 'bg-rose-50/40 dark:bg-rose-950/10 opacity-75' : 'hover:bg-gray-50 dark:hover:bg-gray-800/50' }}">
                            <td class="px-3 py-2 whitespace-nowrap text-gray-700 dark:text-gray-300">
                                {{ $payment->payment_date?->translatedFormat('d M Y') ?? '-' }}
                            </td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                <div class="font-mono font-semibold {{ $payment->isVoid() ? 'line-through text-gray-400' : 'text-gray-900 dark:text-gray-100' }}">
                                    {{ \App\Utils\RupiahHelper::format($payment->amount) }}
                                </div>
                                @if ($payment->isVoid())
                                    <span class="text-[10px] font-semibold text-rose-600 dark:text-rose-400">Dibatalkan</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap text-gray-700 dark:text-gray-300">
                                {{ $payment->payment_method_name }}
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap font-medium text-gray-900 dark:text-gray-100">
                                {{ $payment->paid_by }}
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap text-gray-700 dark:text-gray-300">
                                {{ $payment->recorder?->nama_lengkap ?? $payment->recorded_by ?? '-' }}
                            </td>
                            <td class="px-3 py-2 text-gray-600 dark:text-gray-300">
                                {{ filled($payment->notes) ? $payment->notes : '-' }}
                                @if ($payment->isVoid() && filled($payment->void_reason))
                                    <div class="text-[11px] text-rose-600 dark:text-rose-400 mt-0.5">
                                        Alasan batal: {{ $payment->void_reason }}
                                    </div>
                                @endif
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap">
                                @if ($payment->evidence_url)
                                    <a
                                        href="{{ $payment->evidence_url }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="inline-flex items-center gap-1 text-primary-600 hover:underline dark:text-primary-400 font-medium"
                                    >
                                        <x-filament::icon icon="heroicon-m-paper-clip" class="w-3.5 h-3.5" />
                                        <span>Lihat</span>
                                    </a>
                                @else
                                    <span class="text-gray-400">-</span>
                                @endif
                            </td>
                            @if ($canCorrectPayment)
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <x-filament::button
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-m-pencil-square"
                                        wire:click="openEditPayment({{ $payment->id }})"
                                        type="button"
                                    >
                                        Koreksi
                                    </x-filament::button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canCorrectPayment ? 8 : 7 }}" class="px-4 py-4 text-center text-gray-500">
                                Belum ada pembayaran ganti rugi tercatat.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Audit Log Perubahan Ganti Rugi --}}
    @if ($showAuditLogs && $auditLogs->isNotEmpty())
        <div class="pt-2 border-t border-gray-200 dark:border-gray-800 space-y-2">
            <h4 class="text-xs uppercase tracking-wider font-bold text-gray-500 dark:text-gray-400">
                Audit Log Perubahan Ganti Rugi
            </h4>
            <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-left text-xs">
                    <thead class="bg-gray-50 dark:bg-gray-800 font-semibold text-gray-600 dark:text-gray-300">
                        <tr>
                            <th class="px-3 py-2 whitespace-nowrap">Waktu</th>
                            <th class="px-3 py-2 whitespace-nowrap">Aksi</th>
                            <th class="px-3 py-2 whitespace-nowrap">Admin</th>
                            <th class="px-3 py-2">Detail Perubahan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-800 bg-white dark:bg-gray-900">
                        @foreach ($auditLogs as $audit)
                            <tr>
                                <td class="px-3 py-2 whitespace-nowrap text-gray-500 dark:text-gray-400">
                                    {{ $audit->created_at?->translatedFormat('d M Y, H:i') ?? '-' }}
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <x-filament::badge :color="$audit->action_color">
                                        {{ $audit->action_label }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap font-medium text-gray-900 dark:text-gray-100">
                                    {{ $audit->user?->nama_lengkap ?? $audit->user_id ?? 'Sistem' }}
                                </td>
                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300 space-y-1">
                                    @if (filled($audit->note))
                                        <div class="font-medium">{{ $audit->note }}</div>
                                    @endif
                                    @foreach ($audit->changes as $change)
                                        <div class="text-[11px] text-gray-500 dark:text-gray-400">
                                            <span class="font-semibold text-gray-700 dark:text-gray-200">{{ $change['label'] }}:</span>
                                            {{ $change['old'] ?? '-' }} &rarr; {{ $change['new'] ?? '-' }}
                                        </div>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endif
</div>
