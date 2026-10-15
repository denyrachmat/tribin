<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seed M_SOLAR_RATE for every branch of the active company database.
 *
 * Measured basis (staging, 2026-10-15, probes in the task workspace):
 *  - SPBU rows: CSPK_UANG_SOLAR/CSPK_LITER == 6800 exactly on every SPBU row of
 *    jatpt (6), jatcv (4), retail (7). Both write paths hardcode 6800 for SPBU,
 *    so SPBU seeds 6800.
 *  - Non-SPBU rows with litres: 57 of 59 are 0/litre (the saveSPK path dominates),
 *    only 2 retail rows show 10000 (an updateSPK edit afterwards). The owner asked
 *    for a settings menu precisely to fix this, so NON-SPBU seeds 0 - the value
 *    live rows already agree on - and is corrected per company from the screen.
 *    Seeding 10000 would silently start deducting 10000/litre from driver
 *    incentives (DRIVER_SEWA_* = 0.90*net - solar) for stock fuel nobody priced.
 *
 * Idempotent: rows are upserted against the (BRANCH, MSLR_SUPPLIER_TYPE) unique
 * key, but only while they still carry this migration's created_by marker, so a
 * re-run never overwrites an owner's manual rate.
 *
 * Branches come from M_BRANCH of the company being migrated (the app's branch
 * master); a company with no M_BRANCH rows gets nothing and keeps the logged
 * fallback path.
 */
return new class extends Migration
{
    private const SEED_USER = 'solar-seed';

    /** [type => rate] — see class docblock for the measurement behind these. */
    private const RATES = [
        'SPBU' => 6800.00,
        'NON-SPBU' => 0.00,
    ];

    public function up(): void
    {
        if (!Schema::hasTable('M_SOLAR_RATE') || !Schema::hasTable('M_BRANCH')) {
            return;
        }

        $now = now();
        $branches = DB::table('M_BRANCH')->pluck('MBRANCH_CD')->all();

        foreach ($branches as $branch) {
            foreach (self::RATES as $type => $rate) {
                $existing = DB::table('M_SOLAR_RATE')
                    ->where('BRANCH', $branch)
                    ->where('MSLR_SUPPLIER_TYPE', $type)
                    ->whereNull('deleted_at')
                    ->first();

                if ($existing) {
                    // Never overwrite a row an owner (or another migration run with
                    // edits) has taken over; only refresh untouched seed rows.
                    if ($existing->created_by !== self::SEED_USER) {
                        continue;
                    }
                    DB::table('M_SOLAR_RATE')
                        ->where('id', $existing->id)
                        ->update(['MSLR_RATE_PER_LITER' => $rate, 'updated_at' => $now]);

                    continue;
                }

                DB::table('M_SOLAR_RATE')->insert([
                    'created_at' => $now,
                    'updated_at' => $now,
                    'created_by' => self::SEED_USER,
                    'BRANCH' => $branch,
                    'MSLR_SUPPLIER_TYPE' => $type,
                    'MSLR_RATE_PER_LITER' => $rate,
                    'MSLR_ACTIVE' => 1,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('M_SOLAR_RATE')) {
            return;
        }

        DB::table('M_SOLAR_RATE')->where('created_by', self::SEED_USER)->delete();
    }
};
