<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public const AUDIT_CORRECTION_PERMISSION = 'correct_session_report_audit';

    private const SUPER_ADMIN_ROLE_NAMES = [
        'super admin',
        'super_admin',
        'superadmin',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('session_report_audit_corrections')) {
            Schema::create('session_report_audit_corrections', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('session_report_id');
                $table->string('report_number', 64);
                $table->unsignedInteger('old_total_sessions');
                $table->unsignedInteger('new_total_sessions');
                $table->unsignedInteger('old_total_sheets');
                $table->unsignedInteger('new_total_sheets');
                $table->text('reason');
                $table->string('corrected_by', 20)->nullable();
                $table->string('corrected_by_name');
                $table->timestamp('corrected_at');
                $table->timestamps();

                $table->index(['session_report_id', 'corrected_at'], 'idx_sr_audit_corr_rep_time');
                $table->foreign('session_report_id', 'fk_sr_audit_corr_report')
                    ->references('id')
                    ->on('session_reports')
                    ->cascadeOnDelete();
                $table->foreign('corrected_by', 'fk_sr_audit_corr_user')
                    ->references('karyawan_id')
                    ->on('karyawan')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('session_reports') && ! Schema::hasColumn('session_reports', 'has_audit_correction')) {
            Schema::table('session_reports', function (Blueprint $table) {
                $table->boolean('has_audit_correction')->default(false)->after('needs_manual_sheet_verification');
            });
        }

        $permission = Permission::query()
            ->where('name', self::AUDIT_CORRECTION_PERMISSION)
            ->where('guard_name', 'web')
            ->first();

        if (! $permission) {
            $nextId = 'P' . strtoupper(Str::random(9));
            $permission = Permission::firstOrCreate(
                ['name' => self::AUDIT_CORRECTION_PERMISSION, 'guard_name' => 'web'],
                ['permission_id' => $nextId]
            );
        }

        // Berikan permission HANYA kepada role Super Admin (bukan Admin R01, Supervisor, atau Karyawan)
        $superAdminRoles = Role::query()
            ->where('guard_name', 'web')
            ->get()
            ->filter(function (Role $role): bool {
                $normalized = strtolower(trim((string) $role->name));

                return in_array($normalized, self::SUPER_ADMIN_ROLE_NAMES, true);
            });

        foreach ($superAdminRoles as $role) {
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

        if ($permission) {
            DB::table('role_has_permissions')->where('permission_id', $permission->permission_id)->delete();
            $permission->delete();
        }

        if (Schema::hasTable('session_reports') && Schema::hasColumn('session_reports', 'has_audit_correction')) {
            Schema::table('session_reports', function (Blueprint $table) {
                $table->dropColumn('has_audit_correction');
            });
        }

        Schema::dropIfExists('session_report_audit_corrections');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
