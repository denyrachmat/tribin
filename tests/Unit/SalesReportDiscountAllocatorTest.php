<?php

namespace Tests\Unit;

use App\Support\SalesReportDiscountAllocator as A;
use PHPUnit\Framework\TestCase;

/**
 * The per-line discount allocation for the sales report.
 *
 * These are the arithmetic invariants the report's Disc column depends on. They
 * run without the application or a database: the allocator is pure on purpose, so
 * the money path can be pinned down exactly, including cases staging's live data
 * cannot produce (nothing there is discounted yet).
 */
class SalesReportDiscountAllocatorTest extends TestCase
{
    /** Build a report buffer row the way the view hands it over. */
    private function row(string $slocd, string $dlvcd, string $act, float $amount): array
    {
        return [
            'TSLO_SLOCD' => $slocd,
            'TDLVORDDETA_DLVCD' => $dlvcd,
            'MITM_ITMCD' => $act,
            'TSLODETA_ITMQT' => $amount,
        ];
    }

    /** Build a T_DLVORDDETA row. */
    private function delivery(string $slocd, string $dlvcd, string $act, ?string $ordered): object
    {
        return (object) ['slocd' => $slocd, 'dlvcd' => $dlvcd, 'act' => $act, 'ordered' => $ordered];
    }

    /** @param array<int,string> $qids */
    private function candidates(array $qids): array
    {
        return array_fill_keys($qids, true);
    }

