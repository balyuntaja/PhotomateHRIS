<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public const AUDIT_CORRECTION_PERMISSION = 'correct_session_report_audit';

    private const ALLOWED_ROLE_NAMES = [
        'admin',
        'super admin',
        'super_admin',
        'super-admin',
        'superadmin',
    ];

    public function up(): void
    {
        $permission = Permission::firstOrCreate([
            'name' => self::AUDIT_CORRECTION_PERMISSION,
            'guard_name' => 'web',
        ]);

        $targetRoles = Role::query()
            ->where('guard_name', 'web')
            ->get()
            ->filter(function (Role $role): bool {
                if ($role->role_id === 'R01') {
                    return true;
                }

                $normalized = strtolower(trim((string) $role->name));

                return in_array($normalized, self::ALLOWED_ROLE_NAMES, true);
            });

        foreach ($targetRoles as $role) {
            DB::table('role_has_permissions')->updateOrInsert([
                'permission_id' => $permission->permission_id,
                'role_id' => $role->role_id,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::query()
            ->where('name', self::AUDIT_CORRECTION_PERMISSION)
            ->where('guard_name', 'web')
            ->first();

        if (! $permission) {
            return;
        }

        $adminRoles = Role::query()
            ->where('guard_name', 'web')
            ->get()
            ->filter(fn (Role $role): bool => $role->role_id === 'R01' || strtolower(trim((string) $role->name)) === 'admin');

        foreach ($adminRoles as $role) {
            DB::table('role_has_permissions')
                ->where('permission_id', $permission->permission_id)
                ->where('role_id', $role->role_id)
                ->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
