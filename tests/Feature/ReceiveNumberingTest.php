<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_e412d769 - the receipt document number generator read the newest
 * T_RCV_HEAD of the month with only `NOT LIKE 'STK%'`, so a stock-adjustment
 * head (ADJ-20261213-1510) won the ordering, explode('/')[0] cast to 0 and the
 * series restarted at 0001/JAT/RCV/XII/2026. Every later receipt then matched
 * the same head and updateOrCreate() kept replacing its details: 30 detail
 * rows, 28 soft-deleted, 447 qty of C_ITRN on one document.
 *
 * Two assertions: the counter ignores ADJ-* heads, and a save naming a code
 * that already reached stock is refused instead of overwriting its history.
 * Every write runs inside a transaction that is rolled back, so no fixture
 * survives the test.
 */
class ReceiveNumberingTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';

    private const MONTHS = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    private bool $began = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        date_default_timezone_set('Asia/Jakarta');

        DB::connection(self::CG)->beginTransaction();
        $this->began = true;

        $this->actingAs(
            User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail()
        );
    }

    protected function tearDown(): void
    {
        if ($this->began) {
            DB::connection(self::CG)->rollBack();
        }
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function code(int $seq): string
    {
        return substr('000' . $seq, -4) . '/JAT/RCV/'
            . self::MONTHS[date('n') - 1] . '/' . date('Y');
    }

    private function saveReceipt(array $overrides = [])
    {
        return $this->postJson('receive/saveAPI', array_merge([
            'TRCV_SUPCD' => 'ZZNUMTEST',
            'TRCV_ISSUDT' => date('Y-m-d'),
            'det' => [
                ['item_code' => 'ZZNUMTEST-ITM', 'quantity' => 1, 'unit_price' => 1],
            ],
        ], $overrides));
    }

    /** ADJ-* head newer than every receipt number, exactly the poisoning case. */
    private function seedAdjustmentHead(): void
    {
        DB::connection(self::CG)->table('T_RCV_HEAD')->insert([
            'TRCV_RCVCD' => 'ADJ-ZZNUMTEST-1510',
            'TRCV_BRANCH' => self::BRANCH,
            'TRCV_SUPCD' => '',
            'TRCV_ISSUDT' => date('Y-m-d'),
            'TRCV_DOCNO' => 'ADJ-ZZNUMTEST-1510',
            'created_by' => 'zzt',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function lastSeq(): int
    {
        $row = DB::connection(self::CG)->table('T_RCV_HEAD')
            ->whereYear('created_at', date('Y'))
            ->whereMonth('created_at', date('m'))
            ->whereRaw("TRCV_RCVCD REGEXP '^[0-9]{4}/'")
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(TRCV_RCVCD, '/', 1) AS UNSIGNED)) AS seq")
            ->first();

        return (int) ($row->seq ?? 0);
    }

    /** Two saves in a row get the next two numbers, even with an ADJ-* head newest. */
    public function test_adjustment_head_does_not_reset_the_counter(): void
    {
        $this->seedAdjustmentHead();
        $before = $this->lastSeq();

        $r1 = $this->saveReceipt();
        $this->assertSame(200, $r1->getStatusCode(), $r1->getContent());
        $r2 = $this->saveReceipt();
        $this->assertSame(200, $r2->getStatusCode(), $r2->getContent());

        $first = $r1->json('data.TRCV_RCVCD');
        $second = $r2->json('data.TRCV_RCVCD');

        $this->assertSame($this->code($before + 1), $first, $r1->getContent());
        $this->assertSame($this->code($before + 2), $second, $r2->getContent());
        $this->assertNotSame($first, $second);

        // Each save owns exactly one live detail, none soft-deleted: the reuse
        // that stacked 28 dead detail rows on one number must not happen.
        foreach ([$r1->json('data.id'), $r2->json('data.id')] as $headId) {
            $this->assertSame(1, DB::connection(self::CG)->table('T_RCV_DETAIL')
                ->where('id_header', $headId)->whereNull('deleted_at')->count());
            $this->assertSame(0, DB::connection(self::CG)->table('T_RCV_DETAIL')
                ->where('id_header', $headId)->whereNotNull('deleted_at')->count());
        }
    }

    /** A code that already reached stock may not be rewritten. */
    public function test_save_refuses_a_code_that_is_already_posted(): void
    {
        $r1 = $this->saveReceipt();
        $this->assertSame(200, $r1->getStatusCode(), $r1->getContent());
        $headId = $r1->json('data.id');
        $code = $r1->json('data.TRCV_RCVCD');

        DB::connection(self::CG)->table('T_RCV_HEAD')
            ->where('id', $headId)
            ->update(['TRCV_SUBMITTED_AT' => date('Y-m-d H:i:s')]);

        $r2 = $this->saveReceipt(['TRCV_RCVCD' => $code, 'TRCV_SUPCD' => 'OTHER']);

        $this->assertSame(406, $r2->getStatusCode(), $r2->getContent());
        $this->assertArrayHasKey('TRCV_RCVCD', $r2->json(), $r2->getContent());
        $this->assertSame('ZZNUMTEST', DB::connection(self::CG)->table('T_RCV_HEAD')
            ->where('id', $headId)->value('TRCV_SUPCD'), 'The posted head was rewritten.');
        $this->assertSame(1, DB::connection(self::CG)->table('T_RCV_DETAIL')
            ->where('id_header', $headId)->whereNull('deleted_at')->count());
    }
}
