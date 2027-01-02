<div class="space-y-4">
    @if ($canCorrect || $corrections->isNotEmpty())
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50/70 dark:bg-gray-800/60 p-4 space-y-3">
            <div class="flex items-center justify-between flex-wrap gap-2">
                <div>
                    <h3 class="text-xs uppercase tracking-wider font-bold text-gray-600 dark:text-gray-300">
                        Riwayat Koreksi Audit
                    </h3>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">
                        Catatan audit resmi atas penyesuaian Tanggal Sesi, Total Sesi, dan Total Lembar oleh Admin / Super Admin.
                    </p>
                </div>

                @if ($canCorrect && ! $isEditing)
                    <x-filament::button
                        size="xs"
                        color="warning"
                        outlined
                        icon="heroicon-m-pencil-square"
                        wire:click="openEdit"
                        type="button"
                    >
                        Edit Koreksi Audit
                    </x-filament::button>
                @endif
            </div>

            @if ($isEditing && $canCorrect)
                <form wire:submit="save" class="p-3.5 rounded-xl bg-white dark:bg-gray-900 border border-amber-300 dark:border-amber-700 shadow-sm space-y-3">
                    {{ $this->form }}

                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100 dark:border-gray-800">
                        <x-filament::button
                            size="xs"
                            color="gray"
                            outlined
                            wire:click="cancelEdit"
                            type="button"
                        >
                            Batal
                        </x-filament::button>

                        <x-filament::button
                            size="xs"
                            color="warning"
                            icon="heroicon-m-check"
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="save"
                        >
                            <span wire:loading.remove wire:target="save">Simpan Koreksi</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </x-filament::button>
                    </div>
                </form>
            @endif

            @if ($corrections->isNotEmpty())
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-left text-xs">
                        <thead class="bg-gray-50 dark:bg-gray-800 font-semibold text-gray-600 dark:text-gray-300">
                            <tr>
                                <th class="px-3 py-2 whitespace-nowrap">Waktu Koreksi</th>
                                <th class="px-3 py-2 whitespace-nowrap">No. Rekap</th>
                                <th class="px-3 py-2 text-center whitespace-nowrap">Total Sesi</th>
                                <th class="px-3 py-2 text-center whitespace-nowrap">Total Lembar</th>
                                <th class="px-3 py-2 whitespace-nowrap">Rincian Transaksi &amp; Nominal</th>
                                <th class="px-3 py-2 whitespace-nowrap">Oleh</th>
                                <th class="px-3 py-2">Alasan Koreksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                            @foreach ($corrections as $correction)
                                @php
                                    $txChanges = is_array($correction->transaction_changes) ? $correction->transaction_changes : [];
                                    $hasDateChange = $correction->old_report_date !== null
                                        && $correction->new_report_date !== null
                                        && $correction->old_report_date->toDateString() !== $correction->new_report_date->toDateString();
                                    $hasGrandChange = $correction->old_grand_total_amount !== null
                                        && $correction->new_grand_total_amount !== null
                                        && (int) $correction->old_grand_total_amount !== (int) $correction->new_grand_total_amount;
                                @endphp
                                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/50 align-top">
                                    <td class="px-3 py-2 text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                        {{ $correction->corrected_at?->translatedFormat('d M Y, H:i') }}
                                    </td>
                                    <td class="px-3 py-2 font-mono font-semibold text-primary-600 dark:text-primary-400 whitespace-nowrap">
                                        {{ $correction->report_number }}
                                    </td>
                                    <td class="px-3 py-2 text-center whitespace-nowrap">
                                        <span class="text-gray-500">{{ number_format($correction->old_total_sessions) }}</span>
                                        <span class="mx-1 text-gray-400">&rarr;</span>
                                        <span class="font-bold text-sky-700 dark:text-sky-300">{{ number_format($correction->new_total_sessions) }}</span>
                                    </td>
                                    <td class="px-3 py-2 text-center whitespace-nowrap">
                                        <span class="text-gray-500">{{ number_format($correction->old_total_sheets) }}</span>
                                        <span class="mx-1 text-gray-400">&rarr;</span>
                                        <span class="font-bold text-primary-700 dark:text-primary-300">{{ number_format($correction->new_total_sheets) }}</span>
                                    </td>
                                    <td class="px-3 py-2 space-y-1">
                                        @if ($hasDateChange)
                                            <div class="text-[11px] leading-snug">
                                                <span class="font-semibold text-gray-800 dark:text-gray-200">Tanggal Sesi:</span>
                                                <span class="text-gray-500">{{ $correction->old_report_date->translatedFormat('d M Y') }}</span>
                                                <span class="mx-1 text-gray-400">&rarr;</span>
                                                <strong class="text-amber-700 dark:text-amber-300">{{ $correction->new_report_date->translatedFormat('d M Y') }}</strong>
                                            </div>
                                        @endif
                                        @if ($txChanges !== [])
                                            @foreach ($txChanges as $chg)
                                                <div class="text-[11px] leading-snug">
                                                    <span class="font-semibold text-gray-800 dark:text-gray-200">
                                                        Transaksi #{{ $chg['transaction_number'] ?? $chg['transaction_id'] }} ({{ $chg['payment_method_label'] ?? $chg['payment_method'] }}):
                                                    </span>
                                                    @if (($chg['action'] ?? null) === 'deleted')
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-rose-100 text-rose-700 dark:bg-rose-950 dark:text-rose-300">
                                                            Dihapus
                                                        </span>
                                                        <span>
                                                            {{ number_format((int) ($chg['old_sheets'] ?? 0)) }} lbr
                                                            · {{ \App\Utils\RupiahHelper::format((int) ($chg['old_amount'] ?? 0)) }}
                                                            &rarr; <strong class="text-rose-600 dark:text-rose-400">Dihapus (0 lbr · Rp 0)</strong>
                                                        </span>
                                                    @else
                                                        <span>
                                                            {{ number_format((int) ($chg['old_sheets'] ?? 0)) }} &rarr; {{ number_format((int) ($chg['new_sheets'] ?? 0)) }} lbr
                                                            · {{ \App\Utils\RupiahHelper::format((int) ($chg['old_amount'] ?? 0)) }}
                                                            &rarr; <strong class="text-emerald-700 dark:text-emerald-300">{{ \App\Utils\RupiahHelper::format((int) ($chg['new_amount'] ?? 0)) }}</strong>
                                                        </span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        @endif
                                        @if ($hasGrandChange)
                                            <div class="text-[11px] font-semibold text-gray-700 dark:text-gray-300">
                                                Grand Total: {{ \App\Utils\RupiahHelper::format((int) $correction->old_grand_total_amount) }}
                                                &rarr; <span class="text-emerald-700 dark:text-emerald-300">{{ \App\Utils\RupiahHelper::format((int) $correction->new_grand_total_amount) }}</span>
                                            </div>
                                        @elseif ($txChanges === [] && ! $hasDateChange)
                                            <span class="text-gray-400">-</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 font-medium text-gray-900 dark:text-gray-100 whitespace-nowrap">
                                        {{ $correction->corrected_by_name }}
                                    </td>
                                    <td class="px-3 py-2 text-gray-700 dark:text-gray-300">
                                        {{ $correction->reason }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @elseif ($canCorrect)
                <p class="text-xs italic text-gray-400 dark:text-gray-500">
                    Belum ada koreksi audit pada rekap sesi ini.
                </p>
            @endif
        </div>
    @endif

    @if ($canCorrect)
        <x-filament-actions::modals />
    @endif
</div>
