<?php

namespace App\Filament\Pages;

use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryTransactionResource;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Services\InventoryService;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class InventoryOverview extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Inventory';

    protected static ?string $navigationGroup = null;

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Inventory';

    protected static ?string $slug = 'inventory';

    protected static string $view = 'filament.pages.inventory-overview';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return InventoryAccess::allowed(Auth::user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill([
            'cabang_id' => null,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('cabang_id')
                    ->label('Filter Cabang')
                    ->options(fn (): array => InventoryBranches::options())
                    ->placeholder('Semua Cabang')
                    ->live()
                    ->afterStateUpdated(function (?string $state): void {
                        $this->dispatch('inventory-branch-filter-changed', cabangId: $state);
                    }),
            ])
            ->statePath('data')
            ->columns(1);
    }

    #[On('inventory-updated')]
    public function refreshSummary(): void
    {
        // Livewire otomatis me-render ulang ringkasan dari query terbaru.
    }

    public function getSummaryData(): array
    {
        return app(InventoryService::class)->summary($this->data['cabang_id'] ?? null);
    }

    /**
     * @return Collection<int, InventoryStock>
     */
    public function getAttentionItems(): Collection
    {
        return app(InventoryService::class)
            ->attentionQuery($this->data['cabang_id'] ?? null)
            ->limit(6)
            ->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('tambah_barang')
                ->label('Tambah Barang')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                ->modalHeading('Tambah Barang Baru')
                ->modalSubmitActionLabel('Simpan Barang')
                ->modalWidth('2xl')
                ->form(fn (): array => InventoryItemResource::itemFormSchema(includeInitialStock: true))
                ->action(function (array $data, Actions\Action $action, Form $form): void {
                    try {
                        app(InventoryService::class)->createItem($data);
                    } catch (ValidationException $exception) {
                        InventoryTransactionResource::throwModalValidationException($exception, $form->getStatePath(), $action);
                    }

                    Notification::make()
                        ->title('Barang berhasil ditambahkan')
                        ->success()
                        ->send();

                    $this->dispatch('inventory-updated');
                }),

            Actions\Action::make('catat_transaksi')
                ->label('Catat Transaksi')
                ->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->visible(fn (): bool => InventoryAccess::allowed(Auth::user()))
                ->modalHeading('Catat Transaksi Stok')
                ->modalSubmitActionLabel('Simpan Transaksi')
                ->modalWidth('2xl')
                ->form(fn (): array => InventoryTransactionResource::transactionFormSchema())
                ->fillForm(fn (): array => [
                    'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                    'tanggal_transaksi' => now()->toDateString(),
                    'cabang_id' => InventoryBranches::filterCanonicalId($this->data['cabang_id'] ?? null),
                    'idempotency_key' => Str::uuid()->toString(),
                ])
                ->action(function (array $data, Actions\Action $action, Form $form): void {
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
        ];
    }
}
