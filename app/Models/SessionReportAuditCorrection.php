<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionReportAuditCorrection extends Model
{
    use HasFactory;

    protected $table = 'session_report_audit_corrections';

    protected $fillable = [
        'session_report_id',
        'report_number',
        'old_report_date',
        'new_report_date',
        'old_total_sessions',
        'new_total_sessions',
        'old_total_sheets',
        'new_total_sheets',
        'old_cash_amount',
        'new_cash_amount',
        'old_qris_amount',
        'new_qris_amount',
        'old_grand_total_amount',
        'new_grand_total_amount',
        'transaction_changes',
        'reason',
        'corrected_by',
        'corrected_by_name',
        'corrected_at',
    ];

    protected $casts = [
        'old_report_date' => 'date',
        'new_report_date' => 'date',
        'old_total_sessions' => 'integer',
        'new_total_sessions' => 'integer',
        'old_total_sheets' => 'integer',
        'new_total_sheets' => 'integer',
        'old_cash_amount' => 'integer',
        'new_cash_amount' => 'integer',
        'old_qris_amount' => 'integer',
        'new_qris_amount' => 'integer',
        'old_grand_total_amount' => 'integer',
        'new_grand_total_amount' => 'integer',
        'transaction_changes' => 'array',
        'corrected_at' => 'datetime',
    ];

    public function sessionReport(): BelongsTo
    {
        return $this->belongsTo(SessionReport::class, 'session_report_id');
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'corrected_by', 'karyawan_id');
    }
}
