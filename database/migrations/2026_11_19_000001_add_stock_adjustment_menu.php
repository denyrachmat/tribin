<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu entry BCCF "Stock Adjustment" under Delivery Order (BC), plus the role
 * grants that make it visible.
 *
 * The feature already shipped (routes/web.php:567-576, InventoryController,
 * StockAdjustmentTraits) but had no menus row, so no sidebar link existed and
 * the page was unreachable. The sidebar is menu_roles JOIN menus filtered by
 * the acting role (AccessRulesController::getAccessRolesByRoleName), so a menus
 * row without grants is invisible to everyone.
 *
 * Grants are the intersection of the roles holding the parent BC *and* the
 * roles holding CH (Stock Status) - measured on staging as 7 roles. Computed by
 * query (not hardcoded) so prod picks up its own holders.
 *
 * The menus table lives in the MAIN database, so this runs on the default
 * connection. Idempotent: skips the insert when code or url already exists.
 */
return new class extends Migration
{
    private const CODE = 'BCCF';

    private const NAME = 'Stock Adjustment';

    private const URL = 'inventory/stockAdjustment/form';

    /** Sibling whose role holders are intersected with the parent's holders. */
    private const MIRROR_CODE = 'CH';

    private const PARENT_CODE = 'BC';

    public function up(): void
    {
        // Only the DEFAULT connection holds the menus/menu_roles the sidebar
        // reads. A per-company `migrate` run would otherwise insert BCCF into
        // that company's menus copy, where nobody ever looks.
        //
        // NOTE: do NOT test `$this->getConnection()` - Laravel's Migrator never
        // assigns a migration's `$connection` property, so it is always NULL,
        // and `--database=X` mutates config('database.default') instead.
        $current = DB::connection()->getName();
        $primary = env('DB_CONNECTION', 'mysql');
        if ($current !== $primary) {
            return;
        }

        if (!Schema::hasTable('menus') || !Schema::hasTable('menu_roles')) {
            return;
        }

        $this->insertMenuRow();
        $this->grantRoles();
    }

    private function insertMenuRow(): void
    {
        // Idempotent: skip when the code or the url is already taken.
        $exists = DB::table('menus')
            ->where('code', self::CODE)
            ->orWhere('url', self::URL)
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('menus')->insert([
            'code' => self::CODE,
            'name' => self::NAME,
            'description' => 'Koreksi stok per item dengan persetujuan (gated approval)',
            'parent_code' => self::PARENT_CODE,
            'url' => self::URL,
            'icon' => 'fa fa-sliders',
        ]);
    }

    /**
     * Grant BCCF to every role that holds the parent BC *and* can render CH
     * (a child under an ungranted parent does not render).
     */
    private function grantRoles(): void
    {
        $roles = DB::table('menu_roles')
            ->where('menu_code', self::MIRROR_CODE)
            ->whereIn('role_name', function ($query) {
                $query->select('role_name')
                    ->from('menu_roles')
                    ->where('menu_code', self::PARENT_CODE);
            })
            ->pluck('role_name');

        foreach ($roles as $role) {
            $already = DB::table('menu_roles')
                ->where('role_name', $role)
                ->where('menu_code', self::CODE)
                ->exists();

            if ($already) {
                continue;
            }

            DB::table('menu_roles')->insert([
                'role_name' => $role,
                'menu_code' => self::CODE,
                'created_by' => 'system',
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Same connection test as up() - never use $this->getConnection(), the
        // Migrator leaves it NULL (see the note in up()).
        $current = DB::connection()->getName();
        $primary = env('DB_CONNECTION', 'mysql');
        if ($current !== $primary) {
            return;
        }

        if (Schema::hasTable('menu_roles')) {
            DB::table('menu_roles')->where('menu_code', self::CODE)->delete();
        }

        if (Schema::hasTable('menus')) {
            DB::table('menus')->where('code', self::CODE)->delete();
        }
    }
};
