<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * T_STK_STAGE is shared by Stock Take (STK-) and Stock Adjustment (ADJ-).
     *
     * STK_MODE says how the staged quantity must be read at approval time:
     *   DELTA (default) - STK_TARGET is the SIGNED delta (+inc / -dec).
     *   COUNT           - STK_TARGET is the COUNTED qty; the delta is
     *                     computed against live stock when the batch is approved.
     *
     * Stock-take rows and every pre-existing adjustment row keep DELTA through
     * the column default, so their behaviour is unchanged.
     *
     * Lives in each company DB - run per connection, e.g.:
     *   php artisan migrate --database=connect_jos_retail
     */
    public function up(): void
    {
        if (!Schema::hasTable('T_STK_STAGE') || Schema::hasColumn('T_STK_STAGE', 'STK_MODE')) {
            return;
        }

        Schema::table('T_STK_STAGE', function (Blueprint $table) {
            $table->string('STK_MODE', 8)->default('DELTA')->after('STK_TARGET');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('T_STK_STAGE') || !Schema::hasColumn('T_STK_STAGE', 'STK_MODE')) {
            return;
        }

        Schema::table('T_STK_STAGE', function (Blueprint $table) {
            $table->dropColumn('STK_MODE');
        });
    }
};
