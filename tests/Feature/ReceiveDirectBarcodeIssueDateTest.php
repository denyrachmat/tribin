<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_cf1bb31c - the ledger row a direct barcode creates must carry the date it was
 * CREATED on, not the date of the source document it was split from.
 *
 * saveDirectBarcode() split a pool row and copied `CITRN_ISSUDT` from it, so a
 * barcode taken today off a document dated last month landed in last month's
 * opening balance and never showed up as a movement in the current stock ledger
 * period. LocationTraits::createStockRow() - the other ledger writer - already
 * uses date('Y-m-d'). Measured on staging: BC20261105131 ledger=2026-09-07,
 * created 2026-11-05 21:40.
 *
 * Fixtures are ZZBCTEST rows removed in setUp/tearDown. The source row's own date
 * must stay untouched - this is about the new row only.
 */
class ReceiveDirectBarcodeIssueDateTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const LOC = 'WH1';
    private const FORM = 'INC-SHP';
    private const PAST = '2025-03-04';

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
            DB::connection($cg)->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZBCTEST%')->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_DOCNO', 'like', 'ZZBCTEST%')->delete();
        }
    }

    /** Today in the timezone the controller sets on boot (Asia/Jakarta). */
    private function today(): string
    {
        return (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
    }

    private function seedPool(string $doc, string $item, float $qty, float $price): void
    {
        // Un-barcoded WH1 pool row owned by a back-dated document.
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD'  => self::LOC,
            'CITRN_DOCNO'  => $doc,
            'CITRN_ISSUDT' => self::PAST,
            'CITRN_FORM'   => self::FORM,
            'CITRN_ITMCD'  => $item,
            'CITRN_ITMQT'  => $qty,
            'CITRN_PRCPER' => $price,
            'CITRN_PRCAMT' => $price * $qty,
            'id_reff'      => null,
            'created_by'   => 'zzbctest',
            'created_at'   => self::PAST . ' 08:00:00',
        ]);
    }

    private function submitBarcode(string $doc, string $item, float $qty)
    {
        $this->actingAs(User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail());

        return $this->post('receive/saveDirectBarcode', [
            'source_docno' => $doc,
            'source_form'  => self::FORM,
            'item_code'    => $item,
            'quantity'     => $qty,
        ]);
    }

    /** @return array<int, object> the ledger rows for one document, oldest id first */
    private function rows(string $doc): array
    {
        return DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_DOCNO', $doc)
            ->orderBy('id')
            ->get(['id', 'CITRN_ITMQT', 'CITRN_ISSUDT', 'CITRN_FORM', 'id_reff'])
            ->all();
    }

    /** Case 1: partial split - labelled portion today, remainder keeps the source date. */
    public function test_partial_split_taken_quantity_is_dated_today(): void
    {
        $doc = 'ZZBCTEST-PART';
        $item = 'ZZBCTEST-ITM-1';
        $this->seedPool($doc, $item, 10, 1000);

        $res = $this->submitBarcode($doc, $item, 4);
        $res->assertStatus(200);
        $bc = $res->json('TRCVBC_BCCD');
        $this->assertNotEmpty($bc, 'No barcode was allocated: ' . $res->getContent());

        $rows = $this->rows($doc);
        $this->assertCount(2, $rows, 'Expected a labelled row plus a remainder: ' . json_encode($rows));

        $labelled  = array_values(array_filter($rows, fn ($r) => $r->id_reff === $bc));
        $remainder = array_values(array_filter($rows, fn ($r) => $r->id_reff === null));
        $this->assertCount(1, $labelled, 'Labelled row missing: ' . json_encode($rows));
        $this->assertCount(1, $remainder, 'Remainder row missing: ' . json_encode($rows));

        $this->assertSame(
            $this->today(),
            substr((string) $labelled[0]->CITRN_ISSUDT, 0, 10),
            'New barcode row must carry the creation date, not the source document date ('
            . self::PAST . '): ' . json_encode($labelled[0])
        );
        $this->assertSame(4.0, (float) $labelled[0]->CITRN_ITMQT);
        $this->assertSame('BC-DIRECT', $labelled[0]->CITRN_FORM);

        // The pre-existing row keeps its original date - no history rewrite.
        $this->assertSame(self::PAST, substr((string) $remainder[0]->CITRN_ISSUDT, 0, 10));
        $this->assertSame(6.0, (float) $remainder[0]->CITRN_ITMQT);
    }

    /** Case 2: full split - the pool row is consumed, the labelled row is today. */
    public function test_full_split_row_is_dated_today(): void
    {
        $doc = 'ZZBCTEST-FULL';
        $item = 'ZZBCTEST-ITM-2';
        $this->seedPool($doc, $item, 10, 1000);

        $res = $this->submitBarcode($doc, $item, 10);
        $res->assertStatus(200);
        $bc = $res->json('TRCVBC_BCCD');
        $this->assertNotEmpty($bc, 'No barcode was allocated: ' . $res->getContent());

        $rows = $this->rows($doc);
        $this->assertCount(1, $rows, 'A full split must leave only the labelled row: ' . json_encode($rows));

        $this->assertSame($bc, $rows[0]->id_reff);
        $this->assertSame(
            $this->today(),
            substr((string) $rows[0]->CITRN_ISSUDT, 0, 10),
            'New barcode row must carry the creation date, not the source document date ('
            . self::PAST . '): ' . json_encode($rows[0])
        );
        $this->assertSame(10.0, (float) $rows[0]->CITRN_ITMQT);
    }

    /**
     * Case 3: the pool row is dated in the past on purpose, so the fixture itself
     * proves the assertions above are not passing on a same-day coincidence.
     */
    public function test_source_row_date_differs_from_today(): void
    {
        $doc = 'ZZBCTEST-GUARD';
        $this->seedPool($doc, 'ZZBCTEST-ITM-3', 1, 1);

        $rows = $this->rows($doc);
        $this->assertCount(1, $rows);
        $this->assertNotSame($this->today(), substr((string) $rows[0]->CITRN_ISSUDT, 0, 10));
    }
}
