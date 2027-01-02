<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\Karyawan;
use App\Models\SessionReport;

class BranchBonusService
{
    public const TARGET_SESSIONS = 30; // Batas sesi: bonus aktif jika total sesi > 30 (minimal 31 sesi)
    public const MIN_QUALIFYING_SESSIONS = 31;
    public const TOTAL_BONUS_AMOUNT = 50000;
    public const ELIGIBLE_BRANCH_NAME = 'Newspaper Janus';
    public const EXCLUDED_BRANCH_NAME = 'Photomate Express';

    /**
     * Check if the specified cabang is eligible for the bonus (Newspaper Janus ONLY).
     */
    public function isEligibleBranch(Cabang|string|null $cabang, ?string $cabangId = null): bool
    {
        if (!$cabang && $cabangId) {
            $cabang = Cabang::withTrashed()->find($cabangId);
        }

        if (is_string($cabang)) {
            $cabang = Cabang::withTrashed()->find($cabang);
        }

        if (!$cabang) {
            return false;
        }

        $namaCabang = strtolower(trim($cabang->nama_cabang));

        // Photomate Express is explicitly NOT eligible
        if (str_contains($namaCabang, 'express')) {
            return false;
        }

        // Only Newspaper Janus is eligible
        return str_contains($namaCabang, 'janus') || str_contains($namaCabang, 'newspaper');
    }

    /**
     * Calculate bonus summary for a single report from its session count, crew count, and cabang.
     * Aturan: total sesi > 30 mendapat Rp 50.000, selain itu (<= 30) mendapat Rp 0.
     */
    public function calculateDailyBonus(
        int $totalSessions,
        int $crewCount,
        Cabang|string|null $cabang = null,
        ?string $cabangId = null,
        int $totalSheets = 0
    ): array {
        $isEligible = $this->isEligibleBranch($cabang, $cabangId);
        $target = self::TARGET_SESSIONS;
        $normalizedSessions = max(0, $totalSessions);
        $targetReached = $isEligible && ($normalizedSessions > $target);
        $totalBonus = $targetReached ? self::TOTAL_BONUS_AMOUNT : 0;
        $remainingSessions = $targetReached
            ? 0
            : max(0, self::MIN_QUALIFYING_SESSIONS - $normalizedSessions);

        $bonusPerCrewExact = ($targetReached && $crewCount > 0)
            ? (self::TOTAL_BONUS_AMOUNT / $crewCount)
            : 0;

        $bonusPerCrewRounded = (int) round($bonusPerCrewExact);

        return [
            'is_eligible_branch' => $isEligible,
            'target_sessions' => $target,
            'total_sessions' => $normalizedSessions, // Jumlah Sesi (transaksi) pada rekap
            'total_sheets' => $totalSheets,           // Jumlah Lembar (cetakan)
            'target_reached' => $targetReached,
            'remaining_sessions' => $remainingSessions,
            'total_bonus' => $totalBonus,
            'crew_count' => $crewCount,
            'bonus_per_crew' => $bonusPerCrewRounded,
            'bonus_per_crew_exact' => $bonusPerCrewExact,
        ];
    }

    /**
     * Evaluasi jumlah sesi untuk preview input form (hanya memakai sesi pada rekap saat ini,
     * tidak digabungkan dengan rekap lain pada tanggal yang sama).
     */
    public function dailySessionTotalFor(
        ?string $cabangId,
        $reportDate,
        int $sessionsFromCurrentInput = 0,
        ?int $excludeReportId = null
    ): int {
        return max(0, $sessionsFromCurrentInput);
    }

