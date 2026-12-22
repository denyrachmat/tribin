<?php

namespace App\Support;

/**
 * Positions the per-line quotation discount onto the sales report's OWN rows.
 *
 * The report row is a DELIVERY line, and a quotation line fans out to many of
 * them (measured on staging: up to 63 report rows for one quotation line, spread
 * over as many as 25 delivery documents that share one quotation). So joining
 * T_QUODETA into the report query - or into the view - would repeat that line's
 * discount once per row and inflate the existing Jumlah/Pajak/Total. The discount
 * is therefore attributed and split in PHP instead, and this class is the pure
 * part of that: no DB, no request, no formatting.
 *
 * Three properties this class exists to guarantee:
 *
 * 1. The allocation pool is keyed by BUFFER POSITION, never by the row-key string.
 *    The report view emits byte-identical duplicate rows on its own natural key
 *    (TSLO_SLOCD, TDLVORDDETA_DLVCD, MITM_ITMCD); a string-keyed map collapses
 *    them, so the allocator would count a row once while the renderer added its
 *    share twice and the grand total would drift. Position-keying is exact.
 * 2. The pool is keyed by QUOTATION LINE, not by document. One quotation is
 *    routinely delivered by several documents, so a per-document pool would hand
 *    each sibling the whole line discount: measured on staging, one line's
 *    3,780,000 came out as 49,140,000 over 13 documents. Splitting one pool across
 *    every row that maps to the line keeps sum(shares) === the line's discount.
 * 3. A row that maps to no quotation line, or to more than one, gets 0 - never a
 *    guess. A visible "Rp 0" is honest; a wrong rupiah figure is not.
 * 4. A line's discount is released against what that line has DELIVERED so far,
 *    never against what was quoted (owner decision D-1). The writer caps a line's
 *    discount at the QUOTED gross (QuotationController.php:1721), while this
 *    report only ever sees delivered rows, so a discounted line that is partially
 *    delivered would otherwise print Disc > Jumlah and a NEGATIVE Total - measured
 *    on staging at a realistic 5% line discount: Disc Rp 3.750.000 against Jumlah
 *    Rp 2.220.000, Total Rp -1.285.800, 18 of 1690 jatpt rows. So each report
 *    period releases
 *
 *        pool = min(D, B + A) - min(D, B)
 *
 *    where D is the line discount, A what the line delivered in THIS period and B
 *    what it delivered in earlier periods. pool <= A, so no row can be given more
 *    discount than its own Jumlah, and the pools telescope: once delivery
 *    completes, sum over all periods is exactly D. The unreleased remainder (D
 *    minus everything released so far) is the carry-forward: it is reported, not
 *    printed, and it is released by the later periods as the delivery lands. A
 *    line delivered across two months therefore charges each month its own share
 *    instead of the whole discount in both.
 */
class SalesReportDiscountAllocator
{
    /** Guard against float noise when deciding whether a discount overshoots. */
    private const MONEY_EPSILON = 0.005;

    /**
     * Same idea, before floor(): a whole rupiah product can land at
     * 115499.99999999999 in binary, and a bare floor() would then hand that row one
     * rupiah less than its share and push it onto the last row.
     */
    private const FLOOR_EPSILON = 1e-9;

    /**
     * Decimals every allocated share is rounded to. 0 == whole rupiah, matching
     * rupiah()'s own precision, so the printed Disc cells sum to the printed grand
     * total. Changing this without also changing the report's formatter re-opens
     * the Rp 99-vs-Rp 100 discrepancy this constant exists to close.
     */
    public const MONEY_DP = 0;

    /** Round a money figure to the report's printed precision. */
    private static function money(float $n): float
    {
        return round($n, self::MONEY_DP);
    }

    /** Key lining a report row up with its delivery-line row. */
    public static function rowKey($slocd, $dlvcd, $act): string
    {
        return (string) $slocd . '|' . (string) $dlvcd . '|' . (string) $act;
    }

    /** Key identifying one item on one delivery document. */
    public static function lineKey($slocd, $orderedCode): string
    {
        return (string) $slocd . '|' . (string) $orderedCode;
    }

