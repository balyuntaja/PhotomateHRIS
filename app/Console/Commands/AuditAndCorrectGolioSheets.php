<?php

namespace App\Console\Commands;

use App\Models\Karyawan;
use App\Services\GolioLuminashCorrectionService;
use App\Utils\RupiahHelper;
use Illuminate\Console\Command;

class AuditAndCorrectGolioSheets extends Command
{
    protected $signature = 'golio:audit-and-correct-sheets
                            {--dry-run : Jalankan audit tanpa menyimpan perubahan ke database}
                            {--csv=* : Path file CSV Luminash opsional sebagai sumber verifikasi tambahan}
                            {--date= : Filter tanggal rekap sesi tertentu (YYYY-MM-DD)}
                            {--actor= : ID karyawan opsional untuk audit log koreksi}';

    protected $description = 'Audit dan koreksi idempoten Total Sesi vs Total Lembar Rekap Sesi Golio beserta sinkronisasi Manajemen HPP dan audit inventory.';

    public function handle(GolioLuminashCorrectionService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $csvPaths = (array) $this->option('csv');
        $date = $this->option('date') ? (string) $this->option('date') : null;
        $actor = null;

        if ($actorId = $this->option('actor')) {
            $actor = Karyawan::withTrashed()->find($actorId);
            if (! $actor) {
                $this->error("Karyawan dengan ID '{$actorId}' tidak ditemukan.");

                return self::FAILURE;
            }
        }

        if ($dryRun) {
            $this->warn('MODE DRY-RUN: Tidak ada data yang diubah.');
        }

        $result = $service->auditAndCorrect(
            dryRun: $dryRun,
            csvPaths: $csvPaths,
            reportDate: $date,
            actor: $actor,
        );

        $affectedRows = [];
        $manualRows = [];

        foreach ($result['details'] as $detail) {
            if (in_array($detail['status'], ['needs_correction', 'corrected'], true)) {
                $affectedRows[] = [
                    $detail['report_number'],
                    $detail['report_date'] ?? '-',
                    "{$detail['old_sessions']} -> {$detail['new_sessions']}",
                    "{$detail['old_sheets']} -> {$detail['new_sheets']}",
                    ($detail['delta_sheets'] >= 0 ? '+' : '') . $detail['delta_sheets'],
                    RupiahHelper::format($detail['revenue']),
                    $detail['hpp_action'],
                ];
            } elseif ($detail['status'] === 'manual_verification') {
                $manualRows[] = [
                    $detail['report_number'],
                    $detail['report_date'] ?? '-',
                    $detail['old_sessions'],
                    $detail['old_sheets'],
                    $detail['reason'],
                ];
            }
        }

        if ($affectedRows !== []) {
            $this->table(
                ['No Rekap', 'Tanggal', 'Sesi', 'Lembar', 'Delta Lembar', 'Nominal', 'Aksi HPP'],
                $affectedRows
            );
        }

        if ($manualRows !== []) {
            $this->warn('Rekap yang ditandai untuk pemeriksaan manual (data sumber tidak lengkap/tidak tersedia):');
            $this->table(['No Rekap', 'Tanggal', 'Sesi', 'Lembar', 'Alasan'], $manualRows);
        }

        $this->table(['Ringkasan Audit & Koreksi Golio', 'Nilai'], [
            ['Mode', $dryRun ? 'DRY-RUN' : 'EKSEKUSI'],
            ['Total Rekap Golio Dipindai', $result['reports_scanned']],
            ['Sudah Akurat', $result['reports_already_accurate']],
            ['Perlu Koreksi', $result['reports_needing_correction']],
            ['Berhasil Dikoreksi', $result['reports_corrected']],
            ['Ditandai Pemeriksaan Manual', $result['reports_manual_verification']],
            ['Total Selisih Lembar (Delta)', ($result['total_delta_sheets'] >= 0 ? '+' : '') . $result['total_delta_sheets']],
            ['Manajemen HPP Dibuat', $result['hpp_created']],
            ['Manajemen HPP Dikoreksi', $result['hpp_corrected']],
            ['Manajemen HPP Terposting Ditandai Unbalanced', $result['hpp_posted_flagged']],
            ['Inventory Otomatis Disesuaikan', $result['inventory_adjusted']],
            ['Inventory Cabang Golio Manual (Non Auto-Deduct)', $result['inventory_manual_branch']],
            ['Batch Impor Diperbarui', $result['batches_updated']],
        ]);

        if (! $dryRun) {
            $this->info('Audit & koreksi Rekap Sesi Golio selesai.');
        }

        return self::SUCCESS;
    }
}
