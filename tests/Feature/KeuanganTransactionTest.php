<?php

namespace Tests\Feature;

use App\Filament\Pages\KeuanganInputTransaksi;
use App\Filament\Resources\FinancialCategoryResource\Pages\ListFinancialCategories;
use App\Filament\Resources\FinancialParentCategoryResource\Pages\ListFinancialParentCategories;
use App\Filament\Resources\FinancialTransactionResource;
use App\Filament\Resources\FinancialTransactionResource\Pages\ListFinancialTransactions;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialPaymentMethod;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Services\KeuanganService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class KeuanganTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $managerFinance;

    protected Karyawan $accountPayment;

    protected FinancialCategory $incomeCategory;

    protected FinancialCategory $expenseCategory;

    protected FinancialPaymentMethod $cash;

    protected FinancialAccount $expressAccount;

    protected FinancialAccount $janusAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        Cabang::create([
            'cabang_id' => 'C0005',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Photomate Express',
        ]);

        Cabang::create([
            'cabang_id' => 'C0004',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Newspaper Janus',
        ]);

        $this->incomeCategory = FinancialCategory::where('name', 'Pelunasan')
            ->where('transaction_type', FinancialCategory::TYPE_INCOME)
            ->firstOrFail();

        $this->expenseCategory = FinancialCategory::where('name', 'Tinta')
            ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
            ->firstOrFail();

        $this->cash = FinancialPaymentMethod::where('name', 'Cash')->firstOrFail();
        $this->expressAccount = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $this->janusAccount = FinancialAccount::where('name', 'Janus')->firstOrFail();

        $this->managerFinance = $this->makeUser('K0001', 'Manager Finance', 'R04', 'manager.finance@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_keuangan_transaction',
            'delete_keuangan_transaction',
            'restore_keuangan_transaction',
            'force_delete_keuangan_transaction',
            'export_keuangan_report',
        ]);

        $this->accountPayment = $this->makeUser('K0002', 'Account Payment', 'R05', 'account.payment@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_own_keuangan_transaction',
            'delete_own_keuangan_transaction',
        ]);
    }

    public function test_tombol_tambah_transaksi_mengarah_ke_halaman_input_transaksi(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(ListFinancialTransactions::class)
            ->assertActionVisible('tambah_transaksi')
            ->assertActionHasUrl('tambah_transaksi', KeuanganInputTransaksi::getUrl());
    }

    public function test_halaman_kategori_keuangan_menampilkan_parent_sub_kategori_dan_filter(): void
    {
        $admin = $this->makeUser('K0010', 'Admin', 'R01', 'admin.kategori@photomate.id', []);

        $this->actingAs($admin);

        Livewire::test(ListFinancialCategories::class)
            ->assertSuccessful()
            ->assertActionVisible('kategori_utama')
            ->assertTableColumnExists('parentCategory.name')
            ->assertTableColumnExists('name')
            ->assertTableFilterExists('parent_category_id')
            ->assertTableFilterExists('transaction_type')
            ->searchTable('Tinta')
            ->assertCanSeeTableRecords([$this->expenseCategory])
            ->searchTable('Persediaan')
            ->assertCanSeeTableRecords([$this->expenseCategory]);
    }

    public function test_halaman_kategori_keuangan_dapat_difilter_berdasarkan_kategori_utama(): void
    {
        $admin = $this->makeUser('K0012', 'Admin', 'R01', 'admin.kategori.filter@photomate.id', []);

        $this->actingAs($admin);

        $transportasi = FinancialParentCategory::query()->where('name', 'Transportasi')->firstOrFail();
        $bensin = FinancialCategory::query()->where('name', 'Bensin')->firstOrFail();

        Livewire::test(ListFinancialCategories::class)
            ->filterTable('parent_category_id', $transportasi->id)
            ->assertCanSeeTableRecords([$bensin])
            ->assertCanNotSeeTableRecords([$this->expenseCategory]);
    }

    public function test_tabel_transaksi_dapat_difilter_berdasarkan_kategori_utama(): void
    {
        $this->actingAs($this->managerFinance);

        $income = $this->makeTransaction(100000, $this->incomeCategory->id);
        $expense = $this->makeTransaction(200000, $this->expenseCategory->id);
        $persediaan = FinancialParentCategory::query()->where('name', 'Persediaan')->firstOrFail();

        Livewire::test(ListFinancialTransactions::class)
            ->filterTable('parent_category_id', $persediaan->id)
            ->assertCanSeeTableRecords([$expense])
            ->assertCanNotSeeTableRecords([$income]);
    }

    public function test_halaman_kategori_utama_menampilkan_jumlah_sub_kategori_dan_menolak_hapus_parent_terpakai(): void
    {
        $admin = $this->makeUser('K0011', 'Admin', 'R01', 'admin.kategori.utama@photomate.id', []);

        $this->actingAs($admin);

        $persediaan = FinancialParentCategory::query()->where('name', 'Persediaan')->firstOrFail();

        Livewire::test(ListFinancialParentCategories::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$persediaan])
            ->assertTableColumnExists('subcategories_count')
            ->callTableAction('delete', $persediaan)
            ->assertNotified();

        $this->assertDatabaseHas('financial_parent_categories', ['id' => $persediaan->id]);
    }

    public function test_kategori_utama_tidak_dapat_dihapus_jika_dipakai_transaksi_tanpa_sub_kategori(): void
    {
        $admin = $this->makeUser('K0013', 'Admin', 'R01', 'admin.kategori.transaksi@photomate.id', []);

        $this->actingAs($admin);

        $box = FinancialParentCategory::query()->where('name', 'Box')->firstOrFail();

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 100000,
            'parent_category_id' => $box->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'transaction_date' => Carbon::today()->toDateString(),
        ]);

        Livewire::test(ListFinancialParentCategories::class)
            ->callTableAction('delete', $box)
            ->assertNotified();

        $this->assertDatabaseHas('financial_parent_categories', ['id' => $box->id]);
        $this->assertDatabaseHas('financial_transactions', [
            'id' => $transaction->id,
            'parent_category_id' => $box->id,
        ]);
    }

    public function test_field_nominal_modal_edit_transaksi_memakai_mask_ribuan_indonesia(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(1500000, $this->incomeCategory->id);

        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet(['amount' => '1.500.000'])
            ->assertSeeHtml('x-mask:dynamic="$money($input, \',\', \'.\', 0)"');
    }

    public function test_modal_edit_transaksi_mengisi_kategori_utama_dari_sub_kategori_tersimpan(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(1500000, $this->expenseCategory->id);

        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet([
                'parent_category_id' => $this->expenseCategory->parent_category_id,
                'category_id' => $this->expenseCategory->id,
            ]);
    }

    public function test_field_nominal_halaman_input_transaksi_memakai_mask_ribuan_indonesia(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSuccessful()
            ->assertSeeHtml('x-mask:dynamic="$money($input, \',\', \'.\', 0)"');
    }

    public function test_edit_transaksi_memakai_nilai_numerik_setelah_mask_ribuan(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(1000000, $this->incomeCategory->id);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, ['amount' => '1.250.000'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1250000, $transaction->fresh()->amount);
    }

    public function test_edit_transaksi_mencatat_audit_log_perubahan(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(500000, $this->expenseCategory->id);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, ['amount' => '550.000'])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();
        $this->assertSame(550000, $transaction->amount);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->updated_by);

        $log = FinancialAuditLog::where('financial_transaction_id', $transaction->id)
            ->where('action', FinancialTransaction::ACTION_UPDATED)
            ->firstOrFail();

        $this->assertSame(500000, $log->old_data['amount']);
        $this->assertSame(550000, $log->new_data['amount']);
    }

    public function test_hapus_transaksi_soft_delete_dan_tercatat_di_audit_log(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(381550, $this->expenseCategory->id);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('delete', $transaction)
            ->assertHasNoTableActionErrors();

        $this->assertSoftDeleted('financial_transactions', ['id' => $transaction->id]);

        $this->assertDatabaseHas('financial_audit_logs', [
            'financial_transaction_id' => $transaction->id,
            'action' => FinancialTransaction::ACTION_DELETED,
        ]);
    }

    public function test_user_tanpa_permission_tidak_dapat_mengakses_modul_keuangan(): void
    {
        $staff = $this->makeUser('K0003', 'Staff HRD', 'R02', 'staff.hrd@photomate.id', ['view_any_karyawan']);

        $this->actingAs($staff)->get('/admin/keuangan-transaksi')->assertForbidden();

        $this->assertFalse(FinancialTransactionResource::canViewAny());
        $this->assertFalse(FinancialTransactionResource::shouldRegisterNavigation());
    }

    public function test_super_admin_tanpa_permission_keuangan_tetap_dapat_mengakses_modul(): void
    {
        $admin = $this->makeUser('K0009', 'Admin', 'R01', 'admin.super@photomate.id', []);

        $this->actingAs($admin);

        $this->assertTrue(FinancialTransactionResource::canViewAny());
        $this->assertTrue(FinancialTransactionResource::shouldRegisterNavigation());
        $this->assertTrue(\App\Filament\Resources\FinancialCategoryResource::canViewAny());
        $this->assertTrue(\App\Filament\Resources\FinancialCategoryResource::shouldRegisterNavigation());
        $this->assertTrue(\App\Filament\Resources\FinancialPaymentMethodResource::canViewAny());
        $this->assertFalse(\App\Filament\Resources\FinancialPaymentMethodResource::shouldRegisterNavigation());

        $this->get('/admin/keuangan-transaksi')->assertOk();
        $this->get('/admin/keuangan-kategori')->assertOk();
        $this->get('/admin/keuangan-metode-pembayaran')->assertOk();

        Livewire::test(ListFinancialTransactions::class)
            ->assertActionVisible('export');
    }

    public function test_tombol_tambah_transaksi_tersembunyi_tanpa_permission_create(): void
    {
        $viewer = $this->makeUser('K0004', 'CEO', 'R06', 'ceo@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
        ]);

        $this->actingAs($viewer);

        $transaction = $this->makeTransaction(100000, $this->expenseCategory->id, 'C0005');

        Livewire::test(ListFinancialTransactions::class)
            ->assertActionHidden('tambah_transaksi')
            ->assertTableActionHidden('edit', $transaction)
            ->assertTableActionHidden('delete', $transaction);
    }

    public function test_account_payment_hanya_dapat_mengubah_transaksi_miliknya(): void
    {
        $milikSendiri = $this->makeTransaction(
            200000,
            $this->expenseCategory->id,
            'C0005',
            $this->accountPayment->karyawan_id
        );

        $milikOrangLain = $this->makeTransaction(
            300000,
            $this->expenseCategory->id,
            'C0005',
            $this->managerFinance->karyawan_id
        );

        $this->actingAs($this->accountPayment);

        Livewire::test(ListFinancialTransactions::class)
            ->assertTableActionVisible('edit', $milikSendiri)
            ->assertTableActionHidden('edit', $milikOrangLain)
            ->assertTableActionVisible('delete', $milikSendiri)
            ->assertTableActionHidden('delete', $milikOrangLain);
    }

    public function test_filter_periode_default_adalah_bulan_ini(): void
    {
        $this->actingAs($this->managerFinance);

        $bulanIni = $this->makeTransaction(
            1000000,
            $this->incomeCategory->id,
            'C0005',
            null,
            Carbon::today()->toDateString()
        );

        $bulanLalu = $this->makeTransaction(
            500000,
            $this->incomeCategory->id,
            'C0005',
            null,
            Carbon::today()->subMonthNoOverflow()->toDateString()
        );

        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$bulanIni])
            ->assertCanNotSeeTableRecords([$bulanLalu]);
    }

    public function test_tabel_transaksi_memakai_filter_akun_bukan_cabang(): void
    {
        $this->actingAs($this->managerFinance);

        $express = $this->makeTransaction(
            2000000,
            $this->incomeCategory->id,
            'C0005',
            null,
            null,
            $this->expressAccount->id
        );
        $janus = $this->makeTransaction(
            381550,
            $this->expenseCategory->id,
            'C0004',
            null,
            null,
            $this->janusAccount->id
        );

        $component = Livewire::test(ListFinancialTransactions::class)
            ->assertTableColumnExists('account.name')
            ->assertTableColumnExists('recording_info_name')
            ->assertTableColumnDoesNotExist('cabang.nama_cabang')
            ->assertTableFilterExists('account_id')
            ->filterTable('account_id', ['value' => $this->expressAccount->id])
            ->assertCanSeeTableRecords([$express])
            ->assertCanNotSeeTableRecords([$janus]);

        $this->assertNull($component->instance()->getTable()->getFilter('cabang_id'));
    }

    public function test_input_transaksi_menyimpan_transaksi_tanpa_redirect_dan_reset_form(): void
    {
        $this->actingAs($this->managerFinance);

        $account = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $party = FinancialParty::where('name', 'Balyun')->firstOrFail();
        $tanggalTransaksi = Carbon::today()->day > 1
            ? Carbon::today()->subDays(1)->toDateString()
            : Carbon::today()->addDay()->toDateString();
        $expectedDate = Carbon::parse($tanggalTransaksi);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSuccessful()
            ->assertFormFieldDoesNotExist('period')
            ->fillForm([
                'account_id' => $account->id,
                'transaction_date' => $tanggalTransaksi,
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
                'parent_category_id' => $this->incomeCategory->parent_category_id,
                'category_id' => $this->incomeCategory->id,
                'amount' => '2.000.000',
                'party_id' => $party->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'description' => 'Pelunasan Event A',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertNotified()
            ->assertNoRedirect()
            ->assertSet('data.amount', null)
            ->assertSet('data.parent_category_id', null)
            ->assertSet('data.category_id', null)
            ->assertSet('data.description', null)
            ->assertSet('data.party_id', null)
            ->assertSet('data.account_id', $account->id)
            ->assertSet('data.transaction_date', fn ($value): bool => Carbon::parse($value)->toDateString() === $tanggalTransaksi)
            ->assertSet('data.transaction_type', FinancialTransaction::TYPE_INCOME);

        $transaction = FinancialTransaction::firstOrFail();

        $this->assertSame(FinancialTransaction::TYPE_INCOME, $transaction->transaction_type);
        $this->assertSame(2000000, $transaction->amount);
        $this->assertSame($account->id, $transaction->account_id);
        $this->assertSame($party->id, $transaction->party_id);
        $this->assertSame($tanggalTransaksi, $transaction->transaction_date->toDateString());
        $this->assertSame((int) $expectedDate->year, $transaction->period_year);
        $this->assertSame((int) $expectedDate->month, $transaction->period_month);
        $this->assertNotSame($transaction->transaction_date->toDateString(), $transaction->created_at->toDateString());
        $this->assertSame('Pelunasan Event A', $transaction->description);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->created_by);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->submitted_by);
        $this->assertSame($this->managerFinance->nama_lengkap, $transaction->submitted_by_name);

        $this->assertDatabaseHas('financial_audit_logs', [
            'financial_transaction_id' => $transaction->id,
            'user_id' => $this->managerFinance->karyawan_id,
            'action' => FinancialTransaction::ACTION_CREATED,
        ]);

        // Transaksi langsung tampil di halaman Transaksi (model & database yang sama)
        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$transaction]);
    }

    public function test_input_transaksi_menolak_user_tanpa_permission(): void
    {
        $staff = $this->makeUser('K0005', 'Staff HRD', 'R02', 'staff.hrd.kedua@photomate.id', ['view_any_karyawan']);

        $this->actingAs($staff);

        $this->assertFalse(KeuanganInputTransaksi::canAccess());
        $this->get('/admin/keuangan-input-transaksi')->assertForbidden();
    }

    public function test_account_payment_dapat_membuka_halaman_input_transaksi(): void
    {
        $this->actingAs($this->accountPayment);

        $this->assertTrue(KeuanganInputTransaksi::canAccess());
        $this->get('/admin/keuangan-input-transaksi')->assertOk();
    }

    public function test_edit_transaksi_dapat_mengubah_akun_tanpa_mengubah_submitter(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = $this->makeTransaction(100000, $this->expenseCategory->id);

        $this->assertSame($this->expressAccount->id, $transaction->account_id);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->submitted_by);

        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet([
                'account_id' => $this->expressAccount->id,
            ]);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'account_id' => $this->janusAccount->id,
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();

        $this->assertSame($this->janusAccount->id, $transaction->account_id);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->submitted_by);
        $this->assertSame($this->managerFinance->nama_lengkap, $transaction->submitted_by_name);
    }

    public function test_tabel_transaksi_menampilkan_nama_pembayar_untuk_transaksi_manual(): void
    {
        $this->actingAs($this->managerFinance);

        $party = FinancialParty::create([
            'name' => 'Aldo',
            'type' => FinancialParty::TYPE_EMPLOYEE,
            'is_active' => true,
        ]);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 500000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'party_id' => $party->id,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Pembelian tinta',
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$transaction])
            ->assertSee('Dibayarkan / Disubmit Oleh')
            ->assertSee('Aldo');
    }

    public function test_detail_transaksi_manual_menampilkan_pihak_pembayar(): void
    {
        $this->actingAs($this->managerFinance);

        $party = FinancialParty::create([
            'name' => 'Aldo',
            'type' => FinancialParty::TYPE_EMPLOYEE,
            'is_active' => true,
        ]);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 500000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'party_id' => $party->id,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Pembelian tinta',
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('view', $transaction)
            ->assertSee('Informasi Pencatatan')
            ->assertSee('Dibayarkan Oleh')
            ->assertSee('Aldo');
    }

    public function test_edit_transaksi_dapat_mengisi_dibayarkan_oleh_pada_transaksi_lama_yang_kosong(): void
    {
        $this->actingAs($this->managerFinance);

        // Transaksi lama manual tanpa pihak pembayar (party_id = null)
        $transaction = $this->makeTransaction(250000, $this->expenseCategory->id);
        $this->assertNull($transaction->party_id);
        $this->assertSame('-', $transaction->recording_info_name);

        // Modal edit menampilkan field recording_info_name dalam keadaan kosong/null
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet([
                'recording_info_name' => null,
            ]);

        // Simpan nama pembayar baru
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'recording_info_name' => 'Budi Supplier',
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();

        // Database menyimpan party_id dan relasi ke FinancialParty
        $this->assertNotNull($transaction->party_id);
        $this->assertSame('Budi Supplier', $transaction->party->name);
        $this->assertSame('Budi Supplier', $transaction->recording_info_name);

        // Field lain tidak berubah
        $this->assertSame(250000, $transaction->amount);
        $this->assertSame($this->expenseCategory->id, $transaction->category_id);
        $this->assertSame($this->expressAccount->id, $transaction->account_id);

        // Tercermin pada tabel
        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$transaction])
            ->assertSee('Budi Supplier');

        // Tercermin pada modal detail
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('view', $transaction)
            ->assertSee('Budi Supplier');

        // Tercermin pada export Excel/CSV
        $headers = KeuanganService::EXPORT_HEADERS;
        $row = app(KeuanganService::class)->exportRow($transaction);
        $this->assertSame('Budi Supplier', $row[array_search('Dibayarkan / Disubmit Oleh', $headers, true)]);
    }

    public function test_edit_transaksi_dapat_mengubah_nama_dibayarkan_oleh(): void
    {
        $this->actingAs($this->managerFinance);

        $party = FinancialParty::create([
            'name' => 'Aldo',
            'type' => FinancialParty::TYPE_EMPLOYEE,
            'is_active' => true,
        ]);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 150000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'party_id' => $party->id,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Pembelian perlengkapan',
        ]);

        // Modal edit memuat nama yang sudah ada
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet([
                'recording_info_name' => 'Aldo',
            ]);

        // Ubah nama menjadi Toko Surya
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'recording_info_name' => 'Toko Surya',
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();

        $this->assertSame('Toko Surya', $transaction->party->name);
        $this->assertSame('Toko Surya', $transaction->recording_info_name);

        // Tercermin pada modal detail dan export
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('view', $transaction)
            ->assertSee('Toko Surya');

        $headers = KeuanganService::EXPORT_HEADERS;
        $row = app(KeuanganService::class)->exportRow($transaction);
        $this->assertSame('Toko Surya', $row[array_search('Dibayarkan / Disubmit Oleh', $headers, true)]);
    }

    public function test_edit_transaksi_dapat_mengosongkan_kembali_dibayarkan_oleh(): void
    {
        $this->actingAs($this->managerFinance);

        $party = FinancialParty::create([
            'name' => 'Aldo',
            'type' => FinancialParty::TYPE_EMPLOYEE,
            'is_active' => true,
        ]);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 175000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'party_id' => $party->id,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Uji hapus party',
        ]);

        // Kosongkan nama
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'recording_info_name' => '',
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();

        $this->assertNull($transaction->party_id);
        $this->assertSame('-', $transaction->recording_info_name);

        $headers = KeuanganService::EXPORT_HEADERS;
        $row = app(KeuanganService::class)->exportRow($transaction);
        $this->assertSame('-', $row[array_search('Dibayarkan / Disubmit Oleh', $headers, true)]);
    }

    public function test_edit_transaksi_otomatis_dapat_mengedit_dan_mengosongkan_submitter(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'source_type' => 'luminash_csv',
            'source_id' => 'ORDER-99',
            'amount' => 300000,
            'category_id' => $this->incomeCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'submitted_by_name' => 'Kasir Lama',
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Transaksi otomatis import',
        ]);

        $this->assertSame('Kasir Lama', $transaction->recording_info_name);

        // Modal edit memuat Kasir Lama
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionDataSet([
                'recording_info_name' => 'Kasir Lama',
            ]);

        // Ubah submitter menjadi Kasir Baru
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'recording_info_name' => 'Kasir Baru',
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();
        $this->assertSame('Kasir Baru', $transaction->submitted_by_name);
        $this->assertSame('Kasir Baru', $transaction->recording_info_name);

        // Kosongkan submitter
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'recording_info_name' => null,
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();
        $this->assertSame('-', $transaction->recording_info_name);
    }

    public function test_urutan_kolom_tabel_transaksi_keuangan_sesuai_spesifikasi(): void
    {
        $this->actingAs($this->managerFinance);

        $party = FinancialParty::create([
            'name' => 'Rani Pihak Kedua',
            'type' => FinancialParty::TYPE_OTHER,
            'is_active' => true,
        ]);

        $income = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 750000,
            'category_id' => $this->incomeCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => $this->cash->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Pendapatan event uji urutan kolom',
            'party_id' => $party->id,
        ]);

        $expense = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 125000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->janusAccount->id,
            'payment_method_id' => $this->cash->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Pembelian tinta uji urutan kolom',
            'party_id' => $party->id,
        ]);

        $component = Livewire::test(ListFinancialTransactions::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$income, $expense])
            ->assertSee('+ Rp 750.000')
            ->assertSee('- Rp 125.000')
            ->assertSee('Rani Pihak Kedua');

        $columns = array_keys($component->instance()->getTable()->getColumns());

        $this->assertSame([
            'transaction_date',
            'transaction_type',
            'payment_status',
            'account.name',
            'parentCategory.name',
            'category.name',
            'description',
            'amount',
            'source_type',
            'recording_info_name',
            'evidence_path',
            'creator.nama_lengkap',
        ], $columns);

        $component->assertTableColumnDoesNotExist('payment_method_label');
        $this->assertNull($component->instance()->getTable()->getFilter('payment_method_id'));

        // Search, sorting, and filter remain functional
        $component->searchTable('Pendapatan event uji urutan kolom')
            ->assertCanSeeTableRecords([$income])
            ->assertCanNotSeeTableRecords([$expense])
            ->searchTable('')
            ->sortTable('amount', 'desc')
            ->assertCanSeeTableRecords([$income, $expense], inOrder: true);
    }

    public function test_metode_pembayaran_dihilangkan_dari_transaksi_keuangan_detail_dan_edit_transaksi(): void
    {
        $this->actingAs($this->managerFinance);

        $tanpaMetode = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 250000,
            'category_id' => $this->expenseCategory->id,
            'account_id' => $this->expressAccount->id,
            'payment_method_id' => null,
            'transaction_date' => Carbon::today()->toDateString(),
            'description' => 'Transaksi manual tanpa metode',
        ]);

        $denganMetodeLama = $this->makeTransaction(350000, $this->incomeCategory->id);

        $table = Livewire::test(ListFinancialTransactions::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$tanpaMetode, $denganMetodeLama])
            ->assertTableColumnDoesNotExist('payment_method_label')
            ->assertDontSee('Metode Pembayaran');

        $this->assertNull($table->instance()->getTable()->getFilter('payment_method_id'));

        // Modal Detail Transaksi tidak menampilkan Metode Pembayaran
        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('view', $denganMetodeLama)
            ->assertTableActionMounted('view')
            ->assertDontSee('Metode Pembayaran');

        // Modal Edit Transaksi tidak menampilkan field Metode Pembayaran dan tetap bisa menyimpan
        $editTanpaMetode = Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $tanpaMetode)
            ->assertTableActionMounted('edit')
            ->assertDontSee('Metode Pembayaran');

        $this->assertArrayNotHasKey(
            'payment_method_id',
            $editTanpaMetode->instance()->getMountedTableActionForm()->getFlatFields()
        );

        $editTanpaMetode
            ->setTableActionData([
                'amount' => '275.000',
                'description' => 'Diubah tanpa metode pembayaran',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame(275000, $tanpaMetode->fresh()->amount);
        $this->assertSame('Diubah tanpa metode pembayaran', $tanpaMetode->fresh()->description);
        $this->assertNull($tanpaMetode->fresh()->payment_method_id);

        // Edit transaksi lama tetap mempertahankan payment_method_id historis di database tanpa field UI-nya
        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $denganMetodeLama, [
                'amount' => '400.000',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(400000, $denganMetodeLama->fresh()->amount);
        $this->assertSame($this->cash->id, $denganMetodeLama->fresh()->payment_method_id);
    }

    protected function makeTransaction(
        int $amount,
        int $categoryId,
        ?string $cabangId = null,
        ?string $createdBy = null,
        ?string $date = null,
        ?int $accountId = null
    ): FinancialTransaction {
        return FinancialTransaction::create([
            'transaction_type' => $categoryId === $this->incomeCategory->id
                ? FinancialTransaction::TYPE_INCOME
                : FinancialTransaction::TYPE_EXPENSE,
            'amount' => $amount,
            'category_id' => $categoryId,
            'account_id' => $accountId ?? $this->expressAccount->id,
            'cabang_id' => $cabangId,
            'payment_method_id' => $this->cash->id,
            'transaction_date' => $date ?? Carbon::today()->toDateString(),
            'description' => 'Transaksi uji',
            'created_by' => $createdBy,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    protected function makeUser(
        string $karyawanId,
        string $roleName,
        string $roleId,
        string $email,
        array $permissions
    ): Karyawan {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web'], ['role_id' => $roleId]);
        $role->syncPermissions($permissions);

        $user = Karyawan::create([
            'karyawan_id' => $karyawanId,
            'role_id' => $roleId,
            'perusahaan_id' => 'P0001',
            'nik' => str_pad((string) crc32($karyawanId), 12, '0', STR_PAD_LEFT),
            'nama_lengkap' => $roleName.' Uji',
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Jakarta',
        ]);

        $user->assignRole($role);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }
}
