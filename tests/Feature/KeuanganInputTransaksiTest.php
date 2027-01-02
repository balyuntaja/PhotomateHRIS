<?php

namespace Tests\Feature;

use App\Filament\Forms\Components\EvidenceUpload;
use App\Filament\Pages\KeuanganInputTransaksi;
use App\Filament\Pages\KeuanganReport;
use App\Filament\Resources\FinancialTransactionResource\Pages\ListFinancialTransactions;
use App\Models\FinancialAccount;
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
use App\Services\RekapPerbulanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class KeuanganInputTransaksiTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $managerFinance;

    protected FinancialCategory $incomeCategory;

    protected FinancialCategory $expenseCategory;

    protected FinancialParentCategory $incomeParentCategory;

    protected FinancialParentCategory $expenseParentCategory;

    protected FinancialPaymentMethod $cash;

    protected FinancialAccount $express;

    protected FinancialAccount $golio;

    protected FinancialAccount $janus;

    protected FinancialAccount $ekspansi;

    protected FinancialParty $pihak;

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

        $this->incomeCategory = FinancialCategory::where('name', 'Pelunasan')
            ->where('transaction_type', FinancialCategory::TYPE_INCOME)
            ->firstOrFail();

        $this->expenseCategory = FinancialCategory::where('name', 'Tinta')
            ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
            ->firstOrFail();

        $this->incomeParentCategory = $this->incomeCategory->parentCategory;
        $this->expenseParentCategory = $this->expenseCategory->parentCategory;

        $this->cash = FinancialPaymentMethod::where('name', 'Cash')->firstOrFail();

        $this->express = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $this->golio = FinancialAccount::where('name', 'Golio')->firstOrFail();
        $this->janus = FinancialAccount::where('name', 'Janus')->firstOrFail();
        $this->ekspansi = FinancialAccount::where('name', 'Ekspansi')->firstOrFail();

        $this->pihak = FinancialParty::where('name', 'Balyun')->firstOrFail();

        $this->managerFinance = $this->makeUser('K0001', 'Manager Finance', 'R04', 'manager.finance@photomate.id', [
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
            'create_keuangan_transaction',
            'update_keuangan_transaction',
            'delete_keuangan_transaction',
            'view_keuangan_report',
            'view_keuangan_dashboard',
        ]);
    }

    public function test_akun_keuangan_tersedia_photomate_express_golio_janus_dan_ekspansi(): void
    {
        $accounts = FinancialAccount::query()->active()->orderBy('sort_order')->pluck('name')->all();

        $this->assertSame(['Photomate Express', 'Golio', 'Janus', 'Ekspansi'], $accounts);
    }

    public function test_menu_dan_halaman_input_transaksi_dapat_diakses_dengan_permission_create(): void
    {
        $this->actingAs($this->managerFinance);

        $this->assertTrue(KeuanganInputTransaksi::canAccess());
        $this->assertTrue(KeuanganInputTransaksi::shouldRegisterNavigation());

        $this->get('/admin/keuangan-input-transaksi')
            ->assertOk()
            ->assertSee('Input Transaksi')
            ->assertSee('Catat transaksi keuangan dengan cepat dan sederhana.')
            ->assertDontSee('Input Transaksi V2');

        $this->get('/admin/keuangan-input-transaksi-v2')
            ->assertRedirect('/admin/keuangan-input-transaksi');
    }

    public function test_halaman_input_transaksi_menolak_user_tanpa_permission_create_transaksi(): void
    {
        $staff = $this->makeUser('K0005', 'Staff HRD', 'R02', 'staff.hrd@photomate.id', ['view_any_karyawan']);

        $this->actingAs($staff);

        $this->assertFalse(KeuanganInputTransaksi::canAccess());
        $this->assertFalse(KeuanganInputTransaksi::shouldRegisterNavigation());

        $this->get('/admin/keuangan-input-transaksi')->assertForbidden();
    }

    public function test_field_nominal_halaman_input_transaksi_memakai_mask_ribuan_indonesia(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSuccessful()
            ->assertSeeHtml('x-mask:dynamic="$money($input, \',\', \'.\', 0)"');
    }

    public function test_input_transaksi_menyimpan_transaksi_beserta_akun_periode_dan_pihak(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertFormFieldDoesNotExist('period')
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '500.000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'description' => 'Pembelian tinta printer Janus',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertNotified()
            ->assertNoRedirect();

        $transaction = FinancialTransaction::firstOrFail();

        $this->assertSame($this->express->id, $transaction->account_id);
        $this->assertSame($this->expenseCategory->id, $transaction->category_id);
        $this->assertSame($this->pihak->id, $transaction->party_id);
        $this->assertSame(500000, $transaction->amount);
        $this->assertSame('2026-10-07', $transaction->transaction_date->toDateString());
        $this->assertSame(2026, $transaction->period_year);
        $this->assertSame(10, $transaction->period_month);
        $this->assertSame('Oktober 2026', $transaction->period_label);
        $this->assertSame(FinancialTransaction::PAYMENT_STATUS_LUNAS, $transaction->payment_status);
        $this->assertFalse($transaction->is_utang);
        $this->assertNull($transaction->due_date);
        $this->assertNull($transaction->counterparty);
        $this->assertSame('Pembelian tinta printer Janus', $transaction->description);
        $this->assertNull($transaction->evidence_path);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->created_by);
        $this->assertSame($this->managerFinance->karyawan_id, $transaction->submitted_by);
        $this->assertSame($this->managerFinance->nama_lengkap, $transaction->submitted_by_name);
        $this->assertSame($this->managerFinance->nama_lengkap, $transaction->submitted_by_label);
    }

    public function test_input_transaksi_boleh_disimpan_tanpa_sub_kategori(): void
    {
        $this->actingAs($this->managerFinance);

        $box = FinancialParentCategory::query()->where('name', 'Box')->firstOrFail();

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => Carbon::today()->toDateString(),
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $box->id,
                'category_id' => null,
                'amount' => '125.000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            ])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $transaction = FinancialTransaction::firstOrFail();

        $this->assertNull($transaction->category_id);
        $this->assertSame($box->id, $transaction->parent_category_id);
        $this->assertSame('Box', $transaction->category_label);

        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$transaction]);
    }

    public function test_preview_bukti_transaksi_memakai_url_relatif_same_origin(): void
    {
        $this->assertSame('/storage', config('filesystems.disks.public.url'));

        $path = 'keuangan/evidence/bukti-transaksi.png';

        Storage::fake('public', ['url' => 'https://domain-lain.example/storage']);
        Storage::disk('public')->put($path, 'bukti');

        $this->assertSame(
            '/storage/'.$path,
            EvidenceUpload::relativeUrl(Storage::disk('public'), $path),
        );
    }

    public function test_modal_edit_transaksi_merender_preview_bukti_tersimpan(): void
    {
        Storage::fake('public');

        $this->actingAs($this->managerFinance);

        $path = 'keuangan/evidence/bukti-transaksi.png';
        Storage::disk('public')->put($path, 'bukti');

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 150000,
            'category_id' => $this->incomeCategory->id,
            'account_id' => $this->express->id,
            'payment_method_id' => $this->cash->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => Carbon::today()->toDateString(),
            'evidence_path' => $path,
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertSeeHtml('evidencePreview')
            ->assertSee('bukti-transaksi.png');
    }

    public function test_input_transaksi_menyimpan_bukti_transaksi_yang_diunggah(): void
    {
        Storage::fake('public');

        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '500.000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                'evidence_upload' => UploadedFile::fake()->image('bukti-transaksi.png'),
            ])
            ->call('simpan')
            ->assertHasNoFormErrors();

        $transaction = FinancialTransaction::firstOrFail();

        $this->assertNotNull($transaction->evidence_path);
        $this->assertStringStartsWith('keuangan/evidence/', $transaction->evidence_path);
        Storage::disk('public')->assertExists($transaction->evidence_path);
    }

    public function test_edit_transaksi_mengganti_bukti_tersimpan(): void
    {
        Storage::fake('public');

        $this->actingAs($this->managerFinance);

        $oldPath = 'keuangan/evidence/bukti-lama.png';
        Storage::disk('public')->put($oldPath, 'bukti lama');

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_INCOME,
            'amount' => 150000,
            'category_id' => $this->incomeCategory->id,
            'account_id' => $this->express->id,
            'payment_method_id' => $this->cash->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => Carbon::today()->toDateString(),
            'evidence_path' => $oldPath,
        ]);

        Livewire::test(ListFinancialTransactions::class)
            ->callTableAction('edit', $transaction, [
                'evidence_upload' => UploadedFile::fake()->image('bukti-baru.png'),
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();

        $this->assertNotSame($oldPath, $transaction->evidence_path);
        $this->assertStringStartsWith('keuangan/evidence/', $transaction->evidence_path);
        Storage::disk('public')->assertExists($transaction->evidence_path);
    }

    public function test_input_transaksi_menyimpan_transaksi_utang_beserta_jatuh_tempo_dan_pihak_kepada(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->golio->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '500000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
                'due_date' => '2026-10-15',
                'counterparty' => 'Supplier ABC',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors();

        $transaction = FinancialTransaction::firstOrFail();

        $this->assertTrue($transaction->is_utang);
        $this->assertSame('Utang', $transaction->payment_status_label);
        $this->assertSame('2026-10-15', $transaction->due_date->toDateString());
        $this->assertSame('Supplier ABC', $transaction->counterparty);
    }

    public function test_input_transaksi_menolak_transaksi_tanpa_akun_kategori_utama_dan_pihak(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'amount' => '100000',
                'transaction_date' => '2026-10-07',
            ])
            ->call('simpan')
            ->assertHasFormErrors([
                'account_id' => 'required',
                'parent_category_id' => 'required',
                'party_id' => 'required',
            ]);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_transaksi_menolak_nominal_nol_dan_negatif(): void
    {
        $this->actingAs($this->managerFinance);

        foreach ([0, -5000] as $nominal) {
            Livewire::test(KeuanganInputTransaksi::class)
                ->fillForm([
                    'account_id' => $this->ekspansi->id,
                    'transaction_date' => '2026-10-07',
                    'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                    'parent_category_id' => $this->expenseParentCategory->id,
                    'category_id' => $this->expenseCategory->id,
                    'amount' => $nominal,
                    'party_id' => $this->pihak->id,
                    'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
                ])
                ->call('simpan')
                ->assertHasFormErrors(['amount']);
        }

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_transaksi_mewajibkan_jatuh_tempo_dan_pihak_kepada_saat_status_utang(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '100000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
                'due_date' => null,
                'counterparty' => null,
            ])
            ->call('simpan')
            ->assertHasFormErrors([
                'due_date' => 'required',
                'counterparty' => 'required',
            ]);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_transaksi_menolak_kategori_yang_tidak_sesuai_jenis_transaksi(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->incomeParentCategory->id,
                'category_id' => $this->incomeCategory->id,
                'amount' => '100000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            ])
            ->call('simpan')
            ->assertHasFormErrors(['category_id']);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_transaksi_mereset_kategori_utama_dan_sub_kategori_saat_jenis_transaksi_berubah(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
            ])
            ->set('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->assertSet('data.parent_category_id', null)
            ->assertSet('data.category_id', null);
    }

    public function test_input_transaksi_mereset_sub_kategori_saat_kategori_utama_berubah(): void
    {
        $this->actingAs($this->managerFinance);

        $transportasi = FinancialParentCategory::query()->where('name', 'Transportasi')->firstOrFail();

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
            ])
            ->set('data.parent_category_id', $transportasi->id)
            ->assertSet('data.category_id', null);
    }

    public function test_semua_kategori_utama_muncul_di_form_walau_belum_punya_sub_kategori(): void
    {
        $this->actingAs($this->managerFinance);

        $box = FinancialParentCategory::query()->where('name', 'Box')->firstOrFail();

        $this->assertSame(0, $box->subcategories()->count());

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSuccessful()
            ->assertSee('Box')
            ->assertSee('Konsumsi')
            ->assertSee('RnD')
            ->assertSee('Tenant', escape: false);
    }

    public function test_input_transaksi_menolak_sub_kategori_dari_kategori_utama_lain(): void
    {
        $this->actingAs($this->managerFinance);

        $bensin = FinancialCategory::query()
            ->where('name', 'Bensin')
            ->where('transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->firstOrFail();

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $bensin->id,
                'amount' => '100000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            ])
            ->call('simpan')
            ->assertHasFormErrors(['category_id']);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_input_transaksi_menolak_akun_jenis_status_dan_pihak_yang_tidak_valid(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => 99999,
                'transaction_date' => '2026-10-07',
                'transaction_type' => 'transfer',
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '100000',
                'party_id' => 99999,
                'payment_status' => 'belum-bayar',
            ])
            ->call('simpan')
            ->assertHasFormErrors([
                'account_id' => 'exists',
                'transaction_type' => 'in',
                'party_id' => 'exists',
                'payment_status' => 'in',
            ]);

        $this->assertDatabaseCount('financial_transactions', 0);
    }

    public function test_halaman_input_transaksi_menampilkan_pilihan_akun_dan_label_pihak_dinamis(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->assertSuccessful()
            ->assertSee('Photomate Express')
            ->assertSee('Golio')
            ->assertSee('Janus')
            ->assertSee('Ekspansi')
            ->assertSee('Diterima Oleh')
            ->fillForm(['transaction_type' => FinancialTransaction::TYPE_EXPENSE])
            ->assertSee('Dibayarkan Oleh')
            ->assertDontSee('Diterima Oleh');
    }

    public function test_input_transaksi_mempertahankan_akun_periode_dan_jenis_setelah_simpan(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => '2026-10-07',
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '100000',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
                'due_date' => '2026-10-15',
                'counterparty' => 'Supplier ABC',
                'description' => 'Pembelian kertas',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertSet('data.account_id', $this->express->id)
            ->assertSet('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->assertSet('data.transaction_date', fn ($value): bool => Carbon::parse($value)->toDateString() === '2026-10-07')
            ->assertSee('Periode laporan otomatis: Oktober 2026')
            ->assertSet('data.amount', null)
            ->assertSet('data.parent_category_id', null)
            ->assertSet('data.category_id', null)
            ->assertSet('data.party_id', null)
            ->assertSet('data.payment_status', FinancialTransaction::PAYMENT_STATUS_LUNAS)
            ->assertSet('data.due_date', null)
            ->assertSet('data.counterparty', null)
            ->assertSet('data.description', null)
            ->assertSet('data.evidence_path', null)
            ->assertSet('data.evidence_upload', []);
    }

    public function test_transaksi_muncul_di_halaman_transaksi_dan_laporan(): void
    {
        $this->actingAs($this->managerFinance);

        Livewire::test(KeuanganInputTransaksi::class)
            ->fillForm([
                'account_id' => $this->express->id,
                'transaction_date' => Carbon::today()->toDateString(),
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '381.550',
                'party_id' => $this->pihak->id,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
                'due_date' => Carbon::today()->addDays(7)->toDateString(),
                'counterparty' => 'Supplier ABC',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors();

        $transaction = FinancialTransaction::firstOrFail();

        Livewire::test(ListFinancialTransactions::class)
            ->assertCanSeeTableRecords([$transaction])
            ->filterTable('account_id', ['value' => $this->express->id])
            ->assertCanSeeTableRecords([$transaction]);

        Livewire::test(KeuanganReport::class)
            ->assertCanSeeTableRecords([$transaction]);
    }

    public function test_periode_transaksi_lama_tanpa_kolom_periode_memakai_bulan_tanggal_transaksi(): void
    {
        $this->actingAs($this->managerFinance);

        $transaction = FinancialTransaction::create([
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 150000,
            'category_id' => $this->expenseCategory->id,
            'payment_method_id' => $this->cash->id,
            'transaction_date' => '2026-09-05',
        ]);

        $this->assertNull($transaction->period_month);
        $this->assertNull($transaction->period_year);
        $this->assertSame('September 2026', $transaction->period_label);
    }

    public function test_halaman_input_transaksi_merender_segmented_toggle_buttons_dan_state_aktif_konsisten(): void
    {
        $this->actingAs($this->managerFinance);

        $component = Livewire::test(KeuanganInputTransaksi::class);

        $html = $component->html();

        $this->assertStringContainsString('pm-segmented-toggle', $html);
        $this->assertStringContainsString('type="radio"', $html);
        $this->assertStringContainsString('fi-color-primary', $html);
        $this->assertStringContainsString('fi-color-success', $html);
        $this->assertStringContainsString('fi-color-danger', $html);
        $this->assertStringContainsString('fi-color-orange', $html);

        $component
            ->assertSee('Photomate Express')
            ->assertSee('Golio')
            ->assertSee('Janus')
            ->assertSee('Ekspansi')
            ->assertSee('Pemasukan')
            ->assertSee('Pengeluaran')
            ->assertSee('Lunas')
            ->assertSee('Utang');

        // Default state matches initial selection on each group
        $component
            ->assertSet('data.account_id', null)
            ->assertSet('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->assertSet('data.payment_status', FinancialTransaction::PAYMENT_STATUS_LUNAS);

        // Selecting account & switching pilihan mengganti active state secara eksklusif (single selection)
        $component
            ->assertFormFieldDoesNotExist('period')
            ->fillForm(['account_id' => $this->express->id])
            ->assertSet('data.account_id', $this->express->id)
            ->fillForm([
                'account_id' => $this->golio->id,
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
                'payment_status' => FinancialTransaction::PAYMENT_STATUS_UTANG,
            ])
            ->assertSet('data.account_id', $this->golio->id)
            ->assertSet('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->assertSet('data.payment_status', FinancialTransaction::PAYMENT_STATUS_UTANG)
            ->fillForm([
                'transaction_date' => '2026-10-12',
                'parent_category_id' => $this->expenseParentCategory->id,
                'category_id' => $this->expenseCategory->id,
                'amount' => '250.000',
                'party_id' => $this->pihak->id,
                'due_date' => '2026-10-20',
                'counterparty' => 'Vendor Test',
            ])
            ->call('simpan')
            ->assertHasNoFormErrors()
            ->assertSet('data.account_id', $this->golio->id)
            ->assertSet('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->assertSet('data.payment_status', FinancialTransaction::PAYMENT_STATUS_LUNAS);

        $saved = FinancialTransaction::firstOrFail();
        $this->assertSame($this->golio->id, $saved->account_id);
        $this->assertSame(FinancialTransaction::TYPE_EXPENSE, $saved->transaction_type);
        $this->assertSame(FinancialTransaction::PAYMENT_STATUS_UTANG, $saved->payment_status);
        $this->assertSame(250000, $saved->amount);
        $this->assertSame(2026, $saved->period_year);
        $this->assertSame(10, $saved->period_month);

        $start = Carbon::create(2026, 10, 1)->startOfMonth();
        $end = Carbon::create(2026, 10, 1)->endOfMonth();

        $keuanganSummary = app(KeuanganService::class)->summary($start, $end);
        $this->assertSame(250000, (int) $keuanganSummary['expense']);

        $rekapReport = app(RekapPerbulanService::class)->getReportData(2026, 10);
        $rekapExpenses = collect($rekapReport['summary'])->firstWhere('key', 'expenses');
        $rekapUtang = collect($rekapReport['summary'])->firstWhere('key', 'utang');
        $this->assertSame(250000, (int) ($rekapExpenses['nominal'] ?? 0));
        $this->assertSame(0, (int) ($rekapUtang['nominal'] ?? 0));
    }

    public function test_compiled_filament_theme_css_memiliki_rule_active_state_toggle_buttons(): void
    {
        $themeCssPath = public_path('css/filament/admin/theme.css');

        $this->assertFileExists($themeCssPath);

        $css = file_get_contents($themeCssPath);
        $this->assertIsString($css);

        $this->assertStringContainsString('.fi-btn-color-primary:not(.fi-btn-outlined):not(label)', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons label.fi-btn', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons input:checked + label.fi-btn::after', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons input:checked + label.fi-btn.fi-color-primary', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons input:checked + label.fi-btn.fi-color-success', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons input:checked + label.fi-btn.fi-color-danger', $css);
        $this->assertStringContainsString('.fi-fo-toggle-buttons input:checked + label.fi-btn.fi-color-orange', $css);
        $this->assertStringContainsString('.dark .fi-fo-toggle-buttons label.fi-btn', $css);
    }

    public function test_modal_edit_transaksi_menggunakan_segmented_toggle_buttons_sesuai_jenis_transaksi(): void
    {
        $this->actingAs($this->managerFinance);

        $today = Carbon::today();

        $transaction = FinancialTransaction::create([
            'account_id' => $this->express->id,
            'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            'amount' => 175000,
            'category_id' => $this->expenseCategory->id,
            'payment_method_id' => $this->cash->id,
            'party_id' => $this->pihak->id,
            'payment_status' => FinancialTransaction::PAYMENT_STATUS_LUNAS,
            'transaction_date' => $today->toDateString(),
            'period_month' => $today->month,
            'period_year' => $today->year,
        ]);

        $component = Livewire::test(ListFinancialTransactions::class)
            ->mountTableAction('edit', $transaction)
            ->assertTableActionMounted('edit')
            ->assertTableActionDataSet([
                'transaction_type' => FinancialTransaction::TYPE_EXPENSE,
            ]);

        $modalHtml = $component->html();
        $this->assertStringContainsString('pm-segmented-toggle', $modalHtml);
        $this->assertStringContainsString('fi-color-success', $modalHtml);
        $this->assertStringContainsString('fi-color-danger', $modalHtml);

        $component
            ->setTableActionData([
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
                'parent_category_id' => $this->incomeParentCategory->id,
                'category_id' => $this->incomeCategory->id,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame(FinancialTransaction::TYPE_INCOME, $transaction->fresh()->transaction_type);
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
