<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property int $id
 * @property int $compensation_id
 * @property int $session_report_id
 * @property int $amount
 * @property Carbon $payment_date
 * @property int|null $payment_method_id
 * @property string $payment_method_name
 * @property string $paid_by
 * @property string|null $notes
 * @property string|null $evidence_path
 * @property string $status
 * @property string|null $void_reason
 * @property string|null $idempotency_key
 * @property string|null $recorded_by
 * @property string|null $updated_by
 * @property string|null $voided_by
 * @property Carbon|null $voided_at
 * @property int|null $financial_transaction_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class SessionReportCompensationPayment extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const STATUS_VALID = 'valid';

    public const STATUS_VOID = 'void';

    public const STATUS_LABELS = [
        self::STATUS_VALID => 'Valid',
        self::STATUS_VOID => 'Dibatalkan',
    ];

    public const STATUS_COLORS = [
        self::STATUS_VALID => 'success',
        self::STATUS_VOID => 'danger',
    ];

    protected $table = 'session_report_compensation_payments';

    protected $fillable = [
        'compensation_id',
        'session_report_id',
        'amount',
        'payment_date',
        'payment_method_id',
        'payment_method_name',
        'paid_by',
        'notes',
        'evidence_path',
        'status',
        'void_reason',
        'idempotency_key',
        'recorded_by',
        'updated_by',
        'voided_by',
        'voided_at',
        'financial_transaction_id',
    ];

    protected $casts = [
        'compensation_id' => 'integer',
        'session_report_id' => 'integer',
        'amount' => 'integer',
        'payment_date' => 'date',
        'payment_method_id' => 'integer',
        'voided_at' => 'datetime',
        'financial_transaction_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::forceDeleting(function (): void {
            throw new RuntimeException('Histori pembayaran ganti rugi tidak dapat dihapus secara permanen.');
        });
    }

    public function compensation(): BelongsTo
    {
        return $this->belongsTo(SessionReportCompensation::class, 'compensation_id');
    }

    public function sessionReport(): BelongsTo
    {
        return $this->belongsTo(SessionReport::class, 'session_report_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(FinancialPaymentMethod::class, 'payment_method_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'recorded_by', 'karyawan_id')->withTrashed();
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'updated_by', 'karyawan_id')->withTrashed();
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'voided_by', 'karyawan_id')->withTrashed();
    }

    public function financialTransaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'financial_transaction_id')->withTrashed();
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SessionReportCompensationAuditLog::class, 'payment_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function isValid(): bool
    {
        return $this->status === self::STATUS_VALID;
    }

    public function isVoid(): bool
    {
        return $this->status === self::STATUS_VOID;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusColorAttribute(): string
    {
        return self::STATUS_COLORS[$this->status] ?? 'gray';
    }

    public function getEvidenceUrlAttribute(): ?string
    {
        if (blank($this->evidence_path)) {
            return null;
        }

        return asset('storage/' . ltrim($this->evidence_path, '/'));
    }

    public function getEvidenceIsImageAttribute(): bool
    {
        if (blank($this->evidence_path)) {
            return false;
        }

        return in_array(
            strtolower(pathinfo($this->evidence_path, PATHINFO_EXTENSION)),
            ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            true
        );
    }

    /**
     * Snapshot normalized payment fields for audit logging.
     *
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        return [
            'amount' => (int) $this->amount,
            'payment_date' => $this->payment_date?->toDateString(),
            'payment_method_id' => $this->payment_method_id !== null ? (int) $this->payment_method_id : null,
            'payment_method_name' => $this->payment_method_name,
            'paid_by' => $this->paid_by,
            'notes' => $this->notes,
            'evidence_path' => $this->evidence_path,
            'status' => $this->status,
            'void_reason' => $this->void_reason,
        ];
    }
}
