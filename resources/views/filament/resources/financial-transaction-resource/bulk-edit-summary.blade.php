<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                {{ $summary['selected_count'] }} transaksi akan diperbarui.
            </div>
            <div class="text-xs text-gray-500 dark:text-gray-400">
                Total Nominal Terpilih: {{ \App\Utils\RupiahHelper::format($summary['total_amount'] ?? 0) }}
            </div>
        </div>
    </div>

    <div class="overflow-hidden rounded-lg border border-gray-200 dark:border-white/10">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <tr>
                    <th class="px-4 py-2.5">Field</th>
                    <th class="px-4 py-2.5">Ringkasan Perubahan</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($summary['rows'] as $row)
                    <tr>
                        <td class="px-4 py-2.5 font-medium text-gray-700 dark:text-gray-200">
                            {{ $row['label'] }}
                        </td>
                        <td class="px-4 py-2.5">
                            @if ($row['changed'])
                                <span class="text-gray-500 dark:text-gray-400">{{ $row['before'] }}</span>
                                <span class="mx-1.5 text-gray-400">&rarr;</span>
                                <span class="font-semibold text-warning-600 dark:text-warning-400">{{ $row['after'] }}</span>
                            @else
                                <span class="text-gray-500 dark:text-gray-400">Tidak berubah</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="rounded-lg border border-warning-200 bg-warning-50/70 px-4 py-2.5 text-xs text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
        Pastikan ringkasan di atas sudah sesuai. Nominal, tanggal transaksi, deskripsi, bukti, dan informasi pihak tidak akan diubah. Perubahan akan dicatat ke dalam audit log.
    </div>
</div>
