<?php

use App\Models\LuminashImportRow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('session_reports', 'needs_manual_sheet_verification')) {
            Schema::table('session_reports', function (Blueprint $table) {
                $table->boolean('needs_manual_sheet_verification')
                    ->default(false)
                    ->after('validation_status')
                    ->index('sr_manual_sheet_verif_idx');
            });
        }

        if (! Schema::hasColumn('luminash_import_batches', 'total_sheets')) {
            Schema::table('luminash_import_batches', function (Blueprint $table) {
                $table->unsignedInteger('total_prints')->default(0)->after('total_imported_amount');
                $table->unsignedInteger('total_extra_prints')->default(0)->after('total_prints');
                $table->unsignedInteger('total_sheets')->default(0)->after('total_extra_prints');
            });
        }

        if (! Schema::hasColumn('luminash_import_rows', 'sheet_count')) {
            Schema::table('luminash_import_rows', function (Blueprint $table) {
                $table->unsignedSmallInteger('sheet_count')->nullable()->after('extra_prints');
            });
        }

        // Normalisasi extra_prints ('0' yang sempat tersimpan null) dan isi sheet_count per baris sumber CSV.
        DB::table('luminash_import_rows')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $payload = is_string($row->raw_payload)
                        ? (json_decode($row->raw_payload, true) ?: [])
                        : [];

                    $extraPrints = $row->extra_prints;
                    if ($extraPrints === null && isset($payload['extra_prints']) && is_numeric(trim((string) $payload['extra_prints']))) {
                        $extraPrints = max(0, (int) trim((string) $payload['extra_prints']));
                    }

                    $sheetCount = $row->sheet_count;
                    if ($sheetCount === null) {
                        if (isset($payload['total_prints']) && is_numeric(trim((string) $payload['total_prints']))) {
                            $sheetCount = max(0, (int) trim((string) $payload['total_prints']));
                        } elseif ($row->print_count !== null) {
                            $sheetCount = max(0, (int) $row->print_count) + max(0, (int) ($extraPrints ?? 0));
                        }
                    }

                    if ($extraPrints !== $row->extra_prints || $sheetCount !== $row->sheet_count) {
                        DB::table('luminash_import_rows')
                            ->where('id', $row->id)
                            ->update([
                                'extra_prints' => $extraPrints,
                                'sheet_count' => $sheetCount,
                            ]);
                    }
                }
            });

        // Backfill ringkasan cetak di batch impor dari baris lolos impor.
        DB::table('luminash_import_batches')
            ->orderBy('id')
            ->chunkById(100, function ($batches): void {
                foreach ($batches as $batch) {
                    $stats = DB::table('luminash_import_rows')
                        ->where('batch_id', $batch->id)
                        ->where('result', LuminashImportRow::RESULT_IMPORTED)
                        ->selectRaw('
                            COALESCE(SUM(COALESCE(print_count, 0)), 0) as total_prints,
                            COALESCE(SUM(COALESCE(extra_prints, 0)), 0) as total_extra_prints,
                            COALESCE(SUM(COALESCE(sheet_count, COALESCE(print_count, 0) + COALESCE(extra_prints, 0))), 0) as total_sheets
                        ')
                        ->first();

                    DB::table('luminash_import_batches')
                        ->where('id', $batch->id)
                        ->update([
                            'total_prints' => (int) ($stats->total_prints ?? 0),
                            'total_extra_prints' => (int) ($stats->total_extra_prints ?? 0),
                            'total_sheets' => (int) ($stats->total_sheets ?? 0),
                        ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('luminash_import_rows', 'sheet_count')) {
            Schema::table('luminash_import_rows', function (Blueprint $table) {
                $table->dropColumn('sheet_count');
            });
        }

        if (Schema::hasColumn('luminash_import_batches', 'total_sheets')) {
            Schema::table('luminash_import_batches', function (Blueprint $table) {
                $table->dropColumn(['total_prints', 'total_extra_prints', 'total_sheets']);
            });
        }

        if (Schema::hasColumn('session_reports', 'needs_manual_sheet_verification')) {
            Schema::table('session_reports', function (Blueprint $table) {
                $table->dropColumn('needs_manual_sheet_verification');
            });
        }
    }
};
