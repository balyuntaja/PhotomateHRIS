<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pemulihan aman bila eksekusi sebelumnya gagal di tengah jalan pada MySQL
        if (
            ! Schema::hasTable('session_report_compensation_audit_logs')
            && Schema::hasTable('session_report_compensation_payments')
            && DB::table('session_report_compensation_payments')->count() === 0
        ) {
            Schema::dropIfExists('session_report_compensation_payments');
        }

        if (! Schema::hasTable('session_report_compensations')) {
            Schema::create('session_report_compensations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('session_report_id')
                    ->unique('sr_comp_report_unique')
                    ->constrained('session_reports', 'id', 'sr_comp_report_fk')
                    ->cascadeOnDelete();
                $table->string('obligation_status', 30)
                    ->default('no_obligation')
                    ->index('sr_comp_status_idx')
                    ->comment('has_obligation, no_obligation');
                $table->unsignedInteger('min_sessions')->nullable();
                $table->unsignedBigInteger('min_revenue')->nullable();
                $table->unsignedBigInteger('agreed_compensation_amount')->default(0);
                $table->text('agreement_notes')->nullable();
                $table->string('created_by', 5)->nullable();
                $table->string('updated_by', 5)->nullable();
                $table->timestamps();

                $table->foreign('created_by', 'sr_comp_created_by_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();
                $table->foreign('updated_by', 'sr_comp_updated_by_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('session_report_compensation_payments')) {
            Schema::create('session_report_compensation_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('compensation_id')
                    ->constrained('session_report_compensations', 'id', 'sr_comp_pay_comp_fk')
                    ->cascadeOnDelete();
                $table->foreignId('session_report_id')
                    ->constrained('session_reports', 'id', 'sr_comp_pay_report_fk')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('amount');
                $table->date('payment_date')->index('sr_comp_pay_date_idx');
                $table->foreignId('payment_method_id')
                    ->nullable()
                    ->constrained('financial_payment_methods', 'id', 'sr_comp_pay_method_fk')
                    ->nullOnDelete();
                $table->string('payment_method_name', 100);
                $table->string('paid_by', 150);
                $table->text('notes')->nullable();
                $table->string('evidence_path', 500)->nullable();
                $table->string('status', 20)->default('valid')->index('sr_comp_pay_status_idx')->comment('valid, void');
                $table->text('void_reason')->nullable();
                $table->string('idempotency_key', 64)->nullable();
                $table->string('recorded_by', 5)->nullable();
                $table->string('updated_by', 5)->nullable();
                $table->string('voided_by', 5)->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->foreignId('financial_transaction_id')
                    ->nullable()
                    ->constrained('financial_transactions', 'id', 'sr_comp_pay_fin_tx_fk')
                    ->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->foreign('recorded_by', 'sr_comp_pay_rec_by_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();
                $table->foreign('updated_by', 'sr_comp_pay_upd_by_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();
                $table->foreign('voided_by', 'sr_comp_pay_void_by_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();

                $table->unique(['compensation_id', 'idempotency_key'], 'comp_pay_idempotency_unique');
                $table->index(['session_report_id', 'status', 'payment_date'], 'comp_pay_report_status_date_idx');
            });
        }

        if (! Schema::hasTable('session_report_compensation_audit_logs')) {
            Schema::create('session_report_compensation_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('compensation_id')
                    ->constrained('session_report_compensations', 'id', 'sr_comp_log_comp_fk')
                    ->cascadeOnDelete();
                $table->foreignId('session_report_id')
                    ->constrained('session_reports', 'id', 'sr_comp_log_report_fk')
                    ->cascadeOnDelete();
                $table->foreignId('payment_id')
                    ->nullable()
                    ->constrained('session_report_compensation_payments', 'id', 'sr_comp_log_pay_fk')
                    ->nullOnDelete();
                $table->string('user_id', 5)->nullable();
                $table->string('action', 50)->index('sr_comp_log_action_idx');
                $table->json('old_data')->nullable();
                $table->json('new_data')->nullable();
                $table->text('note')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('user_id', 'sr_comp_log_user_fk')->references('karyawan_id')->on('karyawan')->nullOnDelete();
                $table->index(['compensation_id', 'created_at'], 'comp_audit_comp_created_idx');
                $table->index(['session_report_id', 'created_at'], 'comp_audit_report_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('session_report_compensation_audit_logs');
        Schema::dropIfExists('session_report_compensation_payments');
        Schema::dropIfExists('session_report_compensations');
    }
};
