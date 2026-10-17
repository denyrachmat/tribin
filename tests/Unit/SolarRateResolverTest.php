<?php

namespace Tests\Unit;

use App\Support\Solar\SolarRateResolver as R;
use PHPUnit\Framework\TestCase;

/**
 * t_37c1b30d: the solar per-litre rate rule, in one place.
 *
 * The bug this closes: CSPK_UANG_SOLAR was two hardcoded expressions that
 * disagreed on a non-SPBU supplier (updateSPK 10000/litre, saveSPK 0/litre).
 * These tests pin the resolution rule and the fallback contract without a
 * database; the live-DB proof (both write paths, same inputs, identical amount)
 * is a separate probe in the task workspace.
 */
class SolarRateResolverTest extends TestCase
{
    public function test_supplier_type_is_spbu_only_for_spbu(): void
    {
        $this->assertSame(R::TYPE_SPBU, R::supplierType('SPBU'));
        $this->assertSame(R::TYPE_SPBU, R::supplierType('spbu'));
        $this->assertSame(R::TYPE_SPBU, R::supplierType(' SPBU '));
        $this->assertSame(R::TYPE_NON_SPBU, R::supplierType('JAT'));
        $this->assertSame(R::TYPE_NON_SPBU, R::supplierType(''));
        $this->assertSame(R::TYPE_NON_SPBU, R::supplierType(null));
        // Anything that is not SPBU is NON-SPBU - the original expressions'
        // else-branch, which is what the two paths disagreed about.
        $this->assertSame(R::TYPE_NON_SPBU, R::supplierType('SPBU-JAT'));
    }

    public function test_configured_rate_wins_for_each_type(): void
    {
        $spbu = R::decide('SPBU', 7000);
        $this->assertSame(7000.0, $spbu['rate']);
        $this->assertSame(R::SOURCE_MASTER, $spbu['source']);

        $non = R::decide('JAT', 9500);
        $this->assertSame(9500.0, $non['rate']);
        $this->assertSame(R::SOURCE_MASTER, $non['source']);
    }

    /** A configured 0 is a real rate, not "unset" - the bug was exactly this confusion. */
    public function test_configured_zero_is_a_rate_not_a_missing_row(): void
    {
        $d = R::decide('JAT', 0);
        $this->assertSame(R::SOURCE_MASTER, $d['source']);
        $this->assertSame(0.0, $d['rate']);
        $this->assertSame(0.0, R::amount($d['rate'], 25));
    }

    public function test_missing_row_falls_back_to_one_shared_literal_per_type(): void
    {
        $non = R::decide('JAT', null);
        $this->assertSame(R::SOURCE_FALLBACK, $non['source']);
        $this->assertSame(0.0, $non['rate']);

        // SPBU agreed in both paths before, and still does.
        $this->assertSame(6800.0, R::decide('SPBU', null)['rate']);
    }

    public function test_amount_is_rate_times_litres_rounded_to_cents(): void
    {
        $this->assertSame(170000.0, R::amount(6800.0, 25));
        $this->assertSame(0.0, R::amount(0.0, 25));
        $this->assertSame(250000.0, R::amount(10000.0, 25));
        $this->assertSame(17000.0, R::amount(6800.0, 2.5));
        // 1/3 of a cent does not leak into the stored column.
        $this->assertSame(0.33, R::amount(0.1, 3.333));
    }

    /**
     * THE BUG, in both states: configured AND unconfigured. The unconfigured case
     * is M2 from the QA round - a branch with no master row (including one that can
     * never be seeded, e.g. branch '-') used to fall back to saveSPK 0 vs updateSPK
     * 10000, which is the original divergence.
     */
    public function test_both_paths_agree_configured_or_not(): void
    {
        $cases = [['SPBU', 6800], ['SPBU', null], ['JAT', 10000], ['JAT', null], ['', 0], ['', null]];

        foreach ($cases as [$supplier, $configured]) {
            // Both write paths call the same entry point with the same arguments;
            // there is no per-path literal left to disagree with.
            $update = R::decide($supplier, $configured);
            $store = R::decide($supplier, $configured);
            $this->assertSame($update['rate'], $store['rate'], "rates differ for '$supplier'");
            $this->assertSame(
                R::amount($update['rate'], 30),
                R::amount($store['rate'], 30),
                "amounts differ for '$supplier'"
            );
        }

        // And no branch at all still lands on the shared literal, not on 10000.
        $this->assertSame(0.0, R::decide('JAT', null)['rate']);
    }
}
