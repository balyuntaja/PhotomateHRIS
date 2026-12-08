<?php

use App\Models\Cabang;
use App\Models\Perusahaan;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $perusahaanId = null;
        foreach (['Express Sewa', 'Express Self Run', 'Wedding Photomate', 'Photomate Express', 'Newspaper Janus'] as $siblingBranch) {
            $perusahaanId ??= Cabang::withTrashed()->where('nama_cabang', $siblingBranch)->value('perusahaan_id');
        }
        $perusahaanId ??= Perusahaan::first()?->perusahaan_id;

        if (! $perusahaanId) {
            return;
        }

        if (Cabang::withTrashed()->where('nama_cabang', 'Express Sharing Profit')->exists()) {
            return;
        }

        $nextNumber = ((int) Cabang::withTrashed()
            ->pluck('cabang_id')
            ->map(fn ($id) => (int) substr((string) $id, 1))
            ->max()) + 1;

        Cabang::create([
            'cabang_id' => 'C' . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT),
            'perusahaan_id' => $perusahaanId,
            'nama_cabang' => 'Express Sharing Profit',
            'alamat' => 'Express Sharing Profit Outlet',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Cabang::where('nama_cabang', 'Express Sharing Profit')->delete();
    }
};
