<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Karyawan;
use App\Models\Permission;
use App\Models\Perusahaan;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoicePermissionAccessTest extends TestCase
{
    use RefreshDatabase;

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

    protected Perusahaan $perusahaan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->perusahaan = Perusahaan::create([
            'perusahaan_id' => 'P0001',
            'nama_perusahaan' => 'Photomate Indonesia',
            'email' => 'info@photomate.id',
            'nomor_telepon' => '08123456789',
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_tanpa_spatie_permission_tersinkron_tetap_memiliki_hak_akses_penuh_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        // User Admin dibuat hanya dengan role_id = R01 (seperti form KaryawanResource)
        // tanpa entri model_has_roles / role_has_permissions Spatie.
        $roleAdminR01 = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $adminR01 = $this->makeUser('ADM01', 'Admin Utama', $roleAdminR01, 'admin.utama@photomate.id', '9100000001', assignSpatieRole: false);

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-ADM-TEST-R01',
            'event_date' => '2026-10-20',
            'event_end_date' => '2026-10-20',
        ]);

        $this->assertFullInvoiceAccessFor($adminR01, $invoice);
    }

    public function test_admin_dengan_role_id_selain_r01_dan_ceo_tetap_memiliki_akses_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        // Simulasi environment di mana role Admin memakai role_id non-R01 (tanpa permission Spatie terpasang)
        $roleAdminCustom = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R10']);
        $adminNonR01 = $this->makeUser('ADM10', 'Admin Non R01', $roleAdminCustom, 'admin.nonr01@photomate.id', '9100000010', assignSpatieRole: false);

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-ADM-NONR01',
            'event_date' => '2026-10-21',
            'event_end_date' => '2026-10-21',
        ]);

        $this->assertFullInvoiceAccessFor($adminNonR01, $invoice);

        // Pastikan CEO yang memiliki permission Spatie *_invoice tetap dapat mengelola invoice tanpa regresi
        foreach (self::INVOICE_PERMISSIONS as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }
        $roleCeo = Role::firstOrCreate(['name' => 'CEO', 'guard_name' => 'web'], ['role_id' => 'R06']);
        $roleCeo->syncPermissions(self::INVOICE_PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ceo = $this->makeUser('CEO01', 'CEO Photomate', $roleCeo, 'ceo@photomate.id', '9100000099');
        $this->assertFullInvoiceAccessFor($ceo, $invoice);
    }

    public function test_super_admin_tetap_memiliki_seluruh_hak_akses_invoice_setara_dengan_admin(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        $roleSuperAdmin = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $roleSnakeSuperAdmin = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'], ['role_id' => 'R11']);

        $superAdmin = $this->makeUser('SUP01', 'Super Admin R09', $roleSuperAdmin, 'superadmin@photomate.id', '9200000001');
        $snakeSuperAdmin = $this->makeUser('SUP02', 'Super Admin Snake', $roleSnakeSuperAdmin, 'super_admin@photomate.id', '9200000002');

        foreach ([$superAdmin, $snakeSuperAdmin] as $actor) {
            $invoice = $this->makeInvoice([
                'invoice_number' => 'INV-SUP-' . $actor->karyawan_id,
                'event_name' => 'Acara Super Admin ' . $actor->karyawan_id,
                'event_date' => '2026-10-18',
                'event_end_date' => '2026-10-18',
            ]);

            $this->assertFullInvoiceAccessFor($actor, $invoice);
            $this->get('/admin/invoices')->assertOk()->assertSee($invoice->event_name);
        }
    }

    public function test_admin_dapat_membuat_mengedit_mengelola_pembayaran_menghapus_invoice_dan_memperbarui_event_30_hari_ke_depan(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        $roleAdmin = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $admin = $this->makeUser('ADM03', 'Admin Operasional', $roleAdmin, 'admin.ops@photomate.id', '9100000003');

        $this->actingAs($admin);

        // 1. Admin membuat invoice baru melalui halaman CreateInvoice (event dalam 30 hari ke depan)
        $createTest = Livewire::test(CreateInvoice::class)->assertOk();
        $initialItems = $createTest->get('data.invoiceItems');
        $firstUuid = array_key_first($initialItems);

        $createTest->fillForm([
            'client_name' => 'PT Klien Awal',
            'event_name' => 'Event Peluncuran Produk Awal',
            'event_location' => 'Hotel Santika Malang',
            'person_in_charge' => 'Budi Santoso',
            'event_date' => '2026-10-18',
            'event_end_date' => '2026-10-18',
            'invoice_date' => '2026-10-10',
            'due_date' => '2026-10-16',
            'status' => 'Belum Dibayar',
            'invoiceItems' => [
                $firstUuid => [
                    'item_type' => 'service',
                    'service_description' => 'Sewa Photobooth Paket Silver',
                    'is_tba' => false,
                    'start_time' => '09:00',
                    'end_time' => '12:00',
                    'duration' => '3 Jam',
                    'price' => '1.599.000',
                    'device_count' => 1,
                    'amount' => '1.599.000',
                ],
            ],
            'subtotal' => '1.599.000',
            'discount' => '0',
            'total' => '1.599.000',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

        $invoice = Invoice::where('client_name', 'PT Klien Awal')->first();
        $this->assertNotNull($invoice);
        $this->assertSame('Event Peluncuran Produk Awal', $invoice->event_name);

        // 2. Pastikan Event 30 Hari ke Depan menampilkan event baru tersebut beserta link Edit yang valid
        Livewire::test(ListInvoices::class)
            ->assertSee('Event 30 Hari ke Depan')
            ->assertSee('Event Peluncuran Produk Awal')
            ->assertSee('18 Oktober 2026')
            ->assertSee('PT Klien Awal')
            ->assertSeeHtml('href="' . InvoiceResource::getUrl('edit', ['record' => $invoice->getKey()]) . '"');

        // 3. Admin mengedit nama event, tanggal acara, klien, item & nominal, dan status menjadi Sebagian Dibayar
        $editTest = Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])->assertOk();
        $editItems = $editTest->get('data.invoiceItems');
        $editUuid = array_key_first($editItems);

        $editTest->fillForm([
            'client_name' => 'PT Klien Terupdate',
            'event_name' => 'Gala Dinner Terupdate Admin',
            'event_location' => 'Grand Mercure Malang',
            'person_in_charge' => 'Siti Aminah',
            'event_date' => '2026-10-25',
            'event_end_date' => '2026-10-26',
            'invoice_date' => '2026-10-10',
            'due_date' => '2026-10-22',
            'status' => 'Sebagian Dibayar',
            'down_payment' => '1.000.000',
            'dp_date' => '2026-10-11',
            'invoiceItems' => [
                $editUuid => [
                    'item_type' => 'service',
                    'service_description' => 'Sewa Photobooth Paket Platinum',
                    'is_tba' => false,
                    'start_time' => '18:00',
                    'end_time' => '21:00',
                    'duration' => '3 Jam',
                    'price' => '2.699.000',
                    'device_count' => 2,
                    'amount' => '5.398.000',
                ],
            ],
            'subtotal' => '5.398.000',
            'discount' => '0',
            'total' => '5.398.000',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame('PT Klien Terupdate', $invoice->client_name);
        $this->assertSame('Gala Dinner Terupdate Admin', $invoice->event_name);
        $this->assertSame('2026-10-25', $invoice->event_date->toDateString());
        $this->assertSame('2026-10-26', $invoice->event_end_date->toDateString());
        $this->assertSame(5398000.0, (float) $invoice->total);
        $this->assertSame('Sebagian Dibayar', $invoice->status);
        $this->assertSame(1000000.0, (float) $invoice->down_payment);

        // 4. Event 30 Hari ke Depan langsung memperbarui data event yang ditampilkan
        Livewire::test(ListInvoices::class)
            ->assertSee('Gala Dinner Terupdate Admin')
            ->assertSee('25–26 Oktober 2026')
            ->assertSee('PT Klien Terupdate')
            ->assertSee('Sebagian Dibayar')
            ->assertSee('Rp 5.398.000')
            ->assertDontSee('Event Peluncuran Produk Awal')
            // 5. Admin juga dapat membuka modal status pembayaran & menandai invoice lunas
            ->call('openStatusModal', 'Sebagian Dibayar')
            ->assertSet('selectedPaymentStatus', 'Sebagian Dibayar')
            ->assertSee('Gala Dinner Terupdate Admin')
            ->callTableAction('markAsPaid', $invoice);

        $this->assertSame('Lunas', $invoice->fresh()->status);

        // 6. Admin dapat menghapus invoice melalui table DeleteAction
        Livewire::test(ListInvoices::class)
            ->callTableAction('delete', $invoice);

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
    }

    public function test_karyawan_dan_supervisor_serta_role_lain_diblokir_dari_pengelolaan_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 09:00:00', 'Asia/Jakarta'));

        $invoice = $this->makeInvoice([
            'invoice_number' => 'INV-RESTRICTED-001',
            'event_date' => '2026-10-18',
            'event_end_date' => '2026-10-18',
        ]);

        // Pastikan unauthenticated guest diblokir pada route PDF
        $this->get(route('invoice.pdf', $invoice))->assertForbidden();

        $restrictedRoles = [
            ['id' => 'USR-KRY', 'role_id' => 'R07', 'name' => 'Karyawan'],
            ['id' => 'USR-SPV', 'role_id' => 'R08', 'name' => 'Supervisor'],
            ['id' => 'USR-HRD', 'role_id' => 'R02', 'name' => 'Staff HRD'],
            ['id' => 'USR-MHR', 'role_id' => 'R03', 'name' => 'Manager HRD'],
            ['id' => 'USR-FIN', 'role_id' => 'R04', 'name' => 'Manager Finance'],
            ['id' => 'USR-PAY', 'role_id' => 'R05', 'name' => 'Account Payment'],
        ];

        foreach ($restrictedRoles as $index => $meta) {
            $role = Role::firstOrCreate(['name' => $meta['name'], 'guard_name' => 'web'], ['role_id' => $meta['role_id']]);
            $user = $this->makeUser(
                $meta['id'],
                $meta['name'] . ' User',
                $role,
                strtolower(str_replace(' ', '.', $meta['name'])) . '@photomate.id',
                '930000000' . $index
            );

            $this->switchUser($user);

            $this->assertFalse(InvoiceResource::canAccess(), "Role {$meta['name']} seharusnya tidak boleh mengakses InvoiceResource.");
            $this->assertFalse(InvoiceResource::shouldRegisterNavigation());
            $this->assertFalse(InvoiceResource::canViewAny());
            $this->assertFalse(InvoiceResource::canCreate());
            $this->assertFalse(InvoiceResource::canView($invoice));
            $this->assertFalse(InvoiceResource::canEdit($invoice));
            $this->assertFalse(InvoiceResource::canDelete($invoice));
            $this->assertFalse(InvoiceResource::canDeleteAny());

            $this->get('/admin/invoices')->assertForbidden();
            $this->get('/admin/invoices/create')->assertForbidden();
            $this->get('/admin/invoices/' . $invoice->getKey() . '/edit')->assertForbidden();
            $this->get(route('invoice.pdf', $invoice))->assertForbidden();

            Livewire::test(ListInvoices::class)->assertForbidden();
            Livewire::test(CreateInvoice::class)->assertForbidden();
            Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])->assertForbidden();
        }
    }

    public function test_migrasi_permission_invoice_mensinkronkan_admin_dan_super_admin_tanpa_mengubah_karyawan_atau_supervisor(): void
    {
        $roleAdmin = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web'], ['role_id' => 'R01']);
        $roleSuperAdmin = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'], ['role_id' => 'R09']);
        $roleSupervisor = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web'], ['role_id' => 'R08']);
        $roleKaryawan = Role::firstOrCreate(['name' => 'Karyawan', 'guard_name' => 'web'], ['role_id' => 'R07']);
        $roleFinance = Role::firstOrCreate(['name' => 'Manager Finance', 'guard_name' => 'web'], ['role_id' => 'R04']);

        $migration = require database_path('migrations/2026_12_01_120000_sync_invoice_permissions_for_admin_and_super_admin.php');
        $migration->up();

        // Idempotency check
        $migration->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::INVOICE_PERMISSIONS as $permName) {
            $permission = Permission::where('name', $permName)->where('guard_name', 'web')->first();
            $this->assertNotNull($permission, "Permission {$permName} harus tersedia.");

            $this->assertTrue(
                DB::table('role_has_permissions')
                    ->where('role_id', $roleAdmin->role_id)
                    ->where('permission_id', $permission->permission_id)
                    ->exists(),
                "Role Admin wajib memiliki permission {$permName}."
            );

            $this->assertTrue(
                DB::table('role_has_permissions')
                    ->where('role_id', $roleSuperAdmin->role_id)
                    ->where('permission_id', $permission->permission_id)
                    ->exists(),
                "Role Super Admin wajib memiliki permission {$permName}."
            );

            foreach ([$roleSupervisor, $roleKaryawan, $roleFinance] as $restricted) {
                $this->assertFalse(
                    DB::table('role_has_permissions')
                        ->where('role_id', $restricted->role_id)
                        ->where('permission_id', $permission->permission_id)
                        ->exists(),
                    "Role {$restricted->name} tidak boleh diberi permission {$permName}."
                );
            }
        }
    }

    protected function makeUser(
        string $id,
        string $name,
        Role $role,
        string $email,
        string $nik,
        bool $assignSpatieRole = true
    ): Karyawan {
        $user = Karyawan::create([
            'karyawan_id' => $id,
            'role_id' => $role->role_id,
            'perusahaan_id' => $this->perusahaan->perusahaan_id,
            'nik' => $nik,
            'nama_lengkap' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'tanggal_lahir' => '1992-01-01',
            'jenis_kelamin' => 'Laki-laki',
            'alamat' => 'Malang',
        ]);

        if ($assignSpatieRole) {
            $user->assignRole($role);
        }

        return $user->refresh();
    }

    protected function switchUser(Karyawan $actor): void
    {
        $this->flushSession();
        $this->actingAs($actor);
    }

    protected function assertFullInvoiceAccessFor(Karyawan $actor, Invoice $invoice): void
    {
        $this->switchUser($actor);

        $this->assertTrue(InvoiceResource::canAccess());
        $this->assertTrue(InvoiceResource::shouldRegisterNavigation());
        $this->assertTrue(InvoiceResource::canViewAny());
        $this->assertTrue(InvoiceResource::canCreate());
        $this->assertTrue(InvoiceResource::canView($invoice));
        $this->assertTrue(InvoiceResource::canEdit($invoice));
        $this->assertTrue(InvoiceResource::canDelete($invoice));
        $this->assertTrue(InvoiceResource::canDeleteAny());
        $this->assertTrue(InvoiceResource::canForceDelete($invoice));
        $this->assertTrue(InvoiceResource::canForceDeleteAny());
        $this->assertTrue(InvoiceResource::canRestore($invoice));
        $this->assertTrue(InvoiceResource::canRestoreAny());
        $this->assertTrue(InvoiceResource::canReplicate($invoice));
        $this->assertTrue(InvoiceResource::canReorder());

        $this->get('/admin/invoices')->assertOk();
        $this->get('/admin/invoices/create')->assertOk();
        $this->get('/admin/invoices/' . $invoice->getKey() . '/edit')->assertOk();
        $this->get(route('invoice.pdf', $invoice))->assertOk();
    }

    protected function makeInvoice(array $attributes = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'client_name' => 'Keluarga Uji',
            'event_name' => 'Wedding Uji',
            'event_location' => 'Malang',
            'person_in_charge' => 'PIC Uji',
            'event_date' => '2026-10-18',
            'event_end_date' => '2026-10-18',
            'invoice_date' => '2026-10-10',
            'due_date' => '2026-10-15',
            'subtotal' => 2199000,
            'discount' => 0,
            'total' => 2199000,
            'down_payment' => 0,
            'status' => 'Belum Dibayar',
            'notes' => null,
        ], $attributes));

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'item_type' => 'service',
            'service_description' => 'Sewa Photobooth Paket Gold',
            'start_time' => '10:00',
            'end_time' => '13:00',
            'duration' => '3 Jam',
            'price' => 2199000,
            'device_count' => 1,
            'amount' => 2199000,
        ]);

        return $invoice;
    }
}
