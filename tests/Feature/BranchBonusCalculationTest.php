<?php

namespace Tests\Feature;

use App\Filament\Resources\SessionReportResource\Pages\ListSessionReports;
use App\Models\Cabang;
use App\Models\Karyawan;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\SessionReport;
use App\Models\SessionTransaction;
use App\Services\BranchBonusService;
use App\Services\PricingService;
use App\Services\SessionWorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BranchBonusCalculationTest extends TestCase
{
    use RefreshDatabase;

    protected const DATE = '2026-10-06';

    protected Cabang $janus;

    protected Cabang $golio;

    protected Karyawan $kia;

    protected Karyawan $shasha;

    protected Karyawan $bima;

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

        $this->janus = $this->makeCabang('C0006', 'Newspaper Janus');
        $this->golio = $this->makeCabang('C0009', 'Golio');

        $this->kia = $this->makeKaryawan('K0002', 'Kia Uji');
        $this->shasha = $this->makeKaryawan('K0003', 'Shasha Uji');
        $this->bima = $this->makeKaryawan('K0004', 'Bima Uji');
    }

    public function test_skenario_1_total_19_sesi_tanpa_rekap_lain_bonus_nol(): void
    {
        $report = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 19, [$this->kia, $this->shasha]);

        $details = app(BranchBonusService::class)->calculateBonusForReport($report);

        $this->assertSame(19, $details['total_sessions']);
        $this->assertSame(19, $details['day_total_sessions']);
        $this->assertFalse($details['target_reached']);
        $this->assertSame(0, $details['total_bonus']);
        $this->assertSame(0, $details['bonus_per_crew']);
        $this->assertSame(12, $details['remaining_sessions']);
    }

    public function test_skenario_2_total_29_sesi_belum_mencapai_target(): void
    {
        $report = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 29, [$this->kia, $this->shasha]);

        $details = app(BranchBonusService::class)->calculateBonusForReport($report);

        $this->assertSame(29, $details['total_sessions']);
        $this->assertSame(29, $details['day_total_sessions']);
        $this->assertFalse($details['target_reached']);
        $this->assertSame(0, $details['total_bonus']);
        $this->assertSame(2, $details['remaining_sessions']);
    }

    public function test_skenario_3_total_tepat_30_sesi_bonus_nol_dan_31_sesi_bonus_50000(): void
    {
        $report30 = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 30, [$this->kia]);
        $details30 = app(BranchBonusService::class)->calculateBonusForReport($report30);

        $this->assertSame(30, $details30['total_sessions']);
        $this->assertFalse($details30['target_reached']);
        $this->assertSame(0, $details30['total_bonus']);
        $this->assertSame(0, $details30['bonus_per_crew']);
        $this->assertSame(1, $details30['remaining_sessions']);

        $report31 = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 31, [$this->kia]);
        $details31 = app(BranchBonusService::class)->calculateBonusForReport($report31);

        $this->assertSame(31, $details31['total_sessions']);
        $this->assertTrue($details31['target_reached']);
        $this->assertSame(50000, $details31['total_bonus']);
        $this->assertSame(50000, $details31['bonus_per_crew']);
        $this->assertSame(0, $details31['remaining_sessions']);
        $this->assertCount(1, $details31['crew_breakdown']);
    }

    /**
     * Regression test eksplisit untuk kasus 16, 17, 27, 29, 30, dan 31 sesi:
     * hanya > 30 sesi (minimal 31) yang mendapatkan bonus Rp 50.000.
     */
    public function test_regresi_aturan_batas_bonus_untuk_16_17_27_29_30_dan_31_sesi(): void
    {
        $supervisor = $this->makeSupervisor();
        $bonusService = app(BranchBonusService::class);

        $cases = [
            ['sessions' => 16, 'expected_bonus' => 0, 'expected_reached' => false, 'expected_remaining' => 15],
            ['sessions' => 17, 'expected_bonus' => 0, 'expected_reached' => false, 'expected_remaining' => 14],
            ['sessions' => 27, 'expected_bonus' => 0, 'expected_reached' => false, 'expected_remaining' => 4],
            ['sessions' => 29, 'expected_bonus' => 0, 'expected_reached' => false, 'expected_remaining' => 2],
            ['sessions' => 30, 'expected_bonus' => 0, 'expected_reached' => false, 'expected_remaining' => 1],
            ['sessions' => 31, 'expected_bonus' => 50000, 'expected_reached' => true, 'expected_remaining' => 0],
        ];

        foreach ($cases as $idx => $case) {
            $reportDate = Carbon::parse('2026-12-23')->addDays($idx)->toDateString();
            $report = $this->makeReportWithTransactions(
                $this->janus,
                SessionReport::STATUS_WAITING_APPROVAL,
                $case['sessions'],
                [$this->kia, $this->shasha],
                $reportDate
            );

            // Saat create / submit (WAITING_APPROVAL) harus sudah konsisten
            $this->assertSame($case['sessions'], (int) $report->total_transactions);
            $this->assertSame($case['expected_bonus'], (int) $report->bonus_amount, "Pre-approval bonus mismatch for {$case['sessions']} sessions");

            // Saat approve harus tetap konsisten
            app(SessionWorkflowService::class)->approve($report, $supervisor);
            $report->refresh();

            $this->assertSame($case['sessions'], (int) $report->total_transactions);
            $this->assertSame($case['expected_bonus'], (int) $report->bonus_amount, "Post-approval bonus mismatch for {$case['sessions']} sessions");

            $details = $bonusService->calculateBonusForReport($report);
            $this->assertSame($case['sessions'], $details['total_sessions']);
            $this->assertSame($case['expected_reached'], $details['target_reached']);
            $this->assertSame($case['expected_bonus'], $details['total_bonus']);
            $this->assertSame($case['expected_remaining'], $details['remaining_sessions']);

            $expectedPerCrew = $case['expected_reached'] ? 25000 : 0;
            $this->assertSame($expectedPerCrew, $details['bonus_per_crew']);
        }
    }

    /**
     * Regresi anomali 29 Desember 2026:
     * SR-20261229-001 (27 sesi) dan SR-20261229-002 (17 sesi) pada tanggal & cabang yang sama
     * tidak boleh digabungkan (27 + 17 = 44) sehingga keduanya harus tetap berbonus Rp 0.
     */
    public function test_regresi_kasus_29_desember_2026_dua_rekap_17_dan_27_sesi_tidak_digabung(): void
    {
        $supervisor = $this->makeSupervisor();
        $date = '2026-12-29';

        $report001 = $this->makeReportWithTransactions(
            $this->janus,
            SessionReport::STATUS_WAITING_APPROVAL,
            27,
            [$this->kia],
            $date,
            'SR-20261229-001'
        );
        app(SessionWorkflowService::class)->approve($report001, $supervisor);

        $report002 = $this->makeReportWithTransactions(
            $this->janus,
            SessionReport::STATUS_WAITING_APPROVAL,
            17,
            [$this->shasha],
            $date,
            'SR-20261229-002'
        );

        // Sebelum approval report kedua pun tidak boleh terakumulasi dengan 27 sesi report pertama
        $this->assertSame(0, (int) $report002->bonus_amount);

        app(SessionWorkflowService::class)->approve($report002, $supervisor);

        $report001->refresh();
        $report002->refresh();

        $this->assertSame(27, (int) $report001->total_transactions);
        $this->assertSame(0, (int) $report001->bonus_amount);
        $this->assertSame(17, (int) $report002->total_transactions);
        $this->assertSame(0, (int) $report002->bonus_amount);

        $service = app(BranchBonusService::class);
        $details001 = $service->calculateBonusForReport($report001);
        $details002 = $service->calculateBonusForReport($report002);

        $this->assertSame(27, $details001['total_sessions']);
        $this->assertSame(0, $details001['total_bonus']);
        $this->assertSame(1, $details001['day_report_count']);

        $this->assertSame(17, $details002['total_sessions']);
        $this->assertSame(0, $details002['total_bonus']);
        $this->assertSame(1, $details002['day_report_count']);
    }

    public function test_skenario_4_dua_rekap_di_hari_sama_dievaluasi_masing_masing(): void
    {
        $supervisor = $this->makeSupervisor();

        $qualified = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 31, [$this->kia, $this->shasha]);
        $unqualified = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 17, [$this->bima]);

        app(SessionWorkflowService::class)->approve($qualified, $supervisor);
        app(SessionWorkflowService::class)->approve($unqualified, $supervisor);

        $qualified->refresh();
        $unqualified->refresh();

        $this->assertSame(50000, (int) $qualified->bonus_amount);
        $this->assertSame(0, (int) $unqualified->bonus_amount);

        $service = app(BranchBonusService::class);
        $detailsQualified = $service->calculateBonusForReport($qualified);
        $this->assertSame(31, $detailsQualified['total_sessions']);
        $this->assertTrue($detailsQualified['target_reached']);
        $this->assertSame(50000, $detailsQualified['total_bonus']);
        $this->assertSame(2, $detailsQualified['crew_count']);
        $this->assertSame(25000, $detailsQualified['bonus_per_crew']);
        $this->assertSame(50000, array_sum(array_column($detailsQualified['crew_breakdown'], 'bonus')));

        $detailsUnqualified = $service->calculateBonusForReport($unqualified);
        $this->assertSame(17, $detailsUnqualified['total_sessions']);
        $this->assertFalse($detailsUnqualified['target_reached']);
        $this->assertSame(0, $detailsUnqualified['total_bonus']);
        $this->assertSame(1, $detailsUnqualified['crew_count']);
        $this->assertSame(0, $detailsUnqualified['bonus_per_crew']);
    }

    public function test_skenario_5_rekap_tidak_terpengaruh_rekap_lain_di_tanggal_yang_sama(): void
    {
        $first = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 20, [$this->kia]);
        $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 16, [$this->shasha]);

        $details = app(BranchBonusService::class)->calculateBonusForReport($first);

        $this->assertSame(20, $details['total_sessions']);
        $this->assertSame(20, $details['day_total_sessions']);
        $this->assertSame(1, $details['day_report_count']);
        $this->assertSame(0, $details['total_bonus']);
        $this->assertCount(1, collect($details['day_reports'])->where('is_current', true));
    }

    public function test_skenario_6_rekap_cabang_lain_tidak_ikut_dihitung_dan_tidak_mendapat_bonus(): void
    {
        $janusReport = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 19, [$this->kia]);
        $golioReport = $this->makeReportWithTransactions($this->golio, SessionReport::STATUS_APPROVED, 35, [$this->shasha]);

        $details = app(BranchBonusService::class)->calculateBonusForReport($janusReport);

        $this->assertSame(19, $details['total_sessions']);
        $this->assertSame(1, $details['day_report_count']);
        $this->assertSame(0, $details['total_bonus']);

        $golioDetails = app(BranchBonusService::class)->calculateBonusForReport($golioReport);
        $this->assertFalse($golioDetails['is_eligible_branch']);
        $this->assertSame(0, $golioDetails['total_bonus']);
        $this->assertSame(0, (int) $golioReport->bonus_amount);
    }

    /**
     * Rekap waiting approval / draft / revision tidak boleh menambah total sesi rekap lain.
     */
    public function test_skenario_7_rekap_belum_disetujui_tidak_menambah_total_rekap_lain(): void
    {
        $approved = $this->makeReport($this->janus, SessionReport::STATUS_APPROVED, 19, [$this->kia, $this->shasha]);
        $this->makeReport($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 17, [$this->bima]);
        $this->makeReport($this->janus, SessionReport::STATUS_DRAFT, 40, [$this->bima]);
        $this->makeReport($this->janus, SessionReport::STATUS_REVISION, 25, [$this->bima]);

        $details = app(BranchBonusService::class)->calculateBonusForReport($approved);

        $this->assertSame(19, $details['total_sessions']);
        $this->assertFalse($details['target_reached']);
        $this->assertSame(0, $details['total_bonus']);
        $this->assertSame(2, $details['crew_count']);
        $this->assertSame(0, (int) $approved->fresh()->bonus_amount);
    }

    public function test_bonus_diperbarui_konsisten_saat_edit_hitung_ulang_dan_koreksi_audit(): void
    {
        $this->travelTo('2026-12-30 18:00:00');
        $date = '2026-12-30';
        $admin = $this->makeSuperAdmin();
        $supervisor = $this->makeSupervisor();
        $pricingService = app(PricingService::class);
        $workflowService = app(SessionWorkflowService::class);

        // 1. Draft dengan 30 sesi -> bonus harus Rp 0
        $report = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_DRAFT, 30, [$this->kia], $date);
        $this->assertSame(0, (int) $report->bonus_amount);

        // 2. Edit tambah 1 transaksi (31 sesi) & recalculate -> bonus menjadi Rp 50.000
        SessionTransaction::create([
            'session_report_id' => $report->id,
            'payment_method' => 'CASH',
            'session_count' => 1,
            'amount' => 30000,
        ]);
        $pricingService->recalculateReport($report);
        $report->refresh();
        $this->assertSame(31, (int) $report->total_transactions);
        $this->assertSame(50000, (int) $report->bonus_amount);

        // 3. Submit & approve -> tetap Rp 50.000
        $workflowService->submit($report, $this->kia);
        $workflowService->approve($report->fresh(), $supervisor);
        $report->refresh();
        $this->assertSame(50000, (int) $report->bonus_amount);

        // 4. Koreksi lembar/sesi approved turun ke 30 sesi -> bonus turun menjadi Rp 0
        $workflowService->correctApprovedSheets($report, $admin, 30, 30, 'Koreksi turun ke 30 sesi');
        $report->refresh();
        $this->assertSame(30, (int) $report->total_transactions);
        $this->assertSame(0, (int) $report->bonus_amount);

        // 5. Koreksi naik ke 31 sesi -> bonus kembali Rp 50.000
        $workflowService->correctApprovedSheets($report, $admin, 31, 31, 'Koreksi naik ke 31 sesi');
        $report->refresh();
        $this->assertSame(31, (int) $report->total_transactions);
        $this->assertSame(50000, (int) $report->bonus_amount);

        // 6. Audit correction pada rekap non-approved (WAITING_APPROVAL) juga langsung menyinkronkan bonus_amount
        $waiting = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 31, [$this->shasha], $date);
        $this->assertSame(50000, (int) $waiting->bonus_amount);

        $firstTx = $waiting->transactions()->orderBy('id')->firstOrFail();
        app(\App\Services\SessionAuditCorrectionService::class)->correctTotals(
            $waiting,
            $admin,
            30,
            30,
            'Hapus 1 transaksi pada rekap menunggu approval',
            deletedTransactionIds: [$firstTx->id],
        );
        $waiting->refresh();
        $this->assertSame(30, (int) $waiting->total_transactions);
        $this->assertSame(0, (int) $waiting->bonus_amount);
    }

    public function test_migrasi_rekonsiliasi_memperbaiki_bonus_amount_lama_tanpa_mengubah_transaksi_atau_cabang_lain(): void
    {
        $janus17 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_APPROVED, 17, [$this->kia], '2026-12-29', 'SR-20261229-002');
        $janus27 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_APPROVED, 27, [$this->shasha], '2026-12-29', 'SR-20261229-001');
        $janus30 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_APPROVED, 30, [$this->kia], '2026-12-30', 'SR-20261230-001');
        $janus31 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_APPROVED, 31, [$this->kia], '2026-12-31', 'SR-20261231-001');
        $golio35 = $this->makeReportWithTransactions($this->golio, SessionReport::STATUS_APPROVED, 35, [$this->shasha], '2026-12-29', 'SR-20261229-GOLIO');

        // Simulasikan data lama di DB yang terlanjur salah bonus_amount
        SessionReport::whereIn('id', [$janus17->id, $janus27->id, $janus30->id])->update(['bonus_amount' => 50000]);
        SessionReport::where('id', $janus31->id)->update(['bonus_amount' => 0]);

        $migration = require database_path('migrations/2027_01_02_100000_recalculate_newspaper_janus_session_report_bonus.php');
        $migration->up();

        $this->assertSame(0, (int) $janus17->fresh()->bonus_amount);
        $this->assertSame(0, (int) $janus27->fresh()->bonus_amount);
        $this->assertSame(0, (int) $janus30->fresh()->bonus_amount);
        $this->assertSame(50000, (int) $janus31->fresh()->bonus_amount);
        $this->assertSame(0, (int) $golio35->fresh()->bonus_amount);

        // Nominal pendapatan dan jumlah transaksi tidak berubah
        $this->assertSame(17 * 30000, (int) $janus17->fresh()->grand_total_amount);
        $this->assertSame(27 * 30000, (int) $janus27->fresh()->grand_total_amount);
        $this->assertSame(17, $janus17->transactions()->count());
        $this->assertSame(27, $janus27->transactions()->count());
    }

    public function test_tampilan_tabel_rekap_sesi_dan_live_summary_konsisten_dengan_aturan_per_rekap(): void
    {
        $supervisor = $this->makeSupervisor();

        $r001 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 27, [$this->kia], '2026-12-29', 'SR-20261229-001');
        $r002 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 17, [$this->shasha], '2026-12-29', 'SR-20261229-002');
        $r30 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 30, [$this->kia], '2026-12-30', 'SR-20261230-030');
        $r31 = $this->makeReportWithTransactions($this->janus, SessionReport::STATUS_WAITING_APPROVAL, 31, [$this->kia, $this->shasha], '2026-12-31', 'SR-20261231-031');

        foreach ([$r001, $r002, $r30, $r31] as $rep) {
            app(SessionWorkflowService::class)->approve($rep, $supervisor);
        }

        // Tabel halaman Rekap Sesi menampilkan kolom Bonus Crew yang konsisten dengan Total Sesi per rekap
        $this->actingAs($supervisor);
        Livewire::test(ListSessionReports::class)
            ->assertCanSeeTableRecords([$r001, $r002, $r30, $r31])
            ->assertTableColumnFormattedStateSet('bonus_amount', 'Rp 0 (Target > 30 sesi)', $r001)
            ->assertTableColumnFormattedStateSet('bonus_amount', 'Rp 0 (Target > 30 sesi)', $r002)
            ->assertTableColumnFormattedStateSet('bonus_amount', 'Rp 0 (Target > 30 sesi)', $r30)
            ->assertTableColumnFormattedStateSet('bonus_amount', 'Rp 50.000 (@ Rp 25.000)', $r31);

        // Live summary saat create/edit 17 sesi di tanggal 2026-12-29 tidak terakumulasi dengan SR-20261229-001 (27 sesi)
        $tx17 = array_fill(0, 17, ['payment_method' => 'CASH', 'amount' => 30000, 'session_count' => 1]);
        $view17 = $this->view('filament.resources.session-reports.live-summary', [
            'get' => fn (string $key) => match ($key) {
                'transactions' => $tx17,
                '/report_date' => '2026-12-29',
                '/cabang_id' => $this->janus->cabang_id,
                '/crews' => [$this->shasha->karyawan_id],
                default => null,
            },
        ]);
        $view17->assertSee('Target Bonus Newspaper Janus: 17 Sesi (Syarat > 30 Sesi)');
        $view17->assertDontSee('BONUS CREW NEWSPAPER JANUS: RP 50.000 AKTIF!');

        // Live summary saat 30 sesi tetap belum aktif; saat 31 sesi aktif
        $tx30 = array_fill(0, 30, ['payment_method' => 'CASH', 'amount' => 30000, 'session_count' => 1]);
        $view30 = $this->view('filament.resources.session-reports.live-summary', [
            'get' => fn (string $key) => match ($key) {
                'transactions' => $tx30,
                '/report_date' => '2026-12-30',
                '/cabang_id' => $this->janus->cabang_id,
                '/crews' => [$this->kia->karyawan_id],
                default => null,
            },
        ]);
        $view30->assertSee('Target Bonus Newspaper Janus: 30 Sesi (Syarat > 30 Sesi)');
        $view30->assertSee('Kurang');
        $view30->assertSee('1 sesi lagi');

        $tx31 = array_fill(0, 31, ['payment_method' => 'CASH', 'amount' => 30000, 'session_count' => 1]);
        $view31 = $this->view('filament.resources.session-reports.live-summary', [
            'get' => fn (string $key) => match ($key) {
                'transactions' => $tx31,
                '/report_date' => '2026-12-31',
                '/cabang_id' => $this->janus->cabang_id,
                '/crews' => [$this->kia->karyawan_id, $this->shasha->karyawan_id],
                default => null,
            },
        ]);
        $view31->assertSee('BONUS CREW NEWSPAPER JANUS: RP 50.000 AKTIF!');
        $view31->assertSee('Target > 30 Sesi Tercapai');

        // Pembatalan approval ke REJECTED me-reset bonus_amount menjadi 0
        app(SessionWorkflowService::class)->cancelApproval($r31->fresh(), $supervisor, 'Dibatalkan untuk uji regresi', SessionReport::STATUS_REJECTED);
        $this->assertSame(0, (int) $r31->fresh()->bonus_amount);
    }

    protected function makeReport(
        Cabang $cabang,
        string $status,
        int $sessions,
        array $crews = [],
        string $date = self::DATE,
        ?string $reportNumber = null,
    ): SessionReport {
        $attributes = [
            'report_date' => $date,
            'cabang_id' => $cabang->cabang_id,
            'status' => $status,
            'total_transactions' => $sessions,
            'total_sessions' => $sessions,
            'grand_total_amount' => $sessions * 30000,
        ];

        if ($reportNumber !== null) {
            $attributes['report_number'] = $reportNumber;
        }

        $report = SessionReport::create($attributes);

        if ($crews !== []) {
            $report->crews()->attach(collect($crews)->pluck('karyawan_id')->all());
        }

        return $report;
    }

    /**
     * @param  array<int, Karyawan>  $crews
     */
    protected function makeReportWithTransactions(
        Cabang $cabang,
        string $status,
        int $sessions,
        array $crews = [],
        string $date = self::DATE,
        ?string $reportNumber = null,
    ): SessionReport {
        $report = $this->makeReport($cabang, $status, 0, $crews, $date, $reportNumber);

        for ($i = 0; $i < $sessions; $i++) {
            SessionTransaction::create([
                'session_report_id' => $report->id,
                'payment_method' => 'CASH',
                'session_count' => 1,
                'amount' => 30000,
            ]);
        }

        app(PricingService::class)->recalculateReport($report);

        return $report->fresh();
    }

    protected function makeCabang(string $cabangId, string $nama): Cabang
    {
        return Cabang::create([
            'cabang_id' => $cabangId,
            'perusahaan_id' => 'P0001',
            'nama_cabang' => $nama,
            'alamat' => $nama . ' Outlet',
        ]);
    }

    protected function makeKaryawan(string $karyawanId, string $nama, string $roleId = 'R07', string $roleName = ''): Karyawan
    {
        Role::firstOrCreate(
            ['role_id' => $roleId],
            ['name' => $roleName !== '' ? $roleName : ('Crew ' . $roleId), 'guard_name' => 'web']
        );

        return Karyawan::create([
            'karyawan_id' => $karyawanId,
            'role_id' => $roleId,
            'perusahaan_id' => 'P0001',
            'nik' => str_pad((string) crc32($karyawanId), 12, '0', STR_PAD_LEFT),
            'nama_lengkap' => $nama,
            'email' => strtolower($karyawanId) . '@photomate.id',
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);
    }

    protected function makeSupervisor(): Karyawan
    {
        return $this->makeKaryawan('K0001', 'Supervisor Uji', 'R08', 'Supervisor');
    }

    protected function makeSuperAdmin(): Karyawan
    {
        return $this->makeKaryawan('K0009', 'Super Admin Uji', 'R01', 'Super Admin');
    }
}
