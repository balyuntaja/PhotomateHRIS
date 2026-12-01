<?php

namespace App\Policies;

use App\Models\Karyawan;
use App\Models\SessionReportCompensation;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

class SessionReportCompensationPolicy
{
    use HandlesAuthorization;

    public function view(Karyawan $user, SessionReportCompensation $compensation): bool
    {
        $report = $compensation->sessionReport;

        return $report ? Gate::forUser($user)->allows('viewCompensation', $report) : false;
    }

    public function create(Karyawan $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole(['superadmin', 'Superadmin'])
            || $user->can('manage_session_compensation');
    }

    public function update(Karyawan $user, SessionReportCompensation $compensation): bool
    {
        $report = $compensation->sessionReport;

        return $report ? Gate::forUser($user)->allows('manageCompensation', $report) : false;
    }

    public function delete(Karyawan $user, SessionReportCompensation $compensation): bool
    {
        return false;
    }
}
