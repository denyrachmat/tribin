<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_5a8a8d3d - T_LOC_REQ double-save. saveTransferLocDraft() used plain
 * create(), so a double-clicked save appended a second identical row
 * (prod-shape: T_LOC_REQ id 791/792, JAT/SRV/26/12/02/0347-1, 4s apart).
 *
 * Row identity is (DOCNO, ITMCD, FRLOC, TOLOC, ISREP). FRLOC/TOLOC/ISREP are in
 * the key because the reversal row deliberately shares docno+item with its own
 * normal row.
 *
 * Drives the real route against staging. Fixtures use the ZZTREQ prefix and are
 * removed in setUp/tearDown.
 */
class TransferLocReqDedupTest extends TestCase
{
    private const CG = 'connect_jos_service';
    private const ITM = 'ZZTREQ-ITM-1';
    private const ITM2 = 'ZZTREQ-ITM-2';
    private const FRLOC = 'ZZTREQ-WH1';
    private const FRLOC2 = 'ZZTREQ-WH2';
    private const TOLOC = 'ZZTREQ-SVC';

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
        DB::connection(self::CG)->table('T_LOC_REQ')
            ->where('TLOCREQ_DOCNO', 'like', 'ZZTREQ%')->delete();
    }

    private function rows(string $doc): array
    {
        return DB::connection(self::CG)->table('T_LOC_REQ')
            ->where('TLOCREQ_DOCNO', $doc)
            ->orderBy('TLOCREQ_FRLOC')->orderBy('TLOCREQ_ISREP')
            ->get(['id', 'TLOCREQ_ITMCD', 'TLOCREQ_QTY', 'TLOCREQ_FRLOC', 'TLOCREQ_TOLOC', 'TLOCREQ_ISREP'])
            ->map(fn ($r) => (array) $r)->all();
    }

    private function postDraft(string $doc, array $detail, array $overrides = [])
    {
        $this->actingAs(User::where('active', 1)->firstOrFail());

        return $this->post('servicesOPRs/saveTransferLocDraft', array_merge([
            'TLOCREQ_DOCNO' => $doc,
            'TLOCREQ_FRLOC' => self::FRLOC,
            'TLOCREQ_TOLOC' => self::TOLOC,
            'detail' => $detail,
        ], $overrides));
    }

    /** Case 1: the reported defect - two identical saves must leave ONE row. */
    public function test_two_identical_saves_keep_one_row_and_update_qty(): void
    {
        $doc = 'ZZTREQ-DOC-1';
        $line = [['TLOCREQ_ITMCD' => self::ITM, 'TLOCREQ_QTY' => 1, 'TLOCREQ_ISREP' => 0]];

        $this->postDraft($doc, $line)->assertStatus(200);
        $this->postDraft($doc, $line)->assertStatus(200);

        $rows = $this->rows($doc);
        $this->assertCount(1, $rows, 'Identical save appended a second row: ' . json_encode($rows));
        $this->assertSame(1, (int) $rows[0]['TLOCREQ_QTY']);

        // A later save of the same line must update qty, not append.
        $this->postDraft($doc, [['TLOCREQ_ITMCD' => self::ITM, 'TLOCREQ_QTY' => 7, 'TLOCREQ_ISREP' => 0]])
            ->assertStatus(200);

        $rows = $this->rows($doc);
        $this->assertCount(1, $rows, 'Qty update appended a row: ' . json_encode($rows));
        $this->assertSame(7, (int) $rows[0]['TLOCREQ_QTY'], 'Qty was not updated: ' . json_encode($rows));
    }

    /** Case 2: same item from a different source location stays TWO rows. */
    public function test_same_item_from_a_different_frloc_stays_two_rows(): void
    {
        $doc = 'ZZTREQ-DOC-2';
        $line = [['TLOCREQ_ITMCD' => self::ITM2, 'TLOCREQ_QTY' => 1, 'TLOCREQ_ISREP' => 0]];

        $this->postDraft($doc, $line)->assertStatus(200);
        $this->postDraft($doc, $line, ['TLOCREQ_FRLOC' => self::FRLOC2])->assertStatus(200);

        $rows = $this->rows($doc);
        $this->assertCount(2, $rows, 'Distinct FRLOC collapsed into one row: ' . json_encode($rows));
        $this->assertSame([self::FRLOC, self::FRLOC2], array_column($rows, 'TLOCREQ_FRLOC'));
    }

    /** Case 3: a reversal line (ISREP=1) must not be rejected by the unique key. */
    public function test_reversal_row_shares_docno_and_item_without_conflict(): void
    {
        $doc = 'ZZTREQ-DOC-3';

        $this->postDraft($doc, [[
            'TLOCREQ_ITMCD' => self::ITM,
            'TLOCREQ_QTY'   => 2,
            'TLOCREQ_ISREP' => 1,
        ]])->assertStatus(200);

        $rows = $this->rows($doc);
        $this->assertCount(2, $rows, 'Reversal row missing or rejected: ' . json_encode($rows));

        $normal = array_values(array_filter($rows, fn ($r) => (int) $r['TLOCREQ_ISREP'] === 0));
        $reversal = array_values(array_filter($rows, fn ($r) => (int) $r['TLOCREQ_ISREP'] === 1));
        $this->assertCount(1, $normal);
        $this->assertCount(1, $reversal);
        $this->assertSame(self::ITM, $normal[0]['TLOCREQ_ITMCD']);
        $this->assertSame(self::ITM, $reversal[0]['TLOCREQ_ITMCD']);
        // Reversal swaps FRLOC/TOLOC, exactly as before the fix.
        $this->assertSame(self::TOLOC, $reversal[0]['TLOCREQ_FRLOC']);
        $this->assertSame(self::FRLOC, $reversal[0]['TLOCREQ_TOLOC']);

        // Saving the same reversal line again must still leave two rows.
        $this->postDraft($doc, [[
            'TLOCREQ_ITMCD' => self::ITM,
            'TLOCREQ_QTY'   => 3,
            'TLOCREQ_ISREP' => 1,
        ]])->assertStatus(200);

        $rows = $this->rows($doc);
        $this->assertCount(2, $rows, 'Repeated reversal save changed the row count: ' . json_encode($rows));
        $reversal = array_values(array_filter($rows, fn ($r) => (int) $r['TLOCREQ_ISREP'] === 1));
        $this->assertSame(3, (int) $reversal[0]['TLOCREQ_QTY']);
    }

    /** DB guard: the unique index rejects a hand-written duplicate. */
    public function test_unique_index_rejects_a_duplicate_row(): void
    {
        $doc = 'ZZTREQ-DOC-4';
        $row = [
            'TLOCREQ_DOCNO' => $doc,
            'TLOCREQ_ITMCD' => self::ITM,
            'TLOCREQ_QTY'   => 1,
            'TLOCREQ_FRLOC' => self::FRLOC,
            'TLOCREQ_TOLOC' => self::TOLOC,
            'TLOCREQ_ISREP' => 0,
        ];

        DB::connection(self::CG)->table('T_LOC_REQ')->insert($row);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::connection(self::CG)->table('T_LOC_REQ')->insert($row);
    }
}
