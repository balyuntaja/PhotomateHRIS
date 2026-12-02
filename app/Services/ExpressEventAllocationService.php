<?php

namespace App\Services;

use App\Models\ApprovalLog;
use App\Models\Cabang;
use App\Models\ExpressEvent;
use App\Models\ExpressEventAuditLog;
use App\Models\ExpressEventRecap;
use App\Models\ExpressEventRecapAllocation;
use App\Models\Invoice;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Utils\RupiahHelper;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ExpressEventAllocationService
{
    public function __construct(
        protected BranchInputModeService $branchInputModeService
    ) {}

    /**
     * Hitung kapasitas total sesi, lembar, dan omzet sumber dari sebuah SessionReport.
     *
     * @return array{sessions: int, sheets: int, revenue: int}
     */
    public function getSourceTotals(SessionReport $report): array
    {
        if ($report->has_audit_correction) {
            $sessions = $report->totalSessionCount();
            $sheets = $report->totalSheetCount();
        } else {
            // 1. Sesi
            if ($report->cabang && $this->branchInputModeService->usesManualSessionInput($report->cabang)) {
                $sessions = (int) ($report->wedding_total_sessions ?: $report->total_transactions ?: $report->total_sessions);
                $sheets = (int) ($report->wedding_total_sheets ?: $report->total_sessions);
            } else {
                $sessions = (int) $report->total_transactions;
                if ($sessions === 0 && $report->relationLoaded('transactions') && $report->transactions->isNotEmpty()) {
                    $sessions = $report->transactions->count();
                }
                $sheets = (int) $report->total_sessions;
                if ($sheets === 0 && $report->relationLoaded('transactions') && $report->transactions->isNotEmpty()) {
                    $sheets = (int) $report->transactions->sum('session_count');
                }
            }

            $sessions = max(0, $sessions ?: (int) $report->total_sessions);
            $sheets = max(0, $sheets ?: (int) $report->wedding_total_sheets);
        }

        // Jika rekap memiliki relasi invoice (terutama Express Sewa), omzet bersumber dari total nilai invoice
        $isExpressSewa = str_contains(strtolower($report->cabang?->nama_cabang ?? ''), 'express sewa');
        $invoice = $report->invoice ?? ($report->invoice_id ? \App\Models\Invoice::find($report->invoice_id) : null);

        if ($isExpressSewa && $invoice) {
            $revenue = (int) round((float) $invoice->total);
        } elseif ($invoice && (int) $report->grand_total_amount === 0 && ! $report->isExpressSharingProfit()) {
            $revenue = (int) round((float) $invoice->total);
        } else {
            $revenue = $report->totalEventRevenue();
        }

        return [
            'sessions' => $sessions,
            'sheets' => $sheets,
            'revenue' => $revenue,
        ];
    }

    /**
     * Total sesi, lembar, dan omzet yang telah dialokasikan ke SEMUA event
     * untuk sebuah SessionReport (opsional mengecualikan alokasi/event tertentu).
     *
     * @return array{sessions: int, sheets: int, revenue: int}
     */
    public function getAllocatedTotals(SessionReport|int $report, ?int $exceptEventId = null): array
    {
        $reportId = $report instanceof SessionReport ? $report->id : $report;

        $query = DB::table('express_event_recap_allocations')
            ->join('express_event_recaps', 'express_event_recaps.id', '=', 'express_event_recap_allocations.express_event_recap_id')
            ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
            ->whereNull('express_events.deleted_at')
            ->where('express_event_recaps.session_report_id', $reportId);

        if ($exceptEventId !== null) {
            $query->where('express_event_recaps.express_event_id', '!=', $exceptEventId);
        }

        $row = $query->selectRaw('
            COALESCE(SUM(allocated_sessions), 0) as total_sessions,
            COALESCE(SUM(allocated_sheets), 0) as total_sheets,
            COALESCE(SUM(allocated_revenue), 0) as total_revenue
        ')->first();

        return [
            'sessions' => (int) ($row?->total_sessions ?? 0),
            'sheets' => (int) ($row?->total_sheets ?? 0),
            'revenue' => (int) ($row?->total_revenue ?? 0),
        ];
    }

    /**
     * Hitung sisa kapasitas sesi, lembar, dan omzet yang belum dialokasikan untuk sebuah rekap.
     *
     * @return array{sessions: int, sheets: int, revenue: int}
     */
    public function getRemainingTotals(SessionReport $report, ?int $exceptEventId = null): array
    {
        $source = $this->getSourceTotals($report);
        $allocated = $this->getAllocatedTotals($report, $exceptEventId);

        $remainingRevenue = max(0, $source['revenue'] - $allocated['revenue']);

        // Jika rekap terhubung ke invoice, periksa agregasi alokasi untuk invoice yang sama
        // agar invoice yang sama tidak dihitung lebih dari satu kali lintas rekap
        if ($report->invoice_id) {
            $allocatedForInvoiceQuery = DB::table('express_event_recap_allocations')
                ->join('express_event_recaps', 'express_event_recaps.id', '=', 'express_event_recap_allocations.express_event_recap_id')
                ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
                ->join('session_reports', 'session_reports.id', '=', 'express_event_recaps.session_report_id')
                ->whereNull('express_events.deleted_at')
                ->where('session_reports.invoice_id', $report->invoice_id);

            if ($exceptEventId !== null) {
                $allocatedForInvoiceQuery->where('express_event_recaps.express_event_id', '!=', $exceptEventId);
            }

            $totalAllocatedInvoice = (int) $allocatedForInvoiceQuery->sum('express_event_recap_allocations.allocated_revenue');
            $remainingRevenue = min($remainingRevenue, max(0, $source['revenue'] - $totalAllocatedInvoice));
        }

        return [
            'sessions' => max(0, $source['sessions'] - $allocated['sessions']),
            'sheets' => max(0, $source['sheets'] - $allocated['sheets']),
            'revenue' => $remainingRevenue,
        ];
    }

    /**
     * Cek apakah sebuah cabang termasuk kategori Express (bukan Janus dan bukan Golio).
     */
    public function isExpressBranch(?string $branchName): bool
    {
        if (blank($branchName)) {
            return false;
        }

        $lower = strtolower(trim($branchName));

        // Strict exclude Janus & Golio
        if (str_contains($lower, 'janus') || str_contains($lower, 'golio')) {
            return false;
        }

        // Include express or wedding
        return str_contains($lower, 'express') || str_contains($lower, 'wedding');
    }

    /**
     * Resolves the event name for a session report according to Express branch rules:
     * - Explicit event_note on the report (including historical data completed by Super Admin) takes priority
     * - Fallback to connected invoice event_name
     * - Historical fallback: match invoice by event_date/report_date & cabang for Self Run / Sewa
     */
    public function resolveReportEventName(SessionReport $report): ?string
    {
        if (filled($report->event_note)) {
            return trim((string) $report->event_note);
        }

        $cabangName = strtolower($report->cabang?->nama_cabang ?? '');
        $invoice = $report->invoice ?? ($report->invoice_id ? Invoice::find($report->invoice_id) : null);

        // Fallback pencocokan invoice berdasarkan tanggal jika invoice_id dan event_note belum diset pada rekap historis
        if (! $invoice && ($report->event_date || $report->report_date) && (str_contains($cabangName, 'self run') || str_contains($cabangName, 'sewa'))) {
            $dateStr = $report->event_date?->toDateString() ?? $report->report_date?->toDateString();
            if ($dateStr) {
                $matchingInvoice = Invoice::query()
                    ->whereDate('event_date', $dateStr)
                    ->whereNotIn('status', [
                        InvoiceSummaryService::STATUS_DRAFT,
                        InvoiceSummaryService::STATUS_CANCELLED,
                    ])
                    ->forCabang($report->cabang)
                    ->first();
                if ($matchingInvoice) {
                    $invoice = $matchingInvoice;
                }
            }
        }

        $trimmed = trim((string) ($invoice?->event_name ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Resolves human-readable branch type for display:
     * Self Run, Sewa, Sharing Profit, or the branch name.
     */
    public function resolveReportBranchType(SessionReport $report): string
    {
        $cabangName = strtolower($report->cabang?->nama_cabang ?? '');
        if (str_contains($cabangName, 'self run')) {
            return 'Self Run';
        }
        if (str_contains($cabangName, 'sewa')) {
            return 'Sewa';
        }
        if (str_contains($cabangName, 'sharing profit')) {
            return 'Sharing Profit';
        }
        return $report->cabang?->nama_cabang ?? 'Express';
    }

    /**
     * Mengambil daftar nama event unik dari rekap sesi Express yang berstatus Approved
     * dan dari daftar Invoice Express yang tersedia.
     *
     * @param int|null $currentEventId
     * @return array<string, string> [event_name => event_name]
     */
    public function getAvailableEventNames(?int $currentEventId = null): array
    {
        $allocatedToOtherEventReportIds = DB::table('express_event_recaps')
            ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
            ->whereNull('express_events.deleted_at')
            ->when($currentEventId !== null, fn ($q) => $q->where('express_event_recaps.express_event_id', '!=', $currentEventId))
            ->pluck('express_event_recaps.session_report_id')
            ->all();

        $reports = SessionReport::query()
            ->where('status', SessionReport::STATUS_APPROVED)
            ->when(! empty($allocatedToOtherEventReportIds), fn ($q) => $q->whereNotIn('id', $allocatedToOtherEventReportIds))
            ->with(['cabang', 'invoice'])
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->get();

        $names = [];
        $seenLower = [];
        $registerName = function (string $value) use (&$names, &$seenLower): void {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return;
            }
            $lower = strtolower($trimmed);
            if (! isset($seenLower[$lower])) {
                $seenLower[$lower] = $trimmed;
                $names[$trimmed] = $trimmed;
            }
        };

        foreach ($reports as $report) {
            if (! $this->isExpressBranch($report->cabang?->nama_cabang)) {
                continue;
            }

            $eventName = $this->resolveReportEventName($report);
            if ($eventName !== null) {
                $registerName($eventName);
            } else {
                // Rekap historis tanpa nama event tetap disediakan opsinya
                $registerName("Rekap {$report->report_number} ({$report->cabang?->nama_cabang})");
            }
        }

        // Sertakan juga nama-nama event dari Invoice Express (Self Run & Sewa)
        $invoices = Invoice::query()
            ->whereNotNull('event_name')
            ->where('event_name', '!=', '')
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->get();

        foreach ($invoices as $inv) {
            if ($inv->isExpressSelfRun() || $inv->isExpressSewa()) {
                $registerName((string) $inv->event_name);
            }
        }

        $alreadyCreatedEvents = ExpressEvent::query()
            ->when($currentEventId !== null, fn ($q) => $q->where('id', '!=', $currentEventId))
            ->whereNotNull('event_name')
            ->get(['id', 'event_name', 'event_id', 'operational_identity_key', 'start_date', 'end_date']);

        // Hanya sembunyikan nama event jika TIDAK ADA lagi rekap/invoice unallocated yang berasal dari identitas event berbeda
        foreach (array_keys($names) as $candidateName) {
            $matchingExisting = $alreadyCreatedEvents->filter(
                fn (ExpressEvent $ev): bool => strcasecmp(trim((string) $ev->event_name), $candidateName) === 0
            );

            if ($matchingExisting->isEmpty()) {
                continue;
            }

            // Cek apakah masih ada grup identitas operasional yang belum terwakili oleh ExpressEvent existing
            $groupsForName = $this->getOperationalIdentityGroupsForEventName($candidateName, $currentEventId);
            $hasUncreatedGroup = false;

            foreach ($groupsForName as $group) {
                $coveredByExisting = $matchingExisting->contains(function (ExpressEvent $ev) use ($group): bool {
                    if ($group['event_id'] !== null && $ev->event_id !== null) {
                        return (int) $ev->event_id === (int) $group['event_id'];
                    }
                    if ($group['identity_key'] !== null && filled($ev->operational_identity_key)) {
                        return $ev->operational_identity_key === $group['identity_key'];
                    }

                    $evStart = $ev->start_date?->toDateString();
                    $evEnd = $ev->end_date?->toDateString();

                    return $evStart !== null
                        && $evEnd !== null
                        && $group['start_date'] <= $evEnd
                        && $group['end_date'] >= $evStart;
                });

                if (! $coveredByExisting) {
                    $hasUncreatedGroup = true;
                    break;
                }
            }

            if (! $hasUncreatedGroup) {
                unset($names[$candidateName]);
            }
        }

        // Jika dalam mode Edit, pastikan nama event saat ini tetap ada dalam daftar opsi
        if ($currentEventId !== null) {
            $currentEvent = ExpressEvent::find($currentEventId);
            if ($currentEvent && ! blank($currentEvent->event_name)) {
                $names[$currentEvent->event_name] = $currentEvent->event_name;
            }
        }

        ksort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * Kelompokkan rekap sesi unallocated dengan nama event tertentu ke dalam bucket
     * identitas event operasional yang terpisah (mencegah penggabungan event berbeda bernama sama).
     *
     * @return array<string, array{
     *     identity_key: string,
     *     label: string,
     *     event_id: int|null,
     *     invoice_id: int|null,
     *     start_date: string,
     *     end_date: string,
     *     recaps: Collection<int, array<string, mixed>>
     * }>
     */
    public function getOperationalIdentityGroupsForEventName(?string $eventName, ?int $currentEventId = null): array
    {
        if (blank($eventName)) {
            return [];
        }

        $recaps = $this->getEligibleRecapsForEventName($eventName, $currentEventId);
        if ($recaps->isEmpty()) {
            return [];
        }

        $reportModels = SessionReport::with(['cabang', 'event', 'invoice'])
            ->whereIn('id', $recaps->pluck('id')->all())
            ->get()
            ->keyBy('id');

        $buckets = [];

        foreach ($recaps as $recapItem) {
            /** @var SessionReport|null $model */
            $model = $reportModels->get($recapItem['id']);
            if (! $model) {
                continue;
            }

            $identity = $model->resolveOperationalEventIdentity();
            $rawDate = $recapItem['raw_date'] ?? now()->toDateString();

            $matchedBucketKey = null;

            if ($identity['has_explicit_id']) {
                $matchedBucketKey = isset($buckets[$identity['key']]) ? $identity['key'] : null;
                $bucketKey = $matchedBucketKey ?? $identity['key'];
            } else {
                // Untuk manual Sharing Profit tanpa ID eksplisit, hanya gabungkan bila tanggal berurutan langsung (H-1 s/d H+1)
                foreach ($buckets as $bKey => $bucket) {
                    if ($bucket['has_explicit_id'] || $bucket['operational_type'] !== $identity['operational_type']) {
                        continue;
                    }
                    $minAllowed = \Carbon\Carbon::parse($bucket['start_date'])->subDay()->toDateString();
                    $maxAllowed = \Carbon\Carbon::parse($bucket['end_date'])->addDay()->toDateString();
                    if ($rawDate >= $minAllowed && $rawDate <= $maxAllowed) {
                        $matchedBucketKey = $bKey;
                        break;
                    }
                }
                $bucketKey = $matchedBucketKey ?? $identity['key'];
            }

            if (! isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'identity_key' => $bucketKey,
                    'has_explicit_id' => $identity['has_explicit_id'],
                    'operational_type' => $identity['operational_type'],
                    'event_id' => $identity['event_id'],
                    'invoice_id' => $identity['invoice_id'],
                    'start_date' => $rawDate,
                    'end_date' => $rawDate,
                    'recaps' => collect([$recapItem]),
                ];
            } else {
                $buckets[$bucketKey]['start_date'] = min($buckets[$bucketKey]['start_date'], $rawDate);
                $buckets[$bucketKey]['end_date'] = max($buckets[$bucketKey]['end_date'], $rawDate);
                $buckets[$bucketKey]['recaps']->push($recapItem);
            }
        }

        foreach ($buckets as $k => $b) {
            $startFmt = \Carbon\Carbon::parse($b['start_date'])->format('d/m/Y');
            $endFmt = \Carbon\Carbon::parse($b['end_date'])->format('d/m/Y');
            $rangeStr = $startFmt === $endFmt ? $startFmt : "{$startFmt} - {$endFmt}";
            $recapCount = $b['recaps']->count();
            $idBadge = $b['event_id']
                ? "Event ID #{$b['event_id']}"
                : ($b['invoice_id'] ? "Invoice ID #{$b['invoice_id']}" : 'Operasional');

            $buckets[$k]['label'] = "{$eventName} · {$rangeStr} ({$recapCount} rekap · {$idBadge})";
        }

        return $buckets;
    }

    /**
     * Mengambil rekap sesi Express yang relevan dengan nama event terpilih,
     * berstatus Approved, dan belum dialokasikan ke Event HPP lain.
     *
     * @param string|null $eventName
     * @param int|null $currentEventId
     * @return Collection<int, array<string, mixed>>
     */
    public function getEligibleRecapsForEventName(?string $eventName, ?int $currentEventId = null): Collection
    {
        $allocatedToOtherEventReportIds = DB::table('express_event_recaps')
            ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
            ->whereNull('express_events.deleted_at')
            ->when($currentEventId !== null, fn ($q) => $q->where('express_event_recaps.express_event_id', '!=', $currentEventId))
            ->pluck('express_event_recaps.session_report_id')
            ->all();

        $reports = SessionReport::query()
            ->where('status', SessionReport::STATUS_APPROVED)
            ->when(! empty($allocatedToOtherEventReportIds), fn ($q) => $q->whereNotIn('id', $allocatedToOtherEventReportIds))
            ->with(['cabang', 'invoice', 'transactions', 'crews'])
            ->orderBy('report_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $trimmedTarget = blank($eventName) ? null : trim($eventName);

        return $reports
            ->filter(function (SessionReport $report) use ($trimmedTarget, $currentEventId) {
                if (! $this->isExpressBranch($report->cabang?->nama_cabang)) {
                    return false;
                }

                // Jika nama event belum dipilih, tampilkan semua rekap express yang eligible
                if ($trimmedTarget === null) {
                    return true;
                }

                $reportEventName = $this->resolveReportEventName($report);
                if ($reportEventName !== null && strcasecmp($reportEventName, $trimmedTarget) === 0) {
                    return true;
                }

                // Cek fallback rekap historis
                $fallbackName = "Rekap {$report->report_number} ({$report->cabang?->nama_cabang})";
                if (strcasecmp($fallbackName, $trimmedTarget) === 0) {
                    return true;
                }

                if ($currentEventId !== null) {
                    return DB::table('express_event_recaps')
                        ->where('express_event_id', $currentEventId)
                        ->where('session_report_id', $report->id)
                        ->exists();
                }

                return false;
            })
            ->map(function (SessionReport $report) use ($currentEventId) {
                $source = $this->getSourceTotals($report);
                $allocatedExceptCurrent = $this->getAllocatedTotals($report, $currentEventId);

                $remainingForEvent = [
                    'sessions' => max(0, $source['sessions'] - $allocatedExceptCurrent['sessions']),
                    'sheets' => max(0, $source['sheets'] - $allocatedExceptCurrent['sheets']),
                    'revenue' => max(0, $source['revenue'] - $allocatedExceptCurrent['revenue']),
                ];

                $branchType = $this->resolveReportBranchType($report);
                $dateStr = $this->formatRecapDisplayDate($report);
                $revStr = RupiahHelper::format($source['revenue']);
                $label = "{$report->report_number} · {$branchType} ({$dateStr}) — {$source['sessions']} sesi · {$source['sheets']} lbr · {$revStr}";

                return [
                    'id' => $report->id,
                    'report_number' => $report->report_number,
                    'report_date' => $report->report_date?->format('d/m/Y') ?? '-',
                    'event_date' => $report->event_date?->format('d/m/Y'),
                    'event_name' => $this->resolveReportEventName($report),
                    'raw_date' => $report->event_date?->toDateString() ?? $report->report_date?->toDateString(),
                    'cabang_name' => $report->cabang?->nama_cabang ?? '-',
                    'branch_type' => $branchType,
                    'label' => $label,
                    'source_sessions' => $source['sessions'],
                    'source_sheets' => $source['sheets'],
                    'source_revenue' => $source['revenue'],
                    'remaining_sessions' => $remainingForEvent['sessions'],
                    'remaining_sheets' => $remainingForEvent['sheets'],
                    'remaining_revenue' => $remainingForEvent['revenue'],
                ];
            })
            ->values();
    }

    /**
     * Ambil seluruh rekap sesi Express yang sudah approved dan masih memiliki sisa alokasi
     * (atau sudah terhubung ke event yang sedang diedit).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getEligibleRecaps(?int $currentEventId = null): Collection
    {
        $allocatedToOtherEventReportIds = DB::table('express_event_recaps')
            ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
            ->whereNull('express_events.deleted_at')
            ->when($currentEventId !== null, fn ($q) => $q->where('express_event_recaps.express_event_id', '!=', $currentEventId))
            ->pluck('express_event_recaps.session_report_id')
            ->all();

        $reports = SessionReport::query()
            ->where('status', SessionReport::STATUS_APPROVED)
            ->when(! empty($allocatedToOtherEventReportIds), fn ($q) => $q->whereNotIn('id', $allocatedToOtherEventReportIds))
            ->with(['cabang', 'crews', 'transactions', 'invoice'])
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->get();

        return $reports
            ->filter(fn (SessionReport $r) => $this->isExpressBranch($r->cabang?->nama_cabang))
            ->map(function (SessionReport $report) use ($currentEventId) {
                $source = $this->getSourceTotals($report);
                $allocatedGlobal = $this->getAllocatedTotals($report);
                $allocatedExceptCurrent = $this->getAllocatedTotals($report, $currentEventId);

                $remainingForEvent = [
                    'sessions' => max(0, $source['sessions'] - $allocatedExceptCurrent['sessions']),
                    'sheets' => max(0, $source['sheets'] - $allocatedExceptCurrent['sheets']),
                    'revenue' => max(0, $source['revenue'] - $allocatedExceptCurrent['revenue']),
                ];

                $branchType = $this->resolveReportBranchType($report);
                $dateStr = $this->formatRecapDisplayDate($report);
                $revStr = RupiahHelper::format($source['revenue']);
                $label = "{$report->report_number} · {$branchType} ({$dateStr}) — {$source['sessions']} sesi · {$source['sheets']} lbr · {$revStr}";

                return [
                    'id' => $report->id,
                    'report_number' => $report->report_number,
                    'report_date' => $report->report_date?->format('d/m/Y') ?? '-',
                    'event_date' => $report->event_date?->format('d/m/Y'),
                    'event_name' => $this->resolveReportEventName($report),
                    'raw_date' => $report->event_date?->toDateString() ?? $report->report_date?->toDateString(),
                    'cabang_name' => $report->cabang?->nama_cabang ?? '-',
                    'branch_type' => $branchType,
                    'label' => $label,
                    'crews' => $report->crew_names,
                    'source_sessions' => $source['sessions'],
                    'source_sheets' => $source['sheets'],
                    'source_revenue' => $source['revenue'],
                    'allocated_sessions' => $allocatedGlobal['sessions'],
                    'allocated_sheets' => $allocatedGlobal['sheets'],
                    'allocated_revenue' => $allocatedGlobal['revenue'],
                    'remaining_sessions' => $remainingForEvent['sessions'],
                    'remaining_sheets' => $remainingForEvent['sheets'],
                    'remaining_revenue' => $remainingForEvent['revenue'],
                    'is_fully_allocated' => $remainingForEvent['sheets'] === 0 && $remainingForEvent['revenue'] === 0,
                ];
            })
            ->filter(function ($item) use ($currentEventId) {
                // Selalu sertakan jika masih memiliki sisa lembar/omzet atau jika sudah ada alokasi pada currentEventId
                if ($item['remaining_sheets'] > 0 || $item['remaining_revenue'] > 0) {
                    return true;
                }

                if ($currentEventId !== null) {
                    return ExpressEventRecap::where('express_event_id', $currentEventId)
                        ->where('session_report_id', $item['id'])
                        ->exists();
                }

                return false;
            })
            ->values();
    }

    /**
     * Periksa apakah payload alokasi mengubah jumlah sesi atau lembar pada rekap
     * yang sudah terhubung ke event ini (koreksi data sumber).
     */
    public function hasSessionOrSheetCorrections(ExpressEvent $event, array $allocationsData): bool
    {
        if (! $event->exists || $allocationsData === []) {
            return false;
        }

        $existingByReportId = ExpressEventRecap::query()
            ->where('express_event_id', $event->id)
            ->with('allocations')
            ->get()
            ->keyBy('session_report_id');

        foreach ($allocationsData as $item) {
            $reportId = (int) ($item['session_report_id'] ?? 0);
            if ($reportId <= 0) {
                continue;
            }

            /** @var ExpressEventRecap|null $existingRecap */
            $existingRecap = $existingByReportId->get($reportId);
            $existingAllocation = $existingRecap?->allocations->sortByDesc('id')->first();
            if (! $existingAllocation) {
                continue;
            }

            $allocSessions = (int) ($item['allocated_sessions'] ?? 0);
            $allocSheets = (int) ($item['allocated_sheets'] ?? 0);

            if ($allocSessions !== (int) $existingAllocation->allocated_sessions
                || $allocSheets !== (int) $existingAllocation->allocated_sheets) {
                return true;
            }
        }

        return false;
    }

    /**
     * Simpan alokasi rekap sesi untuk sebuah event secara transaksional dengan row locking.
     * Perubahan jumlah sesi/lembar pada alokasi yang sudah terhubung melakukan
     * sinkronisasi dua arah ke SessionReport, Inventory Kertas Foto, dan audit log.
     *
     * @param ExpressEvent $event
     * @param array<int, array{session_report_id: int, allocated_sessions: int, allocated_sheets: int, allocated_revenue: int, notes?: string|null}> $allocationsData
     * @return ExpressEvent
     */
    public function syncAllocations(
        ExpressEvent $event,
        array $allocationsData,
        ?Karyawan $actor = null,
        ?string $correctionReason = null
    ): ExpressEvent {
        return DB::transaction(function () use ($event, $allocationsData, $actor, $correctionReason) {
            // Lock event for update
            $lockedEvent = ExpressEvent::where('id', $event->id)->lockForUpdate()->firstOrFail();

            if ($lockedEvent->isFinalized()) {
                throw new RuntimeException('Event telah berstatus finalized dan tidak dapat diubah tanpa proses pembukaan kembali (reopen).');
            }

            $effectiveActor = $actor ?? (Auth::user() instanceof Karyawan ? Auth::user() : null);
            $trimmedReason = trim((string) ($correctionReason ?? ''));

            $oldSnapshot = [
                'allocations' => $lockedEvent->allocations()->get()->toArray(),
                'reconciliation_status' => $lockedEvent->reconciliation_status,
            ];

            $existingEventRecaps = ExpressEventRecap::query()
                ->where('express_event_id', $lockedEvent->id)
                ->with('allocations')
                ->get()
                ->keyBy('session_report_id');

            $seenReportIds = [];
            $seenExplicitEventIds = [];
            $allRecapsComplete = true;
            $hasAnyAllocation = false;
            $correctionLogs = [];

            // Track active recap IDs to delete removed ones
            $activeRecapIds = [];

            foreach ($allocationsData as $item) {
                $reportId = (int) $item['session_report_id'];

                if (in_array($reportId, $seenReportIds, true)) {
                    throw new RuntimeException("Duplikasi rekap: Rekap ID #{$reportId} tidak boleh dimasukkan lebih dari satu kali pada event yang sama.");
                }
                $seenReportIds[] = $reportId;

                // Lock the source session report to prevent concurrent over-allocation
                $report = SessionReport::where('id', $reportId)->lockForUpdate()->first();
                if (! $report) {
                    throw new RuntimeException("Rekap Sesi ID #{$reportId} tidak ditemukan.");
                }

                if ($report->status !== SessionReport::STATUS_APPROVED) {
                    throw new RuntimeException("Rekap {$report->report_number} belum berstatus APPROVED dan tidak dapat dialokasikan.");
                }

                if ($report->event_id !== null && (int) $report->event_id > 0) {
                    $seenExplicitEventIds[] = (int) $report->event_id;
                    if (count(array_unique($seenExplicitEventIds)) > 1) {
                        throw new RuntimeException("Rekap {$report->report_number} memiliki ID Event Operasional berbeda. Dua event berbeda tidak boleh digabungkan dalam satu Event HPP.");
                    }
                }

                if (! $this->isExpressBranch($report->cabang?->nama_cabang)) {
                    throw new RuntimeException("Rekap {$report->report_number} bukan merupakan cabang Express.");
                }

                // Satu rekap sesi hanya boleh terhubung ke satu Event HPP
                $isAllocatedElsewhere = DB::table('express_event_recaps')
                    ->join('express_events', 'express_events.id', '=', 'express_event_recaps.express_event_id')
                    ->whereNull('express_events.deleted_at')
                    ->where('express_event_recaps.session_report_id', $reportId)
                    ->where('express_event_recaps.express_event_id', '!=', $lockedEvent->id)
                    ->exists();

                if ($isAllocatedElsewhere) {
                    throw new RuntimeException("Rekap {$report->report_number} sudah dialokasikan ke Event HPP lain. Satu rekap sesi hanya boleh terhubung ke satu Event HPP.");
                }

                // Nama event harus konsisten antara invoice, rekap sesi, dan Event HPP
                $reportEventName = $this->resolveReportEventName($report);
                if (! empty($reportEventName) && ! empty($lockedEvent->event_name) && strcasecmp(trim($reportEventName), trim($lockedEvent->event_name)) !== 0) {
                    throw new RuntimeException("Nama event pada rekap {$report->report_number} ('{$reportEventName}') tidak sesuai dengan Nama Event HPP ('{$lockedEvent->event_name}').");
                }

                $allocSessions = (int) ($item['allocated_sessions'] ?? 0);
                $allocSheets = (int) ($item['allocated_sheets'] ?? 0);
                $allocRevenue = (int) ($item['allocated_revenue'] ?? 0);
                $notes = $item['notes'] ?? null;

                // Validation rules
                if ($allocSessions < 0 || $allocSheets < 0 || $allocRevenue < 0) {
                    throw new RuntimeException("Nilai alokasi pada rekap {$report->report_number} tidak boleh bernilai negatif.");
                }

                /** @var ExpressEventRecap|null $existingRecap */
                $existingRecap = $existingEventRecaps->get($reportId);
                $existingAllocation = $existingRecap?->allocations->sortByDesc('id')->first();
                $isSourceCorrection = $existingAllocation !== null
                    && ($allocSessions !== (int) $existingAllocation->allocated_sessions
                        || $allocSheets !== (int) $existingAllocation->allocated_sheets);

                $source = $this->getSourceTotals($report);
                $allocatedElsewhere = $this->getAllocatedTotals($report, $lockedEvent->id);

                $maxSessions = $source['sessions'] - $allocatedElsewhere['sessions'];
                $maxSheets = $source['sheets'] - $allocatedElsewhere['sheets'];
                $maxRevenue = $source['revenue'] - $allocatedElsewhere['revenue'];

                $usesLinkedInvoiceRevenue = $lockedEvent->requiresInvoice() && $lockedEvent->hasLinkedInvoices();

                if ($isSourceCorrection) {
                    if (! $effectiveActor instanceof Karyawan || ! $effectiveActor->isAdminOrSuperAdmin()) {
                        throw new AuthorizationException('Hanya Admin atau Super Admin yang dapat melakukan koreksi jumlah sesi atau lembar pada rekap sumber.');
                    }

                    if (mb_strlen($trimmedReason) < 3) {
                        throw ValidationException::withMessages([
                            'data.correction_reason' => 'Alasan koreksi wajib diisi (minimal 3 karakter) ketika mengubah jumlah sesi atau lembar pada alokasi rekap yang sudah terhubung.',
                        ]);
                    }

                    if ($allocSessions < 1 || $allocSheets < 1) {
                        throw new RuntimeException("Koreksi alokasi pada rekap {$report->report_number} minimal harus memiliki 1 sesi dan 1 lembar.");
                    }

                    if ($allocatedElsewhere['sessions'] > 0 || $allocatedElsewhere['sheets'] > 0) {
                        throw new RuntimeException("Rekap {$report->report_number} memiliki alokasi di Event HPP lain sehingga koreksi dua arah tidak dapat dijalankan.");
                    }

                    if (! $usesLinkedInvoiceRevenue && $allocRevenue > $maxRevenue) {
                        throw new RuntimeException("Alokasi omzet (Rp " . number_format($allocRevenue, 0, ',', '.') . ") pada rekap {$report->report_number} melebihi sisa yang tersedia (Rp " . number_format($maxRevenue, 0, ',', '.') . " dari total Rp " . number_format($source['revenue'], 0, ',', '.') . ").");
                    }

                    $beforeReportSessions = $report->totalSessionCount();
                    $beforeReportSheets = $report->totalSheetCount();
                    $beforeAllocSessions = (int) $existingAllocation->allocated_sessions;
                    $beforeAllocSheets = (int) $existingAllocation->allocated_sheets;

                    // Sinkronisasi dua arah: perbarui jumlah sesi & lembar pada SessionReport
                    // tanpa mengubah nilai omzet tunai/QRIS/grand total atau nominal transaksi keuangan.
                    $report->allowAuthorizedApprovedMutation(true);
                    $report->total_transactions = $allocSessions;
                    $report->total_sessions = $allocSheets;
                    if ($report->usesManualSessionInput()) {
                        $report->wedding_total_sessions = $allocSessions;
                        $report->wedding_total_sheets = $allocSheets;
                    }
                    $report->saveQuietly();
                    $report->allowAuthorizedApprovedMutation(false);

                    app(BranchBonusService::class)->syncDailyBonusAmounts($report);

                    $inventoryContext = "koreksi alokasi Manajemen HPP ({$lockedEvent->event_name}): {$trimmedReason}";
                    app(SessionReportInventoryService::class)->adjustExistingLinkedReportDelta(
                        $report,
                        $effectiveActor,
                        $inventoryContext
                    );

                    $actorName = $effectiveActor->nama_lengkap ?? 'Admin';
                    $correctedAt = now();
                    $timestampLabel = $correctedAt->translatedFormat('d F Y H:i');

                    $changeDescriptions = [];
                    if ($beforeReportSessions !== $allocSessions) {
                        $changeDescriptions[] = "Total sesi {$beforeReportSessions} -> {$allocSessions}";
                    }
                    if ($beforeReportSheets !== $allocSheets) {
                        $changeDescriptions[] = "Total lembar {$beforeReportSheets} -> {$allocSheets}";
                    }
                    if ($changeDescriptions === []) {
                        if ($beforeAllocSessions !== $allocSessions) {
                            $changeDescriptions[] = "Alokasi sesi {$beforeAllocSessions} -> {$allocSessions}";
                        }
                        if ($beforeAllocSheets !== $allocSheets) {
                            $changeDescriptions[] = "Alokasi lembar {$beforeAllocSheets} -> {$allocSheets}";
                        }
                    }

                    $changeDescription = implode('; ', $changeDescriptions);
                    $approvalNote = "Koreksi dari Manajemen HPP ({$lockedEvent->event_name}) — {$report->report_number}: "
                        . $changeDescription
                        . ". Oleh {$actorName} ({$timestampLabel}). Alasan: {$trimmedReason}";

                    ApprovalLog::create([
                        'session_report_id' => $report->id,
                        'user_id' => $effectiveActor->karyawan_id,
                        'action' => 'ALLOCATION_CORRECTED',
                        'note' => $approvalNote,
                        'created_at' => $correctedAt,
                    ]);

                    $correctionLogs[] = [
                        'session_report_id' => $report->id,
                        'report_number' => $report->report_number,
                        'before' => [
                            'report_sessions' => $beforeReportSessions,
                            'report_sheets' => $beforeReportSheets,
                            'allocated_sessions' => $beforeAllocSessions,
                            'allocated_sheets' => $beforeAllocSheets,
                        ],
                        'after' => [
                            'report_sessions' => $allocSessions,
                            'report_sheets' => $allocSheets,
                            'allocated_sessions' => $allocSessions,
                            'allocated_sheets' => $allocSheets,
                        ],
                        'summary' => $approvalNote,
                    ];

                    $report->refresh();
                    $report->loadMissing(['cabang', 'transactions']);
                    $source = $this->getSourceTotals($report);
                    $maxSessions = $source['sessions'] - $allocatedElsewhere['sessions'];
                    $maxSheets = $source['sheets'] - $allocatedElsewhere['sheets'];
                    $maxRevenue = $source['revenue'] - $allocatedElsewhere['revenue'];
                } else {
                    if ($allocSessions > $maxSessions) {
                        throw new RuntimeException("Alokasi sesi ({$allocSessions}) pada rekap {$report->report_number} melebihi sisa yang tersedia ({$maxSessions} dari total {$source['sessions']}).");
                    }

                    if ($allocSheets > $maxSheets) {
                        throw new RuntimeException("Alokasi lembar ({$allocSheets}) pada rekap {$report->report_number} melebihi sisa yang tersedia ({$maxSheets} dari total {$source['sheets']}).");
                    }

                    if (! $usesLinkedInvoiceRevenue && $allocRevenue > $maxRevenue) {
                        throw new RuntimeException("Alokasi omzet (Rp " . number_format($allocRevenue, 0, ',', '.') . ") pada rekap {$report->report_number} melebihi sisa yang tersedia (Rp " . number_format($maxRevenue, 0, ',', '.') . " dari total Rp " . number_format($source['revenue'], 0, ',', '.') . ").");
                    }
                }

                if ($allocSessions > 0 || $allocSheets > 0 || $allocRevenue > 0) {
                    $hasAnyAllocation = true;
                }

                // Check if this source report has remaining unallocated
                $remainingAfterThis = [
                    'sheets' => $maxSheets - $allocSheets,
                    'revenue' => $maxRevenue - $allocRevenue,
                ];
                if ($remainingAfterThis['sheets'] > 0 || $remainingAfterThis['revenue'] > 0) {
                    $allRecapsComplete = false;
                }

                // Create or find ExpressEventRecap
                $eventRecap = ExpressEventRecap::firstOrCreate([
                    'express_event_id' => $lockedEvent->id,
                    'session_report_id' => $reportId,
                ], [
                    'status' => ExpressEventRecap::STATUS_ACTIVE,
                ]);

                $activeRecapIds[] = $eventRecap->id;

                // Update or create allocation
                ExpressEventRecapAllocation::updateOrCreate([
                    'express_event_recap_id' => $eventRecap->id,
                ], [
                    'allocated_sessions' => $allocSessions,
                    'allocated_sheets' => $allocSheets,
                    'allocated_revenue' => $allocRevenue,
                    'notes' => $notes,
                ]);
            }

            // Remove any recaps detached
            ExpressEventRecap::where('express_event_id', $lockedEvent->id)
                ->whereNotIn('id', $activeRecapIds)
                ->delete();

            // Determine reconciliation status
            if (! $hasAnyAllocation || empty($allocationsData)) {
                $newReconStatus = ExpressEvent::RECON_UNALLOCATED;
            } elseif ($allRecapsComplete) {
                $newReconStatus = ExpressEvent::RECON_FULLY_ALLOCATED;
            } else {
                $newReconStatus = ExpressEvent::RECON_PARTIAL;
            }

            // If previously confirmed and recalculation is required
            $newHppStatus = $lockedEvent->hpp_status;
            if ($lockedEvent->hpp_status === ExpressEvent::HPP_CONFIRMED) {
                if ($correctionLogs !== []) {
                    // Koreksi dua arah telah menyelaraskan rekap sumber & event; HPP siap direview/konfirmasi ulang
                    $newHppStatus = $lockedEvent->hpp_rate_per_sheet !== null
                        ? ExpressEvent::HPP_CALCULATED
                        : ExpressEvent::HPP_DRAFT;
                } else {
                    $newReconStatus = ExpressEvent::RECON_NEEDS_REVIEW;
                }
            }

            $eventUpdatePayload = [
                'operational_type' => $lockedEvent->resolved_operational_type,
                'reconciliation_status' => $newReconStatus,
                'hpp_status' => $newHppStatus,
            ];

            $uniqueExplicitEventIds = array_values(array_unique($seenExplicitEventIds));
            if (count($uniqueExplicitEventIds) === 1 && Schema::hasColumn('express_events', 'event_id')) {
                $eventUpdatePayload['event_id'] = $uniqueExplicitEventIds[0];
                $eventUpdatePayload['operational_identity_key'] = 'event:' . $uniqueExplicitEventIds[0];
            }

            $lockedEvent->update($eventUpdatePayload);

            // Selaraskan start_date & end_date dengan seluruh rekap sesi APPROVED yang aktif
            app(ExpressEventSyncService::class)->recalculateEventDatesAndMetadata($lockedEvent);

            if ($lockedEvent->requiresInvoice() && $lockedEvent->hasLinkedInvoices()) {
                app(ExpressEventInvoiceService::class)->syncEventInvoiceAllocations($lockedEvent);
            }

            $lockedEvent->unsetRelation('latestHpp');
            $lockedEvent->load('latestHpp');
            if ($lockedEvent->latestHpp && ! $lockedEvent->isPosted() && $lockedEvent->hpp_rate_per_sheet !== null) {
                $preview = app(ExpressEventHppService::class)->calculatePreview($lockedEvent);
                $lockedEvent->latestHpp->update([
                    'total_sessions' => $preview['total_sessions'],
                    'total_sheets' => $preview['total_sheets'],
                    'total_revenue' => $preview['total_revenue'],
                    'total_hpp' => $preview['total_hpp'],
                    'gross_profit' => $preview['gross_profit'],
                    'calculated_at' => now(),
                ]);
            }

            // Audit log
            if ($correctionLogs !== []) {
                $beforeCorrections = array_map(fn (array $log): array => [
                    'session_report_id' => $log['session_report_id'],
                    'report_number' => $log['report_number'],
                    'before' => $log['before'],
                ], $correctionLogs);

                ExpressEventAuditLog::record(
                    $lockedEvent,
                    'ALLOCATION_CORRECTED',
                    array_merge($oldSnapshot, ['corrections' => $beforeCorrections]),
                    [
                        'allocations' => $lockedEvent->allocations()->get()->toArray(),
                        'reconciliation_status' => $newReconStatus,
                        'corrections' => $correctionLogs,
                        'corrected_by_id' => $effectiveActor?->karyawan_id,
                        'corrected_by_name' => $effectiveActor?->nama_lengkap,
                        'corrected_at' => now()->toIso8601String(),
                        'reason' => $trimmedReason,
                    ],
                    implode(' | ', array_column($correctionLogs, 'summary')),
                    $effectiveActor?->karyawan_id
                );
            } else {
                ExpressEventAuditLog::record(
                    $lockedEvent,
                    'ALLOCATED',
                    $oldSnapshot,
                    [
                        'allocations' => $lockedEvent->allocations()->get()->toArray(),
                        'reconciliation_status' => $newReconStatus,
                    ],
                    'Alokasi rekap sesi diperbarui',
                    $effectiveActor?->karyawan_id
                );
            }

            return $lockedEvent->fresh(['recaps.allocations', 'recaps.sessionReport']);
        });
    }

    /**
     * Periksa apakah ada ketidaksesuaian alokasi pada event (misal rekap sumber berubah).
     */
    public function checkReconciliationIntegrity(ExpressEvent $event): bool
    {
        $event->loadMissing(['recaps.allocations', 'recaps.sessionReport', 'invoices']);

        $usesLinkedInvoiceRevenue = $event->requiresInvoice() && $event->hasLinkedInvoices();

        foreach ($event->recaps as $recap) {
            $report = $recap->sessionReport;
            if (! $report || $report->status !== SessionReport::STATUS_APPROVED) {
                $event->update(['reconciliation_status' => ExpressEvent::RECON_NEEDS_REVIEW]);
                return false;
            }

            $source = $this->getSourceTotals($report);
            $totalAllocatedAcrossEvents = $this->getAllocatedTotals($report);

            if ($totalAllocatedAcrossEvents['sheets'] > $source['sheets']
                || (! $usesLinkedInvoiceRevenue && $totalAllocatedAcrossEvents['revenue'] > $source['revenue'])) {
                $event->update(['reconciliation_status' => ExpressEvent::RECON_NEEDS_REVIEW]);
                return false;
            }
        }

        return true;
    }

    protected function formatRecapDisplayDate(SessionReport $report): string
    {
        $eventDate = $report->event_date?->format('d/m/Y');
        $reportDate = $report->report_date?->format('d/m/Y');

        if ($eventDate && $reportDate && $eventDate !== $reportDate) {
            return "Event {$eventDate} · Sesi {$reportDate}";
        }

        return $eventDate ?? $reportDate ?? '-';
    }
}
