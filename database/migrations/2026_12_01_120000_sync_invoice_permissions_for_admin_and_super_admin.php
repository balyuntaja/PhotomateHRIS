<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const INVOICE_PERMISSIONS = [
        'view_any_invoice',
        'view_invoice',
        'create_invoice',
        'update_invoice',
        'delete_invoice',
        'delete_any_invoice',
        'force_delete_invoice',
        'force_delete_any_invoice',
        'restore_invoice',
        'restore_any_invoice',
        'replicate_invoice',
        'reorder_invoice',
    ];

    private const ALLOWED_ROLE_NAMES = [
        'admin',
        'super admin',
        'super_admin',
        'superadmin',
    ];

    public function up(): void
    {
        foreach (self::INVOICE_PERMISSIONS as $permName) {
            Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'web',
            ]);
        }

        $permissionIds = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', self::INVOICE_PERMISSIONS)
            ->pluck('permission_id');

        // Sinkronkan seluruh permission Invoice hanya ke role Admin & Super Admin
        // tanpa mengubah permission role Karyawan, Supervisor, atau role lainnya.
        $targetRoles = Role::query()
            ->where('guard_name', 'web')
            ->get()
            ->filter(function (Role $role): bool {
                if ($role->role_id === 'R01') {
                    return true;
                }

                $normalizedName = strtolower(trim((string) $role->name));

                return in_array($normalizedName, self::ALLOWED_ROLE_NAMES, true);
            });

        foreach ($targetRoles as $role) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_has_permissions')->updateOrInsert([
                    'permission_id' => $permissionId,
                    'role_id' => $role->role_id,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Sengaja tidak menghapus permission Invoice agar hak akses yang sudah ada
        // sebelum migrasi (termasuk CEO) tidak hilang saat rollback.
    }
};
