<?php

namespace App\Services;

use App\Models\BoothSessionHpp;
use App\Models\ExpressEvent;
use App\Models\ExpressEventAuditLog;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class HppBulkActionService
{
    /** @return array{success: array<int, array{label: string}>, failed: array<int, array{label: string, reason: string}>} */
    public function run(string $action, array $keys, Karyawan $actor, array $data = []): array
    {
        abort_unless($actor->isAdminOrSuperAdmin(), 403, 'Bulk Actions Manajemen HPP hanya dapat digunakan Admin atau Super Admin.');
        abort_unless(in_array($action, ['reopen', 'fix', 'edit', 'delete'], true), 422, 'Aksi Bulk HPP tidak dikenal.');
        abort_if(count($keys) > 200, 422, 'Maksimal 200 event dapat diproses dalam satu kali aksi.');

        if ($action === 'reopen' && blank($data['reason'] ?? null)) {
            throw new \InvalidArgumentException('Alasan Reopen HPP wajib diisi.');
        }
        if ($action === 'edit' && empty($data['update_notes'])) {
            throw new \InvalidArgumentException('Pilih minimal satu field untuk diubah.');
        }

        $result = ['success' => [], 'failed' => []];
        foreach (array_values(array_unique($keys)) as $key) {
            [$kind, $id] = $this->parseKey((string) $key);
            $label = $this->labelFor($kind, $id);

            try {
                DB::transaction(function () use ($action, $kind, $id, $actor, $data): void {
                    if ($kind === 'booth') {
                        $record = BoothSessionHpp::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                        Gate::forUser($actor)->authorize($action === 'reopen' ? 'reopen' : 'view', $record);
                        $this->applyBooth($action, $record, $actor, $data);
                        return;
                    }

                    $event = ExpressEvent::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                    Gate::forUser($actor)->authorize($action === 'reopen' ? 'reopen' : 'manageHpp', $event);
                    $this->applyExpress($action, $event, $actor, $data);
                });
                $result['success'][] = ['label' => $label];
            } catch (Throwable $exception) {
                $result['failed'][] = ['label' => $label, 'reason' => $exception->getMessage()];
            }
        }

        return $result;
    }

    private function parseKey(string $key): array
    {
        if (! preg_match('/^(booth|express):(\d+)$/', $key, $matches)) {
            throw new \InvalidArgumentException('Pilihan event tidak valid.');
        }

        return [$matches[1], (int) $matches[2]];
    }

    private function labelFor(string $kind, int $id): string
    {
        if ($kind === 'booth') {
            $record = BoothSessionHpp::with('sessionReport')->find($id);
            return $record ? ($record->sessionReport?->report_number ?? "Rekap #{$id}") : "Rekap #{$id}";
        }

        return ExpressEvent::find($id)?->event_name ?? "Event #{$id}";
    }

    private function applyBooth(string $action, BoothSessionHpp $record, Karyawan $actor, array $data): void
    {
        if ($action === 'reopen') {
            if (! $record->isConfirmed()) {
                throw new \RuntimeException('Hanya HPP Fixed/Confirmed yang dapat dibuka kembali.');
            }
            if ($record->status === BoothSessionHpp::STATUS_POSTED || $record->financial_transaction_id || $this->hasBoothFinancialSource($record)) {
                throw new \RuntimeException('HPP memiliki posting keuangan historis. Reopen ditahan agar tidak membatalkan transaksi akuntansi otomatis.');
            }
            app(BoothHppService::class)->reopenHpp($record, $data['reason'], $actor);
            return;
        }

        if ($action === 'fix') {
            if ($record->isConfirmed()) {
                throw new \RuntimeException('HPP sudah Fixed.');
            }
            if ($record->hpp_rate_per_sheet === null || $record->reconciliation_status !== BoothSessionHpp::RECON_BALANCED) {
                throw new \RuntimeException('Tarif HPP belum lengkap atau rekonsiliasi belum seimbang.');
            }
            if ($record->sessionReport?->status !== \App\Models\SessionReport::STATUS_APPROVED) {
                throw new \RuntimeException('Rekap sesi sumber belum berstatus Approved.');
            }
            app(BoothHppService::class)->confirmHpp($record, $actor);
            return;
        }

        if ($action === 'edit') {
            if (empty($data['update_notes'])) {
                throw new \RuntimeException('Catatan tidak dipilih untuk diperbarui.');
            }
            $old = ['notes' => $record->notes];
            $record->notes = $data['notes'];
            $record->save();
            app(BoothHppService::class)->logAudit($record, 'bulk_notes_updated', $actor, 'Catatan diperbarui melalui Bulk Edit HPP.', $old, ['notes' => $record->notes]);
            return;
        }

        if ($action === 'delete') {
            throw new \RuntimeException('Rekap HPP terhubung ke Rekap Sesi; penghapusan massal ditolak untuk menjaga histori sumber.');
        }
    }

    private function applyExpress(string $action, ExpressEvent $event, Karyawan $actor, array $data): void
    {
        if ($action === 'reopen') {
            if (! $event->isConfirmed()) {
                throw new \RuntimeException('Hanya HPP Fixed/Confirmed yang dapat dibuka kembali.');
            }
            if ($event->hpp_status === ExpressEvent::HPP_POSTED || $this->hasExpressFinancialSource($event)) {
                throw new \RuntimeException('Event memiliki posting keuangan historis. Reopen ditahan agar tidak membatalkan transaksi akuntansi otomatis.');
            }
            app(ExpressEventHppService::class)->reopenEvent($event, $data['reason'], $actor);
            return;
        }

        if ($action === 'fix') {
            if ($event->isConfirmed()) {
                throw new \RuntimeException('HPP sudah Fixed.');
            }
            app(ExpressEventHppService::class)->confirmHpp($event, $actor);
            return;
        }

        if ($action === 'edit') {
            if (empty($data['update_notes'])) {
                throw new \RuntimeException('Catatan tidak dipilih untuk diperbarui.');
            }
            $old = ['notes' => $event->notes];
            $event->notes = $data['notes'];
            $event->save();
            ExpressEventAuditLog::record($event, 'BULK_UPDATED', $old, ['notes' => $event->notes], 'Catatan diperbarui melalui Bulk Edit HPP.', $actor->karyawan_id);
            return;
        }

        if ($action === 'delete') {
            if ($event->operationalEvent()->exists()) {
                throw new \RuntimeException('Event HPP masih terhubung ke data Event operasional; penghapusan ditolak.');
            }
            if ($event->recaps()->exists()) {
                throw new \RuntimeException('Event memiliki relasi Rekap Sesi/alokasi; hapus tidak aman.');
            }
            if ($event->eventInvoices()->exists()) {
                throw new \RuntimeException('Event memiliki relasi Invoice; hapus tidak aman.');
            }
            if ($event->hppSnapshots()->exists()) {
                throw new \RuntimeException('Event memiliki histori perhitungan HPP; hapus ditolak untuk menjaga histori.');
            }
            if ($this->hasExpressFinancialSource($event)) {
                throw new \RuntimeException('Event memiliki transaksi keuangan terkait; hapus tidak aman.');
            }
            $event->delete(); // Soft delete; never cascades to financial data.
            return;
        }
    }

    private function hasBoothFinancialSource(BoothSessionHpp $record): bool
    {
        return FinancialTransaction::withTrashed()
            ->where('source_type', 'booth_session_hpp')
            ->where('source_id', (string) $record->id)
            ->exists();
    }

    private function hasExpressFinancialSource(ExpressEvent $event): bool
    {
        return FinancialTransaction::withTrashed()
            ->where('source_type', 'express_event_hpp')
            ->where(function ($query) use ($event): void {
                $query->where('source_id', (string) $event->id)
                    ->orWhere('source_id', 'like', $event->id . '-%');
            })
            ->exists();
    }
}
