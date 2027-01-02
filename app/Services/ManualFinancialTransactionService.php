<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialParentCategory;
use App\Models\FinancialParty;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Utils\MonthHelper;
use App\Utils\RupiahHelper;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualFinancialTransactionService
{
    /**
     * Turunkan tahun & bulan periode laporan secara otomatis dari Tanggal Transaksi.
     *
     * @return array{year: int, month: int, label: string}
     */
    public function derivePeriodFromDate(CarbonInterface|string|null $transactionDate): array
    {
        $date = $transactionDate instanceof CarbonInterface
            ? $transactionDate
            : Carbon::parse((string) $transactionDate);

        $year = (int) $date->year;
        $month = (int) $date->month;

        return [
            'year' => $year,
            'month' => $month,
            'label' => MonthHelper::formatPeriod($month, $year),
        ];
    }

    /**
     * Parse tanggal secara ketat agar format tidak valid (mis. 2026-02-30) ikut tertolak.
     */
    public function parseDateValue(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            $parsed = Carbon::instance($value)->startOfDay();
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed);
                if (! $parsed || $parsed->format('Y-m-d') !== $trimmed) {
                    return null;
                }
            } else {
                try {
                    $parsed = Carbon::parse($trimmed);
                } catch (\Throwable) {
                    return null;
                }
            }
        } else {
            try {
                $parsed = Carbon::parse((string) $value);
            } catch (\Throwable) {
                return null;
            }
        }

        if ($parsed->year < 1900 || $parsed->year > 2100) {
            return null;
        }

        return $parsed;
    }

    /**
     * Validasi header dan seluruh baris transaksi untuk mode Input Massal.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{
     *     valid: bool,
     *     header_errors: array<string, string>,
     *     row_errors: array<int, array<string, string>>,
     *     normalized_rows: array<int, array<string, mixed>>,
     *     summary: array<string, mixed>
     * }
     */
    public function validateBatch(mixed $accountId, array $rows): array
    {
        $headerErrors = [];
        $rowErrors = [];
        $normalizedRows = [];

        $resolvedAccountId = is_numeric($accountId) ? (int) $accountId : null;
        $account = $resolvedAccountId
            ? FinancialAccount::query()->whereKey($resolvedAccountId)->where('is_active', true)->first()
            : null;

        if (! $resolvedAccountId || ! $account) {
            $headerErrors['account_id'] = 'Akun wajib dipilih dan harus aktif.';
        }

        if ($rows === []) {
            $headerErrors['rows'] = 'Minimal harus ada 1 baris transaksi.';
        }

        $activePartyIds = FinancialParty::query()->active()->pluck('id')->flip()->all();
        $activeParentIds = FinancialParentCategory::query()->where('is_active', true)->pluck('id')->flip()->all();
        $activeCategories = FinancialCategory::query()
            ->where('is_active', true)
            ->get(['id', 'parent_category_id', 'transaction_type'])
            ->keyBy('id');

        $incomeCount = 0;
        $incomeTotal = 0;
        $expenseCount = 0;
        $expenseTotal = 0;
        $lunasCount = 0;
        $utangCount = 0;
        $datesByString = [];
        $periodsByYm = [];

        foreach (array_values($rows) as $index => $row) {
            $errors = [];

            $rawTransactionDate = $row['transaction_date'] ?? null;
            $parsedRowDate = null;
            if (blank($rawTransactionDate)) {
                $errors['transaction_date'] = 'Tanggal transaksi wajib diisi.';
            } else {
                $parsedRowDate = $this->parseDateValue($rawTransactionDate);
                if (! $parsedRowDate) {
                    $errors['transaction_date'] = 'Tanggal transaksi tidak valid.';
                }
            }

            $type = (string) ($row['transaction_type'] ?? '');
            if (! array_key_exists($type, FinancialTransaction::TYPE_LABELS)) {
                $errors['transaction_type'] = 'Jenis transaksi tidak valid.';
            }

            $parentId = filled($row['parent_category_id'] ?? null) ? (int) $row['parent_category_id'] : null;
            if (! $parentId || ! isset($activeParentIds[$parentId])) {
                $errors['parent_category_id'] = 'Kategori utama wajib dipilih.';
            }

            $categoryId = filled($row['category_id'] ?? null) ? (int) $row['category_id'] : null;
            if ($categoryId !== null) {
                $cat = $activeCategories->get($categoryId);
                if (
                    ! $cat
                    || ($parentId !== null && (int) $cat->parent_category_id !== $parentId)
                    || ($type !== '' && $cat->transaction_type !== $type)
                ) {
                    $errors['category_id'] = 'Sub kategori tidak sesuai dengan kategori utama dan jenis transaksi.';
                }
            }

            $amount = RupiahHelper::toInt($row['amount'] ?? 0);
            if ($amount < 1) {
                $errors['amount'] = 'Nominal harus lebih dari Rp0.';
            }

            $partyId = filled($row['party_id'] ?? null) ? (int) $row['party_id'] : null;
            if (! $partyId || ! isset($activePartyIds[$partyId])) {
                $errors['party_id'] = 'Pihak pembayar/penerima wajib dipilih.';
            }

            $paymentStatus = (string) ($row['payment_status'] ?? '');
            if (! array_key_exists($paymentStatus, FinancialTransaction::PAYMENT_STATUS_LABELS)) {
                $errors['payment_status'] = 'Status pembayaran tidak valid.';
            }

            $dueDate = null;
            $counterparty = null;

            if ($paymentStatus === FinancialTransaction::PAYMENT_STATUS_UTANG) {
                if (blank($row['due_date'] ?? null)) {
                    $errors['due_date'] = 'Jatuh tempo wajib diisi untuk transaksi utang.';
                } else {
                    $parsedDueDate = $this->parseDateValue($row['due_date']);
                    if (! $parsedDueDate) {
                        $errors['due_date'] = 'Tanggal jatuh tempo tidak valid.';
                    } else {
                        $dueDate = $parsedDueDate->toDateString();
                    }
                }

                $rawCounterparty = trim((string) ($row['counterparty'] ?? ''));
                if ($rawCounterparty === '') {
                    $errors['counterparty'] = 'Pihak/kepada wajib diisi untuk transaksi utang.';
                } else {
                    $counterparty = mb_substr($rawCounterparty, 0, 150);
                }
            }

            $rawDescription = trim((string) ($row['description'] ?? ''));
            if (mb_strlen($rawDescription) > 500) {
                $errors['description'] = 'Deskripsi maksimal 500 karakter.';
            }

            if ($errors !== []) {
                $rowErrors[$index] = $errors;
            }

            if ($type === FinancialTransaction::TYPE_INCOME) {
                $incomeCount++;
                $incomeTotal += max(0, $amount);
            } elseif ($type === FinancialTransaction::TYPE_EXPENSE) {
                $expenseCount++;
                $expenseTotal += max(0, $amount);
            }

            if ($paymentStatus === FinancialTransaction::PAYMENT_STATUS_UTANG) {
                $utangCount++;
            } elseif ($paymentStatus === FinancialTransaction::PAYMENT_STATUS_LUNAS) {
                $lunasCount++;
            }

            if ($parsedRowDate) {
                $dateString = $parsedRowDate->toDateString();
                $datesByString[$dateString] = $dateString;
                $periodsByYm[$parsedRowDate->format('Y-m')] = MonthHelper::formatPeriod(
                    (int) $parsedRowDate->month,
                    (int) $parsedRowDate->year,
                );
            }

            $normalizedRows[$index] = [
                'account_id' => $resolvedAccountId,
                'transaction_date' => $parsedRowDate?->toDateString(),
                'transaction_type' => $type,
                'parent_category_id' => $parentId,
                'category_id' => $categoryId,
                'amount' => $amount,
                'party_id' => $partyId,
                'payment_status' => $paymentStatus,
                'due_date' => $dueDate,
                'counterparty' => $counterparty,
                'description' => $rawDescription !== '' ? $rawDescription : null,
                'evidence_path' => filled($row['evidence_path'] ?? null) ? (string) $row['evidence_path'] : null,
            ];
        }

        ksort($datesByString);
        ksort($periodsByYm);

        $uniqueDates = array_values($datesByString);
        $uniquePeriods = array_values($periodsByYm);
        $minDate = $uniqueDates !== [] ? $uniqueDates[0] : null;
        $maxDate = $uniqueDates !== [] ? $uniqueDates[count($uniqueDates) - 1] : null;

        $summaryDate = match (true) {
            count($uniqueDates) === 1 => $uniqueDates[0],
            count($uniqueDates) > 1 => "{$minDate} s/d {$maxDate}",
            default => '-',
        };

        $summaryPeriodLabel = match (true) {
            count($uniquePeriods) === 0 => '-',
            count($uniquePeriods) <= 3 => implode(', ', $uniquePeriods),
            default => count($uniquePeriods).' periode ('.$uniquePeriods[0].' – '.end($uniquePeriods).')',
        };

        return [
            'valid' => $headerErrors === [] && $rowErrors === [],
            'header_errors' => $headerErrors,
            'row_errors' => $rowErrors,
            'normalized_rows' => $normalizedRows,
            'summary' => [
                'account_id' => $account?->id,
                'account_name' => $account?->name ?? '-',
                'transaction_date' => $summaryDate,
                'min_date' => $minDate,
                'max_date' => $maxDate,
                'unique_dates_count' => count($uniqueDates),
                'dates' => $uniqueDates,
                'period_label' => $summaryPeriodLabel,
                'period_labels' => $uniquePeriods,
                'total_rows' => count($normalizedRows),
                'income_count' => $incomeCount,
                'income_total' => $incomeTotal,
                'expense_count' => $expenseCount,
                'expense_total' => $expenseTotal,
                'net_total' => $incomeTotal - $expenseTotal,
                'lunas_count' => $lunasCount,
                'utang_count' => $utangCount,
            ],
        ];
    }

    /**
     * Simpan satu transaksi keuangan manual melalui model FinancialTransaction
     * sehingga seluruh mekanisme audit log, COA/kategori, saldo, dan jurnal berjalan konsisten.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createSingle(array $attributes, ?Karyawan $actor = null): FinancialTransaction
    {
        $period = $this->derivePeriodFromDate($attributes['transaction_date']);

        $paymentStatus = (string) ($attributes['payment_status'] ?? FinancialTransaction::PAYMENT_STATUS_LUNAS);
        $isUtang = $paymentStatus === FinancialTransaction::PAYMENT_STATUS_UTANG;

        $payload = [
            'account_id' => (int) $attributes['account_id'],
            'transaction_date' => $attributes['transaction_date'] instanceof CarbonInterface
                ? $attributes['transaction_date']->toDateString()
                : Carbon::parse((string) $attributes['transaction_date'])->toDateString(),
            'period_year' => $period['year'],
            'period_month' => $period['month'],
            'transaction_type' => (string) $attributes['transaction_type'],
            'parent_category_id' => (int) $attributes['parent_category_id'],
            'category_id' => filled($attributes['category_id'] ?? null) ? (int) $attributes['category_id'] : null,
            'amount' => RupiahHelper::toInt($attributes['amount']),
            'party_id' => (int) $attributes['party_id'],
            'payment_status' => $paymentStatus,
            'due_date' => $isUtang ? ($attributes['due_date'] ?? null) : null,
            'counterparty' => $isUtang ? ($attributes['counterparty'] ?? null) : null,
            'description' => filled($attributes['description'] ?? null) ? trim((string) $attributes['description']) : null,
            'evidence_path' => filled($attributes['evidence_path'] ?? null) ? (string) $attributes['evidence_path'] : null,
            'submitted_by' => $actor?->karyawan_id ?? auth()->id(),
            'submitted_by_name' => $actor?->nama_lengkap ?? auth()->user()?->nama_lengkap,
        ];

        return FinancialTransaction::create($payload);
    }

    /**
     * Simpan seluruh baris transaksi secara atomik dalam satu DB transaction.
     * Setiap baris tetap disimpan sebagai record FinancialTransaction terpisah.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return Collection<int, FinancialTransaction>
     *
     * @throws ValidationException
     */
    public function createBatch(
        mixed $accountId,
        array $rows,
        ?Karyawan $actor = null,
    ): Collection {
        $validation = $this->validateBatch($accountId, $rows);

        if (! $validation['valid']) {
            $messages = [];
            foreach ($validation['header_errors'] as $field => $msg) {
                $messages["bulkHeader.{$field}"] = [$msg];
            }
            foreach ($validation['row_errors'] as $idx => $fields) {
                foreach ($fields as $field => $msg) {
                    $messages["bulkRows.{$idx}.{$field}"] = [$msg];
                }
            }

            throw ValidationException::withMessages($messages);
        }

        return DB::transaction(function () use ($validation, $actor): Collection {
            $created = collect();

            foreach ($validation['normalized_rows'] as $rowPayload) {
                $created->push($this->createSingle($rowPayload, $actor));
            }

            return $created;
        });
    }
}
