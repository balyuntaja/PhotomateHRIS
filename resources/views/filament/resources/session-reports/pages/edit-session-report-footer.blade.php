@if ($record instanceof \App\Models\SessionReport && $record->isExpressSharingProfit())
    <div class="mt-6">
        @livewire('session-report-compensation-panel', ['reportId' => $record->id], key('edit-session-report-compensation-' . $record->id))
    </div>
@endif
