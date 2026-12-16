<?php

namespace App\Models;

use App\Services\InvoiceSummaryService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property int|null $invoice_id
 * @property string|null $cabang_id
 * @property string $service_category
 * @property string|null $express_service_type
 * @property string|null $invoice_number
 * @property string|null $client_name
 * @property string $title
 * @property string|null $event_location
 * @property string|null $person_in_charge
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property int $used
 * @property int $capacity
 * @property int|null $agreed_revenue
 * @property string|null $agreement_info
 * @property string|null $notes
 * @property bool $is_active
 * @property string $sync_status
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Schedule extends Model
{
    use SoftDeletes;

    public const CATEGORY_EXPRESS = 'express';

    public const CATEGORY_NON_EXPRESS = 'non_express';

    public const SERVICE_CATEGORY_LABELS = [
        self::CATEGORY_EXPRESS => 'Layanan Express',
        self::CATEGORY_NON_EXPRESS => 'Selain Express',
    ];

    public const EXPRESS_SELF_RUN = 'express_self_run';

    public const EXPRESS_SEWA = 'express_sewa';

    public const EXPRESS_SHARING_PROFIT = 'express_sharing_profit';

    public const EXPRESS_SERVICE_OPTIONS = [
        self::EXPRESS_SELF_RUN => 'Express Self Run',
        self::EXPRESS_SEWA => 'Express Sewa',
        self::EXPRESS_SHARING_PROFIT => 'Express Sharing Profit',
    ];

    public const EXPRESS_BRANCH_NAMES = [
        self::EXPRESS_SELF_RUN => 'Express Self Run',
        self::EXPRESS_SEWA => 'Express Sewa',
        self::EXPRESS_SHARING_PROFIT => 'Express Sharing Profit',
    ];

    public const SYNC_STATUS_MANUAL = 'manual';

    public const SYNC_STATUS_SYNCED = 'synced';

    public const SYNC_STATUS_INVOICE_DRAFT = 'invoice_draft';

    public const SYNC_STATUS_INVOICE_CANCELLED = 'invoice_cancelled';

    public const SYNC_STATUS_INVOICE_DELETED = 'invoice_deleted';

    public const SYNC_STATUS_LABELS = [
        self::SYNC_STATUS_MANUAL => 'Jadwal Manual',
        self::SYNC_STATUS_SYNCED => 'Tersinkronisasi Invoice',
        self::SYNC_STATUS_INVOICE_DRAFT => 'Nonaktif (Invoice Draft)',
        self::SYNC_STATUS_INVOICE_CANCELLED => 'Nonaktif (Invoice Dibatalkan)',
        self::SYNC_STATUS_INVOICE_DELETED => 'Nonaktif (Invoice Dihapus)',
    ];

    protected $fillable = [
        'invoice_id',
        'cabang_id',
        'service_category',
        'express_service_type',
        'invoice_number',
        'client_name',
        'title',
        'event_location',
        'person_in_charge',
        'start_date',
        'end_date',
        'used',
        'capacity',
        'agreed_revenue',
        'agreement_info',
        'notes',
        'is_active',
        'sync_status',
    ];

    protected $casts = [
        'invoice_id' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'used' => 'integer',
        'capacity' => 'integer',
        'agreed_revenue' => 'integer',
        'is_active' => 'boolean',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function cabang(): BelongsTo
    {
        return $this->belongsTo(Cabang::class, 'cabang_id', 'cabang_id')->withTrashed();
    }

    /**
     * Scope jadwal aktif untuk tampilan publik, chatbot, dan daftar event pada menu Invoices.
     * Menjamin invoice Draft/Dibatalkan tidak pernah tampil meskipun sinkronisasi observer dilewati.
     */
    public function scopeActive(Builder $query): Builder
    {
        $columns = array_map(
            'strtolower',
            Schema::connection($this->getConnectionName())->getColumnListing($this->getTable())
        );

        // Jaga kompatibilitas query publik sebelum migrasi softDeletes & kolom baru dijalankan.
        if (! in_array(strtolower($this->getDeletedAtColumn()), $columns, true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        if (! in_array('is_active', $columns, true)) {
            return $query;
        }

        return $query->where('is_active', true)
            ->where(function (Builder $q): void {
                $q->whereNull('invoice_id')
                    ->orWhereHas('invoice', function (Builder $inv): void {
                        $inv->whereNotIn('status', [
                            InvoiceSummaryService::STATUS_DRAFT,
                            InvoiceSummaryService::STATUS_CANCELLED,
                        ]);
                    });
            });
    }

    /**
     * Scope jadwal mendatang & sedang berlangsung berdasarkan timezone Asia/Jakarta
     * (end_date >= hari ini di Jakarta), diurutkan dari Tanggal Mulai terdekat.
     */
    public function scopeUpcoming(Builder $query, ?CarbonInterface $reference = null): Builder
    {
        $todayJakarta = ($reference ? Carbon::instance($reference) : Carbon::now())
            ->setTimezone(InvoiceSummaryService::TIMEZONE)
            ->toDateString();

        return $query->active()
            ->whereDate('end_date', '>=', $todayJakarta)
            ->orderBy('start_date', 'asc')
            ->orderBy('end_date', 'asc')
            ->orderBy('id', 'asc');
    }

    public function scopeForExpressType(Builder $query, ?string $expressType): Builder
    {
        if (blank($expressType)) {
            return $query;
        }

        return $query->where('service_category', self::CATEGORY_EXPRESS)
            ->where('express_service_type', $expressType);
    }

    public function isExpress(): bool
    {
        return $this->service_category === self::CATEGORY_EXPRESS
            || filled($this->express_service_type);
    }

    public function getServiceTypeLabelAttribute(): string
    {
        if (filled($this->express_service_type) && isset(self::EXPRESS_SERVICE_OPTIONS[$this->express_service_type])) {
            return self::EXPRESS_SERVICE_OPTIONS[$this->express_service_type];
        }

        if ($this->service_category === self::CATEGORY_EXPRESS) {
            return 'Express';
        }

        return 'Selain Express';
    }

    public function getSyncStatusLabelAttribute(): string
    {
        return self::SYNC_STATUS_LABELS[$this->sync_status] ?? (string) $this->sync_status;
    }

    /**
     * Petakan nama cabang menjadi kode jenis layanan Express kanonis.
     */
    public static function resolveExpressTypeFromBranchName(?string $branchName): ?string
    {
        $normalized = strtolower(trim((string) $branchName));
        if ($normalized === '') {
            return null;
        }

        if (str_contains($normalized, 'self run') || str_contains($normalized, 'selfrun') || str_contains($normalized, 'self-run')) {
            return self::EXPRESS_SELF_RUN;
        }

        if (str_contains($normalized, 'sharing profit')) {
            return self::EXPRESS_SHARING_PROFIT;
        }

        if (str_contains($normalized, 'sewa')) {
            return self::EXPRESS_SEWA;
        }

        return null;
    }

    /**
     * Cari Cabang yang sesuai dengan jenis layanan Express tertentu.
     */
    public static function resolveCabangForExpressType(?string $expressType): ?Cabang
    {
        $branchName = self::EXPRESS_BRANCH_NAMES[$expressType ?? ''] ?? null;
        if ($branchName === null) {
            return null;
        }

        return Cabang::query()
            ->whereRaw('LOWER(nama_cabang) = ?', [strtolower($branchName)])
            ->first();
    }

    /**
     * Periksa apakah jadwal sudah memiliki histori atau data operasional yang terhubung
     * sehingga tidak boleh dihapus otomatis ketika invoice berubah status / dihapus.
     */
    public function hasOperationalHistory(): bool
    {
        if (filled($this->notes) || filled($this->agreement_info) || $this->agreed_revenue !== null) {
            return true;
        }

        if ($this->invoice_id !== null) {
            $invoice = $this->relationLoaded('invoice') ? $this->invoice : $this->invoice()->first();
            if ($invoice instanceof Invoice) {
                if ($invoice->sessionReports()->exists() || $invoice->expressEventLink()->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
