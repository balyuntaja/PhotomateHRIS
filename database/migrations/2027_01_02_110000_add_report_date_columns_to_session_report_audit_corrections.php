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
            if (! Schema::hasColumn('session_report_audit_corrections', 'old_report_date')) {
                $table->date('old_report_date')->nullable()->after('report_number');
            }
            if (! Schema::hasColumn('session_report_audit_corrections', 'new_report_date')) {
                $table->date('new_report_date')->nullable()->after('old_report_date');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('session_report_audit_corrections')) {
            return;
        }

        $columns = array_values(array_filter(
            ['old_report_date', 'new_report_date'],
            fn (string $col): bool => Schema::hasColumn('session_report_audit_corrections', $col)
        ));

        if ($columns !== []) {
            Schema::table('session_report_audit_corrections', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
