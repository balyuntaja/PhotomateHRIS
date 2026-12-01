<?php

namespace App\Policies;

use App\Models\Karyawan;
use App\Models\SessionReportCompensationPayment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

class SessionReportCompensationPaymentPolicy
{
    use HandlesAuthorization;

    public function view(Karyawan $user, SessionReportCompensationPayment $payment): bool
    {
        $report = $payment->sessionReport;

        return $report ? Gate::forUser($user)->allows('viewCompensation', $report) : false;
    }

    public function create(Karyawan $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole(['superadmin', 'Superadmin'])
            || $user->can('record_session_compensation_payment');
    }

    public function update(Karyawan $user, SessionReportCompensationPayment $payment): bool
    {
        $report = $payment->sessionReport;

        return $report ? Gate::forUser($user)->allows('correctCompensationPayment', $report) : false;
    }

    public function delete(Karyawan $user, SessionReportCompensationPayment $payment): bool
    {
        return false;
    }

    public function forceDelete(Karyawan $user, SessionReportCompensationPayment $payment): bool
    {
        return false;
    }
}
