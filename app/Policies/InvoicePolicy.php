<?php

namespace App\Policies;

use App\Models\Karyawan;
use App\Models\Invoice;
use Illuminate\Auth\Access\HandlesAuthorization;

class InvoicePolicy
{
    use HandlesAuthorization;

    /**
     * Authorize full invoice actions for Admin and Super Admin roles or explicit permissions.
     */
    private function canManage(Karyawan $karyawan, string $permission): bool
    {
        return $karyawan->isAdminOrSuperAdmin() || $karyawan->can($permission);
    }

    /**
     * Determine whether the karyawan can view any models.
     */
    public function viewAny(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'view_any_invoice');
    }

    /**
     * Determine whether the karyawan can view the model.
     */
    public function view(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'view_invoice');
    }

    /**
     * Determine whether the karyawan can create models.
     */
    public function create(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'create_invoice');
    }

    /**
     * Determine whether the karyawan can update the model.
     */
    public function update(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'update_invoice');
    }

    /**
     * Determine whether the karyawan can delete the model.
     */
    public function delete(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'delete_invoice');
    }

    /**
     * Determine whether the karyawan can bulk delete.
     */
    public function deleteAny(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'delete_any_invoice');
    }

    /**
     * Determine whether the karyawan can permanently delete.
     */
    public function forceDelete(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'force_delete_invoice');
    }

    /**
     * Determine whether the karyawan can permanently bulk delete.
     */
    public function forceDeleteAny(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'force_delete_any_invoice');
    }

    /**
     * Determine whether the karyawan can restore.
     */
    public function restore(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'restore_invoice');
    }

    /**
     * Determine whether the karyawan can bulk restore.
     */
    public function restoreAny(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'restore_any_invoice');
    }

    /**
     * Determine whether the karyawan can replicate.
     */
    public function replicate(Karyawan $karyawan, Invoice $invoice): bool
    {
        return $this->canManage($karyawan, 'replicate_invoice');
    }

    /**
     * Determine whether the karyawan can reorder.
     */
    public function reorder(Karyawan $karyawan): bool
    {
        return $this->canManage($karyawan, 'reorder_invoice');
    }
}
