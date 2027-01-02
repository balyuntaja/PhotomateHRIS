<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\SessionReport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ResponsiveSidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected Karyawan $superAdmin;

    protected Karyawan $restrictedStaff;

    protected function setUp(): void
    {
        parent::setUp();

        Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);

        Cabang::create([
            'cabang_id' => 'CB001',
            'perusahaan_id' => 'P0001',
            'nama_cabang' => 'Janus',
            'alamat_cabang' => 'Jakarta',
            'status' => 'aktif',
        ]);

        $this->superAdmin = $this->makeUser('K0001', 'super_admin', 'R01', 'superadmin@photomate.id', [
            'super_admin',
        ]);

        $this->restrictedStaff = $this->makeUser('K0002', 'Crew', 'R06', 'crew.nav@photomate.id', [
            'view_any_karyawan',
        ]);
    }

    public function test_compiled_css_dan_js_sidebar_drawer_tersedia_dengan_rule_responsif(): void
    {
        $themeCssPath = public_path('css/filament/admin/theme.css');
        $drawerJsPath = public_path('js/sidebar-drawer.js');

        $this->assertFileExists($themeCssPath);
        $this->assertFileExists($drawerJsPath);

        $css = file_get_contents($themeCssPath);
        $js = file_get_contents($drawerJsPath);

        $this->assertIsString($css);
        $this->assertIsString($js);

        // Mobile & tablet drawer rules
        $this->assertStringContainsString('.fi-main-sidebar.fi-sidebar', $css);
        $this->assertStringContainsString('min(292px, 85vw)', $css);
        $this->assertStringContainsString('min(304px, 85vw)', $css);
        $this->assertStringContainsString('100dvh', $css);
        $this->assertStringContainsString('z-index: 45', $css);
        $this->assertStringContainsString('env(safe-area-inset-top)', $css);
        $this->assertStringContainsString('env(safe-area-inset-bottom)', $css);
        $this->assertStringContainsString('.pm-drawer-open', $css);
        $this->assertStringContainsString('250ms cubic-bezier', $css);

        // JS drawer accessibility & interaction hooks
        $this->assertStringContainsString('(max-width: 1023px)', $js);
        $this->assertStringContainsString('Escape', $js);
        $this->assertStringContainsString('pm-drawer-open', $js);
        $this->assertStringContainsString('data-sidebar-close-btn', $js);
        $this->assertStringContainsString('data-sidebar-open-btn', $js);
        $this->assertStringContainsString('inert', $js);
    }

    public function test_halaman_admin_merender_drawer_aksesibel_lengkap_dengan_struktur_menu_dan_badge_approval(): void
    {
        SessionReport::create([
            'report_code' => 'SR-NAV-001',
            'cabang_id' => 'CB001',
            'report_date' => '2026-12-29',
            'submitted_by' => $this->superAdmin->karyawan_id,
            'total_sesi' => 20,
            'status' => SessionReport::STATUS_WAITING_APPROVAL,
        ]);

        $this->actingAs($this->superAdmin);

        $response = $this->get('/admin');

        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        // Viewport safe-area + script drawer
        $this->assertStringContainsString('viewport-fit=cover', $html);
        $this->assertStringContainsString('js/sidebar-drawer.js', $html);

        // Topbar trigger & drawer attributes
        $this->assertStringContainsString('id="pm-sidebar-drawer"', $html);
        $this->assertStringContainsString('aria-label="Navigasi Utama"', $html);
        $this->assertStringContainsString('data-sidebar-open-btn=""', $html);
        $this->assertStringContainsString('aria-controls="pm-sidebar-drawer"', $html);
        $this->assertStringContainsString('data-sidebar-close-btn=""', $html);
        $this->assertStringContainsString('aria-label="Tutup menu navigasi"', $html);
        $this->assertStringContainsString('fi-sidebar-close-overlay', $html);

        // Klik menu menutup drawer pada < 1024px dan mengarahkan ke halaman lain
        $this->assertStringContainsString("window.matchMedia('(max-width: 1023px)').matches && \$store.sidebar.close(false)", $html);

        // Struktur navigasi lengkap & badge approval
        foreach ([
            'Dashboard',
            'Inventory',
            'Session Management',
            'Rekap Sesi',
            'Approval',
            'History',
            'Sistem Antrean',
            'Dashboard Monitoring',
            'Kelola Antrean',
            'Pelanggan',
            'Operasional',
            'Schedule Karyawan',
            'Keuangan',
            'Transaksi',
            'Input Transaksi',
        ] as $menuLabel) {
            $this->assertStringContainsString($menuLabel, $html);
        }

        // Badge Approval aktif terbaca di sidebar
        $this->assertMatchesRegularExpression('/Approval.*?>\s*1\s*</s', $html);
    }

    public function test_permission_menu_filament_shield_tetap_diterapkan_pada_sidebar_responsif(): void
    {
        $this->actingAs($this->restrictedStaff);

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertIsString($html);

        // User regular tidak boleh melihat menu keuangan atau data master sensitif
        $this->assertStringNotContainsString('Input Transaksi', $html);
        $this->assertStringNotContainsString('Kategori Keuangan', $html);

        // Pastikan konfigurasi panel desktop tetap utuh
        $panel = Filament::getPanel('admin');
        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertSame('17rem', $panel->getSidebarWidth());
        $this->assertSame('4.75rem', $panel->getCollapsedSidebarWidth());
    }

    /**
     * @param  array<int, string>  $permissions
     */
    protected function makeUser(
        string $karyawanId,
        string $roleName,
        string $roleId,
        string $email,
        array $permissions,
    ): Karyawan {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web'], ['role_id' => $roleId]);
        $role->syncPermissions($permissions);

        $user = Karyawan::create([
            'karyawan_id' => $karyawanId,
            'role_id' => $roleId,
            'perusahaan_id' => 'P0001',
            'nik' => str_pad((string) crc32($karyawanId), 12, '0', STR_PAD_LEFT),
            'nama_lengkap' => $roleName.' Uji',
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1990-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Jakarta',
        ]);

        $user->assignRole($role);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }
}
