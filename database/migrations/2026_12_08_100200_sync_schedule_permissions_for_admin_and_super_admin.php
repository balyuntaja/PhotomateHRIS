<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const SCHEDULE_PERMISSIONS = [
        'view_any_schedule',
        'view_schedule',
        'create_schedule',
        'update_schedule',
        'delete_schedule',
        'delete_any_schedule',
        'force_delete_schedule',
        'force_delete_any_schedule',
        'restore_schedule',
        'restore_any_schedule',
        'replicate_schedule',
        'reorder_schedule',
    ];

    private const ALLOWED_ROLE_NAMES = [
        'admin',
        'super admin',
        'super_admin',
        'superadmin',
    ];

    public function up(): void
    {
        foreach (self::SCHEDULE_PERMISSIONS as $permName) {
            Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'web',
            ]);
        }

        $permissionIds = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', self::SCHEDULE_PERMISSIONS)
            ->pluck('permission_id');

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
        // Pertahankan permission Schedule agar hak akses existing tetap aman saat rollback.
    }
};