    /**
     * (slocd, dlvcd, actual item code) => ordered item code, built from
     * T_DLVORDDETA rows carrying slocd / dlvcd / act / ordered properties.
     *
     * That triple is NOT unique on staging (2 duplicate groups on jatpt, 10 on
     * retail), so a key seen with two different ordered codes is genuinely
     * ambiguous: it is stored as null and every row behind it stays at 0 rather
     * than being guessed.
     */
    public static function orderedByRowKey(iterable $deliveryRows): array
    {
        $map = [];

        foreach ($deliveryRows as $x) {
            $key = self::rowKey($x->slocd ?? null, $x->dlvcd ?? null, $x->act ?? null);
            $ordered = $x->ordered === null ? null : (string) $x->ordered;

            if (! array_key_exists($key, $map)) {
                $map[$key] = $ordered;
            } elseif ($map[$key] !== $ordered) {
                $map[$key] = null;
            }
        }

        return $map;
    }

    /**
     * Split a released pool across one line's rows in WHOLE RUPIAH, pro-rata by row
     * amount, with the rounding residual on the last row.
     *
     * Whole rupiah, not cents: every money column of this report is printed by
     * rupiah() at 0 decimals, and USD/IDR report figures are whole. Splitting to 2dp
     * and printing at 0dp made the Disc cells sum to less than the Disc column total
     * (measured: 33.33+33.33+33.34 -> "Rp 33 + Rp 33 + Rp 33 = Rp 99" against
     * "Rp 100"). Shares are therefore whole rupiah, so what a human adds up on the
     * PDF equals the printed total exactly.
     *
     * Each share is additionally capped at its own row's Jumlah. Without the cap a
     * line whose pool is small but spread over many small rows forces a negative
     * Total back onto the last row: with a pool of 2 over three rows of 1, the old
     * "residual on the last row" handed that row 2 against its own 1. The residual
     * therefore goes to the last row first - unchanged for every line whose last row
     * can absorb it - and spills BACKWARDS over the earlier rows' spare headroom
     * only when it cannot.
     *
     * @param  array<int,int>   $positions  buffer positions of this line's rows
     * @param  array<int,float> $amountAt   buffer position => row amount
     * @return array<int,float> position => share; sums to $target unless the rows'
     *                          own amounts cannot hold it (fractional amounts only)
     */
    private static function splitWholeRupiah(array $positions, array $amountAt, float $lineAmount, float $target): array
    {
        $shares = [];
        $remaining = (int) round($target);

        foreach ($positions as $i) {
            $shares[$i] = 0.0;
        }

        if ($remaining <= 0) {
            return $shares;
        }

        // No row may carry more discount than its own Jumlah, whole rupiah.
        $capacity = [];
        foreach ($positions as $i) {
            $capacity[$i] = (int) floor($amountAt[$i] + self::FLOOR_EPSILON);
        }

        foreach ($positions as $i) {
            // Round DOWN: every earlier share is at most its exact pro-rata part, so
            // the remainder can never be negative.
            $exact = $lineAmount > 0.0 ? $target * ($amountAt[$i] / $lineAmount) : 0.0;
            $share = (int) floor($exact + self::FLOOR_EPSILON);

            if ($share > $capacity[$i]) {
                $share = $capacity[$i];
            }

            $shares[$i] = (float) $share;
            $remaining -= $share;
        }

        foreach (array_reverse($positions) as $i) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($capacity[$i] - (int) $shares[$i], $remaining);

            if ($take <= 0) {
                continue;
            }

            $shares[$i] += $take;
            $remaining -= $take;
        }

