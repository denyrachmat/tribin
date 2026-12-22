<?php

namespace Tests\Feature;

use App\Http\Controllers\InventoryController;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_bab7e583 - approveStockTake() used to read T_RCV_HEAD.status BEFORE opening
 * its transaction, so two Approve requests both saw PENDING_APPROVAL and both
 * wrote ADJ-INC/ADJ-OUT rows (double ledger, wrong stock). The header is now
 * read inside the transaction with lockForUpdate() and the status re-checked
 * there, so the second caller loses and writes nothing.
 *
 * The test drives the trait twice in a row on one fixture: exactly one set of
 * ADJ rows must exist for the test docno and the second call must answer
 * "already posted". Fixtures are ZZSTKRACE rows removed in setUp/tearDown.
 */
class StockTakeApproveLockTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const LOC = 'WH1';
    private const ITEM = 'ZZSTKRACE-ITM-1';
    private const DOC = 'STK-ZZSTKRACE-1';
    private const SEEDDOC = 'ZZSTKRACE-SEED';

    private function connections(): array
    {
        return ['connect_jos_jatpt', 'connect_jos_jatcv', 'connect_jos_retail', 'connect_jos_service'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        date_default_timezone_set('Asia/Jakarta');
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach ($this->connections() as $cg) {
            DB::connection($cg)->table('C_ITRN')
                ->whereIn('CITRN_DOCNO', [self::DOC, self::SEEDDOC])->delete();
            DB::connection($cg)->table('T_STK_STAGE')
                ->where('STK_DOCNO', self::DOC)->delete();
            DB::connection($cg)->table('approval_histories')
                ->where('code', self::DOC)->delete();
            DB::connection($cg)->table('T_RCV_HEAD')
                ->where('TRCV_DOCNO', self::DOC)->delete();
        }
    }

    /** One pending batch: counted target 5 against 10 in the ledger -> one ADJ-OUT of 5. */
    public function seedBatch(): void
    {
        $headId = DB::connection(self::CG)->table('T_RCV_HEAD')->insertGetId([
            'TRCV_RCVCD' => self::DOC,
            'TRCV_BRANCH' => self::BRANCH,
            'TRCV_SUPCD' => 'ZZSUP',
            'TRCV_ISSUDT' => date('Y-m-d'),
            'TRCV_DOCNO' => self::DOC,
            'TRCV_STK_STATUS' => 'PENDING_APPROVAL',
            'created_by' => 'zzstkrace',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        DB::connection(self::CG)->table('T_STK_STAGE')->insert([
            'STK_DOCNO' => self::DOC,
            'STK_HEADID' => $headId,
            'STK_ITMCD' => self::ITEM,
            'STK_ITMNM' => 'ZZ STOCK TAKE RACE',
            'STK_LOC' => self::LOC,
            'STK_TARGET' => 5,
            'STK_MODE' => 'COUNT',
            'STK_PRC_BUY' => 1000,
            'STK_UOM' => 'PCS',
            'STK_BRANCH' => self::BRANCH,
            'STK_STATE' => 0,
            'created_by' => 'zzstkrace',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD' => self::LOC,
            'CITRN_DOCNO' => self::SEEDDOC,
            'CITRN_ISSUDT' => '2026-01-01',
            'CITRN_FORM' => 'INC-SHP',
            'CITRN_ITMCD' => self::ITEM,
            'CITRN_ITMQT' => 10,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => 10000,
            'created_by' => 'zzstkrace',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function adjRows(): array
    {
        return DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_DOCNO', self::DOC)
            ->whereIn('CITRN_FORM', ['ADJ-OUT', 'ADJ-INC'])
            ->get(['id', 'CITRN_FORM', 'CITRN_ITMQT', 'CITRN_ITMCD'])
            ->all();
    }

    private function headStatus(): ?string
    {
        return DB::connection(self::CG)->table('T_RCV_HEAD')
            ->where('TRCV_DOCNO', self::DOC)->value('TRCV_STK_STATUS');
    }

    private function approver()
    {
        return User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail();
    }

    /** AC 1 + 2: two approvals in a row -> one set of ADJ rows, second says already posted. */
    public function test_second_approve_posts_nothing(): void
    {
        $this->seedBatch();
        $this->actingAs($this->approver());

        $ctl = new InventoryController();

        [$ok1, $msg1] = $ctl->approveStockTake(self::DOC, self::CG, self::BRANCH);
        $this->assertTrue($ok1, 'First approve failed: ' . $msg1);
        $this->assertStringContainsString('approved', $msg1);
        $this->assertSame('POSTED', $this->headStatus(), 'Header must be POSTED after the first approve.');

        $rowsAfterFirst = $this->adjRows();
        $this->assertCount(1, $rowsAfterFirst, 'Expected exactly one ADJ row: ' . json_encode($rowsAfterFirst));
        $this->assertSame('ADJ-OUT', $rowsAfterFirst[0]->CITRN_FORM);
        $this->assertSame(-5.0, (float) $rowsAfterFirst[0]->CITRN_ITMQT);

        [$ok2, $msg2] = $ctl->approveStockTake(self::DOC, self::CG, self::BRANCH);
        $this->assertTrue($ok2, 'Second approve must be a no-op success, not an error: ' . $msg2);
        $this->assertStringContainsString('already posted', $msg2);

        // The ledger must NOT have grown: this is the whole point of the card.
        $rowsAfterSecond = $this->adjRows();
        $this->assertCount(
            1,
            $rowsAfterSecond,
            'Second approve wrote ADJ rows again: ' . json_encode($rowsAfterSecond)
        );
        $this->assertSame(-5.0, (float) DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_DOCNO', self::DOC)
            ->whereIn('CITRN_FORM', ['ADJ-OUT', 'ADJ-INC'])
            ->sum('CITRN_ITMQT'), 'Stock must move exactly once.');
    }

    /**
     * AC 1: the header read that gates posting must be a locking read taken
     * inside an open transaction. A query listener records the transaction
     * level at which the T_RCV_HEAD select for this docno ran, so dropping
     * lockForUpdate() or moving the read outside DB::transaction() fails here.
     */
    public function test_header_is_locked_inside_the_transaction(): void
    {
        $this->seedBatch();
        $this->actingAs($this->approver());

        $level = null;
        $sql = null;
        DB::connection(self::CG)->listen(function ($q) use (&$level, &$sql) {
            if ($level === null
                && str_contains($q->sql, 'T_RCV_HEAD')
                && in_array(self::DOC, $q->bindings, true)) {
                $level = $q->connection->transactionLevel();
                $sql = $q->sql;
            }
        });

        [$ok, $msg] = (new InventoryController())->approveStockTake(self::DOC, self::CG, self::BRANCH);
        $this->assertTrue($ok, 'Approve failed: ' . $msg);

        $this->assertNotNull($sql, 'The header was never read for ' . self::DOC . '.');
        $this->assertStringContainsStringIgnoringCase('for update', $sql, 'Header read is not a locking read: ' . $sql);
        $this->assertGreaterThanOrEqual(1, $level, 'Header read outside the transaction (level ' . var_export($level, true) . ').');
    }

    /** The lock is on the header row: a batch that is not PENDING must not be posted at all. */
    public function test_non_pending_batch_is_refused_without_posting(): void
    {
        $this->seedBatch();
        DB::connection(self::CG)->table('T_RCV_HEAD')
            ->where('TRCV_DOCNO', self::DOC)->update(['TRCV_STK_STATUS' => 'REJECTED']);
        $this->actingAs($this->approver());

        [$ok, $msg] = (new InventoryController())->approveStockTake(self::DOC, self::CG, self::BRANCH);

        $this->assertFalse($ok);
        $this->assertStringContainsString('REJECTED', $msg);
        $this->assertCount(0, $this->adjRows(), 'A refused batch must not touch the ledger.');
    }
}
