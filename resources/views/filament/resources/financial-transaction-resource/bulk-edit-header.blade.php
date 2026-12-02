<div class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary-200 bg-primary-50/70 px-4 py-3 text-sm dark:border-primary-500/30 dark:bg-primary-500/10">
        <div class="font-semibold text-primary-800 dark:text-primary-200">
            {{ $selectedCount }} transaksi dipilih
        </div>
        <div class="text-xs text-primary-700 dark:text-primary-300">
            Nominal, tanggal, deskripsi, bukti, dan pihak transaksi tidak akan diubah.
        </div>
    </div>

    @if (! empty($ineligible))
        <div class="rounded-lg border border-danger-300 bg-danger-50 px-4 py-3 text-sm text-danger-800 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">
            <div class="font-semibold">
                Terdapat {{ count($ineligible) }} transaksi yang tidak dapat diubah melalui Bulk Edit:
            </div>
            <ul class="mt-1.5 list-disc space-y-1 pl-5 text-xs">
                @foreach (array_slice($ineligible, 0, 5) as $item)
                    <li>
                        <span class="font-medium">{{ $item['label'] }}</span> — {{ $item['reason'] }}
                    </li>
                @endforeach
                @if (count($ineligible) > 5)
                    <li>...dan {{ count($ineligible) - 5 }} transaksi lainnya.</li>
                @endif
            </ul>
        </div>
    @endif
</div>
