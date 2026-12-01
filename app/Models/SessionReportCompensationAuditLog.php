<?php

namespace App\Models;

use App\Utils\RupiahHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $compensation_id
 * @property int $session_report_id
 * @property int|null $payment_id
 * @property string|null $user_id
 * @property string $action
 * @property array|null $old_data
 * @property array|null $new_data
 * @property string|null $note
 * @property Carbon $created_at
 */
class SessionReportCompensationAuditLog extends Model
{
    use HasFactory;

    public const ACTION_AGREEMENT_CREATED = 'AGREEMENT_CREATED';

    public const ACTION_AGREEMENT_UPDATED = 'AGREEMENT_UPDATED';

    public const ACTION_PAYMENT_RECORDED = 'PAYMENT_RECORDED';

    public const ACTION_PAYMENT_CORRECTED = 'PAYMENT_CORRECTED';

    public const ACTION_PAYMENT_VOIDED = 'PAYMENT_VOIDED';

    protected const FIELD_LABELS = [
        'obligation_status' => 'Status Kewajiban',
        'min_sessions' => 'Target Minimum Sesi',
        'min_revenue' => 'Target Minimum Omzet',
        'agreed_compensation_amount' => 'Nominal Ganti Rugi Disepakati',
        'agreement_notes' => 'Catatan Kesepakatan',
        'amount' => 'Nominal Pembayaran',
        'payment_date' => 'Tanggal Pembayaran',
        'payment_method_name' => 'Metode Pembayaran',
        'paid_by' => 'Dibayarkan Oleh',
        'notes' => 'Catatan Pembayaran',
        'evidence_path' => 'Bukti Pembayaran',
        'status' => 'Status Pembayaran',
        'void_reason' => 'Alasan Pembatalan',
    ];

    public $timestamps = false;

    protected $table = 'session_report_compensation_audit_logs';

    protected $fillable = [
        'compensation_id',
        'session_report_id',
        'payment_id',
        'user_id',
        'action',
        'old_data',
        'new_data',
        'note',
        'created_at',
    ];

    protected $casts = [
        'compensation_id' => 'integer',
        'session_report_id' => 'integer',
        'payment_id' => 'integer',
        'old_data' => 'array',
        'new_data' => 'array',
        'created_at' => 'datetime',
    ];

    public function compensation(): BelongsTo
    {
        return $this->belongsTo(SessionReportCompensation::class, 'compensation_id');
    }

    public function sessionReport(): BelongsTo
    {
        return $this->belongsTo(SessionReport::class, 'session_report_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SessionReportCompensationPayment::class, 'payment_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'user_id', 'karyawan_id')->withTrashed();
    }

    public function getActionLabelAttribute(): string
    {
        return match ($this->action) {
            self::ACTION_AGREEMENT_CREATED => 'Kesepakatan Dibuat',
            self::ACTION_AGREEMENT_UPDATED => 'Kesepakatan Diubah',
            self::ACTION_PAYMENT_RECORDED => 'Pembayaran Dicatat',
            self::ACTION_PAYMENT_CORRECTED => 'Pembayaran Dikoreksi',
            self::ACTION_PAYMENT_VOIDED => 'Pembayaran Dibatalkan',
            default => $this->action,
        };
    }

    public function getActionColorAttribute(): string
    {
        return match ($this->action) {
            self::ACTION_AGREEMENT_CREATED, self::ACTION_PAYMENT_RECORDED => 'success',
            self::ACTION_AGREEMENT_UPDATED, self::ACTION_PAYMENT_CORRECTED => 'warning',
            self::ACTION_PAYMENT_VOIDED => 'danger',
            default => 'gray',
        };
    }

    /**
     * Format field-level diffs between old_data and new_data for UI display.
     *
     * @return array<int, array{label: string, old: string|null, new: string|null}>
     */
    public function getChangesAttribute(): array
    {
        $oldData = $this->old_data ?? [];
        $newData = $this->new_data ?? [];
        $keys = array_unique(array_merge(array_keys($oldData), array_keys($newData)));
        $changes = [];

        foreach ($keys as $key) {
            if ($key === 'payment_method_id') {
                continue;
            }

            $old = $oldData[$key] ?? null;
            $new = $newData[$key] ?? null;

            if ($old === $new) {
                continue;
            }

            $changes[] = [
                'label' => self::FIELD_LABELS[$key] ?? $key,
                'old' => $old === null ? null : $this->formatFieldValue($key, $old),
                'new' => $new === null ? null : $this->formatFieldValue($key, $new),
            ];
        }

        return $changes;
    }

    protected function formatFieldValue(string $field, mixed $value): string
    {
        return match ($field) {
            'obligation_status' => SessionReportCompensation::OBLIGATION_LABELS[$value] ?? (string) $value,
            'status' => SessionReportCompensationPayment::STATUS_LABELS[$value] ?? (string) $value,
            'min_sessions' => number_format((int) $value, 0, ',', '.') . ' sesi',
            'min_revenue', 'agreed_compensation_amount', 'amount' => RupiahHelper::format($value),
            'payment_date' => Carbon::parse($value)->translatedFormat('d M Y'),
            'evidence_path' => basename((string) $value),
            default => (string) $value,
        };
    }
}
