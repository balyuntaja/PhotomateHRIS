<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('financial_bulk_edit_logs')) {
            return;
        }

        Schema::create('financial_bulk_edit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('batch_uuid', 36)->unique();
            $table->string('user_id', 5)->nullable();
            $table->string('user_name', 150)->nullable();
            $table->unsignedInteger('transaction_count');
            $table->json('transaction_ids');
            $table->json('changed_fields');
            $table->json('before_data');
            $table->json('after_data');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('user_id', 'fin_bulk_edit_logs_user_fk')
                ->references('karyawan_id')
                ->on('karyawan')
                ->nullOnDelete();

            $table->index(['created_at'], 'fin_bulk_edit_logs_created_idx');
            $table->index(['user_id', 'created_at'], 'fin_bulk_edit_logs_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_bulk_edit_logs');
    }
};
