<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu entry AR "Solar Price" under the Master node (parent A), next to
 * "Distance Price" (AH), plus the role grants that make it visible.
 *
 * The sidebar is menu_roles JOIN menus filtered by the acting role
 * (AccessRulesController::getAccessRolesByRoleName), so a menus row without
 * grants is invisible to everyone. Grants mirror the roles that already hold
 * Distance Price (AH) AND also hold the parent A - the same pattern the CJ2 and
 * AO1/AO2 menu migrations established. Measured holders of AH on staging:
 * accounting, director, ga, ga_manager, hr, root (all six also hold A).
 *
 * The menus table lives in the MAIN database, so this runs on the default
 * connection. Idempotent: skips the insert when code or url already exists.
 */
return new class extends Migration
{
    private const CODE = 'AR';

    private const NAME = 'Solar Price';

    private const URL = 'solar-price/form';

    /** Existing sibling whose visibility this one mirrors. */
    private const MIRROR_CODE = 'AH';

    private const PARENT_CODE = 'A';

    public function up(): void
    {
        // Only the DEFAULT connection holds the menus/menu_roles the sidebar
        // reads. A per-company `migrate` run (the connections where the CG
        // masters live) would otherwise insert AR into that company's menus
        // copy (jatpt has 24 rows of its own), where nobody ever looks.
        //
        // NOTE: do NOT test `$this->getConnection()` here - Laravel's Migrator
        // never assigns a migration's `$connection` property, so it is always
        // NULL, and `--database=X` mutates config('database.default') instead.
        // The always-true guard that used to sit here made this migration a
        // silent no-op on EVERY connection (measured on staging). Compare the
        // connection actually in use against the app's primary connection.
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
            'description' => 'Harga solar per liter untuk SPK (SPBU / NON-SPBU)',
            'parent_code' => self::PARENT_CODE,
            'url' => self::URL,
            'icon' => 'fa fa-gas-pump',
        ]);
    }

    /**
     * Grant AR to every role that can already render AH *and* holds the parent A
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
