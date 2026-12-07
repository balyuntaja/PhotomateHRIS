@if($total > 25)
    @php
        $maxPage = (int) ceil($total / 25);
    @endphp
    <div class="flex items-center justify-between rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800">
        <span class="text-gray-500 dark:text-gray-400">Halaman {{ $page }} dari {{ $maxPage }} · {{ $total }} data</span>
        <div class="flex gap-2">
            <button wire:click="changeHppPage('{{ $list }}', {{ $page - 1 }})" type="button" class="pm-btn pm-btn-secondary pm-btn-xs" @disabled($page <= 1)>Sebelumnya</button>
            <button wire:click="changeHppPage('{{ $list }}', {{ $page + 1 }})" type="button" class="pm-btn pm-btn-secondary pm-btn-xs" @disabled($page >= $maxPage)>Berikutnya</button>
        </div>
    </div>
@endif
