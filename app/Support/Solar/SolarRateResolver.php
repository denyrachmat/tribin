<?php

namespace App\Support\Solar;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The per-litre Solar rate for an SPK line, resolved in ONE place.
 *
 * Before this existed the rate was two hardcoded expressions that disagreed on a
 * non-SPBU supplier: updateSPK stored 10000/litre, saveSPK stored 0/litre, so the
 * same job got a different CSPK_UANG_SOLAR depending on which write path saved it.
 * The DRIVER_SEWA_* incentive formulas read that column, so the divergence paid
 * the same job differently.
 *
 * The configured rate lives in M_SOLAR_RATE, one row per (branch, supplier type)
 * inside each company database. Resolution: SPBU row -> the SPBU rate; anything
 * else -> the NON-SPBU rate.
 *
 * When the master has no row for the branch, the resolver falls back to ONE
 * per-type literal that BOTH paths share - an owner who has not configured a
 * branch (or an actor whose branch is not in M_BRANCH at all, e.g. '-') must not
 * get a different CSPK_UANG_SOLAR depending on which write path saved it. That
 * was the original defect, and a per-path fallback only hid it while a master
 * row happened to exist. A warning is logged and the save still succeeds.
 */
class SolarRateResolver
{
    public const TYPE_SPBU = 'SPBU';

    public const TYPE_NON_SPBU = 'NON-SPBU';

    /** Fallback literals, one per supplier type - the SAME for both write paths. */
    public const LEGACY_SPBU_RATE = 6800.0;

    /**
     * NON-SPBU fallback. 0, not 10000: measured on staging, 57 of 59 live
     * non-SPBU rows are 0/litre (saveSPK dominates) and only 2 retail rows show
     * 10000. Falling back to 10000 would deduct from DRIVER_SEWA_* incentives for
     * stock fuel nobody priced. The owner sets the real rate on the AR screen.
     */
    public const LEGACY_NON_SPBU_RATE = 0.0;

    public const SOURCE_MASTER = 'master';

    public const SOURCE_FALLBACK = 'fallback';

    public const TABLE = 'M_SOLAR_RATE';

    /**
     * SPBU, or anything else -> NON-SPBU. Case/space tolerant; null and '' are
     * NON-SPBU (that is what the original expressions did).
     */
    public static function supplierType($supplier): string
    {
        return strtoupper(trim((string) $supplier)) === self::TYPE_SPBU
            ? self::TYPE_SPBU
            : self::TYPE_NON_SPBU;
    }

    /**
     * The decision itself, with no database involved so the rule is testable alone.
     *
     * There is deliberately no per-caller fallback argument: the fallback is a
     * property of the supplier type, not of the write path that asked. Passing one
     * in is what let saveSPK (0) and updateSPK (10000) disagree on a branch with no
     * master row.
     *
     * @param  mixed  $supplier        the SPK's supplier value
     * @param  mixed  $configuredRate  rate from the master, or null when unconfigured
     * @return array{type: string, rate: float, source: string}
     */
    public static function decide($supplier, $configuredRate): array
    {
        $type = self::supplierType($supplier);

        if ($configuredRate !== null && $configuredRate !== '') {
            return ['type' => $type, 'rate' => (float) $configuredRate, 'source' => self::SOURCE_MASTER];
        }

        return [
            'type' => $type,
            'rate' => $type === self::TYPE_SPBU ? self::LEGACY_SPBU_RATE : self::LEGACY_NON_SPBU_RATE,
            'source' => self::SOURCE_FALLBACK,
        ];
    }

    /** Rate x litres, rounded to the stored column's 2 decimals. */
    public static function amount(float $rate, $liters): float
    {
        return round($rate * (float) $liters, 2);
    }

    /**
     * The one entry point both SPK write paths call.
     *
     * @return array{type: string, rate: float, source: string, amount: float}
     */
    public static function resolve($supplier, $liters, ?string $cg, ?string $branch): array
    {
        $type = self::supplierType($supplier);
        $decision = self::decide($supplier, self::configuredRate($cg, $branch, $type));

        if ($decision['source'] === self::SOURCE_FALLBACK) {
            Log::warning('spk-solar: no ' . self::TABLE . ' row, using the shared per-type fallback rate', [
                'company' => $cg,
                'branch' => $branch,
                'supplier_type' => $type,
                'legacy_rate' => $decision['rate'],
            ]);
        }

        return [
            'type' => $decision['type'],
            'rate' => $decision['rate'],
            'source' => $decision['source'],
            'amount' => self::amount($decision['rate'], $liters),
        ];
    }

    /**
     * Configured per-litre rate, or null when unconfigured or unreadable.
     * Never throws: a missing table must not break an SPK save.
     */
    public static function configuredRate(?string $cg, ?string $branch, string $type): ?float
    {
        if (!$cg || !$branch) {
            return null;
        }

        try {
            $row = DB::connection($cg)
                ->table(self::TABLE)
                ->where('BRANCH', $branch)
                ->where('MSLR_SUPPLIER_TYPE', $type)
                ->where('MSLR_ACTIVE', 1)
                ->whereNull('deleted_at')
                ->first();
        } catch (\Throwable $e) {
            Log::warning('spk-solar: ' . self::TABLE . ' lookup failed', [
                'company' => $cg,
                'branch' => $branch,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $row ? (float) $row->MSLR_RATE_PER_LITER : null;
    }

    /** Every rate configured for a branch, keyed by supplier type. For screens. */
    public static function ratesForBranch(?string $cg, ?string $branch): array
    {
        if (!$cg || !$branch) {
            return [];
        }

        try {
            return DB::connection($cg)
                ->table(self::TABLE)
                ->where('BRANCH', $branch)
                ->whereNull('deleted_at')
                ->orderBy('MSLR_SUPPLIER_TYPE')
                ->get()
                ->keyBy('MSLR_SUPPLIER_TYPE')
                ->all();
        } catch (\Throwable $e) {
            Log::warning('spk-solar: ratesForBranch failed', ['company' => $cg, 'branch' => $branch, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
