<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\InventoryTransaction;
use App\Utils\InventoryAccess;
use App\Utils\InventoryBranches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Daftarkan satu master barang ke satu cabang Inventory saja.
     * Baris stok cabang lain tidak dibuat.
     */
    public function registerBranchStock(
        InventoryItem $item,
        ?string $cabangId,
        int $initialStock = 0,
        ?int $minStock = null,
    ): InventoryStock {
        InventoryAccess::authorize();

        $cabangId = InventoryBranches::normalizeCabangIdForWrite($cabangId);

        $validated = Validator::make(
            [
                'cabang_id' => $cabangId,
                'stok_awal' => $initialStock,
                'min_stok' => $minStock ?? (int) $item->min_stok_default,
            ],
            [
                'cabang_id' => [
                    'required',
                    'string',
                    'max:5',
                    Rule::exists('cabang', 'cabang_id')->whereNull('deleted_at'),
                    Rule::in(array_values(InventoryBranches::canonicalIds())),
                ],
                'stok_awal' => ['required', 'integer', 'min:0'],
                'min_stok' => ['required', 'integer', 'min:0'],
            ],
            [
                'cabang_id.required' => 'Cabang tujuan wajib dipilih.',
                'cabang_id.exists' => 'Cabang tidak ditemukan.',
                'cabang_id.in' => 'Cabang bukan bagian dari Inventory (Express, Golio, Newspaper Janus).',
                'stok_awal.required' => 'Stok awal wajib diisi.',
                'stok_awal.integer' => 'Stok awal harus berupa bilangan bulat.',
                'stok_awal.min' => 'Stok awal tidak boleh negatif.',
                'min_stok.required' => 'Batas minimum stok wajib diisi.',
                'min_stok.integer' => 'Batas minimum stok harus berupa bilangan bulat.',
                'min_stok.min' => 'Batas minimum stok tidak boleh negatif.',
            ],
        )->validate();

        $branchId = (string) $validated['cabang_id'];
        $group = InventoryBranches::readGroups()[InventoryBranches::canonicalKeyForCabangId($branchId)] ?? null;
        $memberIds = $group['members'] ?? [$branchId];

        try {
            return DB::transaction(function () use ($item, $branchId, $validated, $memberIds): InventoryStock {
                InventoryItem::query()
                    ->whereKey($item->getKey())
                    ->lockForUpdate()
                    ->first();

                if (InventoryStock::query()
                    ->where('inventory_item_id', $item->id)
                    ->whereIn('cabang_id', $memberIds)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'cabang_id' => 'Barang ini sudah terdaftar pada cabang '
                            .InventoryBranches::labelForCabangId($branchId)
                            .'. Setiap barang hanya boleh memiliki satu data stok per cabang.',
                    ]);
                }

                $stock = InventoryStock::create([
                    'inventory_item_id' => $item->id,
                    'cabang_id' => $branchId,
                    'jumlah' => (int) $validated['stok_awal'],
                    'min_stok' => (int) $validated['min_stok'],
                    'last_transaction_at' => (int) $validated['stok_awal'] > 0 ? now() : null,
                ]);

                if ((int) $validated['stok_awal'] > 0) {
                    InventoryTransaction::create([
                        'nomor_transaksi' => $this->generateTransactionNumber(),
                        'tanggal_transaksi' => now()->toDateString(),
                        'jenis_transaksi' => InventoryTransaction::TYPE_IN,
                        'inventory_item_id' => $item->id,
                        'cabang_id' => $branchId,
                        'jumlah' => (int) $validated['stok_awal'],
                        'stok_sebelum' => 0,
                        'stok_sesudah' => (int) $validated['stok_awal'],
                        'alasan' => 'Stok awal pendaftaran cabang',
                        'user_id' => auth()->id(),
                        'user_name' => auth()->user()?->nama_lengkap,
                    ]);
                }

                return $stock;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'cabang_id' => 'Barang ini sudah terdaftar pada cabang yang dipilih.',
            ]);
        }
    }

    /**
     * Opsi cabang yang belum memiliki data stok untuk barang ini.
     *
     * @return array<string, string>
     */
    public function availableBranchOptions(InventoryItem $item): array
    {
        InventoryAccess::authorize();

        $registered = InventoryStock::query()
            ->where('inventory_item_id', $item->id)
            ->pluck('cabang_id')
            ->map(fn ($cabangId): string => (string) $cabangId)
            ->flip();

        $options = [];

        foreach (InventoryBranches::readGroups() as $group) {
            foreach ($group['members'] as $memberId) {
                if ($registered->has($memberId)) {
                    continue 2;
                }
            }

            $options[$group['cabang_id']] = InventoryBranches::labelForCabangId($group['cabang_id']);
        }

        return $options;
    }

    public function updateMinStock(InventoryStock $stock, int $minStock): InventoryStock
    {
        InventoryAccess::authorize();

        $validated = Validator::make(
            ['min_stok' => $minStock],
            ['min_stok' => ['required', 'integer', 'min:0']],
            ['min_stok.min' => 'Batas minimum stok tidak boleh negatif.'],
        )->validate();

        $cabangId = InventoryBranches::normalizeCabangIdForWrite($stock->cabang_id)
            ?? (string) $stock->cabang_id;

        $this->insertStockIfMissing(
            (int) $stock->inventory_item_id,
            $cabangId,
            (int) $stock->min_stok,
        );

        $target = InventoryStock::query()
            ->where('inventory_item_id', $stock->inventory_item_id)
            ->where('cabang_id', $cabangId)
            ->firstOrFail();

        $target->update(['min_stok' => $validated['min_stok']]);

        return $target->refresh();
    }

    /**
     * Query stok Inventory yang sudah digabungkan per cabang utama.
     * Satu baris per barang per cabang (Express/Golio/Newspaper Janus).
     */
    public function stockQuery(?string $cabangId = null): Builder
    {
        InventoryAccess::authorize();

        return $this->buildStockQuery($cabangId);
    }

    public function createItem(array $data): InventoryItem
    {
        InventoryAccess::authorize();

        $cabangId = $data['cabang_id'] ?? null;
        $stokAwal = (int) ($data['stok_awal'] ?? 0);

        $itemData = collect($data)
            ->only([
                'kode_barang',
                'nama_barang',
                'kategori',
                'satuan',
                'min_stok_default',
                'is_active',
            ])
            ->all();

        $validated = Validator::make(
            $itemData,
            [
                'nama_barang' => ['required', 'string', 'max:150'],
                'kategori' => ['nullable', 'string', 'max:100'],
                'satuan' => ['required', 'string', Rule::in(array_keys(InventoryItem::SATUAN_OPTIONS))],
                'min_stok_default' => ['required', 'integer', 'min:0'],
                'is_active' => ['boolean'],
            ],
            [
                'nama_barang.required' => 'Nama barang wajib diisi.',
                'nama_barang.max' => 'Nama barang maksimal 150 karakter.',
                'satuan.required' => 'Satuan wajib dipilih.',
                'satuan.in' => 'Satuan tidak valid.',
                'min_stok_default.required' => 'Batas minimum stok wajib diisi.',
                'min_stok_default.min' => 'Batas minimum stok tidak boleh negatif.',
            ],
        )->validate();

        if (filled($itemData['kode_barang'] ?? null)) {
            $validated['kode_barang'] = (string) $itemData['kode_barang'];
        }

        $validated['is_active'] = (bool) ($validated['is_active'] ?? true);

        return DB::transaction(function () use ($validated, $cabangId, $stokAwal): InventoryItem {
            $item = InventoryItem::create($validated);

            $this->registerBranchStock(
                $item,
                is_string($cabangId) ? $cabangId : null,
                $stokAwal,
                (int) $item->min_stok_default,
            );

            return $item->refresh();
        });
    }

    public function updateItem(InventoryItem $item, array $data): InventoryItem
    {
        InventoryAccess::authorize();

        $itemData = collect($data)
            ->only([
                'nama_barang',
                'kategori',
                'satuan',
                'min_stok_default',
                'is_active',
            ])
            ->all();

        $validated = Validator::make(
            $itemData,
            [
                'nama_barang' => ['required', 'string', 'max:150'],
                'kategori' => ['nullable', 'string', 'max:100'],
                'satuan' => ['required', 'string', Rule::in(array_keys(InventoryItem::SATUAN_OPTIONS))],
                'min_stok_default' => ['required', 'integer', 'min:0'],
                'is_active' => ['boolean'],
            ],
            [
                'nama_barang.required' => 'Nama barang wajib diisi.',
                'nama_barang.max' => 'Nama barang maksimal 150 karakter.',
                'satuan.required' => 'Satuan wajib dipilih.',
                'satuan.in' => 'Satuan tidak valid.',
                'min_stok_default.required' => 'Batas minimum stok wajib diisi.',
                'min_stok_default.min' => 'Batas minimum stok tidak boleh negatif.',
            ],
        )->validate();

        $item->update([
            'nama_barang' => trim((string) $validated['nama_barang']),
            'kategori' => filled($validated['kategori'] ?? null) ? trim((string) $validated['kategori']) : null,
            'satuan' => (string) $validated['satuan'],
            'min_stok_default' => (int) $validated['min_stok_default'],
            'is_active' => (bool) ($validated['is_active'] ?? $item->is_active),
        ]);

        return $item->refresh();
    }

    public function record(array $data): InventoryTransaction
    {
        InventoryAccess::authorize();

        $data['cabang_id'] = InventoryBranches::normalizeCabangIdForWrite($data['cabang_id'] ?? null);

        $validated = $this->validateTransaction($data);
        $idempotencyKey = filled($validated['idempotency_key'] ?? null)
            ? (string) $validated['idempotency_key']
            : null;

        if ($idempotencyKey !== null) {
            $existing = InventoryTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $this->resolveIdempotentRetry($existing, $validated);
            }
        }

        try {
            return DB::transaction(fn (): InventoryTransaction => $this->persistTransaction($validated, $idempotencyKey));
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = InventoryTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    return $this->resolveIdempotentRetry($existing, $validated);
                }
            }

            throw $exception;
        }
    }

    public function updateTransaction(InventoryTransaction $transaction, array $data): InventoryTransaction
    {
        InventoryAccess::authorize();

        $data['cabang_id'] = InventoryBranches::normalizeCabangIdForWrite($data['cabang_id'] ?? null);

        $validated = $this->validateTransaction($data);

        return DB::transaction(function () use ($transaction, $validated): InventoryTransaction {
            $lockedTx = InventoryTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->getKey());

            if ($lockedTx->isAutomaticSessionReport()) {
                throw ValidationException::withMessages([
                    'jenis_transaksi' => 'Transaksi stok otomatis dari Rekap Sesi tidak dapat diedit secara langsung. Lakukan koreksi melalui sumber Rekap Sesi atau buat transaksi penyesuaian.',
                ]);
            }

            $oldItemId = (int) $lockedTx->inventory_item_id;
            $oldCanonicalCabangId = InventoryBranches::normalizeCabangIdForWrite((string) $lockedTx->cabang_id)
                ?? (string) $lockedTx->cabang_id;

            $newItemId = (int) $validated['inventory_item_id'];
            $newCanonicalCabangId = (string) $validated['cabang_id'];
            $sameBucket = ($oldItemId === $newItemId) && ($oldCanonicalCabangId === $newCanonicalCabangId);

            // Kunci master barang secara terurut untuk mencegah deadlock.
            $itemIdsToLock = array_values(array_unique([$oldItemId, $newItemId]));
            sort($itemIdsToLock);

            $lockedItems = InventoryItem::query()
                ->whereIn('id', $itemIdsToLock)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $oldItem = $lockedItems->get($oldItemId);
            $newItem = $lockedItems->get($newItemId);

            if (! $newItem) {
                throw ValidationException::withMessages([
                    'inventory_item_id' => 'Barang tidak ditemukan.',
                ]);
            }

            if ($oldItemId !== $newItemId && ! $newItem->is_active) {
                throw ValidationException::withMessages([
                    'inventory_item_id' => 'Barang sudah nonaktif dan tidak dapat dipilih.',
                ]);
            }

            $this->insertStockIfMissing(
                $newItemId,
                $newCanonicalCabangId,
                (int) $newItem->min_stok_default,
            );

            $buckets = $sameBucket
                ? [[$oldItemId, $oldCanonicalCabangId]]
                : collect([
                    [$oldItemId, $oldCanonicalCabangId],
                    [$newItemId, $newCanonicalCabangId],
                ])
                    ->sortBy(fn (array $pair): string => sprintf('%010d-%s', $pair[0], $pair[1]))
                    ->values()
                    ->all();

            $lockedStocks = [];
            $lockedTransactions = [];

            foreach ($buckets as [$bucketItemId, $bucketCabangId]) {
                $bucketKey = $bucketItemId.':'.$bucketCabangId;
                $lockedStocks[$bucketKey] = $this->lockBranchStocks($bucketItemId, $bucketCabangId);
                $lockedTransactions[$bucketKey] = $this->lockBucketTransactions($bucketItemId, $bucketCabangId);
            }

            $oldKey = $oldItemId.':'.$oldCanonicalCabangId;
            $newKey = $newItemId.':'.$newCanonicalCabangId;

            $oldTxsBefore = $lockedTransactions[$oldKey];
            $oldStockBeforeSum = (int) $lockedStocks[$oldKey]->sum(fn (InventoryStock $stock): int => (int) $stock->jumlah);
            $oldBaseStock = $oldTxsBefore->isEmpty()
                ? $oldStockBeforeSum
                : (int) $oldTxsBefore->first()->stok_sebelum;

            $newBaseStock = $oldBaseStock;
            if (! $sameBucket) {
                $newTxsBefore = $lockedTransactions[$newKey];
                $newStockBeforeSum = (int) $lockedStocks[$newKey]->sum(fn (InventoryStock $stock): int => (int) $stock->jumlah);
                $newBaseStock = $newTxsBefore->isEmpty()
                    ? $newStockBeforeSum
                    : (int) $newTxsBefore->first()->stok_sebelum;
            }

            $newType = (string) $validated['jenis_transaksi'];
            $lockedTx->inventory_item_id = $newItemId;
            $lockedTx->cabang_id = $newCanonicalCabangId;
            $lockedTx->tanggal_transaksi = $validated['tanggal_transaksi'];
            $lockedTx->jenis_transaksi = $newType;
            $lockedTx->alasan = filled($validated['alasan'] ?? null)
                ? trim((string) $validated['alasan'])
                : null;

            if (in_array($newType, [InventoryTransaction::TYPE_IN, InventoryTransaction::TYPE_OUT], true)) {
                $lockedTx->jumlah = (int) $validated['jumlah'];
            }

            $adjustmentOverrides = $newType === InventoryTransaction::TYPE_ADJUSTMENT
                ? [(int) $lockedTx->id => (int) $validated['stok_aktual']]
                : [];

            if ($sameBucket) {
                $reordered = $oldTxsBefore
                    ->map(fn (InventoryTransaction $itemTx): InventoryTransaction => $itemTx->id === $lockedTx->id ? $lockedTx : $itemTx)
                    ->values();

                $this->recalculateBucket(
                    item: $newItem,
                    canonicalCabangId: $newCanonicalCabangId,
                    transactions: $reordered,
                    baseStock: $oldBaseStock,
                    stocks: $lockedStocks[$oldKey],
                    adjustmentTargetOverrides: $adjustmentOverrides,
                    editedAdjustmentId: $newType === InventoryTransaction::TYPE_ADJUSTMENT ? (int) $lockedTx->id : null,
                );
            } else {
                $oldRemaining = $oldTxsBefore
                    ->reject(fn (InventoryTransaction $itemTx): bool => $itemTx->id === $lockedTx->id)
                    ->values();

                $newMerged = $lockedTransactions[$newKey]
                    ->push($lockedTx)
                    ->sortBy('id')
                    ->values();

                if ($oldItem) {
                    $this->recalculateBucket(
                        item: $oldItem,
                        canonicalCabangId: $oldCanonicalCabangId,
                        transactions: $oldRemaining,
                        baseStock: $oldBaseStock,
                        stocks: $lockedStocks[$oldKey],
                    );
                }

                $this->recalculateBucket(
                    item: $newItem,
                    canonicalCabangId: $newCanonicalCabangId,
                    transactions: $newMerged,
                    baseStock: $newBaseStock,
                    stocks: $lockedStocks[$newKey],
                    adjustmentTargetOverrides: $adjustmentOverrides,
                    editedAdjustmentId: $newType === InventoryTransaction::TYPE_ADJUSTMENT ? (int) $lockedTx->id : null,
                );
            }

            return $lockedTx->refresh();
        });
    }

    public function deleteTransaction(InventoryTransaction $transaction): void
    {
        InventoryAccess::authorize();

        DB::transaction(function () use ($transaction): void {
            $lockedTx = InventoryTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->getKey());

            if ($lockedTx->isAutomaticSessionReport()) {
                throw ValidationException::withMessages([
                    'transaksi' => 'Transaksi stok otomatis dari Rekap Sesi tidak dapat dihapus. Lakukan pembatalan atau koreksi melalui sumber Rekap Sesi.',
                ]);
            }

            $itemId = (int) $lockedTx->inventory_item_id;
            $canonicalCabangId = InventoryBranches::normalizeCabangIdForWrite((string) $lockedTx->cabang_id)
                ?? (string) $lockedTx->cabang_id;

            $item = InventoryItem::query()
                ->whereKey($itemId)
                ->lockForUpdate()
                ->firstOrFail();

            $stocks = $this->lockBranchStocks($itemId, $canonicalCabangId);
            $transactions = $this->lockBucketTransactions($itemId, $canonicalCabangId);

            $currentSum = (int) $stocks->sum(fn (InventoryStock $stock): int => (int) $stock->jumlah);
            $baseStock = $transactions->isEmpty()
                ? $currentSum
                : (int) $transactions->first()->stok_sebelum;

            $remaining = $transactions
                ->reject(fn (InventoryTransaction $itemTx): bool => $itemTx->id === $lockedTx->id)
                ->values();

            $lockedTx->delete();

            $this->recalculateBucket(
                item: $item,
                canonicalCabangId: $canonicalCabangId,
                transactions: $remaining,
                baseStock: $baseStock,
                stocks: $stocks,
            );
        });
    }

    public function summary(?string $cabangId = null): array
    {
        InventoryAccess::authorize();

        $branchId = InventoryBranches::filterCanonicalId($cabangId);

        $stockQuery = $this->buildStockQuery($branchId)
            ->whereHas('item', fn (Builder $query): Builder => $query->active());

        $stockByUnit = (clone $stockQuery)
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_stocks.inventory_item_id')
            ->where('inventory_items.is_active', true)
            ->selectRaw('inventory_items.satuan as satuan, sum(inventory_stocks.jumlah) as total')
            ->groupBy('inventory_items.satuan')
            ->orderBy('inventory_items.satuan')
            ->get()
            ->mapWithKeys(fn (InventoryStock $row): array => [
                (string) $row->satuan => (int) $row->total,
            ])
            ->filter(fn (int $total): bool => $total > 0)
            ->all();

        $totalStock = (int) array_sum($stockByUnit);

        // Stok menipis dihitung dari lokasi stok barang-cabang, bukan dari
        // jumlah master barang. Baris dengan stok 0 tidak termasuk menipis.
        $lowStock = (clone $stockQuery)
            ->where('jumlah', '>', 0)
            ->whereColumn('jumlah', '<=', 'min_stok')
            ->count();

        // Stok habis hanya menghitung baris stok yang benar-benar terdaftar.
        // Barang yang belum didaftarkan pada cabang tidak dihitung.
        $outOfStock = (clone $stockQuery)
            ->where('jumlah', '<=', 0)
            ->count();

        $totalItems = $branchId !== null
            ? (clone $stockQuery)->distinct()->count('inventory_item_id')
            : InventoryItem::query()->active()->count();

        return [
            'total_items' => $totalItems,
            'active_master_items' => InventoryItem::query()->active()->count(),
            'total_stock' => $totalStock,
            'stock_by_unit' => $stockByUnit,
            'low_stock' => $lowStock,
            'out_of_stock' => $outOfStock,
            'cabang_id' => $branchId,
        ];
    }

    public function attentionQuery(?string $cabangId = null): Builder
    {
        InventoryAccess::authorize();

        return $this->buildStockQuery($cabangId)
            ->with(['item', 'cabang'])
            ->whereHas('item', fn (Builder $query): Builder => $query->active())
            ->where(function (Builder $query): void {
                $query->where('jumlah', '<=', 0)
                    ->orWhere(function (Builder $query): void {
                        $query->where('jumlah', '>', 0)
                            ->whereColumn('jumlah', '<=', 'min_stok');
                    });
            })
            ->orderByRaw('case when jumlah <= 0 then 0 else 1 end')
            ->orderBy('jumlah')
            ->orderBy('cabang_id');
    }

    public function stockSnapshot(?int $itemId, ?string $cabangId): ?array
    {
        InventoryAccess::authorize();

        if (blank($itemId) || blank($cabangId)) {
            return null;
        }

        $stock = $this->buildStockQuery($cabangId)
            ->with('item')
            ->where('inventory_item_id', $itemId)
            ->first();

        if (! $stock) {
            return null;
        }

        return [
            'jumlah' => (int) $stock->jumlah,
            'min_stok' => (int) $stock->min_stok,
            'satuan' => $stock->item?->satuan ?? '',
            'status' => $stock->status_label,
            'status_color' => $stock->status_color,
        ];
    }

    private function buildStockQuery(?string $cabangId = null): Builder
    {
        $groups = InventoryBranches::readGroups();

        if ($groups === []) {
            return InventoryStock::query()->whereRaw('1 = 0');
        }

        $caseParts = [];
        $caseBindings = [];
        $minimumParts = [];
        $minimumBindings = [];
        $memberIds = [];

        foreach ($groups as $group) {
            $members = $group['members'];
            $canonicalId = $group['cabang_id'];

            $memberIds = array_merge($memberIds, $members);

            $placeholders = implode(', ', array_fill(0, count($members), '?'));

            $caseParts[] = "when cabang_id in ({$placeholders}) then ?";

            foreach ($members as $memberId) {
                $caseBindings[] = $memberId;
            }

            $caseBindings[] = $canonicalId;

            $minimumParts[] = 'when cabang_id = ? then min_stok';
            $minimumBindings[] = $canonicalId;
        }

        $caseSql = 'case '.implode(' ', $caseParts).' else cabang_id end';
        $minimumSql = 'coalesce(max(case '.implode(' ', $minimumParts).' end), max(min_stok), 0)';

        $memberIds = array_values(array_unique($memberIds));

        // Kunci kelompok dihitung di derived table agar GROUP BY memakai
        // kolom biasa. MySQL dengan ONLY_FULL_GROUP_BY tidak mengenali
        // ekspresi CASE yang sama di SELECT dan GROUP BY.
        $sourceQuery = DB::table('inventory_stocks')
            ->selectRaw(
                "id, inventory_item_id, ({$caseSql}) as cabang_id, jumlah, min_stok, last_transaction_at, created_at, updated_at",
                $caseBindings,
            )
            ->whereIn('cabang_id', $memberIds);

        $subQuery = DB::table($sourceQuery, 'inventory_stock_source')
            ->selectRaw(
                "min(id) as id, inventory_item_id, cabang_id, sum(jumlah) as jumlah, {$minimumSql} as min_stok, max(last_transaction_at) as last_transaction_at, min(created_at) as created_at, max(updated_at) as updated_at",
                $minimumBindings,
            )
            ->groupBy('inventory_item_id', 'cabang_id');

        $query = InventoryStock::query()
            ->fromSub($subQuery, 'inventory_stocks')
            ->with(['item', 'cabang']);

        if (filled($cabangId)) {
            $query->where('cabang_id', InventoryBranches::filterCanonicalId($cabangId));
        }

        return $query;
    }

    private function insertStockIfMissing(int $itemId, string $branchId, int $defaultMinStock): int
    {
        return InventoryStock::query()->insertOrIgnore([
            'inventory_item_id' => $itemId,
            'cabang_id' => $branchId,
            'jumlah' => 0,
            'min_stok' => $defaultMinStock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function validateTransaction(array $data): array
    {
        return Validator::make(
            $data,
            [
                'jenis_transaksi' => ['required', Rule::in(array_keys(InventoryTransaction::TYPE_LABELS))],
                'tanggal_transaksi' => ['required', 'date'],
                'inventory_item_id' => [
                    'required',
                    'integer',
                    Rule::exists('inventory_items', 'id'),
                ],
                'cabang_id' => [
                    'required',
                    'string',
                    'max:5',
                    Rule::exists('cabang', 'cabang_id')->whereNull('deleted_at'),
                    Rule::in(array_values(InventoryBranches::canonicalIds())),
                ],
                'jumlah' => ['nullable', 'integer', 'min:1', 'required_if:jenis_transaksi,masuk,keluar'],
                'stok_aktual' => ['nullable', 'integer', 'min:0', 'required_if:jenis_transaksi,penyesuaian'],
                'alasan' => ['nullable', 'string', 'max:500', 'required_if:jenis_transaksi,penyesuaian'],
                'idempotency_key' => ['nullable', 'string', 'max:64'],
            ],
            [
                'jenis_transaksi.required' => 'Jenis transaksi wajib dipilih.',
                'jenis_transaksi.in' => 'Jenis transaksi tidak valid.',
                'tanggal_transaksi.required' => 'Tanggal transaksi wajib diisi.',
                'tanggal_transaksi.date' => 'Tanggal transaksi tidak valid.',
                'inventory_item_id.required' => 'Barang wajib dipilih.',
                'inventory_item_id.exists' => 'Barang tidak ditemukan.',
                'cabang_id.required' => 'Cabang wajib dipilih.',
                'cabang_id.exists' => 'Cabang tidak ditemukan.',
                'cabang_id.in' => 'Cabang bukan bagian dari Inventory (Express, Golio, Newspaper Janus).',
                'jumlah.required_if' => 'Jumlah transaksi wajib diisi.',
                'jumlah.integer' => 'Jumlah transaksi harus berupa bilangan bulat.',
                'jumlah.min' => 'Jumlah transaksi harus lebih dari nol.',
                'stok_aktual.required_if' => 'Stok aktual wajib diisi untuk penyesuaian.',
                'stok_aktual.integer' => 'Stok aktual harus berupa bilangan bulat.',
                'stok_aktual.min' => 'Stok aktual tidak boleh negatif.',
                'alasan.required_if' => 'Alasan wajib diisi untuk penyesuaian stok.',
                'alasan.max' => 'Alasan maksimal 500 karakter.',
            ],
        )->validate();
    }

    private function persistTransaction(array $data, ?string $idempotencyKey): InventoryTransaction
    {
        $item = InventoryItem::query()
            ->whereKey($data['inventory_item_id'])
            ->lockForUpdate()
            ->first();

        if (! $item) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Barang tidak ditemukan.',
            ]);
        }

        if (! $item->is_active) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Barang sudah nonaktif dan tidak dapat digunakan untuk transaksi baru.',
            ]);
        }

        $cabangId = (string) $data['cabang_id'];

        $this->insertStockIfMissing(
            (int) $item->id,
            $cabangId,
            (int) $item->min_stok_default,
        );

        $stocks = $this->lockBranchStocks((int) $item->id, $cabangId);

        $canonicalStock = $stocks->get($cabangId);

        $before = (int) $stocks->sum(fn (InventoryStock $stock): int => (int) $stock->jumlah);
        $type = $data['jenis_transaksi'];

        $after = match ($type) {
            InventoryTransaction::TYPE_IN => $before + (int) $data['jumlah'],
            InventoryTransaction::TYPE_OUT => $before - (int) $data['jumlah'],
            InventoryTransaction::TYPE_ADJUSTMENT => (int) $data['stok_aktual'],
        };

        if ($type === InventoryTransaction::TYPE_OUT && $after < 0) {
            throw ValidationException::withMessages([
                'jumlah' => 'Stok tidak mencukupi. Stok tersedia di cabang ini: '.$before.' '.$item->satuan.'.',
            ]);
        }

        if ($after < 0) {
            throw ValidationException::withMessages([
                'stok_aktual' => 'Stok aktual tidak boleh negatif.',
            ]);
        }

        if ($type === InventoryTransaction::TYPE_ADJUSTMENT && $after === $before) {
            throw ValidationException::withMessages([
                'stok_aktual' => 'Stok aktual sama dengan stok sistem ('.$before.' '.$item->satuan.'). Tidak ada perubahan yang perlu dicatat.',
            ]);
        }

        $this->applyAggregateStockChange($stocks, $canonicalStock, $after - $before);

        return InventoryTransaction::create([
            'nomor_transaksi' => $this->generateTransactionNumber(),
            'idempotency_key' => $idempotencyKey,
            'tanggal_transaksi' => $data['tanggal_transaksi'],
            'jenis_transaksi' => $type,
            'inventory_item_id' => $item->id,
            'cabang_id' => $cabangId,
            'jumlah' => abs($after - $before),
            'stok_sebelum' => $before,
            'stok_sesudah' => $after,
            'alasan' => filled($data['alasan'] ?? null) ? trim((string) $data['alasan']) : null,
            'user_id' => auth()->id(),
            'user_name' => auth()->user()?->nama_lengkap,
        ]);
    }

    /**
     * Kunci seluruh baris stok anggota kelompok cabang (mis. semua cabang
     * Express) agar perubahan stok agregat tetap konsisten.
     *
     * @return Collection<string, InventoryStock>
     */
    private function lockBranchStocks(int $itemId, string $cabangId): Collection
    {
        $memberIds = InventoryBranches::expandCabangIds($cabangId) ?? [$cabangId];

        return InventoryStock::query()
            ->where('inventory_item_id', $itemId)
            ->whereIn('cabang_id', $memberIds)
            ->orderBy('cabang_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('cabang_id');
    }

    /**
     * Terapkan selisih stok agregat ke baris-baris anggota. Penambahan
     * masuk ke baris kanonis; pengurangan diambil dari baris kanonis lalu
     * baris anggota lain. Tidak ada baris yang dihapus.
     *
     * @param  Collection<string, InventoryStock>  $stocks
     */
    private function applyAggregateStockChange(Collection $stocks, ?InventoryStock $canonicalStock, int $delta): void
    {
        if ($delta === 0 || ! $canonicalStock) {
            return;
        }

        $now = now();

        if ($delta > 0) {
            $canonicalStock->update([
                'jumlah' => (int) $canonicalStock->jumlah + $delta,
                'last_transaction_at' => $now,
            ]);

            return;
        }

        $remaining = -$delta;

        $ordered = collect([$canonicalStock])
            ->merge($stocks->except($canonicalStock->cabang_id)->sortKeys());

        foreach ($ordered as $stock) {
            if ($remaining <= 0) {
                break;
            }

            $deduct = min((int) $stock->jumlah, $remaining);

            if ($deduct <= 0) {
                continue;
            }

            $stock->update([
                'jumlah' => (int) $stock->jumlah - $deduct,
                'last_transaction_at' => $now,
            ]);

            $remaining -= $deduct;
        }
    }

    /**
     * Kunci seluruh transaksi pada satu kelompok (barang, cabang kanonis)
     * dalam urutan ledger id menaik agar recalculation berjalan deterministik.
     *
     * @return Collection<int, InventoryTransaction>
     */
    private function lockBucketTransactions(int $itemId, string $canonicalCabangId): Collection
    {
        $memberIds = InventoryBranches::expandCabangIds($canonicalCabangId) ?? [$canonicalCabangId];

        return InventoryTransaction::query()
            ->where('inventory_item_id', $itemId)
            ->whereIn('cabang_id', $memberIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Hitung ulang stok_sebelum, stok_sesudah, dan saldo cabang secara atomik.
     *
     * @param  Collection<int, InventoryTransaction>  $transactions
     * @param  Collection<string, InventoryStock>  $stocks
     * @param  array<int, int>  $adjustmentTargetOverrides
     */
    private function recalculateBucket(
        InventoryItem $item,
        string $canonicalCabangId,
        Collection $transactions,
        int $baseStock,
        Collection $stocks,
        array $adjustmentTargetOverrides = [],
        ?int $editedAdjustmentId = null,
    ): void {
        $running = $baseStock;
        $lastCreatedAt = null;

        foreach ($transactions as $tx) {
            $before = $running;
            $type = $tx->jenis_transaksi;

            if ($type === InventoryTransaction::TYPE_IN) {
                $qty = (int) $tx->jumlah;
                $after = $before + $qty;
            } elseif ($type === InventoryTransaction::TYPE_OUT) {
                $qty = (int) $tx->jumlah;
                $after = $before - $qty;

                if ($after < 0 && ! $tx->isAutomaticSessionReport()) {
                    throw ValidationException::withMessages([
                        'jumlah' => sprintf(
                            'Stok tidak mencukupi untuk transaksi %s (akan menjadi %s %s). Stok tersedia sebelum transaksi tersebut: %s %s.',
                            $tx->nomor_transaksi,
                            number_format($after, 0, ',', '.'),
                            $item->satuan,
                            number_format($before, 0, ',', '.'),
                            $item->satuan,
                        ),
                    ]);
                }
            } else {
                $targetActual = $adjustmentTargetOverrides[(int) $tx->id] ?? (int) $tx->stok_sesudah;

                if ($targetActual < 0) {
                    throw ValidationException::withMessages([
                        'stok_aktual' => 'Stok aktual tidak boleh negatif.',
                    ]);
                }

                if ($editedAdjustmentId !== null && (int) $tx->id === $editedAdjustmentId && $targetActual === $before) {
                    throw ValidationException::withMessages([
                        'stok_aktual' => 'Stok aktual sama dengan stok sebelum transaksi ('.number_format($before, 0, ',', '.').' '.$item->satuan.'). Gunakan fitur Hapus jika transaksi ini tidak diperlukan.',
                    ]);
                }

                $after = $targetActual;
                $qty = abs($after - $before);
            }

            $tx->stok_sebelum = $before;
            $tx->stok_sesudah = $after;
            $tx->jumlah = $qty;

            if ($tx->isDirty()) {
                $tx->save();
            }

            $running = $after;
            if ($tx->created_at !== null) {
                $lastCreatedAt = $lastCreatedAt === null || $tx->created_at->gt($lastCreatedAt)
                    ? $tx->created_at
                    : $lastCreatedAt;
            }
        }

        $canonicalStock = $stocks->get($canonicalCabangId);
        if (! $canonicalStock) {
            $this->insertStockIfMissing((int) $item->id, $canonicalCabangId, (int) $item->min_stok_default);
            $stocks = $this->lockBranchStocks((int) $item->id, $canonicalCabangId);
            $canonicalStock = $stocks->get($canonicalCabangId);
        }

        $this->syncBucketStockLevel(
            stocks: $stocks,
            canonicalStock: $canonicalStock,
            targetStock: $running,
            lastTransactionAt: $lastCreatedAt,
            hasTransactions: $transactions->isNotEmpty(),
        );
    }

    /**
     * @param  Collection<string, InventoryStock>  $stocks
     */
    private function syncBucketStockLevel(
        Collection $stocks,
        ?InventoryStock $canonicalStock,
        int $targetStock,
        ?Carbon $lastTransactionAt,
        bool $hasTransactions,
    ): void {
        if (! $canonicalStock) {
            return;
        }

        $currentSum = (int) $stocks->sum(fn (InventoryStock $stock): int => (int) $stock->jumlah);
        $delta = $targetStock - $currentSum;

        if ($delta > 0) {
            $canonicalStock->update([
                'jumlah' => (int) $canonicalStock->jumlah + $delta,
            ]);
        } elseif ($delta < 0) {
            $remaining = -$delta;
            $ordered = collect([$canonicalStock])
                ->merge($stocks->except($canonicalStock->cabang_id)->sortKeys());

            foreach ($ordered as $stock) {
                if ($remaining <= 0) {
                    break;
                }

                $available = max(0, (int) $stock->jumlah);
                $deduct = min($available, $remaining);

                if ($deduct <= 0) {
                    continue;
                }

                $stock->update([
                    'jumlah' => (int) $stock->jumlah - $deduct,
                ]);

                $remaining -= $deduct;
            }

            if ($remaining > 0) {
                $canonicalStock->refresh();
                $canonicalStock->update([
                    'jumlah' => (int) $canonicalStock->jumlah - $remaining,
                ]);
            }
        }

        if (! $hasTransactions) {
            foreach ($stocks as $stock) {
                if ($stock->last_transaction_at !== null) {
                    $stock->update(['last_transaction_at' => null]);
                }
            }

            return;
        }

        if ($lastTransactionAt !== null) {
            $canonicalStock->refresh();
            $canonicalStock->update(['last_transaction_at' => $lastTransactionAt]);

            foreach ($stocks->except($canonicalStock->cabang_id) as $memberStock) {
                if ($memberStock->last_transaction_at !== null && $memberStock->last_transaction_at->gt($lastTransactionAt)) {
                    $memberStock->update(['last_transaction_at' => $lastTransactionAt]);
                }
            }
        }
    }

    private function resolveIdempotentRetry(InventoryTransaction $existing, array $data): InventoryTransaction
    {
        $sameRequest = (int) $existing->inventory_item_id === (int) $data['inventory_item_id']
            && InventoryBranches::normalizeCabangIdForWrite((string) $existing->cabang_id) === (string) $data['cabang_id']
            && $existing->jenis_transaksi === $data['jenis_transaksi']
            && $existing->tanggal_transaksi?->toDateString() === Carbon::parse($data['tanggal_transaksi'])->toDateString();

        if ($sameRequest && $data['jenis_transaksi'] === InventoryTransaction::TYPE_ADJUSTMENT) {
            $sameRequest = (int) $existing->stok_sesudah === (int) $data['stok_aktual'];
        }

        if ($sameRequest && in_array($data['jenis_transaksi'], [InventoryTransaction::TYPE_IN, InventoryTransaction::TYPE_OUT], true)) {
            $sameRequest = (int) $existing->jumlah === (int) $data['jumlah'];
        }

        if (! $sameRequest) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Kunci idempotensi sudah digunakan untuk transaksi lain. Muat ulang form sebelum menyimpan.',
            ]);
        }

        return $existing;
    }

    private function generateTransactionNumber(): string
    {
        do {
            $number = 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
        } while (InventoryTransaction::query()->where('nomor_transaksi', $number)->exists());

        return $number;
    }
}
