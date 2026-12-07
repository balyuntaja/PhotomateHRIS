@if(auth()->user()?->isAdminOrSuperAdmin())
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary-200 bg-primary-50/60 p-3 dark:border-primary-800 dark:bg-primary-950/30">
        <div class="flex items-center gap-2 text-xs font-semibold text-primary-800 dark:text-primary-200">
            <span>{{ count($selectedHppRecords) }} event dipilih</span>
            <button wire:click="selectAllVisibleHpp" type="button" class="pm-btn pm-btn-secondary pm-btn-xs">Select All</button>
            <button wire:click="deselectAllHpp" type="button" class="pm-btn pm-btn-secondary pm-btn-xs">Deselect All</button>
        </div>
        <div class="flex items-center gap-2">
            <label for="hppBulkAction" class="sr-only">Bulk Actions</label>
            <select id="hppBulkAction" wire:model="bulkActionChoice" class="text-xs rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                <option value="">Bulk Actions</option>
                <option value="reopen">Reopen HPP</option>
                <option value="fix">Set Fixed</option>
                <option value="edit">Bulk Edit Catatan</option>
                <option value="delete">Delete Selected</option>
            </select>
            <button wire:click="openSelectedBulkAction" type="button" class="pm-btn pm-btn-primary pm-btn-xs" @disabled(count($selectedHppRecords) === 0)>Jalankan</button>
        </div>
    </div>
@endif
