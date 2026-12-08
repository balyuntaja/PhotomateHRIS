<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\Invoice;
use App\Models\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class InvoiceScheduleSyncService
{
    /**
     * Penjaga re-entrancy agar sinkronisasi dua arah Invoice <-> Schedule
     * tidak memicu loop tak terbatas pada Eloquent observers.
     */
    private static bool $isSyncing = false;

    public static function isSyncing(): bool
    {
        return self::$isSyncing;
    }

    /**
     * Bangun atribut terstandar untuk Schedule CMS berdasarkan data Invoice.
     *
     * @return array<string, mixed>
     */
    public function buildScheduleAttributesFromInvoice(Invoice $invoice, ?Schedule $existing = null): array
    {
        $invoice->loadMissing(['cabang', 'invoiceItems']);

        $startDate = $invoice->event_date?->toDateString();
        $endDate = $startDate;
        if ($invoice->event_end_date && $invoice->event_date && $invoice->event_end_date->gt($invoice->event_date)) {
            $endDate = $invoice->event_end_date->toDateString();
        }

        $expressType = $invoice->resolveExpressServiceType();
        $isExpress = $expressType !== null || $invoice->isExpressRelevant();

        $cabangId = $invoice->cabang_id;
        if (blank($cabangId) && $expressType !== null) {
            $cabangId = Schedule::resolveCabangForExpressType($expressType)?->cabang_id;
        }

        return [
            'invoice_id' => $invoice->id,
            'cabang_id' => $cabangId,
            'service_category' => $isExpress ? Schedule::CATEGORY_EXPRESS : Schedule::CATEGORY_NON_EXPRESS,
            'express_service_type' => $isExpress ? ($expressType ?? $existing?->express_service_type) : null,
            'invoice_number' => $invoice->invoice_number,
            'client_name' => $invoice->client_name,
            'title' => $invoice->event_name,
            'event_location' => $invoice->event_location,
            'person_in_charge' => $invoice->person_in_charge,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];
    }

    /**
     * Hitung estimasi default slot/device terpakai dari item jasa invoice.
     */
    public function resolveDefaultUsedSlots(Invoice $invoice): int
    {
        $invoice->loadMissing('invoiceItems');

        $serviceDevices = (int) $invoice->invoiceItems
            ->filter(fn ($item): bool => $item->item_type !== 'product')
            ->sum(fn ($item): int => max(1, (int) ($item->device_count ?? 1)));

        return max(1, $serviceDevices);
    }

    /**
     * Buat atau hubungkan Schedule CMS dari satu Invoice secara idempoten.
     * - Menolak invoice Draft maupun Dibatalkan.
     * - Tidak pernah membuat invoice baru atau schedule duplikat untuk invoice yang sama.
     *
     * @param  array{existing_schedule_id?: int|null, used?: int|null, capacity?: int|null, express_service_type?: string|null, notes?: string|null, agreed_revenue?: int|null, agreement_info?: string|null}  $options
     */
    public function createOrLinkFromInvoice(Invoice $invoice, array $options = []): Schedule
    {
        if (! Schema::hasTable('schedules') || ! Schema::hasColumn('schedules', 'invoice_id')) {
            throw new RuntimeException('Struktur tabel schedules belum dimigrasi untuk integrasi invoice.');
        }

        if (! $invoice->canBeScheduled()) {
            throw new RuntimeException('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.');
        }

        if (blank($invoice->event_date)) {
            throw new RuntimeException('Tanggal Acara Mulai pada invoice wajib diisi sebelum membuat jadwal CMS.');
        }

        return $this->runWithoutRecursion(function () use ($invoice, $options): Schedule {
            return DB::transaction(function () use ($invoice, $options): Schedule {
                /** @var Invoice $lockedInvoice */
                $lockedInvoice = Invoice::query()
                    ->with(['cabang', 'invoiceItems'])
                    ->lockForUpdate()
                    ->findOrFail($invoice->id);

                if (! $lockedInvoice->canBeScheduled()) {
                    throw new RuntimeException('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.');
                }

                $alreadyLinked = Schedule::withTrashed()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->lockForUpdate()
                    ->first();

                $existingScheduleId = isset($options['existing_schedule_id']) && filled($options['existing_schedule_id'])
                    ? (int) $options['existing_schedule_id']
                    : null;

                if ($alreadyLinked && ! $alreadyLinked->trashed()) {
                    if ($existingScheduleId !== null && (int) $alreadyLinked->id !== $existingScheduleId) {
                        throw new RuntimeException("Invoice {$lockedInvoice->invoice_number} sudah terhubung dengan jadwal CMS lainnya.");
                    }

                    return $this->applySyncedStateToSchedule($lockedInvoice, $alreadyLinked, $options);
                }

                if ($existingScheduleId !== null) {
                    /** @var Schedule $targetSchedule */
                    $targetSchedule = Schedule::query()
                        ->lockForUpdate()
                        ->findOrFail($existingScheduleId);

                    if ($targetSchedule->invoice_id !== null && (int) $targetSchedule->invoice_id !== (int) $lockedInvoice->id) {
                        throw new RuntimeException('Jadwal CMS yang dipilih sudah terhubung ke invoice lain.');
                    }

                    $invoiceType = $lockedInvoice->resolveExpressServiceType();
                    if (
                        $lockedInvoice->hasExplicitExpressBranch()
                        && $targetSchedule->isExpress()
                        && filled($targetSchedule->express_service_type)
                        && $invoiceType !== null
                        && $targetSchedule->express_service_type !== $invoiceType
                    ) {
                        throw new RuntimeException('Jenis layanan Express pada schedule tidak sesuai dengan Cabang Layanan pada invoice.');
                    }

                    return $this->applySyncedStateToSchedule($lockedInvoice, $targetSchedule, $options);
                }

                if ($alreadyLinked && $alreadyLinked->trashed()) {
                    $alreadyLinked->restore();

                    return $this->applySyncedStateToSchedule($lockedInvoice, $alreadyLinked, $options);
                }

                $attributes = $this->buildScheduleAttributesFromInvoice($lockedInvoice);
                $this->applyOptionalOverrides($lockedInvoice, $attributes, $options);

                $used = max(1, (int) ($options['used'] ?? $this->resolveDefaultUsedSlots($lockedInvoice)));
                $capacity = max(1, (int) ($options['capacity'] ?? max(2, $used)));

                $attributes['used'] = $used;
                $attributes['capacity'] = $capacity;
                $attributes['is_active'] = true;
                $attributes['sync_status'] = Schedule::SYNC_STATUS_SYNCED;

                return Schedule::create($attributes);
            });
        });
    }

    /**
     * Sinkronkan perubahan Invoice ke Schedule CMS yang SUDAH terhubung.
     * Tidak pernah otomatis membuat Schedule baru dari invoice Draft maupun invoice yang belum ditautkan.
     */
    public function syncFromInvoice(Invoice $invoice): ?Schedule
    {
        if (self::$isSyncing || ! Schema::hasTable('schedules') || ! Schema::hasColumn('schedules', 'invoice_id')) {
            return null;
        }

        return $this->runWithoutRecursion(function () use ($invoice): ?Schedule {
            return DB::transaction(function () use ($invoice): ?Schedule {
                $schedule = Schedule::query()
                    ->where('invoice_id', $invoice->id)
                    ->lockForUpdate()
                    ->first();

                if (! $schedule instanceof Schedule) {
                    return null;
                }

                $invoice->loadMissing(['cabang', 'invoiceItems']);

                $attributes = $this->buildScheduleAttributesFromInvoice($invoice, $schedule);
                if (blank($attributes['start_date'])) {
                    unset($attributes['start_date'], $attributes['end_date']);
                }

                if (! $invoice->canBeScheduled()) {
                    $attributes['is_active'] = false;
                    $attributes['sync_status'] = $invoice->isDraft()
                        ? Schedule::SYNC_STATUS_INVOICE_DRAFT
                        : Schedule::SYNC_STATUS_INVOICE_CANCELLED;
                } else {
                    $attributes['is_active'] = true;
                    $attributes['sync_status'] = Schedule::SYNC_STATUS_SYNCED;
                }

                $schedule->fill($attributes);
                if ($schedule->isDirty()) {
                    $schedule->save();
                }

                return $schedule;
            });
        });
    }

    /**
     * Sinkronkan perubahan pada Schedule CMS yang terhubung dengan Invoice.
     * Menjaga tanggal, detail operasional, dan konsistensi jenis layanan Express.
     */
    public function syncFromSchedule(Schedule $schedule): ?Invoice
    {
        if (self::$isSyncing || ! Schema::hasTable('schedules') || ! Schema::hasColumn('schedules', 'invoice_id')) {
            return null;
        }

        if ($schedule->invoice_id === null) {
            return null;
        }

        return $this->runWithoutRecursion(function () use ($schedule): ?Invoice {
            return DB::transaction(function () use ($schedule): ?Invoice {
                /** @var Invoice|null $invoice */
                $invoice = Invoice::query()
                    ->with(['cabang', 'invoiceItems'])
                    ->lockForUpdate()
                    ->find($schedule->invoice_id);

                if (! $invoice instanceof Invoice) {
                    return null;
                }

                // Pastikan schedule yang terhubung ke invoice Draft/Dibatalkan tetap nonaktif
                if (! $invoice->canBeScheduled()) {
                    $targetSyncStatus = $invoice->isDraft()
                        ? Schedule::SYNC_STATUS_INVOICE_DRAFT
                        : Schedule::SYNC_STATUS_INVOICE_CANCELLED;

                    if ($schedule->is_active || $schedule->sync_status !== $targetSyncStatus) {
                        $schedule->forceFill([
                            'is_active' => false,
                            'sync_status' => $targetSyncStatus,
                        ])->saveQuietly();
                    }

                    return $invoice;
                }

                $invoiceUpdates = [];

                if ($schedule->start_date && $invoice->event_date?->toDateString() !== $schedule->start_date->toDateString()) {
                    $invoiceUpdates['event_date'] = $schedule->start_date->toDateString();
                }

                if ($schedule->end_date && $invoice->event_end_date?->toDateString() !== $schedule->end_date->toDateString()) {
                    $invoiceUpdates['event_end_date'] = $schedule->end_date->toDateString();
                }

                if (filled($schedule->title) && $invoice->event_name !== $schedule->title) {
                    $invoiceUpdates['event_name'] = $schedule->title;
                }

                if (filled($schedule->event_location) && $invoice->event_location !== $schedule->event_location) {
                    $invoiceUpdates['event_location'] = $schedule->event_location;
                }

                if (filled($schedule->person_in_charge) && $invoice->person_in_charge !== $schedule->person_in_charge) {
                    $invoiceUpdates['person_in_charge'] = $schedule->person_in_charge;
                }

                if (filled($schedule->client_name) && $invoice->client_name !== $schedule->client_name) {
                    $invoiceUpdates['client_name'] = $schedule->client_name;
                }

                // Jika invoice belum punya cabang_id namun schedule memilih jenis Express tertentu, selaraskan cabang_id invoice
                if (blank($invoice->cabang_id) && $schedule->isExpress() && filled($schedule->express_service_type)) {
                    $resolvedCabang = Schedule::resolveCabangForExpressType($schedule->express_service_type);
                    if ($resolvedCabang instanceof Cabang) {
                        $invoiceUpdates['cabang_id'] = $resolvedCabang->cabang_id;
                    }
                }

                if ($invoiceUpdates !== []) {
                    $invoice->fill($invoiceUpdates);
                    $invoice->save();
                    $invoice->refresh();
                    $invoice->load(['cabang', 'invoiceItems']);
                }

                // Pastikan snapshot komersial dan jenis layanan pada Schedule tetap identik dengan Invoice
                $canonical = $this->buildScheduleAttributesFromInvoice($invoice, $schedule);
                $schedule->fill([
                    'invoice_number' => $canonical['invoice_number'],
                    'cabang_id' => $canonical['cabang_id'],
                    'service_category' => $canonical['service_category'],
                    'express_service_type' => $canonical['express_service_type'],
                    'client_name' => $canonical['client_name'],
                    'event_location' => $canonical['event_location'],
                    'person_in_charge' => $canonical['person_in_charge'],
                    'is_active' => true,
                    'sync_status' => Schedule::SYNC_STATUS_SYNCED,
                ]);

                if ($schedule->isDirty()) {
                    $schedule->saveQuietly();
                }

                return $invoice;
            });
        });
    }

    /**
     * Tangani penghapusan Invoice secara aman:
     * - Jika schedule memiliki histori/aktivitas operasional, pertahankan datanya (nonaktifkan & putuskan FK).
     * - Jika tidak memiliki histori operasional, soft-delete secara aman setelah melepas invoice_id.
     */
    public function handleInvoiceDeleting(Invoice $invoice): void
    {
        if (! Schema::hasTable('schedules') || ! Schema::hasColumn('schedules', 'invoice_id')) {
            return;
        }

        $this->runWithoutRecursion(function () use ($invoice): void {
            DB::transaction(function () use ($invoice): void {
                $schedules = Schedule::withTrashed()
                    ->where('invoice_id', $invoice->id)
                    ->lockForUpdate()
                    ->get();

                $invoiceHasOperationalData = $invoice->sessionReports()->exists()
                    || $invoice->expressEventLink()->exists();

                foreach ($schedules as $schedule) {
                    $hasHistory = $invoiceHasOperationalData || $schedule->hasOperationalHistory();

                    $schedule->forceFill([
                        'invoice_id' => null,
                        'invoice_number' => $schedule->invoice_number ?: $invoice->invoice_number,
                        'is_active' => false,
                        'sync_status' => Schedule::SYNC_STATUS_INVOICE_DELETED,
                    ])->saveQuietly();

                    if (! $hasHistory && ! $schedule->trashed()) {
                        $schedule->delete();
                    }
                }
            });
        });
    }

    /**
     * Tangani penghapusan Schedule CMS agar tidak merusak Invoice maupun meninggalkan
     * constraint unique invoice_id pada record yang di-soft-delete.
     */
    public function handleScheduleDeleting(Schedule $schedule): void
    {
        if (self::$isSyncing || $schedule->isForceDeleting() || $schedule->invoice_id === null) {
            return;
        }

        $this->runWithoutRecursion(function () use ($schedule): void {
            $schedule->forceFill([
                'invoice_id' => null,
                'is_active' => false,
            ])->saveQuietly();
        });
    }

    /**
     * Validasi aturan konsistensi antara Schedule CMS dan Invoice (digunakan di form & backend).
     *
     * @param  array<string, mixed>  $data
     */
    public function assertValidSchedulePayload(array $data, ?Schedule $record = null): void
    {
        $category = $data['service_category'] ?? Schedule::CATEGORY_NON_EXPRESS;
        $expressType = $data['express_service_type'] ?? null;
        $invoiceId = isset($data['invoice_id']) && filled($data['invoice_id']) ? (int) $data['invoice_id'] : null;

        if ($category === Schedule::CATEGORY_EXPRESS) {
            if (blank($expressType) || ! array_key_exists((string) $expressType, Schedule::EXPRESS_SERVICE_OPTIONS)) {
                throw new RuntimeException('Jenis layanan Express wajib dipilih (Express Self Run, Express Sewa, atau Express Sharing Profit).');
            }
        }

        if ($invoiceId !== null) {
            /** @var Invoice|null $invoice */
            $invoice = Invoice::query()->with(['cabang', 'invoiceItems'])->find($invoiceId);

            if (! $invoice instanceof Invoice) {
                throw new RuntimeException('Invoice sumber tidak ditemukan.');
            }

            if (! $invoice->canBeScheduled()) {
                throw new RuntimeException('Invoice berstatus Draft atau Dibatalkan tidak dapat dihubungkan ke CMS Schedules.');
            }

            $duplicateExists = Schedule::query()
                ->where('invoice_id', $invoice->id)
                ->when($record !== null, fn ($q) => $q->where('id', '!=', $record->id))
                ->exists();

            if ($duplicateExists) {
                throw new RuntimeException("Invoice {$invoice->invoice_number} sudah memiliki jadwal CMS dan tidak boleh diduplikasi.");
            }

            if ($invoice->hasExplicitExpressBranch()) {
                $expectedType = $invoice->resolveExpressServiceType();
                if ($expectedType !== null && ($category !== Schedule::CATEGORY_EXPRESS || $expressType !== $expectedType)) {
                    $expectedLabel = Schedule::EXPRESS_SERVICE_OPTIONS[$expectedType] ?? $expectedType;
                    throw new RuntimeException("Jenis layanan pada Schedule harus sesuai dengan Cabang Layanan pada Invoice ({$expectedLabel}).");
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function applySyncedStateToSchedule(Invoice $invoice, Schedule $schedule, array $options): Schedule
    {
        $attributes = $this->buildScheduleAttributesFromInvoice($invoice, $schedule);
        $this->applyOptionalOverrides($invoice, $attributes, $options);

        if (isset($options['used']) && is_numeric($options['used'])) {
            $attributes['used'] = max(1, (int) $options['used']);
        }
        if (isset($options['capacity']) && is_numeric($options['capacity'])) {
            $attributes['capacity'] = max(1, (int) $options['capacity']);
        }
        if (array_key_exists('notes', $options) && filled($options['notes'])) {
            $attributes['notes'] = $options['notes'];
        }
        if (array_key_exists('agreed_revenue', $options) && $options['agreed_revenue'] !== null) {
            $attributes['agreed_revenue'] = max(0, (int) $options['agreed_revenue']);
        }
        if (array_key_exists('agreement_info', $options) && filled($options['agreement_info'])) {
            $attributes['agreement_info'] = $options['agreement_info'];
        }

        $attributes['is_active'] = true;
        $attributes['sync_status'] = Schedule::SYNC_STATUS_SYNCED;

        $schedule->fill($attributes)->save();

        return $schedule->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    private function applyOptionalOverrides(Invoice $invoice, array &$attributes, array $options): void
    {
        $requestedType = $options['express_service_type'] ?? null;
        if (filled($requestedType) && array_key_exists((string) $requestedType, Schedule::EXPRESS_SERVICE_OPTIONS)) {
            if ($invoice->hasExplicitExpressBranch()) {
                $expected = $invoice->resolveExpressServiceType();
                if ($expected !== null && $requestedType !== $expected) {
                    throw new RuntimeException('Jenis layanan pada Schedule harus mengikuti Cabang Layanan pada Invoice.');
                }
            }

            $attributes['service_category'] = Schedule::CATEGORY_EXPRESS;
            $attributes['express_service_type'] = $requestedType;

            if (blank($attributes['cabang_id'])) {
                $attributes['cabang_id'] = Schedule::resolveCabangForExpressType((string) $requestedType)?->cabang_id;
            }
        }

        if (array_key_exists('notes', $options) && filled($options['notes'])) {
            $attributes['notes'] = $options['notes'];
        }
        if (array_key_exists('agreed_revenue', $options) && $options['agreed_revenue'] !== null) {
            $attributes['agreed_revenue'] = max(0, (int) $options['agreed_revenue']);
        }
        if (array_key_exists('agreement_info', $options) && filled($options['agreement_info'])) {
            $attributes['agreement_info'] = $options['agreement_info'];
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function runWithoutRecursion(callable $callback): mixed
    {
        $previous = self::$isSyncing;
        self::$isSyncing = true;

        try {
            return $callback();
        } finally {
            self::$isSyncing = $previous;
        }
    }
}
