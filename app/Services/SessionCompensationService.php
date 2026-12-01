<?php

namespace App\Services;

use App\Models\FinancialPaymentMethod;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportCompensation;
use App\Models\SessionReportCompensationAuditLog;
use App\Models\SessionReportCompensationPayment;
use App\Utils\RupiahHelper;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SessionCompensationService
{
    public function __construct(
        protected SessionCompensationFinancialService $financialService,
    ) {}

    /**
     * Hitung ringkasan Pendapatan Event (Pendapatan Booth + Total Pembayaran Ganti Rugi)
     * untuk rekap sesi cabang Express Sharing Profit.
     *
     * @return array{
     *     booth_revenue: int,
     *     cash_revenue: int,
     *     qris_revenue: int,
     *     total_compensation: int,
     *     total_paid: int,
     *     total_event_revenue: int,
     *     valid_payment_count: int,
     *     total_payment_count: int
     * }
     */
    public function eventRevenueSummary(SessionReport $report): array
    {
        $boothRevenue = $report->boothRevenue();
        $cashRevenue = max(0, (int) $report->total_cash_amount);
        $qrisRevenue = max(0, (int) $report->total_qris_amount);

        $payments = $report->relationLoaded('compensationPayments')
            ? $report->compensationPayments
            : $report->compensationPayments()->get();

        $validPayments = $payments->where('status', SessionReportCompensationPayment::STATUS_VALID);
        $totalCompensation = (int) $validPayments->sum('amount');

        return [
            'booth_revenue' => $boothRevenue,
            'cash_revenue' => $cashRevenue,
            'qris_revenue' => $qrisRevenue,
            'total_compensation' => $totalCompensation,
            'total_paid' => $totalCompensation,
            'total_event_revenue' => $boothRevenue + $totalCompensation,
            'valid_payment_count' => $validPayments->count(),
            'total_payment_count' => $payments->count(),
        ];
    }

    /**
     * Alias untuk kompatibilitas pemanggil yang mengambil ringkasan pendapatan & ganti rugi rekap.
     *
     * @return array{
     *     booth_revenue: int,
     *     cash_revenue: int,
     *     qris_revenue: int,
     *     total_compensation: int,
     *     total_paid: int,
     *     total_event_revenue: int,
     *     valid_payment_count: int,
     *     total_payment_count: int
     * }
     */
    public function evaluateReportPerformance(SessionReport $report, ?SessionReportCompensation $compensation = null): array
    {
        return $this->eventRevenueSummary($report);
    }

    /**
     * Catat pembayaran ganti rugi baru secara langsung pada detail Rekap Sesi Express Sharing Profit
     * (mendukung pembayaran bertahap dan penggabungan otomatis ke pendapatan event).
     *
     * @param  array<string, mixed>  $input
     */
    public function recordPayment(SessionReport $report, Karyawan $actor, array $input): SessionReportCompensationPayment
    {
        $this->authorizeForReport($actor, $report, 'recordCompensationPayment');

        $normalized = $this->validatePaymentInput($input);

        return DB::transaction(function () use ($report, $actor, $normalized): SessionReportCompensationPayment {
            $lockedReport = SessionReport::query()
                ->with('cabang')
                ->lockForUpdate()
                ->findOrFail($report->id);

            if (! $lockedReport->isExpressSharingProfit()) {
                throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
            }

            $compensation = $this->ensureCompensationContainer($lockedReport, $actor);

            if (filled($normalized['idempotency_key'])) {
                $duplicate = SessionReportCompensationPayment::withTrashed()
                    ->where('session_report_id', $lockedReport->id)
                    ->where('idempotency_key', $normalized['idempotency_key'])
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Pembayaran ini sudah tercatat sebelumnya (pengiriman ganda dicegah).',
                    ]);
                }
            }

            $payment = SessionReportCompensationPayment::create([
                'compensation_id' => $compensation->id,
                'session_report_id' => $lockedReport->id,
                'amount' => (int) $normalized['amount'],
                'payment_date' => Carbon::parse($normalized['payment_date'])->toDateString(),
                'payment_method_id' => $normalized['payment_method_id'],
                'payment_method_name' => $normalized['payment_method_name'],
                'paid_by' => $normalized['paid_by'],
                'notes' => $normalized['notes'],
                'evidence_path' => $normalized['evidence_path'],
                'status' => SessionReportCompensationPayment::STATUS_VALID,
                'idempotency_key' => $normalized['idempotency_key'],
                'recorded_by' => $actor->karyawan_id,
                'updated_by' => $actor->karyawan_id,
            ]);

            $this->financialService->syncForReport($lockedReport, $actor);
            app(ExpressEventSyncService::class)->reconcileEventsForReport($lockedReport);

            $auditNote = sprintf(
                'Pembayaran ganti rugi dicatat sebesar %s (%s) dari %s.',
                RupiahHelper::format($payment->amount),
                $payment->payment_method_name,
                $payment->paid_by
            );

            SessionReportCompensationAuditLog::create([
                'compensation_id' => $compensation->id,
                'session_report_id' => $lockedReport->id,
                'payment_id' => $payment->id,
                'user_id' => $actor->karyawan_id,
                'action' => SessionReportCompensationAuditLog::ACTION_PAYMENT_RECORDED,
                'old_data' => null,
                'new_data' => $payment->auditSnapshot(),
                'note' => $auditNote,
                'created_at' => now(),
            ]);

            return $payment->fresh(['paymentMethod', 'recorder', 'financialTransaction']);
        });
    }

    /**
     * Koreksi atau batalkan (void) pembayaran ganti rugi yang sudah tercatat tanpa menghapus
     * histori secara permanen, lalu selaraskan pendapatan event & histori audit.
     *
     * @param  array<string, mixed>  $input
     */
    public function correctPayment(SessionReportCompensationPayment $payment, Karyawan $actor, array $input): SessionReportCompensationPayment
    {
        $report = $payment->sessionReport()->with('cabang')->firstOrFail();
        $this->authorizeForReport($actor, $report, 'correctCompensationPayment');

        $normalized = $this->validatePaymentInput($input, $payment);

        return DB::transaction(function () use ($payment, $actor, $normalized): SessionReportCompensationPayment {
            $lockedPayment = SessionReportCompensationPayment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $lockedReport = SessionReport::query()
                ->with('cabang')
                ->lockForUpdate()
                ->findOrFail($lockedPayment->session_report_id);

            if (! $lockedReport->isExpressSharingProfit()) {
                throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
            }

            $compensation = $this->ensureCompensationContainer($lockedReport, $actor);

            $oldSnapshot = $lockedPayment->auditSnapshot();
            $oldStatus = $lockedPayment->status;

            $updateAttributes = [
                'amount' => (int) $normalized['amount'],
                'payment_date' => Carbon::parse($normalized['payment_date'])->toDateString(),
                'payment_method_id' => $normalized['payment_method_id'],
                'payment_method_name' => $normalized['payment_method_name'],
                'paid_by' => $normalized['paid_by'],
                'notes' => $normalized['notes'],
                'evidence_path' => $normalized['evidence_path'],
                'status' => $normalized['status'],
                'updated_by' => $actor->karyawan_id,
            ];

            if ($normalized['status'] === SessionReportCompensationPayment::STATUS_VOID) {
                $updateAttributes['void_reason'] = $normalized['void_reason'];
                $updateAttributes['voided_by'] = $oldStatus !== SessionReportCompensationPayment::STATUS_VOID
                    ? $actor->karyawan_id
                    : $lockedPayment->voided_by;
                $updateAttributes['voided_at'] = $oldStatus !== SessionReportCompensationPayment::STATUS_VOID
                    ? now()
                    : $lockedPayment->voided_at;
            } else {
                $updateAttributes['void_reason'] = null;
                $updateAttributes['voided_by'] = null;
                $updateAttributes['voided_at'] = null;
            }

            $lockedPayment->fill($updateAttributes);

            if (! $lockedPayment->isDirty()) {
                return $lockedPayment->fresh(['paymentMethod', 'recorder', 'updater', 'voider', 'financialTransaction']);
            }

            $lockedPayment->save();

            $this->financialService->syncForReport($lockedReport, $actor);
            app(ExpressEventSyncService::class)->reconcileEventsForReport($lockedReport);

            $newSnapshot = $lockedPayment->auditSnapshot();
            $isVoidAction = $normalized['status'] === SessionReportCompensationPayment::STATUS_VOID
                && $oldStatus !== SessionReportCompensationPayment::STATUS_VOID;

            $action = $isVoidAction
                ? SessionReportCompensationAuditLog::ACTION_PAYMENT_VOIDED
                : SessionReportCompensationAuditLog::ACTION_PAYMENT_CORRECTED;

            $note = $isVoidAction
                ? 'Pembayaran ganti rugi dibatalkan (void): ' . $normalized['void_reason']
                : ($normalized['correction_reason'] ?: 'Data pembayaran ganti rugi dikoreksi oleh Admin.');

            SessionReportCompensationAuditLog::create([
                'compensation_id' => $compensation->id,
                'session_report_id' => $lockedReport->id,
                'payment_id' => $lockedPayment->id,
                'user_id' => $actor->karyawan_id,
                'action' => $action,
                'old_data' => $oldSnapshot,
                'new_data' => $newSnapshot,
                'note' => $note,
                'created_at' => now(),
            ]);

            return $lockedPayment->fresh(['paymentMethod', 'recorder', 'updater', 'voider', 'financialTransaction']);
        });
    }

    /**
     * Normalisasi dan validasi input pencatatan maupun koreksi pembayaran ganti rugi.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function validatePaymentInput(array $input, ?SessionReportCompensationPayment $existing = null): array
    {
        $isCorrection = $existing !== null;
        $targetStatus = $isCorrection
            ? (string) ($input['status'] ?? $existing->status ?? SessionReportCompensationPayment::STATUS_VALID)
            : SessionReportCompensationPayment::STATUS_VALID;

        $methodResolved = $this->resolvePaymentMethod(
            array_key_exists('payment_method_id', $input) ? $input['payment_method_id'] : $existing?->payment_method_id,
            $input['payment_method_name'] ?? $input['payment_method'] ?? $existing?->payment_method_name
        );

        $normalized = [
            'amount' => array_key_exists('amount', $input)
                ? $this->normalizeOptionalMoney($input['amount'])
                : ($existing ? (int) $existing->amount : null),
            'payment_date' => $input['payment_date'] ?? $existing?->payment_date?->toDateString(),
            'payment_method_id' => $methodResolved['id'],
            'payment_method_name' => $methodResolved['name'],
            'paid_by' => array_key_exists('paid_by', $input)
                ? (filled($input['paid_by']) ? trim((string) $input['paid_by']) : null)
                : $existing?->paid_by,
            'notes' => array_key_exists('notes', $input)
                ? (filled($input['notes']) ? trim((string) $input['notes']) : null)
                : $existing?->notes,
            'evidence_path' => array_key_exists('evidence_path', $input)
                ? (filled($input['evidence_path']) ? trim((string) $input['evidence_path']) : null)
                : $existing?->evidence_path,
            'status' => $targetStatus,
            'void_reason' => filled($input['void_reason'] ?? null) ? trim((string) $input['void_reason']) : null,
            'correction_reason' => filled($input['correction_reason'] ?? null) ? trim((string) $input['correction_reason']) : null,
            'idempotency_key' => filled($input['idempotency_key'] ?? null) ? trim((string) $input['idempotency_key']) : null,
        ];

        $rules = [
            'amount' => ['required', 'integer', 'min:1'],
            'payment_date' => ['required', 'date'],
            'payment_method_name' => ['required', 'string', 'max:100'],
            'paid_by' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];

        if ($isCorrection) {
            $rules['status'] = ['required', 'in:' . SessionReportCompensationPayment::STATUS_VALID . ',' . SessionReportCompensationPayment::STATUS_VOID];
            $rules['void_reason'] = $targetStatus === SessionReportCompensationPayment::STATUS_VOID
                ? ['required', 'string', 'min:3', 'max:500']
                : ['nullable', 'string', 'max:500'];
            $rules['correction_reason'] = ['nullable', 'string', 'max:500'];
        }

        Validator::make($normalized, $rules, [
            'amount.required' => 'Nominal pembayaran wajib diisi.',
            'amount.integer' => 'Nominal pembayaran harus berupa angka.',
            'amount.min' => 'Nominal pembayaran harus lebih dari Rp 0 dan tidak boleh negatif.',
            'payment_date.required' => 'Tanggal pembayaran wajib diisi.',
            'payment_date.date' => 'Format tanggal pembayaran tidak valid.',
            'payment_method_name.required' => 'Metode pembayaran wajib dipilih.',
            'paid_by.required' => 'Nama pihak kedua (Dibayarkan Oleh) wajib diisi.',
            'void_reason.required' => 'Alasan pembatalan wajib diisi saat membatalkan pembayaran.',
            'void_reason.min' => 'Alasan pembatalan minimal 3 karakter.',
        ])->validate();

        return $normalized;
    }

    /**
     * Pastikan container relasi session_report_compensations tersedia secara otomatis
     * agar histori pembayaran & audit log tetap terjaga tanpa perlu input kesepakatan manual.
     */
    protected function ensureCompensationContainer(SessionReport $report, Karyawan $actor): SessionReportCompensation
    {
        $existing = SessionReportCompensation::query()
            ->where('session_report_id', $report->id)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            return $existing;
        }

        return SessionReportCompensation::create([
            'session_report_id' => $report->id,
            'obligation_status' => SessionReportCompensation::OBLIGATION_HAS,
            'min_sessions' => null,
            'min_revenue' => null,
            'agreed_compensation_amount' => 0,
            'agreement_notes' => null,
            'created_by' => $actor->karyawan_id,
            'updated_by' => $actor->karyawan_id,
        ]);
    }

    /**
     * Cek otorisasi backend menggunakan sistem permission/policy.
     */
    protected function authorizeForReport(Karyawan $actor, SessionReport $report, string $ability): void
    {
        if (! $report->isExpressSharingProfit()) {
            if (! $actor->isAdminOrSuperAdmin()) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk mengakses fitur ganti rugi.');
            }

            throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
        }

        Gate::forUser($actor)->authorize($ability, $report);
    }

    protected function normalizeOptionalMoney(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) round($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            return RupiahHelper::toInt($trimmed);
        }

        return null;
    }

    /**
     * @return array{id: int|null, name: string|null}
     */
    protected function resolvePaymentMethod(mixed $methodId, mixed $methodName): array
    {
        if (filled($methodId)) {
            $method = FinancialPaymentMethod::find($methodId);
            if ($method) {
                return [
                    'id' => $method->id,
                    'name' => $method->name,
                ];
            }

            throw ValidationException::withMessages([
                'payment_method_id' => 'Metode pembayaran yang dipilih tidak valid.',
            ]);
        }

        if (filled($methodName)) {
            $trimmed = trim((string) $methodName);
            $matched = FinancialPaymentMethod::query()
                ->whereRaw('LOWER(name) = ?', [strtolower($trimmed)])
                ->first();

            return [
                'id' => $matched?->id,
                'name' => $matched?->name ?? $trimmed,
            ];
        }

        return [
            'id' => null,
            'name' => null,
        ];
    }
}
