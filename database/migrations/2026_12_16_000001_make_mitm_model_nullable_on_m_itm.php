<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MITM_MODEL was NOT NULL (and NOT NULL DEFAULT '1' on some company DBs), so
 * Item Master could not store an empty Model: simpan()/update() wrote '-'.
 * Make the column nullable with no default so an empty Model is stored as NULL.
 * MITM_SPEC is already nullable.
 *
 * Idempotent: skips when the column is already nullable without a default.
 * Lives in each company DB — run per connection, e.g.:
 *   php artisan migrate --database=connect_jos_jatcv
 *
 * ponytail: raw ALTER instead of ->change() because Laravel 10 needs
 * doctrine/dbal for change() and dbal is not installed.
 */
return new class extends Migration
{
    private const TABLE = 'M_ITM';
    private const COLUMN = 'MITM_MODEL';
    private const TYPE = 'VARCHAR(45)';

    private function column(): ?object
    {
        return DB::selectOne(
            'SELECT IS_NULLABLE, COLUMN_DEFAULT, COLUMN_TYPE FROM information_schema.columns'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [self::TABLE, self::COLUMN]
        );
    }

    public function up(): void
    {
        $col = $this->column();
        if ($col === null) {
            return;
        }
        if ($col->IS_NULLABLE === 'YES' && $col->COLUMN_DEFAULT === null) {
            return;
        }

        DB::statement('ALTER TABLE ' . self::TABLE . ' MODIFY ' . self::COLUMN . ' ' . self::TYPE . ' NULL DEFAULT NULL');
    }

    public function down(): void
    {
        $col = $this->column();
        if ($col === null || $col->IS_NULLABLE === 'NO') {
            return;
        }

        // NOT NULL again: keep the rows insertable by parking NULLs on '-'.
        DB::table(self::TABLE)->whereNull(self::COLUMN)->update([self::COLUMN => '-']);
        DB::statement('ALTER TABLE ' . self::TABLE . ' MODIFY ' . self::COLUMN . ' ' . self::TYPE . " NOT NULL DEFAULT '1'");
    }
};
