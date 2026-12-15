<?php

namespace App\Livewire;

use App\Filament\Resources\InventoryTransactionResource;
use App\Models\InventoryTransaction;
use App\Services\InventoryService;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class InventoryTransactionsTable extends Component implements HasActions, HasForms, HasTable
{
    use InteractsWithActions;
    use InteractsWithForms;
    use InteractsWithTable;

    public ?string $initialCabangId = null;

    public function mount(?string $initialCabangId = null): void
    {
        InventoryAccess::authorize();

        $this->initialCabangId = InventoryBranches::filterCanonicalId($initialCabangId);

        if ($this->initialCabangId !== null) {
            $this->tableFilters['cabang_id']['value'] = $this->initialCabangId;
        }
    }

    #[On('inventory-updated')]
    public function refreshTransactions(): void
    {
        $this->flushCachedTableRecords();
    }

    #[On('inventory-branch-filter-changed')]
    public function syncBranchFilter(?string $cabangId): void
    {
        $canonical = InventoryBranches::filterCanonicalId($cabangId);
        $this->tableFilters['cabang_id']['value'] = $canonical;
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        return InventoryTransactionResource::table(
            $table->query(InventoryTransactionResource::getEloquentQuery()),
        )
            ->headerActions([
                Tables\Actions\Action::make('sync_session_reports')
                    ->label('Sinkronkan Rekap Sesi')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                    ->action(function (): void {
                        InventoryTransactionResource::runSessionReportSync();

                        $this->dispatch('inventory-updated');
                    }),

                Tables\Actions\Action::make('catat_transaksi')
                    ->label('Catat Transaksi')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                    ->modalHeading('Catat Transaksi Stok')
                    ->modalSubmitActionLabel('Simpan Transaksi')
                    ->modalWidth('2xl')
                    ->form(fn (): array => InventoryTransactionResource::transactionFormSchema())
                    ->fillForm(fn (): array => [
                        'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                        'tanggal_transaksi' => now()->toDateString(),
                        'cabang_id' => $this->tableFilters['cabang_id']['value'] ?? null,
                        'idempotency_key' => Str::uuid()->toString(),
                    ])
                    ->action(function (array $data, Tables\Actions\Action $action, Form $form): void {
                        try {
                            app(InventoryService::class)->record($data);
                        } catch (ValidationException $exception) {
                            InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                        }

                        Notification::make()
                            ->title('Transaksi stok berhasil dicatat')
                            ->success()
                            ->send();

                        $this->dispatch('inventory-updated');
                    }),
            ]);
    }

    public function render()
    {
        return view('livewire.inventory-transactions-table');
    }
}
