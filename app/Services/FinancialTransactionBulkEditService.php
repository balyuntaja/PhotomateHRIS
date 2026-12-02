<?php

namespace App\Services;

use App\Exceptions\BulkEditValidationException;
use App\Models\Cabang;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialBulkEditLog;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class FinancialTransactionBulkEditService
{
    public const CLEAR_CATEGORY = '__clear__';

    /**
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = [
        'account_id',
        'transaction_type',
        'parent_category_id',
        'category_id',
        'payment_status',
    ];

    /**
     * Kategori utama standar yang dikhususkan untuk beban operasional.
     *
     * @var array<int, string>
     */
    private const EXPENSE_ONLY_PARENT_NAMES = [
        'Box',
        'Transportasi',
        'Pengadaan Peralatan',
        'Gaji',
        'Persediaan',
        'Konsumsi',
        'Langganan',
        'Tenant/Sharprof',
        'RnD',
    ];

    public function assertAuthorized(?Karyawan $actor): Karyawan
    {
        if (! $actor instanceof Karyawan || ! Gate::forUser($actor)->allows('bulkUpdate', FinancialTransaction::class)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk melakukan Bulk Edit transaksi keuangan.');
        }

        return $actor;
    }

    /**
     * Normalisasi payload form agar hanya field yang dipilih yang ikut diubah.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     account_id: int|null,
     *     transaction_type: string|null,
     *     parent_category_id: int|null,
     *     category_id: int|null,
     *     category_mode: 'unchanged'|'clear'|'set',
     *     payment_status: string|null,
     *     changed_fields: array<int, string>
     * }
     */
    public function normalizeInput(array $input): array
    {
        $accountId = filled($input['account_id'] ?? null) ? (int) $input['account_id'] : null;
        $transactionType = filled($input['transaction_type'] ?? null) ? (string) $input['transaction_type'] : null;
        $parentCategoryId = filled($input['parent_category_id'] ?? null) ? (int) $input['parent_category_id'] : null;
        $paymentStatus = filled($input['payment_status'] ?? null) ? (string) $input['payment_status'] : null;

        $rawCategory = $input['category_id'] ?? null;
        $categoryMode = 'unchanged';
        $categoryId = null;

        if ($rawCategory === self::CLEAR_CATEGORY) {
            $categoryMode = 'clear';
        } elseif (filled($rawCategory)) {
            $categoryMode = 'set';
            $categoryId = (int) $rawCategory;
        }

        $changedFields = [];
        if ($accountId !== null) {
            $changedFields[] = 'account_id';
        }
        if ($transactionType !== null) {
            $changedFields[] = 'transaction_type';
        }
        if ($parentCategoryId !== null) {
            $changedFields[] = 'parent_category_id';
        }
        if ($categoryMode !== 'unchanged') {
            $changedFields[] = 'category_id';
        }
        if ($paymentStatus !== null) {
            $changedFields[] = 'payment_status';
        }

        return [
            'account_id' => $accountId,
            'transaction_type' => $transactionType,
            'parent_category_id' => $parentCategoryId,
            'category_id' => $categoryId,
            'category_mode' => $categoryMode,
            'payment_status' => $paymentStatus,
            'changed_fields' => $changedFields,
        ];
    }

    /**
     * Periksa apakah transaksi dapat diubah melalui Bulk Edit sesuai aturan integrasi sumber.
     */
    public function eligibilityError(FinancialTransaction $transaction): ?string
    {
        if ($transaction->trashed()) {
            return 'Transaksi berstatus terhapus dan harus dipulihkan terlebih dahulu.';
        }

        if ($transaction->is_manual) {
            return null;
        }

        return match ($transaction->source_type) {
            BoothHppAccountingService::SOURCE_TYPE => 'Transaksi berasal dari posting HPP Booth ke Akuntansi. Lakukan Reopen HPP dari modul Manajemen HPP agar jurnal tetap konsisten.',
            ExpressEventAccountingService::SOURCE_TYPE => 'Transaksi berasal dari posting HPP Event Express ke Jurnal Keuangan. Lakukan Reopen HPP dari modul Express Event.',
            SessionReportFinancialService::SOURCE => 'Transaksi berasal dari sinkronisasi otomatis Rekap Sesi. Gunakan Koreksi Audit Rekap Sesi agar pencatatan tetap konsisten.',
            SessionCompensationFinancialService::SOURCE => 'Transaksi berasal dari integrasi otomatis Ganti Rugi Sesi yang dikelola modul Rekap Sesi.',
            InvoiceFinancialService::SOURCE => 'Transaksi berasal dari integrasi otomatis pelunasan Invoice.',
            LuminashImportService::SOURCE => 'Transaksi berasal dari impor/rekap otomatis Luminash CSV sehingga klasifikasinya mengikuti sumber data.',
            default => "Transaksi berasal dari integrasi otomatis ({$transaction->source_type}) sehingga tidak dapat diubah klasifikasinya via Bulk Edit.",
        };
    }

    /**
     * Daftar opsi Kategori Utama yang aktif dan kompatibel dengan jenis transaksi jika dipilih.
     *
     * @return array<int, string>
     */
    public function parentCategoryOptions(?string $transactionType = null): array
    {
        return FinancialParentCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (FinancialParentCategory $parent): bool => $transactionType === null
                || $this->parentCategoryCompatibilityError($parent, $transactionType) === null)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Daftar opsi Subkategori yang sesuai dengan kategori utama dan jenis transaksi.
     *
     * @param  Collection<int, FinancialTransaction>  $selectedRecords
     * @return array<int|string, string>
     */
    public function subcategoryOptions(
        ?int $formParentCategoryId,
        ?string $formTransactionType,
        Collection $selectedRecords
    ): array {
        $effectiveParentId = $formParentCategoryId ?? $this->commonParentCategoryId($selectedRecords);

        if ($effectiveParentId === null) {
            return [];
        }

        $effectiveType = $formTransactionType ?? $this->commonTransactionType($selectedRecords);

        $query = FinancialCategory::query()
            ->where('is_active', true)
            ->where('parent_category_id', $effectiveParentId)
            ->orderBy('name');

        if ($effectiveType !== null) {
            $query->ofType($effectiveType);
        }

        $options = $query->pluck('name', 'id')->all();

        return [
            self::CLEAR_CATEGORY => 'Tanpa Subkategori (Kosongkan)',
            ...$options,
        ];
    }

    /**
     * @param  Collection<int, FinancialTransaction>  $selectedRecords
     */
    public function commonParentCategoryId(Collection $selectedRecords): ?int
    {
        if ($selectedRecords->isEmpty()) {
            return null;
        }

        $parentIds = $selectedRecords
            ->map(fn (FinancialTransaction $trx): ?int => $trx->parent_category_id ?? $trx->category?->parent_category_id)
            ->unique()
            ->values();

        if ($parentIds->count() === 1 && filled($parentIds->first())) {
            return (int) $parentIds->first();
        }

        return null;
    }

    /**
     * @param  Collection<int, FinancialTransaction>  $selectedRecords
     */
    public function commonTransactionType(Collection $selectedRecords): ?string
    {
        if ($selectedRecords->isEmpty()) {
            return null;
        }

        $types = $selectedRecords->pluck('transaction_type')->filter()->unique()->values();

        return $types->count() === 1 ? (string) $types->first() : null;
    }

    /**
     * Bangun ringkasan perubahan untuk dialog konfirmasi sebelum eksekusi.
     *
     * @param  Collection<int, FinancialTransaction>  $records
     * @param  array<string, mixed>  $input
     * @return array{
     *     selected_count: int,
     *     total_amount: int,
     *     changed_fields: array<int, string>,
     *     ineligible: array<int, array{id: int, label: string, reason: string}>,
     *     rows: array<int, array{key: string, label: string, changed: bool, before: string, after: string}>
     * }
     */
    public function buildSummary(Collection $records, array $input): array
    {
        $records->loadMissing(['account', 'parentCategory', 'category']);

        $normalized = $this->normalizeInput($input);

        $targetAccountName = $normalized['account_id']
            ? (FinancialAccount::query()->whereKey($normalized['account_id'])->value('name') ?? '-')
            : 'Tidak berubah';

        $targetTypeLabel = $normalized['transaction_type']
            ? (FinancialTransaction::TYPE_LABELS[$normalized['transaction_type']] ?? $normalized['transaction_type'])
            : 'Tidak berubah';

        $targetParentName = $normalized['parent_category_id']
            ? (FinancialParentCategory::query()->whereKey($normalized['parent_category_id'])->value('name') ?? '-')
            : 'Tidak berubah';

        $targetCategoryName = match ($normalized['category_mode']) {
            'clear' => 'Tanpa Subkategori (Kosongkan)',
            'set' => FinancialCategory::query()->whereKey($normalized['category_id'])->value('name') ?? '-',
            default => 'Tidak berubah',
        };

        $targetStatusLabel = $normalized['payment_status']
            ? (FinancialTransaction::PAYMENT_STATUS_LABELS[$normalized['payment_status']] ?? $normalized['payment_status'])
            : 'Tidak berubah';

        $ineligible = [];
        foreach ($records as $record) {
            $reason = $this->eligibilityError($record);
            if ($reason !== null) {
                $ineligible[] = [
                    'id' => (int) $record->id,
                    'label' => $this->recordLabel($record),
                    'reason' => $reason,
                ];
            }
        }

        $rows = [
            [
                'key' => 'account_id',
                'label' => 'Akun',
                'changed' => $normalized['account_id'] !== null,
                'before' => $this->summarizeCurrentValues($records->map(fn (FinancialTransaction $r): string => $r->account?->name ?? 'Tanpa Akun')),
                'after' => $targetAccountName,
            ],
            [
                'key' => 'transaction_type',
                'label' => 'Jenis Transaksi',
                'changed' => $normalized['transaction_type'] !== null,
                'before' => $this->summarizeCurrentValues($records->map(fn (FinancialTransaction $r): string => $r->type_label)),
                'after' => $targetTypeLabel,
            ],
            [
                'key' => 'parent_category_id',
                'label' => 'Kategori Utama',
                'changed' => $normalized['parent_category_id'] !== null,
                'before' => $this->summarizeCurrentValues($records->map(
                    fn (FinancialTransaction $r): string => $r->parentCategory?->name
                        ?? $r->category?->parentCategory?->name
                        ?? 'Belum dipetakan'
                )),
                'after' => $targetParentName,
            ],
            [
                'key' => 'category_id',
                'label' => 'Subkategori',
                'changed' => $normalized['category_mode'] !== 'unchanged',
                'before' => $this->summarizeCurrentValues($records->map(fn (FinancialTransaction $r): string => $r->category?->name ?? 'Tanpa Subkategori')),
                'after' => $targetCategoryName,
            ],
            [
                'key' => 'payment_status',
                'label' => 'Status Pembayaran',
                'changed' => $normalized['payment_status'] !== null,
                'before' => $this->summarizeCurrentValues($records->map(fn (FinancialTransaction $r): string => $r->payment_status_label)),
                'after' => $targetStatusLabel,
            ],
        ];

        return [
            'selected_count' => $records->count(),
            'total_amount' => (int) $records->sum('amount'),
            'changed_fields' => $normalized['changed_fields'],
            'ineligible' => $ineligible,
            'rows' => $rows,
        ];
    }

    /**
     * Validasi seluruh transaksi dan aturan kompatibilitas sebelum perubahan disimpan.
     *
     * @param  Collection<int, FinancialTransaction>  $records
     * @param  array<string, mixed>  $input
     * @return array{
     *     valid: bool,
     *     message: string|null,
     *     field: string|null,
     *     failures: array<int, array{id: int|string, label: string, reason: string}>,
     *     normalized: array<string, mixed>,
     *     targets: array{
     *         account: FinancialAccount|null,
     *         parentCategory: FinancialParentCategory|null,
     *         category: FinancialCategory|null,
     *         matchingCabangId: string|null
     *     }
     * }
     */
    public function validateBatch(
        Collection $records,
        array $input,
        ?Karyawan $actor = null,
        bool $checkAuth = true
    ): array {
        if ($checkAuth) {
            $this->assertAuthorized($actor);
        }

        $normalized = $this->normalizeInput($input);
        $targets = [
            'account' => null,
            'parentCategory' => null,
            'category' => null,
            'matchingCabangId' => null,
        ];

        if ($records->isEmpty()) {
            return [
                'valid' => false,
                'message' => 'Pilih minimal satu transaksi untuk diperbarui.',
                'field' => null,
                'failures' => [],
                'normalized' => $normalized,
                'targets' => $targets,
            ];
        }

        if ($normalized['changed_fields'] === []) {
            return [
                'valid' => false,
                'message' => 'Pilih minimal satu field yang akan diperbarui (Akun, Jenis Transaksi, Kategori Utama, Subkategori, atau Status Pembayaran).',
                'field' => 'account_id',
                'failures' => [],
                'normalized' => $normalized,
                'targets' => $targets,
            ];
        }

        if ($normalized['account_id'] !== null) {
            $account = FinancialAccount::query()->whereKey($normalized['account_id'])->where('is_active', true)->first();
            if (! $account) {
                return $this->invalidResult('Akun yang dipilih tidak valid atau sudah nonaktif.', 'account_id', [], $normalized, $targets);
            }
            $targets['account'] = $account;
            $targets['matchingCabangId'] = $this->resolveMatchingCabangId($account);
        }

        if ($normalized['transaction_type'] !== null && ! array_key_exists($normalized['transaction_type'], FinancialTransaction::TYPE_LABELS)) {
            return $this->invalidResult('Jenis transaksi yang dipilih tidak valid.', 'transaction_type', [], $normalized, $targets);
        }

        if ($normalized['payment_status'] !== null && ! array_key_exists($normalized['payment_status'], FinancialTransaction::PAYMENT_STATUS_LABELS)) {
            return $this->invalidResult('Status pembayaran yang dipilih tidak valid.', 'payment_status', [], $normalized, $targets);
        }

        if ($normalized['parent_category_id'] !== null) {
            $parentCategory = FinancialParentCategory::query()->whereKey($normalized['parent_category_id'])->where('is_active', true)->first();
            if (! $parentCategory) {
                return $this->invalidResult('Kategori utama yang dipilih tidak valid atau sudah nonaktif.', 'parent_category_id', [], $normalized, $targets);
            }
            $targets['parentCategory'] = $parentCategory;

            if ($normalized['transaction_type'] !== null) {
                $parentError = $this->parentCategoryCompatibilityError($parentCategory, $normalized['transaction_type']);
                if ($parentError !== null) {
                    return $this->invalidResult($parentError, 'parent_category_id', [], $normalized, $targets);
                }
            }
        }

        if ($normalized['category_mode'] === 'set') {
            $category = FinancialCategory::query()->whereKey($normalized['category_id'])->where('is_active', true)->first();
            if (! $category) {
                return $this->invalidResult('Subkategori yang dipilih tidak valid atau sudah nonaktif.', 'category_id', [], $normalized, $targets);
            }
            $targets['category'] = $category;

            if ($normalized['transaction_type'] !== null && $category->transaction_type !== $normalized['transaction_type']) {
                return $this->invalidResult(
                    "Subkategori '{$category->name}' ({$category->type_label}) tidak sesuai dengan jenis transaksi yang dipilih.",
                    'category_id',
                    [],
                    $normalized,
                    $targets
                );
            }

            if ($normalized['parent_category_id'] !== null && (int) $category->parent_category_id !== (int) $normalized['parent_category_id']) {
                return $this->invalidResult(
                    "Subkategori '{$category->name}' tidak termasuk dalam kategori utama yang dipilih.",
                    'category_id',
                    [],
                    $normalized,
                    $targets
                );
            }
        }

        $records->loadMissing(['account', 'parentCategory', 'category.parentCategory', 'cabang']);

        $failures = [];
        $firstField = null;

        foreach ($records as $trx) {
            $sourceError = $this->eligibilityError($trx);
            if ($sourceError !== null) {
                $failures[] = [
                    'id' => (int) $trx->id,
                    'label' => $this->recordLabel($trx),
                    'reason' => $sourceError,
                ];

                continue;
            }

            $effectiveType = $normalized['transaction_type'] ?? $trx->transaction_type;

            /** @var FinancialParentCategory|null $effectiveParent */
            $effectiveParent = $targets['parentCategory']
                ?? $trx->parentCategory
                ?? $trx->category?->parentCategory;

            $effectiveParentId = $effectiveParent?->id;

            if ($effectiveParent !== null) {
                $parentError = $this->parentCategoryCompatibilityError($effectiveParent, $effectiveType);
                if ($parentError !== null) {
                    $firstField ??= 'parent_category_id';
                    $failures[] = [
                        'id' => (int) $trx->id,
                        'label' => $this->recordLabel($trx),
                        'reason' => $parentError . ' Pilih Kategori Utama yang sesuai.',
                    ];

                    continue;
                }
            }

            if ($normalized['category_mode'] === 'set') {
                /** @var FinancialCategory $targetCategory */
                $targetCategory = $targets['category'];

                if ($targetCategory->transaction_type !== $effectiveType) {
                    $firstField ??= 'category_id';
                    $failures[] = [
                        'id' => (int) $trx->id,
                        'label' => $this->recordLabel($trx),
                        'reason' => "Subkategori '{$targetCategory->name}' ({$targetCategory->type_label}) tidak sesuai dengan jenis transaksi ({$trx->type_label}).",
                    ];

                    continue;
                }

                if ($normalized['parent_category_id'] === null && (int) $effectiveParentId !== (int) $targetCategory->parent_category_id) {
                    $firstField ??= 'parent_category_id';
                    $currentParentName = $effectiveParent?->name ?? 'Belum dipetakan';
                    $targetCatParentName = $targetCategory->parentCategory?->name ?? '-';

                    $failures[] = [
                        'id' => (int) $trx->id,
                        'label' => $this->recordLabel($trx),
                        'reason' => "Kategori utama transaksi ini adalah '{$currentParentName}', sedangkan subkategori '{$targetCategory->name}' berada di bawah '{$targetCatParentName}'. Pilih Kategori Utama terlebih dahulu.",
                    ];

                    continue;
                }
            } elseif ($normalized['category_mode'] === 'unchanged' && filled($trx->category_id)) {
                $existingCategory = $trx->category;

                if ($existingCategory && $existingCategory->transaction_type !== $effectiveType) {
                    $firstField ??= 'category_id';
                    $failures[] = [
                        'id' => (int) $trx->id,
                        'label' => $this->recordLabel($trx),
                        'reason' => "Subkategori lama '{$existingCategory->name}' ({$existingCategory->type_label}) tidak sesuai dengan jenis transaksi baru. Pilih subkategori yang valid atau pilih 'Tanpa Subkategori (Kosongkan)'.",
                    ];

                    continue;
                }

                if (
                    $normalized['parent_category_id'] !== null
                    && $existingCategory
                    && (int) $existingCategory->parent_category_id !== (int) $effectiveParentId
                ) {
                    $firstField ??= 'category_id';
                    $newParentName = $effectiveParent?->name ?? '-';
                    $failures[] = [
                        'id' => (int) $trx->id,
                        'label' => $this->recordLabel($trx),
                        'reason' => "Subkategori '{$existingCategory->name}' tidak sesuai dengan Kategori Utama baru ('{$newParentName}'). Pilih subkategori yang valid atau pilih 'Tanpa Subkategori (Kosongkan)'.",
                    ];

                    continue;
                }
            }
        }

        if ($failures !== []) {
            $summary = $this->formatFailuresSummary($failures);

            return [
                'valid' => false,
                'message' => $summary,
                'field' => $firstField,
                'failures' => $failures,
                'normalized' => $normalized,
                'targets' => $targets,
            ];
        }

        return [
            'valid' => true,
            'message' => null,
            'field' => null,
            'failures' => [],
            'normalized' => $normalized,
            'targets' => $targets,
        ];
    }

    /**
     * Eksekusi perubahan secara atomik di dalam transaksi database dan catat audit log.
     *
     * @param  Collection<int, FinancialTransaction>  $records
     * @param  array<string, mixed>  $input
     * @return array{
     *     updated_count: int,
     *     unchanged_count: int,
     *     selected_count: int,
     *     batch: FinancialBulkEditLog|null
     * }
     */
    public function apply(Collection $records, array $input, ?Karyawan $actor = null): array
    {
        $actor = $this->assertAuthorized($actor);

        $selectedIds = $records
            ->pluck('id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($selectedIds === []) {
            throw new BulkEditValidationException('Pilih minimal satu transaksi untuk diperbarui.');
        }

        return DB::transaction(function () use ($selectedIds, $input, $actor): array {
            $lockedRecords = FinancialTransaction::withTrashed()
                ->with(['account', 'parentCategory', 'category.parentCategory', 'cabang'])
                ->whereKey($selectedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedRecords->count() !== count($selectedIds)) {
                throw new BulkEditValidationException(
                    'Sebagian transaksi terpilih sudah tidak ditemukan. Muat ulang tabel lalu coba kembali.'
                );
            }

            $validation = $this->validateBatch($lockedRecords, $input, $actor, checkAuth: false);
            if (! $validation['valid']) {
                throw new BulkEditValidationException(
                    $validation['message'] ?? 'Validasi Bulk Edit gagal.',
                    $validation['failures'],
                    $validation['field']
                );
            }

            $normalized = $validation['normalized'];
            $targets = $validation['targets'];
            $changedFields = $normalized['changed_fields'];

            $updatedIds = [];
            $unchangedIds = [];
            $beforeData = [];
            $afterData = [];

            foreach ($lockedRecords as $trx) {
                $beforeRecordSnapshot = $this->snapshotRecord($trx, $changedFields);

                $updates = [];
                if ($normalized['account_id'] !== null) {
                    $updates['account_id'] = $normalized['account_id'];
                    if ($trx->cabang_id !== null) {
                        $updates['cabang_id'] = $targets['matchingCabangId'];
                    }
                }
                if ($normalized['transaction_type'] !== null) {
                    $updates['transaction_type'] = $normalized['transaction_type'];
                }
                if ($normalized['parent_category_id'] !== null) {
                    $updates['parent_category_id'] = $normalized['parent_category_id'];
                }
                if ($normalized['category_mode'] === 'clear') {
                    $updates['category_id'] = null;
                } elseif ($normalized['category_mode'] === 'set') {
                    $updates['category_id'] = $normalized['category_id'];
                    if ($targets['category'] && filled($targets['category']->parent_category_id)) {
                        $updates['parent_category_id'] = (int) $targets['category']->parent_category_id;
                    }
                }
                if ($normalized['payment_status'] !== null) {
                    $updates['payment_status'] = $normalized['payment_status'];
                }

                $trx->fill($updates);

                $dirtyColumns = array_keys($trx->getDirty());
                if ($dirtyColumns === []) {
                    $unchangedIds[] = (int) $trx->id;

                    continue;
                }

                $trx->setBulkEditAuditContext($actor->karyawan_id);

                try {
                    $trx->save();
                } finally {
                    $trx->clearBulkEditAuditContext();
                }

                $trx->load(['account', 'parentCategory', 'category']);

                $updatedIds[] = (int) $trx->id;
                $beforeData[(string) $trx->id] = $beforeRecordSnapshot;
                $afterData[(string) $trx->id] = $this->snapshotRecord($trx, $changedFields);
            }

            $batchLog = null;
            if ($updatedIds !== []) {
                $batchLog = FinancialBulkEditLog::create([
                    'batch_uuid' => (string) Str::uuid(),
                    'user_id' => $actor->karyawan_id,
                    'user_name' => $actor->nama_lengkap,
                    'transaction_count' => count($updatedIds),
                    'transaction_ids' => $updatedIds,
                    'changed_fields' => $changedFields,
                    'before_data' => $beforeData,
                    'after_data' => [
                        'requested' => array_intersect_key([
                            'account_id' => $normalized['account_id'],
                            'transaction_type' => $normalized['transaction_type'],
                            'parent_category_id' => $normalized['parent_category_id'],
                            'category_id' => $normalized['category_mode'] === 'clear' ? null : $normalized['category_id'],
                            'payment_status' => $normalized['payment_status'],
                        ], array_flip($changedFields)),
                        'records' => $afterData,
                    ],
                    'created_at' => now(),
                ]);
            }

            return [
                'updated_count' => count($updatedIds),
                'unchanged_count' => count($unchangedIds),
                'selected_count' => $lockedRecords->count(),
                'batch' => $batchLog,
            ];
        });
    }

    public function parentCategoryCompatibilityError(FinancialParentCategory $parent, string $transactionType): ?string
    {
        if ($parent->name === FinancialParentCategory::NAME_INCOME) {
            return $transactionType === FinancialTransaction::TYPE_EXPENSE
                ? "Kategori utama '{$parent->name}' hanya berlaku untuk transaksi Pemasukan."
                : null;
        }

        if ($transactionType === FinancialTransaction::TYPE_INCOME) {
            $hasExpenseSub = FinancialCategory::query()
                ->where('parent_category_id', $parent->id)
                ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
                ->exists();
            $hasIncomeSub = FinancialCategory::query()
                ->where('parent_category_id', $parent->id)
                ->where('transaction_type', FinancialCategory::TYPE_INCOME)
                ->exists();

            if (($hasExpenseSub && ! $hasIncomeSub) || in_array($parent->name, self::EXPENSE_ONLY_PARENT_NAMES, true)) {
                return "Kategori utama '{$parent->name}' adalah kategori Pengeluaran dan tidak sesuai untuk Pemasukan.";
            }
        }

        if ($transactionType === FinancialTransaction::TYPE_EXPENSE) {
            $hasExpenseSub = FinancialCategory::query()
                ->where('parent_category_id', $parent->id)
                ->where('transaction_type', FinancialCategory::TYPE_EXPENSE)
                ->exists();
            $hasIncomeSub = FinancialCategory::query()
                ->where('parent_category_id', $parent->id)
                ->where('transaction_type', FinancialCategory::TYPE_INCOME)
                ->exists();

            if ($hasIncomeSub && ! $hasExpenseSub) {
                return "Kategori utama '{$parent->name}' adalah kategori Pemasukan dan tidak sesuai untuk Pengeluaran.";
            }
        }

        return null;
    }

    /**
     * Cocokkan cabang_id saat akun diubah pada transaksi historis yang masih menyimpan cabang_id.
     */
    protected function resolveMatchingCabangId(FinancialAccount $account): ?string
    {
        $nameLower = strtolower(trim($account->name));

        if (str_contains($nameLower, 'express')) {
            return Cabang::query()->where('nama_cabang', 'Photomate Express')->value('cabang_id')
                ?? Cabang::query()->where('nama_cabang', 'like', '%Express%')->value('cabang_id');
        }

        if (str_contains($nameLower, 'janus')) {
            return Cabang::query()->where('nama_cabang', 'Newspaper Janus')->value('cabang_id')
                ?? Cabang::query()->where('nama_cabang', 'like', '%Janus%')->value('cabang_id');
        }

        if (str_contains($nameLower, 'golio')) {
            return Cabang::query()->where('nama_cabang', 'Golio')->value('cabang_id')
                ?? Cabang::query()->where('nama_cabang', 'like', '%Golio%')->value('cabang_id');
        }

        return null;
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    protected function snapshotRecord(FinancialTransaction $trx, array $fields): array
    {
        $snapshot = [];

        foreach ($fields as $field) {
            $snapshot[$field] = match ($field) {
                'account_id' => $trx->account_id ? (int) $trx->account_id : null,
                'transaction_type' => $trx->transaction_type,
                'parent_category_id' => $trx->parent_category_id ? (int) $trx->parent_category_id : null,
                'category_id' => $trx->category_id ? (int) $trx->category_id : null,
                'payment_status' => $trx->payment_status,
                default => $trx->getAttribute($field),
            };
        }

        return $snapshot;
    }

    /**
     * @param  Collection<int, string>  $values
     */
    protected function summarizeCurrentValues(Collection $values): string
    {
        $unique = $values->map(fn ($v): string => trim((string) $v) ?: '-')->unique()->values();

        if ($unique->isEmpty()) {
            return '-';
        }

        if ($unique->count() === 1) {
            return (string) $unique->first();
        }

        if ($unique->count() <= 3) {
            return 'Beragam (' . $unique->implode(', ') . ')';
        }

        return 'Beragam (' . $unique->take(2)->implode(', ') . ', +' . ($unique->count() - 2) . ' lainnya)';
    }

    protected function recordLabel(FinancialTransaction $trx): string
    {
        $date = $trx->transaction_date?->format('d M Y') ?? '-';
        $desc = filled($trx->description) ? Str::limit((string) $trx->description, 35) : ($trx->category_label ?: 'Transaksi');

        return "#{$trx->id} ({$date} · {$desc})";
    }

    /**
     * @param  array<int, array{id: int|string, label: string, reason: string}>  $failures
     * @param  array<string, mixed>  $normalized
     * @param  array{account: FinancialAccount|null, parentCategory: FinancialParentCategory|null, category: FinancialCategory|null, matchingCabangId: string|null}  $targets
     * @return array<string, mixed>
     */
    protected function invalidResult(
        string $message,
        ?string $field,
        array $failures,
        array $normalized,
        array $targets
    ): array {
        return [
            'valid' => false,
            'message' => $message,
            'field' => $field,
            'failures' => $failures,
            'normalized' => $normalized,
            'targets' => $targets,
        ];
    }

    /**
     * @param  array<int, array{id: int|string, label: string, reason: string}>  $failures
     */
    protected function formatFailuresSummary(array $failures): string
    {
        $lines = array_map(
            fn (array $failure): string => "• {$failure['label']}: {$failure['reason']}",
            array_slice($failures, 0, 5)
        );

        if (count($failures) > 5) {
            $remaining = count($failures) - 5;
            $lines[] = "• ...dan {$remaining} transaksi lainnya tidak memenuhi ketentuan.";
        }

        return "Perubahan dibatalkan (tidak ada transaksi yang diubah):\n" . implode("\n", $lines);
    }
}
