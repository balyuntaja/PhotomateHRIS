<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $session_report_id
 * @property string $obligation_status
 * @property int|null $min_sessions
 * @property int|null $min_revenue
 * @property int $agreed_compensation_amount
 * @property string|null $agreement_notes
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SessionReportCompensation extends Model
{
    use HasFactory;

    public const OBLIGATION_HAS = 'has_obligation';

    public const OBLIGATION_NONE = 'no_obligation';

    public const OBLIGATION_LABELS = [
        self::OBLIGATION_HAS => 'Ada Kewajiban Ganti Rugi',
        self::OBLIGATION_NONE => 'Tidak Ada Kewajiban Ganti Rugi',
    ];

    public const PAYMENT_STATUS_NO_OBLIGATION = 'tidak_ada_kewajiban';

    public const PAYMENT_STATUS_UNPAID = 'belum_dibayar';

    public const PAYMENT_STATUS_PARTIAL = 'sebagian_dibayar';

    public const PAYMENT_STATUS_PAID = 'lunas';

    public const PAYMENT_STATUS_LABELS = [
        self::PAYMENT_STATUS_NO_OBLIGATION => 'Tidak Ada Kewajiban',
        self::PAYMENT_STATUS_UNPAID => 'Belum Dibayar',
        self::PAYMENT_STATUS_PARTIAL => 'Sebagian Dibayar',
        self::PAYMENT_STATUS_PAID => 'Lunas',
    ];

    public const PAYMENT_STATUS_COLORS = [
        self::PAYMENT_STATUS_NO_OBLIGATION => 'gray',
        self::PAYMENT_STATUS_UNPAID => 'orange',
        self::PAYMENT_STATUS_PARTIAL => 'info',
        self::PAYMENT_STATUS_PAID => 'success',
    ];

    protected $table = 'session_report_compensations';

    protected $fillable = [
        'session_report_id',
        'obligation_status',
        'min_sessions',
        'min_revenue',
        'agreed_compensation_amount',
        'agreement_notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'session_report_id' => 'integer',
        'min_sessions' => 'integer',
        'min_revenue' => 'integer',
        'agreed_compensation_amount' => 'integer',
    ];

    public function sessionReport(): BelongsTo
    {
        return $this->belongsTo(SessionReport::class, 'session_report_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SessionReportCompensationPayment::class, 'compensation_id')
            ->orderByDesc('payment_date')
            ->orderByDesc('id');
    }

    public function validPayments(): HasMany
    {
        return $this->hasMany(SessionReportCompensationPayment::class, 'compensation_id')
            ->where('status', SessionReportCompensationPayment::STATUS_VALID)
            ->orderByDesc('payment_date')
            ->orderByDesc('id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SessionReportCompensationAuditLog::class, 'compensation_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'created_by', 'karyawan_id')->withTrashed();
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'updated_by', 'karyawan_id')->withTrashed();
    }

    public function hasObligation(): bool
    {
        return $this->obligation_status === self::OBLIGATION_HAS;
    }

    public function getObligationLabelAttribute(): string
    {
        return self::OBLIGATION_LABELS[$this->obligation_status] ?? $this->obligation_status;
    }

    /**
     * Snapshot normalized agreement fields for compensation audit logging.
     *
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        return [
            'obligation_status' => $this->obligation_status,
            'min_sessions' => $this->min_sessions !== null ? (int) $this->min_sessions : null,
            'min_revenue' => $this->min_revenue !== null ? (int) $this->min_revenue : null,
            'agreed_compensation_amount' => (int) $this->agreed_compensation_amount,
            'agreement_notes' => $this->agreement_notes,
        ];
    }
}
