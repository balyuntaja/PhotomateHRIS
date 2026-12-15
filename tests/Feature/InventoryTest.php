<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryOverview;
use App\Filament\Pages\InventoryStockPage;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\ViewInventoryItem;
use App\Filament\Resources\InventoryItemResource\RelationManagers\StocksRelationManager;
use App\Filament\Resources\InventoryTransactionResource;
use App\Filament\Resources\InventoryTransactionResource\Pages\CreateInventoryTransaction;
use App\Livewire\InventoryStockTable;
use App\Livewire\InventoryTransactionsTable;
use App\Models\Cabang;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Models\Karyawan;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\SessionReport;
use App\Services\InventoryService;
use App\Services\SessionWorkflowService;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $admin;

    protected Karyawan $crew;

    protected Karyawan $supervisor;

    protected Cabang $branchA;

    protected Cabang $branchB;

    protected Cabang $expressBranch;

    protected Cabang $expressSewa;

    protected Cabang $expressSelfRun;

    protected InventoryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);
        Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);

        Perusahaan::firstOrCreate(
            ['perusahaan_id' => 'P01'],
            [
                'nama_perusahaan' => 'Photomate Indonesia',
                'email' => 'info@photomate.id',
                'nomor_telepon' => '08123456789',
                'jam_masuk' => '08:00',
                'jam_pulang' => '17:00',
            ],
        );

        $this->admin = $this->makeUser('ADM01', 'Admin Inventory', 'R01', 'admin.inventory@photomate.id', '9000000000000001', 'Admin');
        $this->crew = $this->makeUser('KRY01', 'Karyawan Biasa', 'R07', 'crew.inventory@photomate.id', '9000000000000002', 'Karyawan');
        $this->supervisor = $this->makeUser('SPV01', 'Supervisor Inventory', 'R08', 'spv.inventory@photomate.id', '9000000000000003', 'Supervisor');

        $this->branchA = $this->makeBranch('C0001', 'Golio');
        $this->branchB = $this->makeBranch('C0002', 'Newspaper Janus');
        $this->expressBranch = $this->makeBranch('C0003', 'Photomate Express');
        $this->expressSewa = $this->makeBranch('C0004', 'Express Sewa');
        $this->expressSelfRun = $this->makeBranch('C0005', 'Express Self Run');

        $this->service = app(InventoryService::class);
        $this->actingAs($this->admin);
    }

    public function test_item_creation_registers_only_the_selected_branch(): void
    {
        Livewire::test(CreateInventoryItem::class)
            ->fillForm([
                'nama_barang' => 'Kertas Foto 4R',
                'kategori' => 'Kertas Foto',
                'satuan' => 'pcs',
                'min_stok_default' => 10,
                'is_active' => true,
                'cabang_id' => $this->branchA->cabang_id,
                'stok_awal' => 184,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = InventoryItem::query()->where('nama_barang', 'Kertas Foto 4R')->firstOrFail();

        $this->assertStringStartsWith('ITM-', $item->kode_barang);
        $this->assertSame(1, $item->stocks()->count());

        $stock = $item->stocks()->firstOrFail();
        $this->assertSame($this->branchA->cabang_id, $stock->cabang_id);
        $this->assertSame(184, (int) $stock->jumlah);
        $this->assertSame(10, (int) $stock->min_stok);

        $this->assertFalse($item->stocks()->where('cabang_id', $this->branchB->cabang_id)->exists());
        $this->assertFalse($item->stocks()->where('cabang_id', $this->expressBranch->cabang_id)->exists());

        $this->assertSame(184, $item->fresh()->total_stock);
        $this->assertSame(1, InventoryTransaction::query()->where('inventory_item_id', $item->id)->count());
        $this->assertSame(
            InventoryTransaction::TYPE_IN,
            InventoryTransaction::query()->where('inventory_item_id', $item->id)->value('jenis_transaksi'),
        );
    }

    public function test_admin_can_edit_item_and_deactivate_it(): void
    {
        $item = $this->makeItem();

        Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
            ->fillForm([
                'nama_barang' => 'Kertas Foto 2R Premium',
                'kategori' => 'Kertas Foto',
                'satuan' => 'rim',
                'min_stok_default' => 7,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Kertas Foto 2R Premium', $item->fresh()->nama_barang);
        $this->assertSame(7, (int) $item->fresh()->min_stok_default);
        $this->assertSame(1, $item->fresh()->stocks()->count());
        $this->assertFalse($item->fresh()->stocks()->where('cabang_id', $this->branchB->cabang_id)->exists());

        $stock = $item->stocks()->where('cabang_id', $this->branchA->cabang_id)->firstOrFail();

        Livewire::test(InventoryStockTable::class)
            ->callTableAction('nonaktifkan', $stock)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($item->fresh()->is_active);
    }

    public function test_branch_minimum_stock_can_be_set_from_relation_manager(): void
    {
        $item = $this->makeItem(minStock: 5);
        $stock = $item->stocks()
            ->where('cabang_id', $this->branchA->cabang_id)
            ->firstOrFail();

        Livewire::test(StocksRelationManager::class, [
            'ownerRecord' => $item,
            'pageClass' => ViewInventoryItem::class,
        ])
            ->callTableAction('atur_minimum', $stock, ['min_stok' => 9])
            ->assertHasNoTableActionErrors();

        $this->assertSame(9, $stock->fresh()->min_stok);
        $this->assertSame(5, (int) $item->fresh()->min_stok_default);
    }

    public function test_stock_transactions_update_only_the_selected_branch_and_record_history(): void
    {
        $item = $this->makeItem();

        $incoming = $this->record(InventoryTransaction::TYPE_IN, 10, $item, $this->branchA, null, 'Pembelian awal');

        $this->assertSame(10, $this->stockOf($item, $this->branchA));
        $this->assertSame(0, $this->stockOf($item, $this->branchB));
        $this->assertSame(0, $incoming->stok_sebelum);
        $this->assertSame(10, $incoming->stok_sesudah);
        $this->assertSame(10, $incoming->jumlah);
        $this->assertSame($this->admin->karyawan_id, $incoming->user_id);
        $this->assertSame('Admin Inventory', $incoming->user_name);
        $this->assertNotEmpty($incoming->nomor_transaksi);

        $outgoing = $this->record(InventoryTransaction::TYPE_OUT, 3, $item, $this->branchA, null, 'Pemakaian operasional');

        $this->assertSame(7, $this->stockOf($item, $this->branchA));
        $this->assertSame(10, $outgoing->stok_sebelum);
        $this->assertSame(7, $outgoing->stok_sesudah);
        $this->assertSame(3, $outgoing->jumlah_keluar);

        $adjustment = $this->record(
            InventoryTransaction::TYPE_ADJUSTMENT,
            null,
            $item,
            $this->branchA,
            4,
            'Hasil stock opname',
        );

        $this->assertSame(4, $this->stockOf($item, $this->branchA));
        $this->assertSame(7, $adjustment->stok_sebelum);
        $this->assertSame(4, $adjustment->stok_sesudah);
        $this->assertSame(3, $adjustment->jumlah);
        $this->assertSame('Hasil stock opname', $adjustment->alasan);
        $this->assertSame(0, $adjustment->jumlah_masuk);
        $this->assertSame(3, $adjustment->jumlah_keluar);

        $this->assertSame(3, InventoryTransaction::query()->count());
    }

    public function test_out_transaction_cannot_make_stock_negative_and_leaves_no_partial_changes(): void
    {
        $item = $this->makeItem();
        $this->record(InventoryTransaction::TYPE_IN, 5, $item, $this->branchA);

        $transactionCount = InventoryTransaction::query()->count();

        try {
            $this->record(InventoryTransaction::TYPE_OUT, 6, $item, $this->branchA);
            $this->fail('Transaksi keluar melebihi stok seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jumlah', $exception->errors());
        }

        $this->assertSame(5, $this->stockOf($item, $this->branchA));
        $this->assertSame($transactionCount, InventoryTransaction::query()->count());
    }

    public function test_adjustment_requires_reason_and_rejects_zero_difference(): void
    {
        $item = $this->makeItem();
        $this->record(InventoryTransaction::TYPE_IN, 6, $item, $this->branchA);

        try {
            $this->record(InventoryTransaction::TYPE_ADJUSTMENT, null, $item, $this->branchA, 4);
            $this->fail('Penyesuaian tanpa alasan seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('alasan', $exception->errors());
        }

        try {
            $this->record(InventoryTransaction::TYPE_ADJUSTMENT, null, $item, $this->branchA, 6, 'Tidak ada perubahan');
            $this->fail('Penyesuaian tanpa selisih seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stok_aktual', $exception->errors());
        }

        $this->assertSame(6, $this->stockOf($item, $this->branchA));
        $this->assertSame(1, InventoryTransaction::query()->count());
    }

    public function test_idempotency_key_prevents_duplicate_stock_processing(): void
    {
        $item = $this->makeItem();
        $key = (string) Str::uuid();

        $first = $this->record(InventoryTransaction::TYPE_IN, 10, $item, $this->branchA, null, 'Pembelian', $key);
        $second = $this->record(InventoryTransaction::TYPE_IN, 10, $item, $this->branchA, null, 'Pembelian', $key);

        $this->assertTrue($first->is($second));
        $this->assertSame(10, $this->stockOf($item, $this->branchA));
        $this->assertSame(1, InventoryTransaction::query()->count());

        try {
            $this->record(InventoryTransaction::TYPE_OUT, 1, $item, $this->branchA, null, 'Payload berbeda', $key);
            $this->fail('Kunci idempotensi yang dipakai ulang dengan payload berbeda seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertSame(10, $this->stockOf($item, $this->branchA));
    }

    public function test_transaction_detail_modal_renders_from_history(): void
    {
        $item = $this->makeItem();
        $transaction = $this->record(InventoryTransaction::TYPE_IN, 5, $item, $this->branchA, null, 'Stok awal');

        Livewire::test(InventoryTransactionsTable::class)
            ->mountTableAction('view', $transaction)
            ->assertSee('Detail Transaksi');
    }

    public function test_inactive_item_cannot_be_used_for_new_transaction(): void
    {
        $item = $this->makeItem();
        $this->record(InventoryTransaction::TYPE_IN, 3, $item, $this->branchA);

        $item->update(['is_active' => false]);

        try {
            $this->record(InventoryTransaction::TYPE_IN, 2, $item, $this->branchA);
            $this->fail('Barang nonaktif seharusnya tidak dapat ditransaksikan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('inventory_item_id', $exception->errors());
        }

        $this->assertSame(3, $this->stockOf($item, $this->branchA));
        $this->assertSame(1, InventoryTransaction::query()->count());
    }

    public function test_stock_status_detects_safe_low_and_out(): void
    {
        $item = $this->makeItem(minStock: 5);
        $stock = InventoryStock::query()
            ->where('inventory_item_id', $item->id)
            ->where('cabang_id', $this->branchA->cabang_id)
            ->firstOrFail();

        $this->assertSame('habis', $stock->status);
        $this->assertSame('habis', $item->fresh()->stock_status);

        $this->record(InventoryTransaction::TYPE_IN, 6, $item, $this->branchA);
        $this->assertSame('aman', $stock->fresh()->status);
        $this->assertSame('aman', $item->fresh()->stock_status);

        $this->record(InventoryTransaction::TYPE_OUT, 1, $item, $this->branchA);
        $this->assertSame('menipis', $stock->fresh()->status);
        $this->assertSame('menipis', $item->fresh()->stock_status);

        $this->record(InventoryTransaction::TYPE_OUT, 5, $item, $this->branchA);
        $this->assertSame('habis', $stock->fresh()->status);
        $this->assertSame('habis', $item->fresh()->stock_status);
    }

    public function test_summary_and_attention_query_respect_branch_filter(): void
    {
        $lowItem = $this->makeItem('KRT-2R', 'Kertas Foto 2R');
        $safeItem = $this->makeItem('TINTA-01', 'Tinta Printer', 2);
        $outItem = $this->makeItem('PAPER-FRAME', 'Paper Frame', 2);

        $this->record(InventoryTransaction::TYPE_IN, 2, $lowItem, $this->branchA);
        $this->record(InventoryTransaction::TYPE_IN, 10, $safeItem, $this->branchA);

        $all = $this->service->summary();
        $this->assertSame(3, $all['total_items']);
        $this->assertSame(12, $all['total_stock']);
        $this->assertSame(1, $all['low_stock']);
        $this->assertSame(1, $all['out_of_stock']);

        $branchA = $this->service->summary($this->branchA->cabang_id);
        $this->assertSame(3, $branchA['total_items']);
        $this->assertSame(12, $branchA['total_stock']);
        $this->assertSame(1, $branchA['low_stock']);
        $this->assertSame(1, $branchA['out_of_stock']);

        $this->assertSame(2, $this->service->attentionQuery($this->branchA->cabang_id)->count());
        $this->assertSame(2, $this->service->attentionQuery()->count());
    }

    public function test_registering_item_to_another_branch_is_independent(): void
    {
        $item = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'pcs', $this->branchA, 184);

        $stock = $item->stocks()->where('cabang_id', $this->branchA->cabang_id)->firstOrFail();

        Livewire::test(InventoryStockTable::class)
            ->callTableAction('daftarkan_cabang', $stock, [
                'cabang_id' => $this->expressBranch->cabang_id,
                'stok_awal' => 12,
                'min_stok' => 3,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(184, $this->stockOf($item, $this->branchA));
        $this->assertSame(12, $this->stockOf($item, $this->expressBranch));
        $this->assertSame(
            3,
            (int) $item->stocks()->where('cabang_id', $this->expressBranch->cabang_id)->value('min_stok'),
        );
        $this->assertFalse($item->stocks()->where('cabang_id', $this->branchB->cabang_id)->exists());
        $this->assertSame(2, $item->stocks()->count());

        $this->assertArrayNotHasKey($this->branchA->cabang_id, $this->service->availableBranchOptions($item));
        $this->assertArrayNotHasKey($this->expressBranch->cabang_id, $this->service->availableBranchOptions($item));
        $this->assertArrayHasKey($this->branchB->cabang_id, $this->service->availableBranchOptions($item));
    }

    public function test_express_transaction_does_not_change_other_branch_stocks(): void
    {
        $item = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'pcs', $this->branchA, 184);

        $this->service->registerBranchStock($item, $this->expressBranch->cabang_id, 12, 3);

        $this->record(InventoryTransaction::TYPE_OUT, 2, $item, $this->expressBranch, null, 'Pemakaian Express');

        $this->assertSame(184, $this->stockOf($item, $this->branchA));
        $this->assertSame(10, $this->stockOf($item, $this->expressBranch));
        $this->assertFalse($item->stocks()->where('cabang_id', $this->branchB->cabang_id)->exists());
    }

    public function test_duplicate_branch_registration_is_rejected(): void
    {
        $item = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'pcs', $this->branchA, 10);

        try {
            $this->service->registerBranchStock($item, $this->branchA->cabang_id, 5, 1);
            $this->fail('Pendaftaran ganda pada cabang yang sama seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cabang_id', $exception->errors());
        }

        $this->assertSame(1, $item->stocks()->count());
        $this->assertSame(10, $this->stockOf($item, $this->branchA));

        $expressItem = $this->makeItem('KRT-3R', 'Kertas Foto 3R', 5, 'pcs', $this->expressBranch, 2);

        try {
            $this->service->registerBranchStock($expressItem, $this->expressSewa->cabang_id, 5, 1);
            $this->fail('Pendaftaran ganda pada anggota kelompok Express seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cabang_id', $exception->errors());
        }

        $this->assertSame(1, $expressItem->stocks()->count());
        $this->assertSame(2, $this->stockOf($expressItem, $this->expressBranch));
    }

    public function test_summary_counts_stock_locations_and_excludes_unregistered_items(): void
    {
        $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'pcs', $this->branchA, 5);
        $this->makeItem('TINTA-01', 'Tinta Printer', 2, 'botol', $this->branchA, 0);
        $this->makeItem('PAPER-FRAME', 'Paper Frame', 3, 'pcs', $this->expressBranch, 0);

        InventoryItem::create([
            'kode_barang' => 'UNREG-01',
            'nama_barang' => 'Barang Belum Terdaftar',
            'kategori' => 'Lainnya',
            'satuan' => 'unit',
            'min_stok_default' => 2,
            'is_active' => true,
        ]);

        $all = $this->service->summary();

        $this->assertSame(4, $all['total_items']);
        $this->assertSame(5, $all['total_stock']);
        $this->assertSame(1, $all['low_stock']);
        $this->assertSame(2, $all['out_of_stock']);
        $this->assertSame(3, $this->service->attentionQuery()->count());

        $golio = $this->service->summary($this->branchA->cabang_id);

        $this->assertSame(2, $golio['total_items']);
        $this->assertSame(5, $golio['total_stock']);
        $this->assertSame(1, $golio['low_stock']);
        $this->assertSame(1, $golio['out_of_stock']);
        $this->assertSame(2, $this->service->attentionQuery($this->branchA->cabang_id)->count());

        $express = $this->service->summary($this->expressBranch->cabang_id);

        $this->assertSame(1, $express['total_items']);
        $this->assertSame(0, $express['total_stock']);
        $this->assertSame(0, $express['low_stock']);
        $this->assertSame(1, $express['out_of_stock']);
        $this->assertSame(1, $this->service->attentionQuery($this->expressBranch->cabang_id)->count());

        $janus = $this->service->summary($this->branchB->cabang_id);

        $this->assertSame(0, $janus['total_items']);
        $this->assertSame(0, $janus['total_stock']);
        $this->assertSame(0, $janus['low_stock']);
        $this->assertSame(0, $janus['out_of_stock']);
        $this->assertSame(0, $this->service->attentionQuery($this->branchB->cabang_id)->count());
    }

    public function test_summary_breaks_down_total_stock_by_unit(): void
    {
        $this->makeItem('PCS-01', 'Kertas Foto', 1, 'pcs', $this->branchA, 10);
        $this->makeItem('RIM-01', 'Kertas Gulung', 1, 'rim', $this->branchA, 3);

        $summary = $this->service->summary($this->branchA->cabang_id);

        $this->assertSame(['pcs' => 10, 'rim' => 3], $summary['stock_by_unit']);
        $this->assertSame(13, $summary['total_stock']);

        $this->get('/admin/inventory')
            ->assertOk()
            ->assertSee('dipecah per satuan')
            ->assertSee('pcs')
            ->assertSee('rim');
    }

    public function test_overview_branch_filter_is_applied_to_summary_and_attention_table(): void
    {
        $item = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'pcs', $this->branchA, 5);

        Livewire::test(InventoryOverview::class)
            ->fillForm(['cabang_id' => $this->branchB->cabang_id])
            ->assertSee('Belum ada barang pada cabang ini')
            ->fillForm(['cabang_id' => $this->branchA->cabang_id])
            ->assertDontSee('Belum ada barang pada cabang ini')
            ->assertSee($item->nama_barang);
    }

    public function test_inventory_branch_options_only_show_three_main_branches(): void
    {
        $this->assertSame(
            [
                $this->expressBranch->cabang_id => 'Express',
                $this->branchA->cabang_id => 'Golio',
                $this->branchB->cabang_id => 'Newspaper Janus',
            ],
            InventoryBranches::options(),
        );
    }

    public function test_express_variant_stocks_are_aggregated_into_one_branch_without_duplication(): void
    {
        $item = $this->makeItem();

        $this->record(InventoryTransaction::TYPE_IN, 4, $item, $this->expressBranch);
        $this->record(InventoryTransaction::TYPE_IN, 7, $item, $this->branchA);
        $this->record(InventoryTransaction::TYPE_IN, 9, $item, $this->branchB);

        InventoryStock::create([
            'inventory_item_id' => $item->id,
            'cabang_id' => $this->expressSewa->cabang_id,
            'jumlah' => 6,
            'min_stok' => 5,
            'last_transaction_at' => now(),
        ]);

        InventoryStock::create([
            'inventory_item_id' => $item->id,
            'cabang_id' => $this->expressSelfRun->cabang_id,
            'jumlah' => 10,
            'min_stok' => 5,
            'last_transaction_at' => now(),
        ]);

        $expressStock = $this->service->stockQuery($this->expressBranch->cabang_id);

        $this->assertSame(1, (clone $expressStock)->count());
        $this->assertSame(20, (int) (clone $expressStock)->sum('jumlah'));

        $expressSummary = $this->service->summary($this->expressBranch->cabang_id);
        $this->assertSame(1, $expressSummary['total_items']);
        $this->assertSame(20, $expressSummary['total_stock']);

        $golioSummary = $this->service->summary($this->branchA->cabang_id);
        $this->assertSame(7, $golioSummary['total_stock']);

        $janusSummary = $this->service->summary($this->branchB->cabang_id);
        $this->assertSame(9, $janusSummary['total_stock']);

        $item->refresh();
        $this->assertSame(36, $item->total_stock);
        $this->assertSame(3, $item->branch_stock_count);

        $this->assertSame(
            36,
            (int) InventoryStock::query()->where('inventory_item_id', $item->id)->sum('jumlah'),
        );
    }

    public function test_express_summary_does_not_count_the_same_item_multiple_times(): void
    {
        $item = $this->makeItem();

        $this->record(InventoryTransaction::TYPE_IN, 4, $item, $this->expressBranch);

        foreach ([$this->expressSewa, $this->expressSelfRun] as $branch) {
            InventoryStock::create([
                'inventory_item_id' => $item->id,
                'cabang_id' => $branch->cabang_id,
                'jumlah' => 4,
                'min_stok' => 5,
                'last_transaction_at' => now(),
            ]);
        }

        $summary = $this->service->summary($this->expressBranch->cabang_id);

        $this->assertSame(1, $summary['total_items']);
        $this->assertSame(12, $summary['total_stock']);
    }

    public function test_new_express_transaction_uses_canonical_express_branch_identity(): void
    {
        $item = $this->makeItem();

        $transaction = $this->record(InventoryTransaction::TYPE_IN, 5, $item, $this->expressSewa);

        $this->assertSame($this->expressBranch->cabang_id, $transaction->cabang_id);
        $this->assertSame('Express', $transaction->inventory_branch_label);
        $this->assertSame(5, $this->stockOf($item, $this->expressBranch));
        $this->assertSame(0, $this->stockOf($item, $this->expressSewa));
    }

    public function test_legacy_express_transactions_remain_traceable_under_express(): void
    {
        $item = $this->makeItem();

        $legacy = InventoryTransaction::create([
            'nomor_transaksi' => 'INV-LEGACY-0001',
            'tanggal_transaksi' => now()->toDateString(),
            'jenis_transaksi' => InventoryTransaction::TYPE_IN,
            'inventory_item_id' => $item->id,
            'cabang_id' => $this->expressSewa->cabang_id,
            'jumlah' => 3,
            'stok_sebelum' => 0,
            'stok_sesudah' => 3,
            'alasan' => 'Data historis Express Sewa',
        ]);

        $this->assertSame('Express', $legacy->inventory_branch_label);
        $this->assertSame('Express Sewa', $legacy->source_branch_label);

        $this->assertContains(
            $this->expressSewa->cabang_id,
            InventoryBranches::expandCabangIds($this->expressBranch->cabang_id),
        );
        $this->assertContains(
            $this->expressSelfRun->cabang_id,
            InventoryBranches::expandCabangIds($this->expressBranch->cabang_id),
        );

        Livewire::test(InventoryTransactionsTable::class)
            ->filterTable('cabang_id', $this->expressBranch->cabang_id)
            ->assertCanSeeTableRecords([$legacy]);
    }

    public function test_non_inventory_branch_is_rejected_for_stock_transactions(): void
    {
        $item = $this->makeItem();
        $wedding = $this->makeBranch('C0006', 'Wedding Photomate');

        try {
            $this->record(InventoryTransaction::TYPE_IN, 1, $item, $wedding);
            $this->fail('Cabang non-Inventory seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cabang_id', $exception->errors());
        }
    }

    public function test_inventory_pages_do_not_expose_legacy_express_branch_labels(): void
    {
        $this->makeItem();

        $this->get('/admin/inventory')
            ->assertOk()
            ->assertSee('Express')
            ->assertDontSee('Express Sewa')
            ->assertDontSee('Express Self Run');

        $this->get('/admin/inventory-persediaan')
            ->assertRedirect(InventoryOverview::getUrl());

        $this->get('/admin/inventory-barang')
            ->assertRedirect(InventoryOverview::getUrl());

        $this->get('/admin/inventory-riwayat')
            ->assertRedirect(InventoryOverview::getUrl());

        $this->get('/admin/inventory-riwayat/create')
            ->assertOk()
            ->assertDontSee('Express Sewa');
    }

    public function test_non_admin_roles_are_forbidden_from_pages_and_backend_mutations(): void
    {
        $item = $this->makeItem();

        foreach ([$this->crew, $this->supervisor] as $user) {
            Auth::logout();
            $this->flushSession();
            $this->actingAs($user);

            $this->assertFalse(InventoryAccess::allowed($user));
            $this->assertFalse(InventoryOverview::canAccess());
            $this->assertFalse(InventoryStockPage::canAccess());
            $this->assertFalse(InventoryItemResource::canViewAny());
            $this->assertFalse(InventoryTransactionResource::canViewAny());

            $this->get('/admin/inventory')->assertForbidden();
            $this->get('/admin/inventory-barang')->assertForbidden();
            $this->get('/admin/inventory-persediaan')->assertForbidden();
            $this->get('/admin/inventory-stok')->assertForbidden();
            $this->get('/admin/inventory-riwayat')->assertForbidden();

            try {
                $this->service->record([
                    'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                    'tanggal_transaksi' => now()->toDateString(),
                    'inventory_item_id' => $item->id,
                    'cabang_id' => $this->branchA->cabang_id,
                    'jumlah' => 1,
                ]);
                $this->fail('Role non-admin seharusnya tidak dapat mencatat transaksi stok.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_admin_and_super_admin_roles_can_access_inventory(): void
    {
        $this->actingAs($this->admin);
        $this->assertTrue(InventoryAccess::allowed($this->admin));
        $this->assertTrue(InventoryOverview::canAccess());
        $this->assertTrue(InventoryStockPage::canAccess());

        $superAdmin = $this->makeUser('SUP01', 'Super Admin Inventory', 'R09', 'super.admin@photomate.id', '9000000000000004', 'Super Admin');

        Auth::logout();
        $this->flushSession();
        $this->actingAs($superAdmin);
        $this->assertTrue(InventoryAccess::allowed($superAdmin));
        $this->assertTrue(InventoryOverview::canAccess());
        $this->assertTrue(InventoryTransactionResource::canViewAny());
    }

    public function test_livewire_transaction_page_persists_transaction_and_updates_stock(): void
    {
        $item = $this->makeItem();

        Livewire::test(CreateInventoryTransaction::class)
            ->fillForm([
                'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                'tanggal_transaksi' => now()->toDateString(),
                'inventory_item_id' => $item->id,
                'cabang_id' => $this->branchA->cabang_id,
                'jumlah' => 8,
                'alasan' => 'Penerimaan perlengkapan',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(8, $this->stockOf($item, $this->branchA));
        $this->assertSame(1, InventoryTransaction::query()->count());
    }

    public function test_inventory_overview_empty_state_renders(): void
    {
        $this->get('/admin/inventory')
            ->assertOk()
            ->assertSee('Belum ada barang');
    }

    public function test_inventory_pages_render_for_admin(): void
    {
        $item = $this->makeItem();
        $this->record(InventoryTransaction::TYPE_IN, 4, $item, $this->branchA, null, 'Stok awal');

        $this->get('/admin/inventory')
            ->assertOk()
            ->assertSee('Ringkasan Inventory')
            ->assertSee('Daftar Persediaan')
            ->assertSee('Riwayat Transaksi Stok');
        $this->get('/admin/inventory-barang')->assertRedirect(InventoryOverview::getUrl());
        $this->get('/admin/inventory-barang/'.$item->id)->assertOk();
        $this->get('/admin/inventory-barang/'.$item->id.'/edit')->assertOk();
        $this->get('/admin/inventory-persediaan')->assertRedirect(InventoryOverview::getUrl());
        $this->get('/admin/inventory-riwayat')->assertRedirect(InventoryOverview::getUrl());
        $this->get('/admin/inventory-riwayat/create')->assertOk();
    }

    public function test_inventory_navigation_exposes_only_single_inventory_menu(): void
    {
        $this->assertTrue(InventoryOverview::shouldRegisterNavigation());
        $this->assertFalse(InventoryStockPage::shouldRegisterNavigation());
        $this->assertFalse(InventoryTransactionResource::shouldRegisterNavigation());
        $this->assertFalse(InventoryItemResource::shouldRegisterNavigation());

        $navigationGroups = Filament::getPanel('admin')->getNavigation();
        $inventoryItems = collect($navigationGroups)
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn ($item): bool => str_contains((string) $item->getUrl(), '/admin/inventory'))
            ->values();

        $this->assertCount(1, $inventoryItems);
        $this->assertSame('Inventory', $inventoryItems->first()->getLabel());
        $this->assertFalse(
            collect($navigationGroups)->contains(fn ($group): bool => $group->getLabel() === 'Inventory'),
        );
    }

    public function test_unified_stock_table_supports_item_management_and_minimum_stock(): void
    {
        $item = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'rim', $this->branchA, 7);
        $stock = $item->stocks()->where('cabang_id', $this->branchA->cabang_id)->firstOrFail();

        Livewire::test(InventoryStockTable::class)
            ->assertSee('Stok Saat Ini')
            ->assertSee('Satuan')
            ->assertSee($item->nama_barang)
            ->assertSee('Tambah Barang')
            ->assertSee('Catat Transaksi')
            ->callTableAction('atur_minimum', $stock, ['min_stok' => 9])
            ->assertHasNoTableActionErrors()
            ->callTableAction('ubah_barang', $stock, [
                'nama_barang' => 'Kertas Foto 2R Glossy',
                'kategori' => 'Kertas Foto',
                'satuan' => 'pack',
                'min_stok_default' => 6,
                'is_active' => true,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(9, (int) $stock->fresh()->min_stok);
        $this->assertSame('Kertas Foto 2R Glossy', $item->fresh()->nama_barang);
        $this->assertSame('pack', $item->fresh()->satuan);
    }

    public function test_unified_stock_table_searches_and_filters_by_branch_and_status(): void
    {
        $paper = $this->makeItem('KRT-2R', 'Kertas Foto 2R', 5, 'rim', $this->branchA, 7);
        $ink = $this->makeItem('TINTA-01', 'Tinta Printer', 5, 'botol', $this->branchB, 2);

        $paperStock = $paper->stocks()->where('cabang_id', $this->branchA->cabang_id)->firstOrFail();
        $inkStock = $ink->stocks()->where('cabang_id', $this->branchB->cabang_id)->firstOrFail();

        Livewire::test(InventoryStockTable::class)
            ->searchTable('Kertas Foto')
            ->assertCanSeeTableRecords([$paperStock])
            ->assertCanNotSeeTableRecords([$inkStock])
            ->searchTable('')
            ->filterTable('cabang_id', $this->branchB->cabang_id)
            ->assertCanSeeTableRecords([$inkStock])
            ->assertCanNotSeeTableRecords([$paperStock])
            ->resetTableFilters()
            ->filterTable('status', InventoryStock::STATUS_MENIPIS)
            ->assertCanSeeTableRecords([$inkStock])
            ->assertCanNotSeeTableRecords([$paperStock]);
    }

    public function test_sku_is_not_exposed_in_inventory_pages(): void
    {
        $item = $this->makeItem();
        $this->record(InventoryTransaction::TYPE_IN, 3, $item, $this->branchA, null, 'Stok awal');

        $this->get('/admin/inventory')
            ->assertOk()
            ->assertDontSee('SKU')
            ->assertDontSee($item->kode_barang);

        $this->get('/admin/inventory-barang/'.$item->id)
            ->assertOk()
            ->assertDontSee('SKU')
            ->assertDontSee($item->kode_barang);
    }

    public function test_overview_and_tables_respect_branch_filter_on_unified_page(): void
    {
        $itemA = $this->makeItem('ACT-A', 'Aktivitas Golio', 10, 'pcs', $this->branchA, 3);
        $itemB = $this->makeItem('ACT-B', 'Aktivitas Janus', 10, 'pcs', $this->branchB, 3);

        Livewire::test(InventoryOverview::class)
            ->assertSee('Ringkasan Inventory')
            ->assertSee('Daftar Persediaan')
            ->assertSee('Riwayat Transaksi Stok')
            ->assertSee($itemA->nama_barang)
            ->assertSee($itemB->nama_barang)
            ->set('data.cabang_id', $this->branchA->cabang_id)
            ->assertDispatched('inventory-branch-filter-changed', cabangId: $this->branchA->cabang_id)
            ->assertSee($itemA->nama_barang)
            ->assertDontSee($itemB->nama_barang);

        Livewire::test(InventoryStockTable::class)
            ->dispatch('inventory-branch-filter-changed', cabangId: $this->branchA->cabang_id)
            ->assertSee($itemA->nama_barang)
            ->assertDontSee($itemB->nama_barang);

        $txA = InventoryTransaction::query()->where('inventory_item_id', $itemA->id)->sole();
        $txB = InventoryTransaction::query()->where('inventory_item_id', $itemB->id)->sole();

        Livewire::test(InventoryTransactionsTable::class)
            ->dispatch('inventory-branch-filter-changed', cabangId: $this->branchA->cabang_id)
            ->assertCanSeeTableRecords([$txA])
            ->assertCanNotSeeTableRecords([$txB]);
    }

    public function test_registered_branch_count_includes_zero_stock_branches(): void
    {
        $item = $this->makeItem('REG-01', 'Barang Dua Cabang', 1, 'pcs', $this->branchA, 0);

        $this->service->registerBranchStock($item, $this->branchB->cabang_id, 0, 1);

        $this->assertSame(2, $item->fresh()->registered_branch_count);
        $this->assertSame(
            2,
            InventoryItemResource::getEloquentQuery()->whereKey($item->id)->firstOrFail()->registered_branch_count,
        );
    }

    public function test_old_inventory_urls_redirect_to_unified_inventory_page(): void
    {
        $this->get('/admin/inventory-stok')
            ->assertRedirect(InventoryOverview::getUrl());

        $this->get('/admin/inventory-persediaan')
            ->assertRedirect(InventoryOverview::getUrl());

        $this->get('/admin/inventory-riwayat')
            ->assertRedirect(InventoryOverview::getUrl());
    }

    public function test_editing_manual_transaction_recalculates_stock_and_subsequent_history(): void
    {
        $item = $this->makeItem('EDIT-01', 'Kertas Edit', 5, 'lembar', $this->branchA, 100);
        $txInitial = InventoryTransaction::query()->where('inventory_item_id', $item->id)->sole();
        $txOut = $this->record(InventoryTransaction::TYPE_OUT, 20, $item, $this->branchA, null, 'Pemakaian event A');
        $txLaterOut = $this->record(InventoryTransaction::TYPE_OUT, 15, $item, $this->branchA, null, 'Pemakaian event B');

        $this->assertSame(65, $this->stockOf($item, $this->branchA));
        $this->assertSame(100, $txOut->stok_sebelum);
        $this->assertSame(80, $txOut->stok_sesudah);
        $this->assertSame(80, $txLaterOut->stok_sebelum);
        $this->assertSame(65, $txLaterOut->stok_sesudah);

        // Edit jumlah keluar 20 -> 10 via Livewire table action (mengikuti contoh pada spesifikasi)
        Livewire::test(InventoryTransactionsTable::class)
            ->callTableAction('edit', $txOut, [
                'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
                'tanggal_transaksi' => '2026-12-10',
                'inventory_item_id' => $item->id,
                'cabang_id' => $this->branchA->cabang_id,
                'jumlah' => 10,
                'alasan' => 'Koreksi jumlah terpakai',
            ])
            ->assertHasNoTableActionErrors()
            ->assertDispatched('inventory-updated');

        $txInitial->refresh();
        $txOut->refresh();
        $txLaterOut->refresh();

        $this->assertSame(0, $txInitial->stok_sebelum);
        $this->assertSame(100, $txInitial->stok_sesudah);

        $this->assertSame(10, $txOut->jumlah);
        $this->assertSame(100, $txOut->stok_sebelum);
        $this->assertSame(90, $txOut->stok_sesudah);
        $this->assertSame('2026-12-10', $txOut->tanggal_transaksi->toDateString());
        $this->assertSame('Koreksi jumlah terpakai', $txOut->alasan);

        $this->assertSame(90, $txLaterOut->stok_sebelum);
        $this->assertSame(75, $txLaterOut->stok_sesudah);
        $this->assertSame(75, $this->stockOf($item, $this->branchA));
    }

    public function test_editing_manual_transaction_supports_changing_type_item_and_branch_atomically(): void
    {
        $itemA = $this->makeItem('MV-A', 'Barang A', 2, 'pcs', $this->branchA, 50);
        $itemB = $this->makeItem('MV-B', 'Barang B', 2, 'pcs', $this->branchB, 10);

        $txMove = $this->record(InventoryTransaction::TYPE_OUT, 20, $itemA, $this->branchA, null, 'Salah pilih barang & cabang');
        $txFollowA = $this->record(InventoryTransaction::TYPE_IN, 5, $itemA, $this->branchA, null, 'Tambah A');

        $this->assertSame(35, $this->stockOf($itemA, $this->branchA));
        $this->assertSame(10, $this->stockOf($itemB, $this->branchB));

        $updated = $this->service->updateTransaction($txMove, [
            'jenis_transaksi' => InventoryTransaction::TYPE_IN,
            'tanggal_transaksi' => now()->toDateString(),
            'inventory_item_id' => $itemB->id,
            'cabang_id' => $this->branchB->cabang_id,
            'jumlah' => 25,
            'alasan' => 'Dipindah ke Barang B cabang Janus',
        ]);

        // Bucket lama (Barang A, Golio) terhitung ulang: 50 + 5 = 55
        $txFollowA->refresh();
        $this->assertSame(50, $txFollowA->stok_sebelum);
        $this->assertSame(55, $txFollowA->stok_sesudah);
        $this->assertSame(55, $this->stockOf($itemA, $this->branchA));

        // Bucket baru (Barang B, Janus) terhitung ulang: 10 + 25 = 35
        $this->assertSame($itemB->id, $updated->inventory_item_id);
        $this->assertSame($this->branchB->cabang_id, $updated->cabang_id);
        $this->assertSame(InventoryTransaction::TYPE_IN, $updated->jenis_transaksi);
        $this->assertSame(10, $updated->stok_sebelum);
        $this->assertSame(35, $updated->stok_sesudah);
        $this->assertSame(35, $this->stockOf($itemB, $this->branchB));
    }

    public function test_editing_or_deleting_transaction_rolls_back_atomically_if_manual_stock_becomes_negative(): void
    {
        $item = $this->makeItem('NEG-01', 'Kertas Anti Negatif', 5, 'pcs', $this->branchA, 40);
        $txIn = InventoryTransaction::query()->where('inventory_item_id', $item->id)->sole();
        $txOut = $this->record(InventoryTransaction::TYPE_OUT, 30, $item, $this->branchA, null, 'Keluar 30');

        // Edit keluar 30 -> 50 harus ditolak karena stok sebelum hanya 40
        try {
            $this->service->updateTransaction($txOut, [
                'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
                'tanggal_transaksi' => now()->toDateString(),
                'inventory_item_id' => $item->id,
                'cabang_id' => $this->branchA->cabang_id,
                'jumlah' => 50,
                'alasan' => 'Melebihi stok',
            ]);
            $this->fail('Edit keluar melebihi stok seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jumlah', $exception->errors());
        }

        // Hapus stok masuk 40 ketika sudah ada keluar 30 harus ditolak dan rollback
        try {
            $this->service->deleteTransaction($txIn);
            $this->fail('Penghapusan transaksi masuk yang membuat transaksi keluar berikutnya negatif seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jumlah', $exception->errors());
        }

        $this->assertSame(10, $this->stockOf($item, $this->branchA));
        $this->assertSame(30, $txOut->fresh()->jumlah);
        $this->assertSame(40, $txIn->fresh()->jumlah);
        $this->assertSame(2, InventoryTransaction::query()->where('inventory_item_id', $item->id)->count());
    }

    public function test_deleting_manual_transaction_recalculates_stock_and_subsequent_transactions(): void
    {
        $item = $this->makeItem('DEL-01', 'Kertas Hapus', 5, 'pcs', $this->branchA, 100);
        $txOut1 = $this->record(InventoryTransaction::TYPE_OUT, 20, $item, $this->branchA, null, 'Keluar salah input');
        $txOut2 = $this->record(InventoryTransaction::TYPE_OUT, 15, $item, $this->branchA, null, 'Keluar valid');

        $this->assertSame(65, $this->stockOf($item, $this->branchA));

        Livewire::test(InventoryTransactionsTable::class)
            ->callTableAction('delete', $txOut1)
            ->assertHasNoTableActionErrors()
            ->assertDispatched('inventory-updated');

        $this->assertDatabaseMissing('inventory_transactions', ['id' => $txOut1->id]);

        $txOut2->refresh();
        $this->assertSame(100, $txOut2->stok_sebelum);
        $this->assertSame(85, $txOut2->stok_sesudah);
        $this->assertSame(85, $this->stockOf($item, $this->branchA));
    }

    public function test_automatic_session_report_transactions_are_protected_and_stay_idempotent_after_manual_edits(): void
    {
        Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $paper = $this->makeItem('KRT-FOTO', 'Kertas Foto', 10, 'lembar', $this->expressBranch, 100);

        $report = SessionReport::create([
            'report_number' => 'SR-20261211-002',
            'report_date' => '2026-12-11',
            'cabang_id' => $this->expressSelfRun->cabang_id,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
            'wedding_total_sessions' => 10,
            'wedding_total_sheets' => 20,
            'total_transactions' => 10,
            'total_sessions' => 20,
            'submitted_by' => $this->crew->karyawan_id,
            'submitted_at' => now(),
        ]);

        app(SessionWorkflowService::class)->approve($report, $this->supervisor);

        $autoTx = InventoryTransaction::query()
            ->where('reference_number', 'SR-20261211-002')
            ->sole();

        $this->assertTrue($autoTx->isAutomaticSessionReport());
        $this->assertTrue($autoTx->hasEditableSourceReport());
        $this->assertFalse($this->admin->can('update', $autoTx));
        $this->assertFalse($this->admin->can('delete', $autoTx));
        $this->assertFalse(InventoryTransactionResource::canEdit($autoTx));
        $this->assertFalse(InventoryTransactionResource::canDelete($autoTx));

        // Upaya update/delete backend pada transaksi otomatis harus ditolak
        try {
            $this->service->updateTransaction($autoTx, [
                'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
                'tanggal_transaksi' => '2026-12-11',
                'inventory_item_id' => $paper->id,
                'cabang_id' => $this->expressBranch->cabang_id,
                'jumlah' => 10,
                'alasan' => 'Coba ubah otomatis',
            ]);
            $this->fail('Transaksi otomatis rekap sesi tidak boleh diedit langsung.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jenis_transaksi', $exception->errors());
        }

        try {
            $this->service->deleteTransaction($autoTx);
            $this->fail('Transaksi otomatis rekap sesi tidak boleh dihapus langsung.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('transaksi', $exception->errors());
        }

        // Mengedit transaksi manual SEBELUM transaksi otomatis harus menghitung ulang stok_sebelum/sesudah transaksi otomatis tanpa memicu duplikasi sync
        $initialTx = InventoryTransaction::query()
            ->where('inventory_item_id', $paper->id)
            ->whereNull('reference_type')
            ->sole();

        $this->service->updateTransaction($initialTx, [
            'jenis_transaksi' => InventoryTransaction::TYPE_IN,
            'tanggal_transaksi' => now()->toDateString(),
            'inventory_item_id' => $paper->id,
            'cabang_id' => $this->expressBranch->cabang_id,
            'jumlah' => 150,
            'alasan' => 'Koreksi stok awal',
        ]);

        $autoTx->refresh();
        $this->assertSame(150, $autoTx->stok_sebelum);
        $this->assertSame(130, $autoTx->stok_sesudah);
        $this->assertSame(20, $autoTx->jumlah);
        $this->assertSame(130, $this->stockOf($paper, $this->expressBranch));

        // Sinkronisasi ulang harus tetap idempoten (0 transaksi baru)
        $sync = app(\App\Services\SessionReportInventoryService::class)->syncEligibleReports($this->admin);
        $this->assertSame(0, $sync['created']);
        $this->assertSame(130, $this->stockOf($paper, $this->expressBranch));

        // Aksi penyesuaian audit untuk transaksi otomatis tetap mencatat histori baru tanpa merusak transaksi asli
        Livewire::test(InventoryTransactionsTable::class)
            ->assertTableActionHidden('edit', $autoTx)
            ->assertTableActionHidden('delete', $autoTx)
            ->assertTableActionVisible('koreksi_rekap', $autoTx)
            ->callTableAction('buat_penyesuaian', $autoTx, [
                'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                'tanggal_transaksi' => now()->toDateString(),
                'inventory_item_id' => $paper->id,
                'cabang_id' => $this->expressBranch->cabang_id,
                'jumlah' => 5,
                'alasan' => 'Penyesuaian audit kertas sisa SR-20261211-002',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(135, $this->stockOf($paper, $this->expressBranch));
        $this->assertSame(20, $autoTx->fresh()->jumlah);
    }

    public function test_transactions_table_supports_date_item_branch_and_type_filters(): void
    {
        $itemA = $this->makeItem('FLT-A', 'Kertas Filter A', 2, 'pcs', $this->branchA, 20);
        $itemB = $this->makeItem('FLT-B', 'Tinta Filter B', 2, 'botol', $this->branchB, 10);

        $txA = $this->service->record([
            'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
            'tanggal_transaksi' => '2026-12-05',
            'inventory_item_id' => $itemA->id,
            'cabang_id' => $this->branchA->cabang_id,
            'jumlah' => 4,
            'alasan' => 'Filter test A',
        ]);

        $txB = $this->service->record([
            'jenis_transaksi' => InventoryTransaction::TYPE_IN,
            'tanggal_transaksi' => '2026-12-12',
            'inventory_item_id' => $itemB->id,
            'cabang_id' => $this->branchB->cabang_id,
            'jumlah' => 6,
            'alasan' => 'Filter test B',
        ]);

        Livewire::test(InventoryTransactionsTable::class)
            ->filterTable('rentang_tanggal', ['dari' => '2026-12-01', 'sampai' => '2026-12-06'])
            ->assertCanSeeTableRecords([$txA])
            ->assertCanNotSeeTableRecords([$txB])
            ->resetTableFilters()
            ->filterTable('inventory_item_id', $itemB->id)
            ->filterTable('cabang_id', $this->branchB->cabang_id)
            ->filterTable('jenis_transaksi', InventoryTransaction::TYPE_IN)
            ->assertCanSeeTableRecords([$txB])
            ->assertCanNotSeeTableRecords([$txA]);
    }

    public function test_non_admin_cannot_update_or_delete_transactions_or_mount_unified_tables(): void
    {
        $item = $this->makeItem('SEC-01', 'Kertas Proteksi', 2, 'pcs', $this->branchA, 15);
        $tx = $this->record(InventoryTransaction::TYPE_OUT, 5, $item, $this->branchA, null, 'Keluar normal');

        foreach ([$this->crew, $this->supervisor] as $user) {
            Auth::logout();
            $this->flushSession();
            $this->actingAs($user);

            $this->assertFalse($user->can('update', $tx));
            $this->assertFalse($user->can('delete', $tx));

            try {
                $this->service->updateTransaction($tx, [
                    'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
                    'tanggal_transaksi' => now()->toDateString(),
                    'inventory_item_id' => $item->id,
                    'cabang_id' => $this->branchA->cabang_id,
                    'jumlah' => 2,
                ]);
                $this->fail('Non-admin tidak boleh mengubah transaksi stok.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }

            try {
                $this->service->deleteTransaction($tx);
                $this->fail('Non-admin tidak boleh menghapus transaksi stok.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_overview_header_modals_create_item_and_record_transaction(): void
    {
        Livewire::test(InventoryOverview::class)
            ->callAction('tambah_barang', [
                'nama_barang' => 'Laminating Glossy',
                'kategori' => 'Consumable',
                'satuan' => 'roll',
                'min_stok_default' => 3,
                'is_active' => true,
                'cabang_id' => $this->branchA->cabang_id,
                'stok_awal' => 12,
            ])
            ->assertHasNoActionErrors()
            ->assertDispatched('inventory-updated');

        $item = InventoryItem::query()->where('nama_barang', 'Laminating Glossy')->firstOrFail();
        $this->assertSame(12, $this->stockOf($item, $this->branchA));

        Livewire::test(InventoryOverview::class)
            ->callAction('catat_transaksi', [
                'jenis_transaksi' => InventoryTransaction::TYPE_OUT,
                'tanggal_transaksi' => now()->toDateString(),
                'inventory_item_id' => $item->id,
                'cabang_id' => $this->branchA->cabang_id,
                'jumlah' => 4,
                'alasan' => 'Pemakaian awal',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertHasNoActionErrors()
            ->assertDispatched('inventory-updated');

        $this->assertSame(8, $this->stockOf($item, $this->branchA));
    }

    private function makeUser(
        string $id,
        string $name,
        string $roleId,
        string $email,
        string $nik,
        string $roleName,
    ): Karyawan {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $roleId,
            'perusahaan_id' => 'P01',
            'nik' => $nik,
            'nama_lengkap' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        $user->assignRole($roleName);

        return $user;
    }

    private function makeBranch(string $id, string $name): Cabang
    {
        return Cabang::create([
            'cabang_id' => $id,
            'perusahaan_id' => 'P01',
            'nama_cabang' => $name,
            'alamat' => $name.' Outlet',
        ]);
    }

    private function makeItem(
        string $sku = 'KRT-2R',
        string $name = 'Kertas Foto 2R',
        int $minStock = 5,
        string $unit = 'rim',
        ?Cabang $branch = null,
        int $initialStock = 0,
    ): InventoryItem {
        $item = InventoryItem::create([
            'kode_barang' => $sku,
            'nama_barang' => $name,
            'kategori' => 'Kertas Foto',
            'satuan' => $unit,
            'min_stok_default' => $minStock,
            'is_active' => true,
        ]);

        $this->service->registerBranchStock(
            $item,
            ($branch ?? $this->branchA)->cabang_id,
            $initialStock,
            $minStock,
        );

        return $item;
    }

    private function record(
        string $type,
        ?int $quantity,
        InventoryItem $item,
        Cabang $branch,
        ?int $actualStock = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): InventoryTransaction {
        return $this->service->record([
            'jenis_transaksi' => $type,
            'tanggal_transaksi' => now()->toDateString(),
            'inventory_item_id' => $item->id,
            'cabang_id' => $branch->cabang_id,
            'jumlah' => $quantity,
            'stok_aktual' => $actualStock,
            'alasan' => $reason,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function stockOf(InventoryItem $item, Cabang $branch): int
    {
        return (int) InventoryStock::query()
            ->where('inventory_item_id', $item->id)
            ->where('cabang_id', $branch->cabang_id)
            ->value('jumlah');
    }
}
