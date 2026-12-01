<?php

namespace Tests\Feature;

use App\Filament\Pages\KeuanganReport;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialPaymentMethod;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Services\KeuanganService;
use App\Utils\MonthHelper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class JurnalUmumTransactionTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $financeUser;

    protected FinancialCategory $incomeCategory;

    protected FinancialCategory $tintaCategory;

    protected FinancialCategory $bensinCategory;

    protected FinancialPaymentMethod $paymentMethod;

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

        $this->tintaCategory = FinancialCategory::where('name', 'Tinta')
            ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
            ->firstOrFail();

        $this->bensinCategory = FinancialCategory::where('name', 'Bensin')
            ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
            ->firstOrFail();

        $this->paymentMethod = FinancialPaymentMethod::where('name', 'Transfer')->firstOrFail();
        $this->expressAccount = FinancialAccount::where('name', 'Photomate Express')->firstOrFail();
        $this->janusAccount = FinancialAccount::where('name', 'Janus')->firstOrFail();

        $this->financeUser = $this->makeFinanceUser();
    }

    public function test_filter_jenis_transaksi_tersedia_dengan_opsi_dan_default_semua_transaksi(): void
    {
        $this->actingAs($this->financeUser);

        $component = Livewire::test(KeuanganReport::class)
            ->assertFormFieldExists('periode')
            ->assertFormFieldExists('account_id')
            ->assertFormFieldExists('transaction_type')
            ->assertFormSet([
                'periode' => KeuanganService::DEFAULT_PRESET,
                'account_id' => null,
                'transaction_type' => KeuanganService::TRANSACTION_TYPE_ALL,
            ])
            ->assertSee('Jenis Transaksi')
            ->assertSee('Semua Transaksi')
            ->assertSee('Pemasukan')
            ->assertSee('Pengeluaran');

        $reportData = $component->instance()->reportData();
        $this->assertNull($reportData['transactionType']);
        $this->assertSame('Semua Transaksi', $reportData['transactionTypeLabel']);
    }

    public function test_filter_jenis_transaksi_menyinkronkan_tabel_dan_ringkasan_secara_realtime(): void
    {
        $seeded = $this->seedSampleTransactions();

        $this->actingAs($this->financeUser);

        $component = Livewire::test(KeuanganReport::class)
            ->assertCanSeeTableRecords([$seeded['incomeExpress'], $seeded['expenseJanus'], $seeded['expenseExpress']])
            ->assertSee('Rp 2.000.000')
            ->assertSee('Rp 481.550')
            ->assertSee('Rp 1.518.450');

        // 1. Pilih Pemasukan: hanya transaksi pemasukan, Total Pengeluaran = Rp 0, Saldo = Rp 2.000.000
        $component->set('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->assertCanSeeTableRecords([$seeded['incomeExpress']])
            ->assertCanNotSeeTableRecords([$seeded['expenseJanus'], $seeded['expenseExpress']])
            ->assertSee('Jenis Transaksi:')
            ->assertSee('Rp 2.000.000')
            ->assertSee('Rp 0')
            ->assertDontSee('Rp 481.550')
            ->assertDontSee('Rp 1.518.450');

        $incomeSummary = $component->instance()->reportData()['summary'];
        $this->assertSame(['income' => 2000000, 'expense' => 0, 'balance' => 2000000], $incomeSummary);

        // 2. Pilih Pengeluaran: hanya transaksi pengeluaran, Total Pemasukan = Rp 0, Saldo = Rp -481.550
        $component->set('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->assertCanSeeTableRecords([$seeded['expenseJanus'], $seeded['expenseExpress']])
            ->assertCanNotSeeTableRecords([$seeded['incomeExpress']])
            ->assertSee('Rp 0')
            ->assertSee('Rp 481.550')
            ->assertSee('Rp -481.550')
            ->assertDontSee('Rp 2.000.000');

        $expenseSummary = $component->instance()->reportData()['summary'];
        $this->assertSame(['income' => 0, 'expense' => 481550, 'balance' => -481550], $expenseSummary);

        // 3. Kembalikan ke Semua Transaksi
        $component->set('data.transaction_type', KeuanganService::TRANSACTION_TYPE_ALL)
            ->assertCanSeeTableRecords([$seeded['incomeExpress'], $seeded['expenseJanus'], $seeded['expenseExpress']])
            ->assertSee('Rp 1.518.450');
    }

    public function test_filter_jenis_transaksi_bekerja_bersamaan_dengan_filter_akun_dan_periode(): void
    {
        $today = Carbon::today();
        $lastMonth = $today->copy()->subMonthNoOverflow()->startOfMonth();

        $seeded = $this->seedSampleTransactions();

        $lastMonthIncome = $this->makeTransaction(
            FinancialTransaction::TYPE_INCOME,
            900000,
            $this->incomeCategory->id,
            'C0005',
            $lastMonth->toDateString(),
            'Pemasukan Bulan Lalu Express',
            $this->expressAccount->id
        );

        $this->makeTransaction(
            FinancialTransaction::TYPE_EXPENSE,
            250000,
            $this->bensinCategory->id,
            'C0005',
            $lastMonth->toDateString(),
            'Pengeluaran Bulan Lalu Express',
            $this->expressAccount->id
        );

        $this->actingAs($this->financeUser);

        // Kombinasi Bulan Ini + Akun Express + Pengeluaran -> hanya Bensin operasional (Rp 100.000)
        $component = Livewire::test(KeuanganReport::class)
            ->set('data.account_id', $this->expressAccount->id)
            ->set('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->assertCanSeeTableRecords([$seeded['expenseExpress']])
            ->assertCanNotSeeTableRecords([$seeded['incomeExpress'], $seeded['expenseJanus'], $lastMonthIncome]);

        $this->assertSame(
            ['income' => 0, 'expense' => 100000, 'balance' => -100000],
            $component->instance()->reportData()['summary']
        );

        // Kombinasi Bulan Lalu + Akun Express + Pemasukan -> hanya Pemasukan Bulan Lalu Express (Rp 900.000)
        $component->set('data.periode', KeuanganService::PRESET_LAST_MONTH)
            ->set('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->assertCanSeeTableRecords([$lastMonthIncome])
            ->assertCanNotSeeTableRecords([$seeded['incomeExpress'], $seeded['expenseExpress'], $seeded['expenseJanus']]);

        $this->assertSame(
            ['income' => 900000, 'expense' => 0, 'balance' => 900000],
            $component->instance()->reportData()['summary']
        );
    }

    public function test_mengubah_filter_jenis_transaksi_mereset_pagination_ke_halaman_pertama(): void
    {
        $this->actingAs($this->financeUser);

        $startOfMonth = Carbon::today()->startOfMonth();

        foreach (range(1, 12) as $i) {
            $this->makeTransaction(
                FinancialTransaction::TYPE_EXPENSE,
                50000 + $i,
                $this->bensinCategory->id,
                'C0005',
                $startOfMonth->copy()->addDays($i % 20)->toDateString(),
                "Pengeluaran {$i}",
                $this->expressAccount->id
            );
        }

        $income = $this->makeTransaction(
            FinancialTransaction::TYPE_INCOME,
            750000,
            $this->incomeCategory->id,
            'C0005',
            $startOfMonth->toDateString(),
            'Satu-satunya Pemasukan',
            $this->expressAccount->id
        );

        Livewire::test(KeuanganReport::class)
            ->call('gotoPage', 2, 'page')
            ->set('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->assertCanSeeTableRecords([$income]);
    }

    public function test_export_csv_mengikuti_filter_jenis_transaksi_periode_dan_akun(): void
    {
        $this->seedSampleTransactions();

        $this->actingAs($this->financeUser);

        // Export dengan filter Pemasukan -> hanya berisi Pelunasan Event A
        $incomeCsvResponse = Livewire::test(KeuanganReport::class)
            ->set('data.transaction_type', FinancialTransaction::TYPE_INCOME)
            ->callAction('export');

        $incomeCsvResponse->assertFileDownloaded();
        $incomeContent = $this->extractCsvContent($incomeCsvResponse->effects['download']['content'] ?? '');
        $this->assertStringContainsString('Tanggal,Jenis,Akun', $incomeContent);
        $this->assertStringContainsString('Pelunasan Event A', $incomeContent);
        $this->assertStringNotContainsString('Pembelian tinta printer Janus', $incomeContent);
        $this->assertStringNotContainsString('Bensin operasional', $incomeContent);

        // Export dengan filter Akun Express + Pengeluaran -> hanya berisi Bensin operasional
        $expenseCsvResponse = Livewire::test(KeuanganReport::class)
            ->set('data.account_id', $this->expressAccount->id)
            ->set('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->callAction('export');

        $expenseCsvResponse->assertFileDownloaded();
        $expenseContent = $this->extractCsvContent($expenseCsvResponse->effects['download']['content'] ?? '');
        $this->assertStringContainsString('Tanggal,Jenis,Akun', $expenseContent);
        $this->assertStringContainsString('Bensin operasional', $expenseContent);
        $this->assertStringNotContainsString('Pelunasan Event A', $expenseContent);
        $this->assertStringNotContainsString('Pembelian tinta printer Janus', $expenseContent);
    }

    public function test_cetak_pdf_dan_modal_cetak_mengikuti_filter_jenis_transaksi(): void
    {
        $this->seedSampleTransactions();

        $this->actingAs($this->financeUser);

        // Modal Cetak PDF membawa parameter transaction_type=expense untuk detail maupun laba_rugi
        Livewire::test(KeuanganReport::class)
            ->set('data.account_id', $this->expressAccount->id)
            ->set('data.transaction_type', FinancialTransaction::TYPE_EXPENSE)
            ->mountAction('cetak')
            ->assertSee('transaction_type=expense')
            ->assertSee('format=detail')
            ->assertSee('format=laba_rugi');

        // Endpoint PDF Detail & Laba Rugi dengan filter Pemasukan dan Pengeluaran berhasil mengunduh PDF
        foreach ([FinancialTransaction::TYPE_INCOME, FinancialTransaction::TYPE_EXPENSE] as $type) {
            $this->get('/keuangan/laporan/cetak?periode=this_month&transaction_type=' . $type . '&format=detail')
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf')
                ->assertDownload();

            $this->get('/keuangan/laporan/cetak?periode=this_month&transaction_type=' . $type . '&format=laba_rugi')
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf')
                ->assertDownload();
        }

        // Verifikasi isi template PDF Detail sesuai filter Pemasukan & Pengeluaran
        $service = app(KeuanganService::class);
        $period = $service->resolvePeriod(KeuanganService::PRESET_THIS_MONTH);

        $incomeTransactions = $service->transactionsForReport(
            $period['start'],
            $period['end'],
            null,
            null,
            FinancialTransaction::TYPE_INCOME
        )->get();

        $incomeHtml = view('pdf.keuangan-laporan', [
            'period' => $period,
            'accountName' => 'Semua Akun',
            'transactionTypeLabel' => 'Pemasukan',
            'summary' => $service->summary($period['start'], $period['end'], null, null, FinancialTransaction::TYPE_INCOME),
            'transactions' => $incomeTransactions,
            'judulDokumen' => 'Laporan Keuangan Photomate',
            'periode' => $period['label'],
            'tanggalCetak' => now()->day . ' ' . MonthHelper::formatPeriod((int) now()->month, (int) now()->year),
        ])->render();

        $this->assertStringContainsString('Jenis Transaksi:</strong> Pemasukan', $incomeHtml);
        $this->assertStringContainsString('Pelunasan Event A', $incomeHtml);
        $this->assertStringNotContainsString('Pembelian tinta printer Janus', $incomeHtml);
        $this->assertStringNotContainsString('Bensin operasional', $incomeHtml);
        $this->assertStringContainsString('Rp 2.000.000', $incomeHtml);
        $this->assertStringContainsString('Rp 0', $incomeHtml);

        $labaRugiIncome = $service->labaRugiReport(
            $period['start'],
            $period['end'],
            null,
            true,
            FinancialTransaction::TYPE_INCOME
        );
        $this->assertSame(2000000, $labaRugiIncome['pendapatan']['total']);
        $this->assertSame(0, $labaRugiIncome['beban']['total']);
        $this->assertSame(2000000, $labaRugiIncome['ringkasan']['laba_rugi']);

        $labaRugiExpense = $service->labaRugiReport(
            $period['start'],
            $period['end'],
            null,
            true,
            FinancialTransaction::TYPE_EXPENSE
        );
        $this->assertSame(0, $labaRugiExpense['pendapatan']['total']);
        $this->assertSame(481550, $labaRugiExpense['beban']['total']);
        $this->assertSame(-481550, $labaRugiExpense['ringkasan']['laba_rugi']);
    }

    /**
     * @return array{incomeExpress: FinancialTransaction, expenseJanus: FinancialTransaction, expenseExpress: FinancialTransaction}
     */
    protected function seedSampleTransactions(): array
    {
        $today = Carbon::today()->toDateString();

        $incomeExpress = $this->makeTransaction(
            FinancialTransaction::TYPE_INCOME,
            2000000,
            $this->incomeCategory->id,
            'C0005',
            $today,
            'Pelunasan Event A',
            $this->expressAccount->id
        );

        $expenseJanus = $this->makeTransaction(
            FinancialTransaction::TYPE_EXPENSE,
            381550,
            $this->tintaCategory->id,
            'C0004',
            $today,
            'Pembelian tinta printer Janus',
            $this->janusAccount->id
        );

        $expenseExpress = $this->makeTransaction(
            FinancialTransaction::TYPE_EXPENSE,
            100000,
            $this->bensinCategory->id,
            'C0005',
            $today,
            'Bensin operasional',
            $this->expressAccount->id
        );

        return compact('incomeExpress', 'expenseJanus', 'expenseExpress');
    }

    protected function makeTransaction(
        string $type,
        int $amount,
        int $categoryId,
        ?string $cabangId,
        string $date,
        string $description,
        ?int $accountId = null
    ): FinancialTransaction {
        return FinancialTransaction::create([
            'transaction_type' => $type,
            'amount' => $amount,
            'category_id' => $categoryId,
            'account_id' => $accountId,
            'cabang_id' => $cabangId,
            'payment_method_id' => $this->paymentMethod->id,
            'transaction_date' => $date,
            'description' => $description,
        ]);
    }

    protected function makeFinanceUser(): Karyawan
    {
        $permissions = [
            'view_keuangan_dashboard',
            'view_keuangan_report',
            'export_keuangan_report',
            'print_keuangan_report',
            'view_any_keuangan_transaction',
            'view_keuangan_transaction',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => 'Manager Finance', 'guard_name' => 'web'], ['role_id' => 'R04']);
        $role->syncPermissions($permissions);

        $user = Karyawan::create([
            'karyawan_id' => 'K0001',
            'role_id' => 'R04',
            'perusahaan_id' => 'P0001',
            'nik' => '991100000001',
            'nama_lengkap' => 'Manager Finance Uji',
            'email' => 'finance.jurnal@photomate.id',
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Jakarta',
        ]);

        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function extractCsvContent(string $rawOrBase64): string
    {
        $decoded = base64_decode($rawOrBase64, true);

        return ($decoded !== false && str_contains($decoded, 'Tanggal,Jenis,Akun'))
            ? $decoded
            : $rawOrBase64;
    }
}
