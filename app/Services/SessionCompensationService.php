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
     * Hitung evaluasi pencapaian target dan ringkasan pembayaran ganti rugi untuk satu rekap Express Sharing Profit.
     * Evaluasi bersifat informatif; nominal ganti rugi tetap ditentukan manual oleh Admin/Superadmin.
     *
     * @return array{
     *     has_agreement: bool,
     *     obligation_status: string,
     *     obligation_label: string,
     *     has_obligation: bool,
     *     min_sessions: int|null,
     *     actual_sessions: int,
     *     actual_sheets: int,
     *     session_status: string,
     *     session_status_label: string,
     *     session_status_color: string,
     *     min_revenue: int|null,
     *     actual_revenue: int,
     *     revenue_status: string,
     *     revenue_status_label: string,
     *     revenue_status_color: string,
     *     agreed_compensation_amount: int,
     *     total_obligation: int,
     *     total_paid: int,
     *     remaining_amount: int,
     *     overpayment_amount: int,
     *     has_overpayment: bool,
     *     payment_status: string,
     *     payment_status_label: string,
     *     payment_status_color: string,
     *     agreement_notes: string|null,
     *     valid_payment_count: int,
     *     total_payment_count: int
     * }
     */
    public function evaluateReportPerformance(SessionReport $report, ?SessionReportCompensation $compensation = null): array
    {
        $compensation ??= $report->relationLoaded('compensation')
            ? $report->compensation
            : $report->compensation()->first();

        $actualSessions = $this->resolveActualSessions($report);
        $actualSheets = $report->totalSheetCount();
        $actualRevenue = $this->resolveActualRevenue($report);

        $minSessions = $compensation?->min_sessions !== null ? (int) $compensation->min_sessions : null;
        $minRevenue = $compensation?->min_revenue !== null ? (int) $compensation->min_revenue : null;

        if ($minSessions === null) {
            $sessionStatus = 'no_target';
            $sessionStatusLabel = 'Tidak Ada Target';
            $sessionStatusColor = 'gray';
        } elseif ($actualSessions >= $minSessions) {
            $sessionStatus = 'met';
            $sessionStatusLabel = 'Memenuhi Target';
            $sessionStatusColor = 'success';
        } else {
            $sessionStatus = 'not_met';
            $sessionStatusLabel = 'Tidak Memenuhi Target';
            $sessionStatusColor = 'danger';
        }

        if ($minRevenue === null) {
            $revenueStatus = 'no_target';
            $revenueStatusLabel = 'Tidak Ada Target';
            $revenueStatusColor = 'gray';
        } elseif ($actualRevenue >= $minRevenue) {
            $revenueStatus = 'met';
            $revenueStatusLabel = 'Memenuhi Target';
            $revenueStatusColor = 'success';
        } else {
            $revenueStatus = 'not_met';
            $revenueStatusLabel = 'Tidak Memenuhi Target';
            $revenueStatusColor = 'danger';
        }

        $obligationStatus = $compensation?->obligation_status ?? SessionReportCompensation::OBLIGATION_NONE;
        $hasObligation = $obligationStatus === SessionReportCompensation::OBLIGATION_HAS;
        $agreedAmount = $compensation ? (int) $compensation->agreed_compensation_amount : 0;
        $totalObligation = $hasObligation ? $agreedAmount : 0;

        if ($compensation) {
            $payments = $compensation->relationLoaded('payments')
                ? $compensation->payments
                : $compensation->payments()->get();
            $validPayments = $payments->where('status', SessionReportCompensationPayment::STATUS_VALID);
            $totalPaid = (int) $validPayments->sum('amount');
            $validPaymentCount = $validPayments->count();
            $totalPaymentCount = $payments->count();
        } else {
            $totalPaid = 0;
            $validPaymentCount = 0;
            $totalPaymentCount = 0;
        }

        $rawBalance = $totalObligation - $totalPaid;
        $remainingAmount = max(0, $rawBalance);
        $overpaymentAmount = max(0, -$rawBalance);
        $hasOverpayment = $overpaymentAmount > 0;

        if (! $hasObligation) {
            $paymentStatus = SessionReportCompensation::PAYMENT_STATUS_NO_OBLIGATION;
        } elseif ($totalPaid <= 0) {
            $paymentStatus = SessionReportCompensation::PAYMENT_STATUS_UNPAID;
        } elseif ($totalPaid < $totalObligation) {
            $paymentStatus = SessionReportCompensation::PAYMENT_STATUS_PARTIAL;
        } else {
            $paymentStatus = SessionReportCompensation::PAYMENT_STATUS_PAID;
        }

        return [
            'has_agreement' => $compensation !== null,
            'obligation_status' => $obligationStatus,
            'obligation_label' => SessionReportCompensation::OBLIGATION_LABELS[$obligationStatus] ?? $obligationStatus,
            'has_obligation' => $hasObligation,
            'min_sessions' => $minSessions,
            'actual_sessions' => $actualSessions,
            'actual_sheets' => $actualSheets,
            'session_status' => $sessionStatus,
            'session_status_label' => $sessionStatusLabel,
            'session_status_color' => $sessionStatusColor,
            'min_revenue' => $minRevenue,
            'actual_revenue' => $actualRevenue,
            'revenue_status' => $revenueStatus,
            'revenue_status_label' => $revenueStatusLabel,
            'revenue_status_color' => $revenueStatusColor,
            'agreed_compensation_amount' => $agreedAmount,
            'total_obligation' => $totalObligation,
            'total_paid' => $totalPaid,
            'remaining_amount' => $remainingAmount,
            'overpayment_amount' => $overpaymentAmount,
            'has_overpayment' => $hasOverpayment,
            'payment_status' => $paymentStatus,
            'payment_status_label' => SessionReportCompensation::PAYMENT_STATUS_LABELS[$paymentStatus],
            'payment_status_color' => SessionReportCompensation::PAYMENT_STATUS_COLORS[$paymentStatus],
            'agreement_notes' => $compensation?->agreement_notes,
            'valid_payment_count' => $validPaymentCount,
            'total_payment_count' => $totalPaymentCount,
        ];
    }

    /**
     * Simpan atau perbarui pengaturan kesepakatan ganti rugi oleh Admin/Superadmin.
     * Tidak pernah menghapus atau menimpa histori pembayaran yang sudah tercatat.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveAgreement(SessionReport $report, Karyawan $actor, array $input): SessionReportCompensation
    {
        $this->authorizeForReport($actor, $report, 'manageCompensation');

        $normalized = [
            'obligation_status' => (string) ($input['obligation_status'] ?? SessionReportCompensation::OBLIGATION_NONE),
            'min_sessions' => $this->normalizeOptionalInteger($input['min_sessions'] ?? null),
            'min_revenue' => $this->normalizeOptionalMoney($input['min_revenue'] ?? null),
            'agreed_compensation_amount' => $this->normalizeOptionalMoney($input['agreed_compensation_amount'] ?? null),
            'agreement_notes' => filled($input['agreement_notes'] ?? null)
                ? trim((string) $input['agreement_notes'])
                : null,
        ];

        $isHasObligation = $normalized['obligation_status'] === SessionReportCompensation::OBLIGATION_HAS;

        if (! $isHasObligation && $normalized['agreed_compensation_amount'] === null) {
            $normalized['agreed_compensation_amount'] = 0;
        }

        Validator::make($normalized, [
            'obligation_status' => ['required', 'in:' . SessionReportCompensation::OBLIGATION_HAS . ',' . SessionReportCompensation::OBLIGATION_NONE],
            'min_sessions' => ['nullable', 'integer', 'min:1'],
            'min_revenue' => ['nullable', 'integer', 'min:1'],
            'agreed_compensation_amount' => $isHasObligation
                ? ['required', 'integer', 'min:1']
                : ['nullable', 'integer', 'min:0'],
            'agreement_notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'obligation_status.required' => 'Status kewajiban ganti rugi wajib dipilih.',
            'obligation_status.in' => 'Status kewajiban ganti rugi tidak valid.',
            'min_sessions.integer' => 'Target minimum sesi harus berupa angka bulat.',
            'min_sessions.min' => 'Target minimum sesi minimal 1 sesi (atau kosongkan jika tidak ada target).',
            'min_revenue.integer' => 'Target minimum omzet harus berupa angka bulat.',
            'min_revenue.min' => 'Target minimum omzet minimal Rp 1 (atau kosongkan jika tidak ada target).',
            'agreed_compensation_amount.required' => 'Nominal ganti rugi yang disepakati wajib diisi ketika ada kewajiban ganti rugi.',
            'agreed_compensation_amount.min' => 'Nominal ganti rugi yang disepakati harus lebih dari Rp 0.',
        ])->validate();

        $agreedAmount = $isHasObligation
            ? (int) $normalized['agreed_compensation_amount']
            : 0;

        return DB::transaction(function () use ($report, $actor, $normalized, $agreedAmount): SessionReportCompensation {
            $lockedReport = SessionReport::query()
                ->with('cabang')
                ->lockForUpdate()
                ->findOrFail($report->id);

            if (! $lockedReport->isExpressSharingProfit()) {
                throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
            }

            $existing = SessionReportCompensation::query()
                ->where('session_report_id', $lockedReport->id)
                ->lockForUpdate()
                ->first();

            $oldSnapshot = $existing?->auditSnapshot();

            if ($existing) {
                $existing->fill([
                    'obligation_status' => $normalized['obligation_status'],
                    'min_sessions' => $normalized['min_sessions'],
                    'min_revenue' => $normalized['min_revenue'],
                    'agreed_compensation_amount' => $agreedAmount,
                    'agreement_notes' => $normalized['agreement_notes'],
                    'updated_by' => $actor->karyawan_id,
                ]);

                $changed = $existing->isDirty();
                if ($changed) {
                    $existing->save();
                }
                $compensation = $existing;
                $action = SessionReportCompensationAuditLog::ACTION_AGREEMENT_UPDATED;
            } else {
                $compensation = SessionReportCompensation::create([
                    'session_report_id' => $lockedReport->id,
                    'obligation_status' => $normalized['obligation_status'],
                    'min_sessions' => $normalized['min_sessions'],
                    'min_revenue' => $normalized['min_revenue'],
                    'agreed_compensation_amount' => $agreedAmount,
                    'agreement_notes' => $normalized['agreement_notes'],
                    'created_by' => $actor->karyawan_id,
                    'updated_by' => $actor->karyawan_id,
                ]);
                $changed = true;
                $action = SessionReportCompensationAuditLog::ACTION_AGREEMENT_CREATED;
            }

            if ($changed) {
                $newSnapshot = $compensation->auditSnapshot();
                $totalPaid = (int) $compensation->validPayments()->sum('amount');
                $effectiveObligation = $compensation->hasObligation() ? (int) $compensation->agreed_compensation_amount : 0;

                $note = $action === SessionReportCompensationAuditLog::ACTION_AGREEMENT_CREATED
                    ? 'Pengaturan kesepakatan ganti rugi dibuat.'
                    : 'Pengaturan kesepakatan ganti rugi diperbarui.';

                if ($totalPaid > $effectiveObligation) {
                    $note .= sprintf(
                        ' Catatan: total pembayaran tercatat (%s) melebihi kewajiban baru (%s).',
                        RupiahHelper::format($totalPaid),
                        RupiahHelper::format($effectiveObligation)
                    );
                }

                SessionReportCompensationAuditLog::create([
                    'compensation_id' => $compensation->id,
                    'session_report_id' => $lockedReport->id,
                    'payment_id' => null,
                    'user_id' => $actor->karyawan_id,
                    'action' => $action,
                    'old_data' => $oldSnapshot,
                    'new_data' => $newSnapshot,
                    'note' => $note,
                    'created_at' => now(),
                ]);
            }

            return $compensation->fresh(['payments', 'auditLogs']);
        });
    }

    /**
     * Catat pembayaran ganti rugi baru (mendukung pembayaran bertahap, anti-duplikasi, dan integrasi keuangan).
     *
     * @param  array<string, mixed>  $input
     */
    public function recordPayment(SessionReport $report, Karyawan $actor, array $input): SessionReportCompensationPayment
    {
        $this->authorizeForReport($actor, $report, 'recordCompensationPayment');

        $methodResolved = $this->resolvePaymentMethod(
            $input['payment_method_id'] ?? null,
            $input['payment_method_name'] ?? $input['payment_method'] ?? null
        );

        $normalized = [
            'amount' => $this->normalizeOptionalMoney($input['amount'] ?? null),
            'payment_date' => $input['payment_date'] ?? null,
            'payment_method_id' => $methodResolved['id'],
            'payment_method_name' => $methodResolved['name'],
            'paid_by' => filled($input['paid_by'] ?? null) ? trim((string) $input['paid_by']) : null,
            'notes' => filled($input['notes'] ?? null) ? trim((string) $input['notes']) : null,
            'evidence_path' => filled($input['evidence_path'] ?? null) ? trim((string) $input['evidence_path']) : null,
            'confirm_overpayment' => (bool) ($input['confirm_overpayment'] ?? false),
            'idempotency_key' => filled($input['idempotency_key'] ?? null) ? trim((string) $input['idempotency_key']) : null,
        ];

        Validator::make($normalized, [
            'amount' => ['required', 'integer', 'min:1'],
            'payment_date' => ['required', 'date'],
            'payment_method_name' => ['required', 'string', 'max:100'],
            'paid_by' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], [
            'amount.required' => 'Nominal pembayaran wajib diisi.',
            'amount.integer' => 'Nominal pembayaran harus berupa angka.',
            'amount.min' => 'Nominal pembayaran harus lebih dari Rp 0 dan tidak boleh negatif.',
            'payment_date.required' => 'Tanggal pembayaran wajib diisi.',
            'payment_date.date' => 'Format tanggal pembayaran tidak valid.',
            'payment_method_name.required' => 'Metode pembayaran wajib dipilih.',
            'paid_by.required' => 'Nama pihak kedua (Dibayarkan Oleh) wajib diisi.',
        ])->validate();

        return DB::transaction(function () use ($report, $actor, $normalized): SessionReportCompensationPayment {
            $lockedReport = SessionReport::query()
                ->with('cabang')
                ->lockForUpdate()
                ->findOrFail($report->id);

            if (! $lockedReport->isExpressSharingProfit()) {
                throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
            }

            $compensation = SessionReportCompensation::query()
                ->where('session_report_id', $lockedReport->id)
                ->lockForUpdate()
                ->first();

            if (! $compensation || ! $compensation->hasObligation()) {
                throw ValidationException::withMessages([
                    'obligation_status' => 'Rekap sesi ini berstatus Tidak Ada Kewajiban Ganti Rugi. Aktifkan kewajiban terlebih dahulu sebelum mencatat pembayaran.',
                ]);
            }

            if ((int) $compensation->agreed_compensation_amount <= 0) {
                throw ValidationException::withMessages([
                    'agreed_compensation_amount' => 'Nominal ganti rugi yang disepakati harus lebih dari Rp 0 sebelum mencatat pembayaran.',
                ]);
            }

            if (filled($normalized['idempotency_key'])) {
                $duplicate = SessionReportCompensationPayment::withTrashed()
                    ->where('compensation_id', $compensation->id)
                    ->where('idempotency_key', $normalized['idempotency_key'])
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Pembayaran ini sudah tercatat sebelumnya (pengiriman ganda dicegah).',
                    ]);
                }
            }

            $currentPaid = (int) $compensation->validPayments()->lockForUpdate()->sum('amount');
            $remaining = max(0, (int) $compensation->agreed_compensation_amount - $currentPaid);
            $newAmount = (int) $normalized['amount'];

            if ($newAmount > $remaining && ! $normalized['confirm_overpayment']) {
                throw ValidationException::withMessages([
                    'amount' => sprintf(
                        'Nominal pembayaran (%s) melebihi sisa kewajiban (%s). Centang konfirmasi kelebihan pembayaran jika Anda yakin ingin melanjutkan.',
                        RupiahHelper::format($newAmount),
                        RupiahHelper::format($remaining)
                    ),
                ]);
            }

            $payment = SessionReportCompensationPayment::create([
                'compensation_id' => $compensation->id,
                'session_report_id' => $lockedReport->id,
                'amount' => $newAmount,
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

            $this->financialService->syncPayment($payment, $actor);

            $auditNote = sprintf(
                'Pembayaran ganti rugi dicatat sebesar %s (%s) dari %s.',
                RupiahHelper::format($payment->amount),
                $payment->payment_method_name,
                $payment->paid_by
            );

            if ($newAmount > $remaining && $normalized['confirm_overpayment']) {
                $auditNote .= ' [Konfirmasi khusus kelebihan pembayaran oleh Admin]';
            }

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
     * Koreksi atau batalkan (void) pembayaran yang sudah tercatat tanpa menghapus histori secara permanen.
     * Setiap perubahan dicatat ke audit log (old_data, new_data, admin, waktu) dan disinkronkan ke Keuangan.
     *
     * @param  array<string, mixed>  $input
     */
    public function correctPayment(SessionReportCompensationPayment $payment, Karyawan $actor, array $input): SessionReportCompensationPayment
    {
        $report = $payment->sessionReport()->with('cabang')->firstOrFail();
        $this->authorizeForReport($actor, $report, 'correctCompensationPayment');

        $targetStatus = (string) ($input['status'] ?? $payment->status ?? SessionReportCompensationPayment::STATUS_VALID);

        $methodResolved = $this->resolvePaymentMethod(
            array_key_exists('payment_method_id', $input) ? $input['payment_method_id'] : $payment->payment_method_id,
            $input['payment_method_name'] ?? $input['payment_method'] ?? $payment->payment_method_name
        );

        $normalized = [
            'amount' => array_key_exists('amount', $input)
                ? $this->normalizeOptionalMoney($input['amount'])
                : (int) $payment->amount,
            'payment_date' => $input['payment_date'] ?? $payment->payment_date?->toDateString(),
            'payment_method_id' => $methodResolved['id'],
            'payment_method_name' => $methodResolved['name'],
            'paid_by' => array_key_exists('paid_by', $input)
                ? (filled($input['paid_by']) ? trim((string) $input['paid_by']) : null)
                : $payment->paid_by,
            'notes' => array_key_exists('notes', $input)
                ? (filled($input['notes']) ? trim((string) $input['notes']) : null)
                : $payment->notes,
            'evidence_path' => array_key_exists('evidence_path', $input)
                ? (filled($input['evidence_path']) ? trim((string) $input['evidence_path']) : null)
                : $payment->evidence_path,
            'status' => $targetStatus,
            'void_reason' => filled($input['void_reason'] ?? null) ? trim((string) $input['void_reason']) : null,
            'correction_reason' => filled($input['correction_reason'] ?? null) ? trim((string) $input['correction_reason']) : null,
            'confirm_overpayment' => (bool) ($input['confirm_overpayment'] ?? false),
        ];

        Validator::make($normalized, [
            'amount' => ['required', 'integer', 'min:1'],
            'payment_date' => ['required', 'date'],
            'payment_method_name' => ['required', 'string', 'max:100'],
            'paid_by' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'evidence_path' => ['nullable', 'string', 'max:500'],
            'status' => ['required', 'in:' . SessionReportCompensationPayment::STATUS_VALID . ',' . SessionReportCompensationPayment::STATUS_VOID],
            'void_reason' => $targetStatus === SessionReportCompensationPayment::STATUS_VOID
                ? ['required', 'string', 'min:3', 'max:500']
                : ['nullable', 'string', 'max:500'],
            'correction_reason' => ['nullable', 'string', 'max:500'],
        ], [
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

        return DB::transaction(function () use ($payment, $actor, $normalized): SessionReportCompensationPayment {
            $lockedPayment = SessionReportCompensationPayment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $compensation = SessionReportCompensation::query()
                ->lockForUpdate()
                ->findOrFail($lockedPayment->compensation_id);

            $lockedReport = SessionReport::query()
                ->with('cabang')
                ->lockForUpdate()
                ->findOrFail($lockedPayment->session_report_id);

            if (! $lockedReport->isExpressSharingProfit()) {
                throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
            }

            if ($normalized['status'] === SessionReportCompensationPayment::STATUS_VALID) {
                if (! $compensation->hasObligation()) {
                    throw ValidationException::withMessages([
                        'status' => 'Tidak dapat mengaktifkan pembayaran ketika status kewajiban adalah Tidak Ada Kewajiban Ganti Rugi.',
                    ]);
                }

                $otherPaid = (int) $compensation->validPayments()
                    ->where('id', '!=', $lockedPayment->id)
                    ->lockForUpdate()
                    ->sum('amount');
                $remainingForThis = max(0, (int) $compensation->agreed_compensation_amount - $otherPaid);
                $newAmount = (int) $normalized['amount'];

                if ($newAmount > $remainingForThis && ! $normalized['confirm_overpayment']) {
                    throw ValidationException::withMessages([
                        'amount' => sprintf(
                            'Nominal koreksi (%s) melebihi sisa kewajiban (%s). Centang konfirmasi kelebihan pembayaran jika memang disengaja.',
                            RupiahHelper::format($newAmount),
                            RupiahHelper::format($remainingForThis)
                        ),
                    ]);
                }
            }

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
            $hasChanges = $lockedPayment->isDirty();

            if (! $hasChanges) {
                return $lockedPayment->fresh(['paymentMethod', 'recorder', 'updater', 'voider', 'financialTransaction']);
            }

            $lockedPayment->save();

            $this->financialService->syncPayment($lockedPayment, $actor);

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
     * Cek otorisasi backend menggunakan sistem permission/policy.
     */
    protected function authorizeForReport(Karyawan $actor, SessionReport $report, string $ability): void
    {
        $isAdminRole = $actor->isSuperAdmin()
            || $actor->hasRole(['superadmin', 'Superadmin'])
            || in_array(strtolower(trim((string) $actor->role?->name)), ['admin', 'super admin', 'super_admin', 'superadmin'], true);

        if (! $report->isExpressSharingProfit()) {
            if (! $isAdminRole) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk mengakses fitur ganti rugi.');
            }

            throw new RuntimeException('Fitur Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.');
        }

        Gate::forUser($actor)->authorize($ability, $report);
    }

    protected function resolveActualSessions(SessionReport $report): int
    {
        $sessions = (int) $report->total_transactions;

        if ($sessions === 0 && $report->transactions()->exists()) {
            $sessions = (int) $report->transactions()->count();
        }

        return max(0, $sessions);
    }

    protected function resolveActualRevenue(SessionReport $report): int
    {
        if ((int) $report->grand_total_amount > 0) {
            return (int) $report->grand_total_amount;
        }

        return max(0, (int) $report->total_cash_amount + (int) $report->total_qris_amount);
    }

    protected function normalizeOptionalInteger(mixed $value): ?int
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
            if (is_numeric($trimmed)) {
                return (int) round((float) $trimmed);
            }

            return RupiahHelper::toInt($trimmed);
        }

        return null;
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