    public function test_no_discount_yields_zero_everywhere(): void
    {
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 1000),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 2000),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-B'),
        ]);
        $cands = [
            A::lineKey('SLO/1', 'ITM-A') => $this->candidates([1]),
            A::lineKey('SLO/1', 'ITM-B') => $this->candidates([2]),
        ];

        $r = A::allocate($buffer, $ordered, $cands, [1 => 0.0, 2 => 0.0]);

        $this->assertSame([0 => 0.0, 1 => 0.0], $r['disc']);
        $this->assertSame([], $r['carry']);
    }

    public function test_single_delivery_row_receives_the_whole_line_discount(): void
    {
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 1000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 250.0]);

        $this->assertSame([0 => 250.0], $r['disc']);
    }

    public function test_one_line_sums_multiple_discounts_onto_its_single_row(): void
    {
        // A line with several applicable discounts is already stored as ONE summed
        // figure on TQUODETA_DISCAMT; the prefetch hands that figure over, and the
        // only row behind the line must receive it in full.
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 10000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 700.0]);

        $this->assertSame([0 => 700.0], $r['disc']);
    }

    public function test_multi_row_line_splits_pro_rata_and_reconciles_exactly(): void
    {
        // 3 delivery rows of one quotation line. 1,000,000 over 10,000,000 of gross
        // is 10% of each row; the third row carries whatever rounding residual is
        // left so the split sums to the line discount exactly.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 1000000),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 3000000),
            $this->row('SLO/1', 'DLV/3', 'ACT/3', 6000000),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/3', 'ACT/3', 'ITM-A'),
        ]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 1000000.0]);

        $this->assertSame([0 => 100000.0, 1 => 300000.0, 2 => 600000.0], $r['disc']);
        $this->assertSame(1000000.0, array_sum($r['disc']), 'split must sum to the line discount');
    }

    public function test_rounding_residual_reconciles_on_a_line_that_does_not_divide_evenly(): void
    {
        // 100 over three equal rows, at the REPORT's printed precision (0dp):
        // 33 + 33 + 34 = 100, so the Disc cells a human adds up equal the
        // printed grand total. (The old 2dp split printed Rp 33 x3 = Rp 99.)
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 100),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 100),
            $this->row('SLO/1', 'DLV/3', 'ACT/3', 100),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/3', 'ACT/3', 'ITM-A'),
        ]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 100.0]);

        $this->assertSame([0 => 33.0, 1 => 33.0, 2 => 34.0], $r['disc']);
        $this->assertSame(100.0, array_sum($r['disc']));
    }

    public function test_printed_cells_sum_to_the_printed_total(): void
    {
        // The reviewer's defect in full: the allocator splits to whole rupiah, so
        // formatting each share at 0dp (what rupiah() does) keeps the column exact.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 100),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 100),
            $this->row('SLO/1', 'DLV/3', 'ACT/3', 100),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/3', 'ACT/3', 'ITM-A'),
        ]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 100.0]);

        // number_format with empty separators: this is what the cell prints, as an
        // int. The comma/dot variant would be cast to int and truncate at the first
        // separator, making the assertion vacuous.
        $asPrinted = array_map(fn ($n) => (int) number_format($n, 0, '', ''), $r['disc']);
        $this->assertSame([33, 33, 34], array_values($asPrinted));
        $this->assertSame(100, array_sum($asPrinted), 'printed cells must sum to the printed total');
    }

    public function test_every_share_is_whole_rupiah_and_never_negative(): void
    {
        // An indivisible line discount over many rows: earlier shares round down,
        // the residual goes back over the later rows, no share may go negative and
        // none may exceed its own row's Jumlah.
        $buffer = [];
        $deliveries = [];
        for ($k = 1; $k <= 13; $k++) {
            $buffer[] = $this->row('SLO/1', "DLV/$k", "ACT/$k", 290770);
            $deliveries[] = $this->delivery('SLO/1', "DLV/$k", "ACT/$k", 'ITM-A');
        }
        $ordered = A::orderedByRowKey($deliveries);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 3780000.0]);

        foreach ($r['disc'] as $i => $share) {
            $this->assertSame($share, floor($share), 'share must be whole rupiah');
            $this->assertGreaterThanOrEqual(0, $share, 'share must never be negative');
            $this->assertLessThanOrEqual((float) $buffer[$i]['TSLODETA_ITMQT'], $share, 'share must never exceed Jumlah');
        }
        $this->assertSame(3780000.0, array_sum($r['disc']));
    }

    public function test_an_under_delivered_line_by_a_few_rupiah_carries_that_remainder(): void
    {
        // 13 rows of 290,769 sum to 3,779,997 - three rupiah SHORT of the 3,780,000
        // discount. The old rule made up the difference on the last row (290,772
        // against its own 290,769), which is the negative-Total defect in miniature.
        // D-1 releases only the 3,779,997 delivered and carries the 3.
        $buffer = [];
        $deliveries = [];
        for ($k = 1; $k <= 13; $k++) {
            $buffer[] = $this->row('SLO/1', "DLV/$k", "ACT/$k", 290769);
            $deliveries[] = $this->delivery('SLO/1', "DLV/$k", "ACT/$k", 'ITM-A');
        }
        $ordered = A::orderedByRowKey($deliveries);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 3780000.0]);

        $this->assertSame(3779997.0, array_sum($r['disc']));
        $this->assertSame(3.0, $r['carry'][7]['carried_forward']);
        foreach ($r['disc'] as $i => $share) {
            $this->assertLessThanOrEqual((float) $buffer[$i]['TSLODETA_ITMQT'], $share);
        }
    }

    public function test_duplicate_view_rows_are_allocated_by_position_not_by_row_key(): void
    {
        // The view emits byte-identical rows on its own natural key. A string-keyed
        // map would collapse the two positions and the grand total would drift; both
        // positions must receive their own share.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 1000000),
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 1000000), // byte-identical duplicate
        ];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 500.0]);

        $this->assertCount(2, $r['disc'], 'both duplicate positions must be allocated');
        $this->assertSame([0 => 250.0, 1 => 250.0], $r['disc']);
        $this->assertSame(500.0, array_sum($r['disc']));
    }

    public function test_row_with_no_ordered_code_gets_zero_and_is_reported_unmatched(): void
    {
        $buffer = [$this->row('SLO/1', 'DLV/9', 'ACT/9', 1000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 999.0]);

        $this->assertSame([], $r['disc']);
        $this->assertSame(['SLO/1' => 1], $r['unmatched']);
    }

    public function test_document_with_no_quotation_line_gets_zero(): void
    {
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 1000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);

        $r = A::allocate($buffer, $ordered, [], []);

        $this->assertSame([], $r['disc']);
        $this->assertSame(['SLO/1' => 1], $r['unmatched']);
    }

    public function test_ambiguous_row_is_left_at_zero_and_reported(): void
    {
        // (QUOCD, ITMCD) is not unique on T_QUODETA. The rule is 0, never a guess.
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 1000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7, 8])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 100.0, 8 => 250.0]);

        $this->assertSame([], $r['disc']);
        $this->assertSame(['SLO/1' => 1], $r['ambiguous']);
        $this->assertSame([], $r['unmatched']);
    }

    public function test_delivery_key_seen_with_two_ordered_codes_is_ambiguous(): void
    {
        // (SLOCD, DLVCD, ITMCD_ACT) is not unique on T_DLVORDDETA either.
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 1000)];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-B'),
        ]);
        $cands = [
            A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7]),
            A::lineKey('SLO/1', 'ITM-B') => $this->candidates([8]),
        ];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 100.0, 8 => 200.0]);

        $this->assertSame([], $r['disc'], 'an unresolvable ordered code must not be guessed');
        $this->assertSame(['SLO/1' => 1], $r['unmatched']);
    }

    public function test_one_quotation_delivered_by_two_documents_splits_across_both(): void
    {
        // 25 documents can share one quotation on staging. The line's discount is a
        // single figure and its rows live on all of those documents, so the pool is
        // split over every row that maps to the line - NOT handed to each document
        // in full, which measured 3,780,000 out as 49,140,000.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 100),   // document 1, 1 row of the line
            $this->row('SLO/2', 'DLV/2', 'ACT/2', 100),   // document 2, 2 rows of it
            $this->row('SLO/2', 'DLV/3', 'ACT/3', 100),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/2', 'DLV/2', 'ACT/2', 'ITM-A'),
            $this->delivery('SLO/2', 'DLV/3', 'ACT/3', 'ITM-A'),
        ]);
        // Both documents reach the SAME quotation line, id 7.
        $cands = [
            A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7]),
            A::lineKey('SLO/2', 'ITM-A') => $this->candidates([7]),
        ];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 30.0]);

        $this->assertSame([0 => 10.0, 1 => 10.0, 2 => 10.0], $r['disc']);
        $this->assertSame(30.0, array_sum($r['disc']), 'the line discount must appear exactly once');
    }

    public function test_under_delivered_line_never_prints_disc_above_its_own_jumlah(): void
    {
        // The QA defect, at the allocator's boundary: the writer caps the discount
        // against the QUOTED gross (Rp 75.000.000 on the real document, giving
        // Rp 3.750.000 at 5%), while the line only ever delivered Rp 2.220.000. The
        // old rule split the whole 3,750,000 over that one row and printed
        // Total = Rp -1.285.800. D-1 releases only what was delivered; the rest is
        // carried forward for a later period.
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 2220000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A')]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 3750000.0]);

        $this->assertSame([0 => 2220000.0], $r['disc'], 'only the delivered part is released');
        $this->assertLessThanOrEqual(2220000.0, $r['disc'][0], 'Disc must never exceed Jumlah');
        $this->assertSame(3750000.0, $r['carry'][7]['disc']);
        $this->assertSame(1530000.0, $r['carry'][7]['carried_forward'], 'the overhang is carried, not printed');
    }

    public function test_a_line_delivered_across_two_periods_charges_each_period_its_own_share(): void
    {
        // The second facet of the defect: the buffer holds only the current period's
        // rows, so the old rule charged the WHOLE line discount in EACH month. With
        // D-1 the same line processed twice - once with no history, once with the
        // first delivery behind it - releases the discount exactly once in total.
        $d = 300.0;

        $period1 = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 400)];
        $period2 = [$this->row('SLO/2', 'DLV/2', 'ACT/2', 600)];   // sibling document
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/2', 'DLV/2', 'ACT/2', 'ITM-A'),
        ]);
        $cands = [
            A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7]),
            A::lineKey('SLO/2', 'ITM-A') => $this->candidates([7]),
        ];

        $r1 = A::allocate($period1, $ordered, $cands, [7 => $d]);
        $r2 = A::allocate($period2, $ordered, $cands, [7 => $d], [7 => 400.0]);

        $this->assertSame([0 => 300.0], $r1['disc'], 'month 1 already delivered more than the discount');
        $this->assertSame([0 => 0.0], $r2['disc'], 'month 2 adds nothing: the discount is already out');
        $this->assertSame($d, array_sum($r1['disc']) + array_sum($r2['disc']), 'charged exactly once');
        $this->assertArrayNotHasKey(7, $r2['carry'], 'nothing left to carry once the discount is fully out');
    }

    public function test_the_whole_discount_lands_when_delivery_completes(): void
    {
        // 400 + 600 delivered, 300 of discount. Once the delivery is complete the
        // pools have released all 300 - whether in one period or across two.
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/2', 'DLV/2', 'ACT/2', 'ITM-A'),
        ]);
        $cands = [
            A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7]),
            A::lineKey('SLO/2', 'ITM-A') => $this->candidates([7]),
        ];
        $d = 300.0;

        // Full delivery in one period: pro-rata, unchanged by D-1 (no history).
        $one = A::allocate(
            [$this->row('SLO/1', 'DLV/1', 'ACT/1', 400), $this->row('SLO/2', 'DLV/2', 'ACT/2', 600)],
            $ordered, $cands, [7 => $d], [7 => 0.0]
        );
        $this->assertSame([0 => 120.0, 1 => 180.0], $one['disc']);
        $this->assertSame([], $one['carry']);

        // Split 400 / 600 across two periods: the sum is still exactly 300.
        $p1 = A::allocate([$this->row('SLO/1', 'DLV/1', 'ACT/1', 400)], $ordered, $cands, [7 => $d]);
        $p2 = A::allocate([$this->row('SLO/2', 'DLV/2', 'ACT/2', 600)], $ordered, $cands, [7 => $d], [7 => 400.0]);
        $this->assertSame($d, array_sum($p1['disc']) + array_sum($p2['disc']));
    }

    public function test_rounding_residual_is_capped_by_the_row_it_lands_on(): void
    {
        // A released pool of 2 over three rows of 1. The residual belongs on the last
        // row, but that row's own Jumlah is 1, so handing it 2 would print a negative
        // Total. It spills backwards over the earlier rows' spare headroom instead.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 1),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 1),
            $this->row('SLO/1', 'DLV/3', 'ACT/3', 1),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/3', 'ACT/3', 'ITM-A'),
        ]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 2.0]);

        // The residual lands as far BACK as it has headroom: the last row first,
        // then the one before it. Neither exceeds its own Jumlah of 1.
        $this->assertSame([0 => 0.0, 1 => 1.0, 2 => 1.0], $r['disc']);
        foreach ($r['disc'] as $i => $share) {
            $this->assertLessThanOrEqual((float) $buffer[$i]['TSLODETA_ITMQT'], $share);
        }
        $this->assertSame(2.0, array_sum($r['disc']), 'the whole pool is still released');
    }

    public function test_zero_amount_line_releases_nothing_and_carries_the_discount(): void
    {
        // Rows that delivered nothing cannot carry a discount: releasing it would put
        // Disc above a Jumlah of zero. D-1 holds it for the period that delivers.
        $buffer = [
            $this->row('SLO/1', 'DLV/1', 'ACT/1', 0),
            $this->row('SLO/1', 'DLV/2', 'ACT/2', 0),
        ];
        $ordered = A::orderedByRowKey([
            $this->delivery('SLO/1', 'DLV/1', 'ACT/1', 'ITM-A'),
            $this->delivery('SLO/1', 'DLV/2', 'ACT/2', 'ITM-A'),
        ]);
        $cands = [A::lineKey('SLO/1', 'ITM-A') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 500.0]);

        $this->assertSame([0 => 0.0, 1 => 0.0], $r['disc']);
        $this->assertSame(500.0, $r['carry'][7]['carried_forward']);
    }

    public function test_a_null_ordered_code_from_the_delivery_row_is_not_a_match(): void
    {
        $buffer = [$this->row('SLO/1', 'DLV/1', 'ACT/1', 1000)];
        $ordered = A::orderedByRowKey([$this->delivery('SLO/1', 'DLV/1', 'ACT/1', null)]);
        $cands = [A::lineKey('SLO/1', '') => $this->candidates([7])];

        $r = A::allocate($buffer, $ordered, $cands, [7 => 100.0]);

        $this->assertSame([], $r['disc']);
        $this->assertSame(['SLO/1' => 1], $r['unmatched']);
    }
}
