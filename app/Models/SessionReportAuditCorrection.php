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
        'old_total_sessions',
        'new_total_sessions',
        'old_total_sheets',
        'new_total_sheets',
        'reason',
        'corrected_by',
        'corrected_by_name',
        'corrected_at',
    ];

    protected $casts = [
        'old_total_sessions' => 'integer',
        'new_total_sessions' => 'integer',
        'old_total_sheets' => 'integer',
        'new_total_sheets' => 'integer',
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
