<?php

use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Services\SessionReportFinancialService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasTable('session_reports')
            || ! Schema::hasTable('financial_transactions')
            || ! Schema::hasTable('financial_categories')
        ) {
            return;
        }

        // Pastikan kategori 'Pendapatan Booth' beserta parent category 'Pendapatan' tersedia.
        $parentIncome = Schema::hasTable('financial_parent_categories')
            ? FinancialParentCategory::firstOrCreate(
                ['name' => FinancialParentCategory::NAME_INCOME],
                ['is_active' => true]
            )
            : null;

        $boothCategory = FinancialCategory::query()
            ->where('name', SessionReportFinancialService::CATEGORY_NAME)
            ->where('transaction_type', FinancialTransaction::TYPE_INCOME)
            ->first();

        if (! $boothCategory) {
            FinancialCategory::create([
                'name' => SessionReportFinancialService::CATEGORY_NAME,
                'transaction_type' => FinancialTransaction::TYPE_INCOME,
                'parent_category_id' => $parentIncome?->id,
                'is_active' => true,
            ]);
        } elseif ($parentIncome && blank($boothCategory->parent_category_id)) {
            $boothCategory->update(['parent_category_id' => $parentIncome->id]);
        }

        // Jalankan rekonsiliasi idempoten seluruh rekap sesi berstatus APPROVED
        // untuk memulihkan rekap yang terlewat, menyelaraskan tanggal/akun/nominal, dan membersihkan orphan batal.
        app(SessionReportFinancialService::class)->reconcileAllApprovedReports(
            restoreTrashed: true,
            restoreSystemReversedOnly: true,
        );
    }

    public function down(): void
    {
        // Tidak ada rollback destruktif karena backfill hanya menyelaraskan transaksi
        // yang memang sah dari rekap sesi berstatus APPROVED.
    }
};
