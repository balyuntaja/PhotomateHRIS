<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('session_report_audit_corrections')) {
            return;
        }

        Schema::table('session_report_audit_corrections', function (Blueprint $table) {
            if (! Schema::hasColumn('session_report_audit_corrections', 'old_cash_amount')) {
                $table->unsignedBigInteger('old_cash_amount')->nullable()->after('new_total_sheets');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'new_cash_amount')) {
                $table->unsignedBigInteger('new_cash_amount')->nullable()->after('old_cash_amount');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'old_qris_amount')) {
                $table->unsignedBigInteger('old_qris_amount')->nullable()->after('new_cash_amount');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'new_qris_amount')) {
                $table->unsignedBigInteger('new_qris_amount')->nullable()->after('old_qris_amount');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'old_grand_total_amount')) {
                $table->unsignedBigInteger('old_grand_total_amount')->nullable()->after('new_qris_amount');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'new_grand_total_amount')) {
                $table->unsignedBigInteger('new_grand_total_amount')->nullable()->after('old_grand_total_amount');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'transaction_changes')) {
                $table->json('transaction_changes')->nullable()->after('new_grand_total_amount');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('session_report_audit_corrections')) {
            return;
        }

        $columns = [
            'old_cash_amount',
            'new_cash_amount',
            'old_qris_amount',
            'new_qris_amount',
            'old_grand_total_amount',
            'new_grand_total_amount',
            'transaction_changes',
        ];

        $existing = array_values(array_filter(
            $columns,
            fn (string $col): bool => Schema::hasColumn('session_report_audit_corrections', $col)
        ));

        if ($existing !== []) {
            Schema::table('session_report_audit_corrections', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
