<?php

namespace App\Policies;

use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Services\SessionWorkflowService;
use Illuminate\Auth\Access\HandlesAuthorization;

class SessionReportPolicy
{
    use HandlesAuthorization;

    protected function isSupervisorOrAdmin(Karyawan $user): bool
    {
        return app(SessionWorkflowService::class)->isSupervisorOrAdmin($user);
    }

    protected function isCrewOnReport(Karyawan $user, SessionReport $report): bool
    {
        if ($report->submitted_by === $user->karyawan_id) {
            return true;
        }

        return $report->crews()->where('karyawan.karyawan_id', $user->karyawan_id)->exists();
    }

    /**
     * Batas waktu input/edit/delete (tanggal rekap + 2 hari 23:59:59) hanya untuk crew.
     */
    protected function isInputClosed(Karyawan $user, SessionReport $report): bool
    {
        return app(SessionWorkflowService::class)->isInputClosed($user, $report->report_date);
    }

    public function viewAny(Karyawan $user): bool
    {
        return true;
    }

    public function view(Karyawan $user, SessionReport $report): bool
    {
        if ($this->isSupervisorOrAdmin($user)) {
            return true;
        }

        return $this->isCrewOnReport($user, $report);
    }

    public function create(Karyawan $user): bool
    {
        return true;
    }

    public function update(Karyawan $user, SessionReport $report): bool
    {
        // Strictly immutable if APPROVED
        if ($report->isApproved()) {
            return false;
        }

        // Crew boleh memperbaiki rekap revisi tanpa batas H+2.
        if (! $report->isRevision() && $this->isInputClosed($user, $report)) {
            return false;
        }

        if ($this->isSupervisorOrAdmin($user)) {
            return true;
        }

        // Crew can only edit when DRAFT or REVISION
        if (in_array($report->status, [SessionReport::STATUS_DRAFT, SessionReport::STATUS_REVISION])) {
            return $this->isCrewOnReport($user, $report);
        }

        return false;
    }

    protected function isAdminOrSuperAdmin(Karyawan $user): bool
    {
        return $user->isAdminOrSuperAdmin();
    }

    /**
     * Lihat informasi ganti rugi dalam mode read-only (khusus Express Sharing Profit).
     */
    public function viewCompensation(Karyawan $user, SessionReport $report): bool
    {
        if (! $report->isExpressSharingProfit()) {
            return false;
        }

        if ($this->isAdminOrSuperAdmin($user) || $user->can('view_session_compensation')) {
            return true;
        }

        return $this->view($user, $report);
    }

    /**
     * Atur/ubah kesepakatan ganti rugi, target minimum, dan nominal ganti rugi (hanya Admin/Superadmin).
     */
    public function manageCompensation(Karyawan $user, SessionReport $report): bool
    {
        if (! $report->isExpressSharingProfit()) {
            return false;
        }

        return $this->isAdminOrSuperAdmin($user) || $user->can('manage_session_compensation');
    }

    /**
     * Catat pembayaran ganti rugi baru (hanya Admin/Superadmin).
     */
    public function recordCompensationPayment(Karyawan $user, SessionReport $report): bool
    {
        if (! $report->isExpressSharingProfit()) {
            return false;
        }

        return $this->isAdminOrSuperAdmin($user) || $user->can('record_session_compensation_payment');
    }

    /**
     * Koreksi data pembayaran ganti rugi (hanya Admin/Superadmin).
     */
    public function correctCompensationPayment(Karyawan $user, SessionReport $report): bool
    {
        if (! $report->isExpressSharingProfit()) {
            return false;
        }

        return $this->isAdminOrSuperAdmin($user) || $user->can('correct_session_compensation_payment');
    }

    /**
     * Hanya Super Admin yang diizinkan melengkapi atau mengedit detail event
     * (Nama Event & Tanggal Event) pada rekap sesi cabang Express (termasuk status APPROVED).
     */
    public function updateEventDetail(Karyawan $user, SessionReport $report): bool
    {
        return $user->isSuperAdmin() && $report->supportsEventDetail();
    }

    /**
     * Koreksi audit Total Sesi & Total Lembar pada Riwayat Rekap Sesi untuk role Admin dan Super Admin
     * (serta pemegang permission eksplisit correct_session_report_audit).
     * Supervisor, Karyawan, dan role lainnya tetap tidak diizinkan.
     */
    public function correctAuditTotals(Karyawan $user, SessionReport $report): bool
    {
        return $user->isAdminOrSuperAdmin() || $user->can('correct_session_report_audit');
    }

    public function delete(Karyawan $user, SessionReport $report): bool
    {
        // Super Admin can delete any report regardless of status
        if ($user->isSuperAdmin()) {
            return true;
        }

        // Cannot delete approved reports for non-superadmin
        if ($report->isApproved()) {
            return false;
        }

        // Crew tidak boleh menghapus rekap yang sudah melewati batas waktu input
        if ($this->isInputClosed($user, $report)) {
            return false;
        }

        if ($this->isSupervisorOrAdmin($user)) {
            return true;
        }

        // Crew can delete own draft
        if ($report->isDraft() && $this->isCrewOnReport($user, $report)) {
            return true;
        }

        return false;
    }

    public function deleteAny(Karyawan $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function approve(Karyawan $user, SessionReport $report): bool
    {
        if ($report->isApproved()) {
            return false;
        }

        if ($this->isCrewOnReport($user, $report)) {
            return false;
        }

        return $this->isSupervisorOrAdmin($user);
    }

    public function requestRevision(Karyawan $user, SessionReport $report): bool
    {
        if ($report->isApproved()) {
            return false;
        }

        if ($this->isCrewOnReport($user, $report)) {
            return false;
        }

        return $this->isSupervisorOrAdmin($user);
    }
}
