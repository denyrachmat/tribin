<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M_SOLAR_RATE - owner-configurable Solar price per litre, one row per branch and
 * supplier type. Lives in each company database, beside M_DISTANCE_PRICE, and
 * copies that table's shape (explicit deleted_at column, created_by/updated_by
 * varchar(16), no SoftDeletes trait).
 *
 * Why this table exists: CSPK_UANG_SOLAR was two hardcoded expressions that
 * disagreed on a non-SPBU supplier (updateSPK 10000/litre, saveSPK 0/litre), and
 * the DRIVER_SEWA_* incentive formulas read that column - so the same job paid
 * differently depending on which path saved it. Both paths now call
 * App\Support\Solar\SolarRateResolver, which reads this table and falls back to
 * the old literals (with a logged warning) when a branch has no row.
 *
 * Run per company connection (the main staging DB has no C_SPK rows and no
 * M_DISTANCE_PRICE data, but the table is created there too so the screen works
 * when the active company is unset):
 *   php artisan migrate --database=connect_jos_jatpt
 *   php artisan migrate --database=connect_jos_jatcv
 *   php artisan migrate --database=connect_jos_retail
 *   php artisan migrate --database=connect_jos_service
 *
 * Seed values are chosen from the live staging measurement, see the seeder
 * migration that follows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('M_SOLAR_RATE')) {
            return;
        }

        Schema::create('M_SOLAR_RATE', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->string('created_by', 16);
            $table->string('updated_by', 16)->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->string('deleted_by', 16)->nullable();
            $table->string('BRANCH', 3);
            // 'SPBU' | 'NON-SPBU' - the resolver's own vocabulary, not free text.
            $table->enum('MSLR_SUPPLIER_TYPE', ['SPBU', 'NON-SPBU']);
            $table->double('MSLR_RATE_PER_LITER', 18, 2)->default(0);
            $table->tinyInteger('MSLR_ACTIVE')->default(1);

            $table->unique(['BRANCH', 'MSLR_SUPPLIER_TYPE'], 'uq_solar_rate_branch_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('M_SOLAR_RATE');
    }
};