    /**
     * Hitung bonus untuk satu SessionReport berdasarkan Total Sesi rekap tersebut saja.
     * Aturan Newspaper Janus: total_sesi > 30 mendapat Rp 50.000, selain itu Rp 0.
     */
    public function calculateBonusForReport(SessionReport $report): array
    {
        $cabang = $report->resolveCabangWithTrashed();
        $isEligible = $this->isEligibleBranch($cabang, $report->cabang_id);
        $reportSessions = $report->totalSessionCount();
        $reportSheets = $report->totalSheetCount();
        $crews = ($report->exists ? $report->crews()->get() : $report->crews)
            ->unique('karyawan_id')
            ->values();

        if (!$isEligible) {
            return [
                'is_eligible_branch' => false,
                'target_sessions' => self::TARGET_SESSIONS,
                'total_sessions' => $reportSessions,
                'total_sheets' => $reportSheets,
                'day_total_sessions' => $reportSessions,
                'day_total_sheets' => $reportSheets,
                'day_report_count' => 1,
                'day_reports' => [],
                'target_reached' => false,
                'remaining_sessions' => self::MIN_QUALIFYING_SESSIONS,
                'total_bonus' => 0,
                'crew_count' => $crews->count(),
                'bonus_per_crew' => 0,
                'bonus_per_crew_exact' => 0.0,
                'crew_breakdown' => [],
            ];
        }

        $crewCount = $crews->count();
        $isRejected = $report->status === SessionReport::STATUS_REJECTED;
        $targetReached = !$isRejected && ($reportSessions > self::TARGET_SESSIONS);
        $totalBonus = $targetReached ? self::TOTAL_BONUS_AMOUNT : 0;
        $remainingSessions = $targetReached
            ? 0
            : max(0, self::MIN_QUALIFYING_SESSIONS - $reportSessions);

        $bonusPerCrewExact = ($targetReached && $crewCount > 0)
            ? (self::TOTAL_BONUS_AMOUNT / $crewCount)
            : 0;

        $bonusPerCrewRounded = (int) round($bonusPerCrewExact);

        $crewBreakdown = $crews
            ->map(fn (Karyawan $crew): array => [
                'karyawan_id' => $crew->karyawan_id,
                'nama_lengkap' => $crew->nama_lengkap,
                'bonus' => $bonusPerCrewRounded,
                'bonus_exact' => $bonusPerCrewExact,
            ])
            ->all();

        $dayReports = [[
            'report_number' => $report->report_number,
            'status' => $report->status,
            'sessions' => $reportSessions,
            'sheets' => $reportSheets,
            'is_current' => true,
        ]];

        return [
            'is_eligible_branch' => true,
            'target_sessions' => self::TARGET_SESSIONS,
            'total_sessions' => $reportSessions, // Sesi pada rekap ini
            'total_sheets' => $reportSheets,     // Lembar pada rekap ini
            'day_total_sessions' => $reportSessions,
            'day_total_sheets' => $reportSheets,
            'day_report_count' => 1,
            'day_reports' => $dayReports,
            'target_reached' => $targetReached,
            'remaining_sessions' => $remainingSessions,
            'total_bonus' => $totalBonus,
            'crew_count' => $crewCount,
            'bonus_per_crew' => $bonusPerCrewRounded,
            'bonus_per_crew_exact' => $bonusPerCrewExact,
            'crew_breakdown' => $crewBreakdown,
        ];
    }

    /**
     * Sinkronkan kolom bonus_amount pada satu rekap berdasarkan total sesi rekap itu sendiri
     * tanpa menggabungkan atau mengubah rekap lain pada tanggal yang sama.
     *
     * @return int 1 jika nilai bonus_amount diperbarui, 0 jika sudah sesuai
     */
    public function syncReportBonusAmount(SessionReport $report): int
    {
        if (! $report->exists) {
            return 0;
        }

        $cabang = $report->resolveCabangWithTrashed();
        $isEligible = $this->isEligibleBranch($cabang, $report->cabang_id);

        if (! $isEligible) {
            if ((int) $report->bonus_amount === 0) {
                return 0;
            }

            $report->bonus_amount = 0;
            $report->saveQuietly();

            return 1;
        }

        $expected = $this->calculateBonusForReport($report)['total_bonus'];

        if ((int) $report->bonus_amount === (int) $expected) {
            return 0;
        }

        $report->bonus_amount = $expected;
        $report->saveQuietly();

        return 1;
    }

    /**
     * Alias kompatibilitas: menyinkronkan bonus hanya untuk rekap yang bersangkutan
     * (tidak lagi menggabungkan beberapa rekap pada hari yang sama).
     *
     * @return int jumlah rekap yang nilainya diperbarui
     */
    public function syncDailyBonusAmounts(SessionReport $report): int
    {
        return $this->syncReportBonusAmount($report);
    }
}
