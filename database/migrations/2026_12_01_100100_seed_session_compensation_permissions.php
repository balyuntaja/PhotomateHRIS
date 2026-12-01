<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const ADMIN_PERMISSIONS = [
        'view_session_compensation',
        'manage_session_compensation',
        'record_session_compensation_payment',
        'correct_session_compensation_payment',
    ];

    private const READ_ONLY_ROLES = [
        'Supervisor',
        'Manager Finance',
        'CEO',
    ];

    private const ADMIN_ROLES = [
        'Admin',
        'Super Admin',
        'super_admin',
        'superadmin',
    ];

    public function up(): void
    {
        foreach (self::ADMIN_PERMISSIONS as $permName) {
            Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'web',
            ]);
        }

        $permissionsByName = Permission::query()
            ->whereIn('name', self::ADMIN_PERMISSIONS)
            ->pluck('permission_id', 'name');

        $adminRoles = Role::query()->whereIn('name', self::ADMIN_ROLES)->get();
        foreach ($adminRoles as $role) {
            foreach ($permissionsByName as $permissionId) {
                DB::table('role_has_permissions')->updateOrInsert([
                    'permission_id' => $permissionId,
                    'role_id' => $role->role_id,
                ]);
            }
        }

        $viewPermissionId = $permissionsByName->get('view_session_compensation');
        if ($viewPermissionId) {
            $readOnlyRoles = Role::query()->whereIn('name', self::READ_ONLY_ROLES)->get();
            foreach ($readOnlyRoles as $role) {
                DB::table('role_has_permissions')->updateOrInsert([
                    'permission_id' => $viewPermissionId,
                    'role_id' => $role->role_id,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $perms = Permission::query()->whereIn('name', self::ADMIN_PERMISSIONS)->get();

        foreach ($perms as $perm) {
            DB::table('role_has_permissions')->where('permission_id', $perm->permission_id)->delete();
            $perm->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
