<?php

use App\Models\SessionReport;
use App\Services\BranchBonusService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('session_reports') || ! Schema::hasColumn('session_reports', 'bonus_amount')) {
            return;
        }

        $bonusService = app(BranchBonusService::class);

        SessionReport::query()
            ->with(['cabang', 'crews'])
            ->orderBy('id')
            ->chunkById(100, function ($reports) use ($bonusService): void {
                foreach ($reports as $report) {
                    if (! $bonusService->isEligibleBranch($report->resolveCabangWithTrashed(), $report->cabang_id)) {
                        continue;
                    }

                    $bonusService->syncReportBonusAmount($report);
                }
            });
    }

    public function down(): void
    {
        // Tidak ada rollback destruktif karena migrasi ini hanya menyelaraskan bonus_amount
        // cabang Newspaper Janus sesuai aturan konsisten (total_sesi > 30 per rekap).
    }
};