        return $shares;
    }

    /**
     * Split each quotation line's discount across every report row that belongs to
     * it, pro-rata by row amount, in whole rupiah.
     *
     * @param  array<int,array>          $buffer                report rows in render order
     * @param  array<string,string|null> $orderedByKey          from orderedByRowKey()
     * @param  array<string,array>       $candidatesByKey       lineKey() => [qid => true]
     * @param  array<int,float>          $discByQid             qid => discount (already the line SUM)
     * @param  array<int,float>          $deliveredBeforeByQid  qid => amount that line delivered in
     *                                                          EARLIER report periods, same view and
     *                                                          filters (D-1); 0 when it has none
     * @return array{disc: array<int,float>, unmatched: array<string,int>, ambiguous: array<string,int>, carry: array<int,array>}
     *         disc      - buffer position => allocated discount (mapped positions only)
     *         unmatched - slocd => rows left at 0 (no ordered code, or no quotation line)
     *         ambiguous - slocd => rows left at 0 (more than one candidate line)
     *         carry     - qid => line whose discount this period could not release in
     *                     full (under-delivered, already released earlier, or a
     *                     non-integral row amount); the remainder is carried forward
     */
    public static function allocate(array $buffer, array $orderedByKey, array $candidatesByKey, array $discByQid, array $deliveredBeforeByQid = []): array
    {
        $positionsByQid = [];   // qid => [buffer position, ...]
        $amountAt = [];         // buffer position => row amount
        $unmatched = [];
        $ambiguous = [];

        foreach ($buffer as $i => $r) {
            $slocd = (string) ($r['TSLO_SLOCD'] ?? '');
            $amountAt[$i] = (float) ($r['TSLODETA_ITMQT'] ?? 0);

            $ordered = $orderedByKey[self::rowKey(
                $slocd,
                $r['TDLVORDDETA_DLVCD'] ?? null,
                $r['MITM_ITMCD'] ?? null
            )] ?? null;

            if ($ordered === null) {
                // Both "the delivery row is unknown" and "the view exposes an
                // actual item code with no matching ordered code on the note".
                $unmatched[$slocd] = ($unmatched[$slocd] ?? 0) + 1;

                continue;
            }

            $candidates = $candidatesByKey[self::lineKey($slocd, $ordered)] ?? [];

            if (count($candidates) === 1) {
                $positionsByQid[array_key_first($candidates)][] = $i;
            } elseif (count($candidates) > 1) {
                // (QUOCD, ITMCD) is not unique on T_QUODETA; deliberately left at 0.
                $ambiguous[$slocd] = ($ambiguous[$slocd] ?? 0) + 1;
            } else {
                $unmatched[$slocd] = ($unmatched[$slocd] ?? 0) + 1;
            }
        }

        $disc = [];
        $carry = [];

        foreach ($positionsByQid as $qid => $positions) {
            $lineAmount = 0.0;

            foreach ($positions as $i) {
                $lineAmount += $amountAt[$i];
            }

            $lineDiscount = (float) ($discByQid[$qid] ?? 0);

            // D-1: release only what this line has actually delivered by the END of
            // this period. min(D, B+A) - min(D, B) is the part the earlier periods
            // have not already taken, and it can never exceed A - so no row can be
            // asked for more discount than its own Jumlah. Once the delivery
            // completes, the per-period pools add up to D exactly.
            $deliveredBefore = (float) ($deliveredBeforeByQid[$qid] ?? 0);
            $releasedTotal = min($lineDiscount, $deliveredBefore + $lineAmount);
            $pool = $releasedTotal - min($lineDiscount, $deliveredBefore);

            // The figure the report PRINTS for this line in this period. Rounding
            // once here and splitting whole rupiah means sum(shares) === the printed
            // total, not merely the float total.
            $target = self::money($pool);
            $shares = self::splitWholeRupiah($positions, $amountAt, $lineAmount, $target);

            foreach ($shares as $i => $share) {
                $disc[$i] = $share;
            }

            // Two honest, quiet conditions, reported rather than printed:
            //  - carried: D is not fully released yet, because the line has not
            //    delivered enough. A later period releases the rest.
            //  - unallocated: this period's whole-rupiah target did not fit inside the
            //    rows' own whole-rupiah amounts (fractional row amounts only).
            $carried = $lineDiscount - $releasedTotal;
            $unallocated = $target - array_sum($shares);

            if ($carried > self::MONEY_EPSILON || $unallocated > self::MONEY_EPSILON) {
                $carry[$qid] = [
                    'disc' => $lineDiscount,
                    'delivered' => round($lineAmount, 2),
                    'delivered_before' => round($deliveredBefore, 2),
                    'released' => round($releasedTotal, 2),
                    'carried_forward' => round($carried, 2),
                    'unallocated' => round($unallocated, 2),
                ];
            }
        }

        return ['disc' => $disc, 'unmatched' => $unmatched, 'ambiguous' => $ambiguous, 'carry' => $carry];
    }
}
