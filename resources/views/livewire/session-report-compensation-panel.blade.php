<div>
@if ($visible && $report && $summary)
@php
    $statusBadgeColor = match ($summary['payment_status']) {
        'tidak_ada_kewajiban' => 'gray',
        'belum_dibayar' => 'orange',
        'sebagian_dibayar' => 'info',
        'lunas' => 'success',
        default => 'gray',
    };
@endphp
<div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 sm:p-5 shadow-sm space-y-4">
    {{-- Header Section --}}
    <div class="flex flex-wrap items-start justify-between gap-3 pb-3 border-b border-gray-200 dark:border-gray-800">
        <div>
            <div class="flex items-center gap-2 flex-wrap">
                <h3 class="text-sm sm:text-base font-bold text-gray-900 dark:text-gray-100">
                    Informasi Ganti Rugi
                </h3>
                <x-filament::badge :color="$statusBadgeColor">
                    {{ $summary['payment_status_label'] }}
                </x-filament::badge>
                @if ($summary['has_overpayment'])
                    <x-filament::badge color="danger">
                        Kelebihan Pembayaran
                    </x-filament::badge>
                @endif
            </div>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                Pencatatan kesepakatan &amp; pembayaran ganti rugi pihak kedua khusus Express Sharing Profit (terpisah dari omzet sesi &amp; QRIS).
            </p>
        </div>

        @if ($canManage || $canRecordPayment)
            <div class="flex items-center gap-2 flex-wrap">
                @if ($canManage && ! $showAgreementForm)
                    <x-filament::button
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-m-cog-6-tooth"
                        wire:click="openAgreementForm"
                        type="button"
                    >
                        {{ $summary['has_agreement'] ? 'Edit Kesepakatan' : 'Atur Kesepakatan' }}
                    </x-filament::button>
                @endif

                @if ($canRecordPayment && $summary['has_obligation'] && ! $showPaymentForm)
                    <x-filament::button
                        size="xs"
                        color="primary"
                        icon="heroicon-m-plus-circle"
                        wire:click="openPaymentForm"
                        type="button"
                    >
                        Catat Pembayaran Ganti Rugi
                    </x-filament::button>
                @endif
            </div>
        @endif
    </div>

    {{-- Form Pengaturan Kesepakatan (Admin & Superadmin Only) --}}
    @if ($showAgreementForm && $canManage)
        <form wire:submit="saveAgreement" class="p-4 rounded-xl bg-gray-50 dark:bg-gray-800/70 border border-primary-200 dark:border-primary-800 space-y-4">
            <div class="flex items-center justify-between gap-2 pb-2 border-b border-gray-200 dark:border-gray-700">
                <span class="text-xs font-bold uppercase tracking-wider text-primary-700 dark:text-primary-300">
                    Pengaturan Kesepakatan Ganti Rugi
                </span>
            </div>

            {{ $this->agreementForm }}

            <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200 dark:border-gray-700">
                <x-filament::button
                    size="xs"
                    color="gray"
                    outlined
                    wire:click="cancelAgreementForm"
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
                    wire:target="saveAgreement"
                >
                    <span wire:loading.remove wire:target="saveAgreement">Simpan Kesepakatan</span>
                    <span wire:loading wire:target="saveAgreement">Menyimpan...</span>
                </x-filament::button>
            </div>
        </form>
    @endif

    {{-- Form Catat / Koreksi Pembayaran (Admin & Superadmin Only) --}}
    @if ($showPaymentForm && (($editingPaymentId === null && $canRecordPayment) || ($editingPaymentId !== null && $canCorrectPayment)))
        <form wire:submit="savePayment" class="p-4 rounded-xl bg-gray-50 dark:bg-gray-800/70 border border-primary-200 dark:border-primary-800 space-y-4">
            <div class="flex items-center justify-between gap-2 pb-2 border-b border-gray-200 dark:border-gray-700">
                <span class="text-xs font-bold uppercase tracking-wider text-primary-700 dark:text-primary-300">
                    {{ $editingPaymentId !== null ? 'Koreksi Pembayaran Ganti Rugi' : 'Catat Pembayaran Ganti Rugi' }}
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

    {{-- Overpayment Alert --}}
    @if ($summary['has_overpayment'])
        <div class="p-3.5 rounded-xl bg-rose-50 dark:bg-rose-950/40 border border-rose-300 dark:border-rose-800 text-xs text-rose-800 dark:text-rose-200">
            <div class="font-bold flex items-center gap-1.5">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="w-4 h-4 text-rose-600 dark:text-rose-400 shrink-0" />
                <span>Kelebihan Pembayaran Terdeteksi ({{ \App\Utils\RupiahHelper::format($summary['overpayment_amount']) }})</span>
            </div>
            <p class="mt-1 text-rose-700 dark:text-rose-300">
                Total pembayaran diterima ({{ \App\Utils\RupiahHelper::format($summary['total_paid']) }}) melebihi kewajiban ganti rugi ({{ \App\Utils\RupiahHelper::format($summary['total_obligation']) }}). Harap verifikasi atau koreksi data kesepakatan / pembayaran.
            </p>
        </div>
    @endif

    {{-- Ringkasan Ketentuan & Realisasi Event --}}
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px;">
        {{-- Ringkasan Ketentuan Kerja Sama --}}
        <div class="p-3.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 space-y-2.5 text-xs">
            <div class="font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Ketentuan Kerja Sama
            </div>
            <div class="flex items-center justify-between gap-2">
                <span class="text-gray-500 dark:text-gray-400">Status Kewajiban</span>
                <x-filament::badge :color="$summary['has_obligation'] ? 'warning' : 'gray'">
                    {{ $summary['obligation_label'] }}
                </x-filament::badge>
            </div>
            <div class="flex items-center justify-between gap-2">
                <span class="text-gray-500 dark:text-gray-400">Nominal Disepakati</span>
                <span class="font-mono font-bold text-gray-900 dark:text-gray-100">
                    {{ $summary['has_obligation'] ? \App\Utils\RupiahHelper::format($summary['agreed_compensation_amount']) : '-' }}
                </span>
            </div>
            <div class="pt-1.5 border-t border-gray-200 dark:border-gray-700">
                <span class="text-gray-500 dark:text-gray-400 block mb-0.5">Catatan Kesepakatan</span>
                <p class="text-gray-800 dark:text-gray-200 whitespace-pre-line">
                    {{ filled($summary['agreement_notes']) ? $summary['agreement_notes'] : '-' }}
                </p>
            </div>
        </div>

        {{-- Evaluasi Realisasi Event --}}
        <div class="p-3.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 space-y-2.5 text-xs">
            <div class="flex items-center justify-between gap-2">
                <span class="font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                    Evaluasi Realisasi Event
                </span>
                <span class="text-[11px] text-gray-400">Informatif</span>
            </div>

            <div class="grid grid-cols-1 gap-2">
                <div class="p-2 rounded-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 flex items-center justify-between gap-2 flex-wrap">
                    <div>
                        <span class="text-gray-500 dark:text-gray-400 block">Target Sesi vs Realisasi</span>
                        <span class="font-semibold text-gray-900 dark:text-gray-100">
                            Target: {{ $summary['min_sessions'] !== null ? number_format($summary['min_sessions'], 0, ',', '.') . ' sesi' : '-' }}
                            · Realisasi: {{ number_format($summary['actual_sessions'], 0, ',', '.') }} sesi
                        </span>
                    </div>
                    <x-filament::badge :color="$summary['session_status_color']">
                        {{ $summary['session_status_label'] }}
                    </x-filament::badge>
                </div>

                <div class="p-2 rounded-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 flex items-center justify-between gap-2 flex-wrap">
                    <div>
                        <span class="text-gray-500 dark:text-gray-400 block">Target Omzet vs Realisasi</span>
                        <span class="font-semibold text-gray-900 dark:text-gray-100">
                            Target: {{ $summary['min_revenue'] !== null ? \App\Utils\RupiahHelper::format($summary['min_revenue']) : '-' }}
                            · Realisasi: {{ \App\Utils\RupiahHelper::format($summary['actual_revenue']) }}
                        </span>
                    </div>
                    <x-filament::badge :color="$summary['revenue_status_color']">
                        {{ $summary['revenue_status_label'] }}
                    </x-filament::badge>
                </div>
            </div>
        </div>
    </div>

    {{-- Ringkasan Nominal Ganti Rugi & Status Pembayaran --}}
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px;">
        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Total Kewajiban</span>
            <div class="text-sm sm:text-base font-bold font-mono text-gray-900 dark:text-gray-100 mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['total_obligation']) }}
            </div>
        </div>

        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Total Dibayarkan</span>
            <div class="text-sm sm:text-base font-bold font-mono text-emerald-600 dark:text-emerald-400 mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['total_paid']) }}
            </div>
        </div>

        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Sisa Ganti Rugi</span>
            <div class="text-sm sm:text-base font-bold font-mono {{ $summary['remaining_amount'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-900 dark:text-gray-100' }} mt-0.5">
                {{ \App\Utils\RupiahHelper::format($summary['remaining_amount']) }}
            </div>
        </div>

        <div class="p-3 rounded-xl bg-gray-50 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 flex flex-col justify-between">
            <span class="text-xs text-gray-500 dark:text-gray-400 block">Status Pembayaran</span>
            <div class="mt-1">
                <x-filament::badge :color="$statusBadgeColor">
                    {{ $summary['payment_status_label'] }}
                </x-filament::badge>
            </div>
        </div>
    </div>

    {{-- Tabel Riwayat Pembayaran --}}
    @if ($summary['has_obligation'] || $payments->isNotEmpty())
        <div>
            <div class="flex items-center justify-between gap-2 mb-2">
                <h4 class="text-xs uppercase tracking-wider font-bold text-gray-500 dark:text-gray-400">
                    Riwayat Pembayaran Ganti Rugi ({{ $payments->count() }})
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
    @elseif ($auditLogs->isNotEmpty())
        <div class="flex justify-end">
            <button
                type="button"
                wire:click="toggleAuditLogs"
                class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400"
            >
                {{ $showAuditLogs ? 'Sembunyikan Audit Log' : 'Lihat Audit Log (' . $auditLogs->count() . ')' }}
            </button>
        </div>
    @endif

    {{-- Audit Log Ganti Rugi --}}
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
