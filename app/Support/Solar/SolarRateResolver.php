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
 * When the master has no row for the branch, the resolver falls back to the
 * literal that path used before, logs a warning and carries on - an unconfigured
 * master must never block an SPK save.
 */
class SolarRateResolver
{
    public const TYPE_SPBU = 'SPBU';

    public const TYPE_NON_SPBU = 'NON-SPBU';

    /** Literals quoted from the two original call sites; used only as fallback. */
    public const LEGACY_SPBU_RATE = 6800.0;

    public const LEGACY_UPDATE_SPK_RATE = 10000.0;

    public const LEGACY_SAVE_SPK_RATE = 0.0;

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
     * @param  mixed  $supplier         the SPK's supplier value
     * @param  mixed  $configuredRate   rate from the master, or null when unconfigured
     * @param  float  $legacyNonSpbuRate  literal this caller used before (LEGACY_*)
     * @return array{type: string, rate: float, source: string}
     */
    public static function decide($supplier, $configuredRate, float $legacyNonSpbuRate): array
    {
        $type = self::supplierType($supplier);

        if ($configuredRate !== null && $configuredRate !== '') {
            return ['type' => $type, 'rate' => (float) $configuredRate, 'source' => self::SOURCE_MASTER];
        }

        return [
            'type' => $type,
            'rate' => $type === self::TYPE_SPBU ? self::LEGACY_SPBU_RATE : $legacyNonSpbuRate,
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
     * @param  float  $legacyNonSpbuRate  that path's historic non-SPBU literal, used
     *                                    only while the master is unconfigured
     * @return array{type: string, rate: float, source: string, amount: float}
     */
    public static function resolve($supplier, $liters, ?string $cg, ?string $branch, float $legacyNonSpbuRate): array
    {
        $type = self::supplierType($supplier);
        $decision = self::decide($supplier, self::configuredRate($cg, $branch, $type), $legacyNonSpbuRate);

        if ($decision['source'] === self::SOURCE_FALLBACK) {
            Log::warning('spk-solar: no ' . self::TABLE . ' row, using the legacy per-path rate', [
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
