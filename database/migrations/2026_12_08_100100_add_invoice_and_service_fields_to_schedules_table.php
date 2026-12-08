<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->nullable()->after('id');
            $table->string('cabang_id')->nullable()->after('invoice_id');
            $table->string('service_category')->default('non_express')->after('cabang_id');
            $table->string('express_service_type')->nullable()->after('service_category');
            $table->string('invoice_number')->nullable()->after('express_service_type');
            $table->string('client_name')->nullable()->after('invoice_number');
            $table->string('event_location')->nullable()->after('title');
            $table->string('person_in_charge')->nullable()->after('event_location');
            $table->unsignedBigInteger('agreed_revenue')->nullable()->after('capacity');
            $table->text('agreement_info')->nullable()->after('agreed_revenue');
            $table->text('notes')->nullable()->after('agreement_info');
            $table->boolean('is_active')->default(true)->after('notes');
            $table->string('sync_status')->default('manual')->after('is_active');
            $table->softDeletes();

            $table->unique('invoice_id');
            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            $table->foreign('cabang_id')->references('cabang_id')->on('cabang')->nullOnDelete();
            $table->index(['service_category', 'express_service_type'], 'schedules_service_type_idx');
            $table->index(['is_active', 'start_date', 'end_date'], 'schedules_active_dates_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropForeign(['invoice_id']);
            $table->dropForeign(['cabang_id']);
            $table->dropUnique(['invoice_id']);
            $table->dropIndex('schedules_service_type_idx');
            $table->dropIndex('schedules_active_dates_idx');
            $table->dropSoftDeletes();
            $table->dropColumn([
                'invoice_id',
                'cabang_id',
                'service_category',
                'express_service_type',
                'invoice_number',
                'client_name',
                'event_location',
                'person_in_charge',
                'agreed_revenue',
                'agreement_info',
                'notes',
                'is_active',
                'sync_status',
            ]);
        });
    }
};
