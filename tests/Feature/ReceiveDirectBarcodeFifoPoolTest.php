<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_b8147236 - the "Pilih Sumber Stok" picker summed each document's own qty,
 * ignoring that OUT rows (ADJ-OUT, OUT-TRF-LOC) had already drained the oldest
 * stock. SP-03114 at WH1 was offered as ADJ-INC 100 + 100 + 209 = 409 while the
 * real un-barcoded balance was 209.
 *
 * The rule: FIFO over the un-barcoded ledger of the item, in (CITRN_ISSUDT, id)
 * order; an OUT row consumes the oldest open document first; a document whose
 * remainder is 0 is not offered; and saveDirectBarcode caps the qty at the
 * remainder of the CHOSEN document (never at its own row qty), leaving the OUT
 * rows untouched.
 *
 * Fixtures are ZZFIFO% rows removed in setUp/tearDown.
 */
class ReceiveDirectBarcodeFifoPoolTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const LOC = 'WH1';
    private const ITEM = 'ZZFIFO-ITM-1';

    private function connections(): array
    {
        return ['connect_jos_jatpt', 'connect_jos_jatcv', 'connect_jos_retail', 'connect_jos_service'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);

        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach ($this->connections() as $cg) {
            DB::connection($cg)->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZFIFO%')->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_DOCNO', 'like', 'ZZFIFO%')->delete();
        }
    }

    /** One un-barcoded WH1 ledger row. $qty < 0 is an OUT row. */
    private function seedRow(string $doc, string $form, string $date, float $qty): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD'  => self::LOC,
            'CITRN_DOCNO'  => $doc,
            'CITRN_ISSUDT' => $date,
            'CITRN_FORM'   => $form,
            'CITRN_ITMCD'  => self::ITEM,
            'CITRN_ITMQT'  => $qty,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => $qty * 1000,
            'id_reff'      => null,
            'created_by'   => 'zzfifo',
            'created_at'   => $date . ' 08:00:00',
        ]);
    }

    /** The SP-03114 WH1 shape: +100 +100 +209, then -158, -35, -7. */
    private function seedSp03114Shape(): void
    {
        $this->seedRow('ZZFIFO-A',  'ADJ-INC',     '2026-01-01', 100);
        $this->seedRow('ZZFIFO-B',  'ADJ-INC',     '2026-01-02', 100);
        $this->seedRow('ZZFIFO-C',  'ADJ-INC',     '2026-01-03', 209);
        $this->seedRow('ZZFIFO-O1', 'ADJ-OUT',     '2026-02-01', -158);
        $this->seedRow('ZZFIFO-O2', 'OUT-TRF-LOC', '2026-03-01', -35);
        $this->seedRow('ZZFIFO-O3', 'OUT-TRF-LOC', '2026-04-01', -7);
    }

    private function asUser(): void
    {
        $this->actingAs(User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail());
    }

    /** @return array<string,float> docno => available_qty as the picker shows it */
    private function pickerPools(): array
    {
        $this->asUser();
        $res = $this->get('receive/unbarcodedSourcePools?q=ZZFIFO&per_page=500');
        $res->assertStatus(200);

        $out = [];
        foreach ($res->json('data') ?? [] as $row) {
            $row = (array) $row;
            $out[(string) $row['source_docno']] = (float) $row['available_qty'];
        }

        return $out;
    }

    /** AC1: only the document with a remainder survives, and it shows 209. */
    public function test_only_the_document_with_remainder_is_offered(): void
    {
        $this->seedSp03114Shape();

        $pools = $this->pickerPools();

        $this->assertSame(
            ['ZZFIFO-C' => 209.0],
            $pools,
            'OUT rows must consume the oldest documents: ' . json_encode($pools)
        );

        // The picker total is the ledger balance for the item+location.
        $balance = (float) DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_ITMCD', self::ITEM)
            ->where('CITRN_LOCCD', self::LOC)
            ->where('CITRN_BRANCH', self::BRANCH)
            ->whereNull('id_reff')
            ->sum('CITRN_ITMQT');

        $this->assertSame($balance, array_sum($pools), 'Picker total must equal SUM(CITRN_ITMQT)');
    }

    /** AC2: the 406 boundary is the line REMAINDER, not the line qty. */
    public function test_quantity_above_the_document_remainder_is_rejected(): void
    {
        $this->seedSp03114Shape();

        // ZZFIFO-C holds 209 but its remainder is 209; 210 must be refused.
        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZFIFO-C',
            'source_form'  => 'ADJ-INC',
            'item_code'    => self::ITEM,
            'quantity'     => 210,
        ]);
        $res->assertStatus(406);

        // ZZFIFO-A is fully consumed by the OUT rows: even 1 must be refused.
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZFIFO-A',
            'source_form'  => 'ADJ-INC',
            'item_code'    => self::ITEM,
            'quantity'     => 1,
        ]);
        $res->assertStatus(406);

        $this->assertSame(0, DB::connection(self::CG)->table('T_RCV_BC_DETAIL')
            ->where('TRCVBC_DOCNO', 'like', 'ZZFIFO%')->count(), 'A rejected request wrote a barcode');
    }

    /** AC2: a partial take (1 of 209) succeeds and the ledger shrinks by exactly 1. */
    public function test_partial_take_of_one_is_accepted_and_ledger_shrinks_by_take(): void
    {
        $this->seedSp03114Shape();

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZFIFO-C',
            'source_form'  => 'ADJ-INC',
            'item_code'    => self::ITEM,
            'quantity'     => 1,
        ]);
        $res->assertStatus(200);
        $this->assertNotEmpty($res->json('TRCVBC_BCCD'), 'No barcode allocated: ' . $res->getContent());

        // Invariant: positives shrank by the take, OUT rows untouched, so a
        // recompute now yields 209 - 1.
        $pools = $this->pickerPools();
        $this->assertSame(['ZZFIFO-C' => 208.0], $pools, 'Recompute after take: ' . json_encode($pools));

        $outRows = DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'like', 'ZZFIFO%')
            ->where('CITRN_ITMQT', '<', 0)
            ->count();
        $this->assertSame(3, $outRows, 'OUT rows must be left alone');
    }

    /** AC1 boundary: exact remainder is still allowed (209 of 209). */
    public function test_exact_remainder_is_accepted(): void
    {
        $this->seedSp03114Shape();

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZFIFO-C',
            'source_form'  => 'ADJ-INC',
            'item_code'    => self::ITEM,
            'quantity'     => 209,
        ]);
        $res->assertStatus(200);

        $this->assertSame([], $this->pickerPools(), 'Nothing left to offer after a full take');
    }

    /**
     * A term matching only the drained document must not resurrect it: the
     * search filter used to run on the raw rows before the FIFO fold, which
     * dropped the OUT rows and made ZZFIFO-A look like it still had 100.
     */
    public function test_search_by_drained_docno_does_not_resurrect_it(): void
    {
        $this->seedSp03114Shape();

        $this->asUser();
        $res = $this->get('receive/unbarcodedSourcePools?q=ZZFIFO-A&per_page=500');
        $res->assertStatus(200);

        $this->assertSame([], $res->json('data') ?? [], 'Drained document came back through the search box');

        // An item/name term still finds the surviving document with its remainder.
        $res = $this->get('receive/unbarcodedSourcePools?q=' . self::ITEM . '&per_page=500');
        $res->assertStatus(200);
        $docs = array_map(fn($r) => [$r['source_docno'], (float) $r['available_qty']], $res->json('data') ?? []);
        $this->assertSame([['ZZFIFO-C', 209.0]], $docs);
    }

    /**
     * An item that goes oversold and later receives stock again: the leftover
     * OUT debt must eat the NEW positive row too. Without carry the total
     * drifted from SUM(CITRN_ITMQT) and stock whose OUT row still stood was
     * offered for labelling.
     */
    public function test_oversold_item_carries_debt_into_the_next_positive_row(): void
    {
        $this->seedRow('ZZFIFO-D1', 'ADJ-INC', '2026-05-01', 100);
        $this->seedRow('ZZFIFO-D2', 'ADJ-OUT', '2026-05-02', -150);
        $this->seedRow('ZZFIFO-D3', 'ADJ-INC', '2026-05-03', 100);

        $pools = $this->pickerPools();

        $this->assertSame(['ZZFIFO-D3' => 50.0], $pools, 'debt must carry: ' . json_encode($pools));

        $balance = (float) DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_ITMCD', self::ITEM)
            ->where('CITRN_LOCCD', self::LOC)
            ->where('CITRN_BRANCH', self::BRANCH)
            ->whereNull('id_reff')
            ->sum('CITRN_ITMQT');

        $this->assertSame(50.0, $balance, 'fixture balance is oversold+refilled = 50');
        $this->assertSame($balance, array_sum($pools), 'Picker total must equal SUM(CITRN_ITMQT)');
    }

    /** Two OUT rows in a row: the second must compound the first one's debt. */
    public function test_consecutive_out_rows_compound_their_debt(): void
    {
        $this->seedRow('ZZFIFO-E1', 'ADJ-INC', '2026-06-01', 100);
        $this->seedRow('ZZFIFO-E2', 'ADJ-OUT', '2026-06-02', -150);
        $this->seedRow('ZZFIFO-E3', 'ADJ-OUT', '2026-06-03', -30);
        $this->seedRow('ZZFIFO-E4', 'ADJ-INC', '2026-06-04', 100);

        $pools = $this->pickerPools();

        $this->assertSame(['ZZFIFO-E4' => 20.0], $pools, '+100,-150,-30,+100: ' . json_encode($pools));
        $this->assertSame(20.0, array_sum($pools), 'Picker total must equal SUM(CITRN_ITMQT) = 20');
    }

    /** Debt carried twice in a row still lands the total on zero. */
    public function test_repeated_oversell_after_refill_drains_everything(): void
    {
        $this->seedRow('ZZFIFO-F1', 'ADJ-INC', '2026-07-01', 100);
        $this->seedRow('ZZFIFO-F2', 'ADJ-OUT', '2026-07-02', -150);
        $this->seedRow('ZZFIFO-F3', 'ADJ-INC', '2026-07-03', 100);
        $this->seedRow('ZZFIFO-F4', 'ADJ-OUT', '2026-07-04', -150);
        $this->seedRow('ZZFIFO-F5', 'ADJ-INC', '2026-07-05', 100);

        $pools = $this->pickerPools();

        $this->assertSame([], $pools, '+100,-150,+100,-150,+100: ' . json_encode($pools));
    }

    /**
     * FIFO is per item: debt of one oversold item must not touch another
     * item's remainder, and a net-negative item offers nothing at all.
     */
    public function test_ledger_is_fifo_per_item_and_net_negative_item_is_hidden(): void
    {
        $rows = [
            ['ZZFIFO-ITM-2', 'ZZFIFO-M1', 'ADJ-INC', '2026-07-01', 100],
            ['ZZFIFO-ITM-2', 'ZZFIFO-M2', 'ADJ-OUT', '2026-07-02', -150],
            ['ZZFIFO-ITM-2', 'ZZFIFO-M3', 'ADJ-INC', '2026-07-03', 100],
            ['ZZFIFO-ITM-3', 'ZZFIFO-N1', 'ADJ-INC', '2026-07-01', 40],
            ['ZZFIFO-ITM-4', 'ZZFIFO-P1', 'ADJ-INC', '2026-07-01', 10],
            ['ZZFIFO-ITM-4', 'ZZFIFO-P2', 'ADJ-OUT', '2026-07-02', -25],
        ];
        foreach ($rows as [$item, $doc, $form, $date, $qty]) {
            DB::connection(self::CG)->table('C_ITRN')->insert([
                'CITRN_BRANCH' => self::BRANCH,
                'CITRN_LOCCD'  => self::LOC,
                'CITRN_DOCNO'  => $doc,
                'CITRN_ISSUDT' => $date,
                'CITRN_FORM'   => $form,
                'CITRN_ITMCD'  => $item,
                'CITRN_ITMQT'  => $qty,
                'CITRN_PRCPER' => 1000,
                'CITRN_PRCAMT' => $qty * 1000,
                'id_reff'      => null,
                'created_by'   => 'zzfifo',
                'created_at'   => $date . ' 08:00:00',
            ]);
        }

        $this->asUser();
        $res = $this->get('receive/unbarcodedSourcePools?q=ZZFIFO&per_page=500');
        $res->assertStatus(200);

        $got = [];
        foreach ($res->json('data') ?? [] as $row) {
            $row = (array) $row;
            if (str_starts_with((string) $row['item_code'], 'ZZFIFO-ITM-')) {
                $got[] = [$row['item_code'], $row['source_docno'], (float) $row['available_qty']];
            }
        }

        // Pool order is the endpoint's newest-first listing; compare the set.
        sort($got);
        $this->assertSame([
            ['ZZFIFO-ITM-2', 'ZZFIFO-M3', 50.0],
            ['ZZFIFO-ITM-3', 'ZZFIFO-N1', 40.0],
        ], $got, 'per-item FIFO: ' . json_encode($got));
    }
}
