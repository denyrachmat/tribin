<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_28f2a71c — Item Master delete/restore.
 *
 * (a) deleting an item that still has LIVE stock must return a real HTTP 406
 *     with a readable message, not a silent 200;
 * (b) a fully reversed document (all C_ITRN rows soft-deleted, sum != 0) must
 *     no longer block deletion forever;
 * (c) bulk delete must report per-code failures;
 * (d) searchAPITBL must expose trashed rows only when asked, and a new
 *     item/restoreItem endpoint must bring a deleted item back intact.
 *
 * Every fixture row this file writes is ZZDEL-prefixed and removed in
 * tearDown(); the default listing is counted before and after to prove no
 * other caller's row set changed.
 */
class ItemMasterDeleteRestoreTest extends TestCase
{
    private const CG = 'connect_jos_jatcv';
    private const BRANCH = '101';

    private const CODE_STOCK = 'ZZDEL-STOCK';   // live ledger, sum 11
    private const CODE_EMPTY = 'ZZDEL-EMPTY';   // no ledger at all
    private const CODE_REVERSED = 'ZZDEL-REVERSED'; // ledger rows all soft-deleted
    private const CODE_TRASHED = 'ZZDEL-TRASHED';   // pre-deleted master

    private const CODES = [self::CODE_STOCK, self::CODE_EMPTY, self::CODE_REVERSED, self::CODE_TRASHED];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        $this->user = User::where('active', 1)
            ->where('branch', self::BRANCH)
            ->firstOrFail();

        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs($this->user);

        $this->cleanup();
        $this->seedFixture();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $conn = DB::connection(self::CG);
        $conn->table('C_ITRN')->whereIn('CITRN_ITMCD', self::CODES)->delete();
        $conn->table('M_ITM')->whereIn('MITM_ITMCD', self::CODES)->delete();
    }

    private function master(string $code, array $overrides = []): void
    {
        DB::connection(self::CG)->table('M_ITM')->insert(array_merge([
            'MITM_ITMCD'   => $code,
            'MITM_BRANCH'  => self::BRANCH,
            'MITM_ITMNM'   => $code . ' TEST ITEM',
            'MITM_ITMTYPE' => 1,
            'MITM_STKUOM'  => 'BOTOL',
            'MITM_MODEL'   => 'ZZ-MODEL',
            'MITM_SPEC'    => 'ZZ-SPEC',
            'MITM_BRAND'   => 'ZZ-BRAND',
        ], $overrides));
    }

    private function ledger(string $code, float $qty, ?string $deletedAt = null): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD'  => 'WH1',
            'CITRN_DOCNO'  => 'ZZDEL-DOC-' . $code,
            'CITRN_ISSUDT' => date('Y-m-d H:i:s'),
            'CITRN_FORM'   => 'INC-ADJ',
            'CITRN_ITMCD'  => $code,
            'CITRN_ITMQT'  => $qty,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => $qty * 1000,
            'created_by'   => $this->user->nick_name,
            'deleted_at'   => $deletedAt,
        ]);
    }

    private function seedFixture(): void
    {
        $this->master(self::CODE_STOCK);
        $this->ledger(self::CODE_STOCK, 11);

        $this->master(self::CODE_EMPTY);

        // Sum is 7 but every row is soft-deleted: a reversed document.
        $this->master(self::CODE_REVERSED);
        $this->ledger(self::CODE_REVERSED, 7, date('Y-m-d H:i:s'));

        $this->master(self::CODE_TRASHED, ['deleted_at' => '2025-03-26 07:23:33']);
    }

    /** Rows the default (unflagged) listing returns for this branch. */
    private function defaultListingCount(): int
    {
        return DB::connection(self::CG)->table('M_ITM')
            ->where('MITM_BRANCH', self::BRANCH)
            ->whereNull('deleted_at')
            ->count();
    }

    private function listing(array $payload = [])
    {
        return $this->postJson('item/searchAPITBL', array_merge([
            'isITMCD'     => 1,
            'searchValue' => 'ZZDEL',
            'paginate' => [
                'page'        => 1,
                'rowsPerPage' => 100,
                'sortBy'      => 'MITM_ITMCD',
            ],
        ], $payload));
    }

    private function codesIn($response): array
    {
        $rows = $response->json('data') ?? [];

        return array_column($rows, 'MITM_ITMCD');
    }

    /** (a) live stock must block deletion with a real 406 and a readable message. */
    public function test_item_with_live_stock_is_refused_with_406(): void
    {
        $before = $this->defaultListingCount();

        $r = $this->getJson('item/deleteItem/' . self::CODE_STOCK);

        $this->assertSame(406, $r->getStatusCode(), 'Rejected delete did not send 406: ' . $r->getContent());
        $body = $r->json();
        $this->assertStringContainsString(self::CODE_STOCK, $body['msg'], 'Message must name the item code.');
        $this->assertStringContainsString('11', $body['msg'], 'Message must name the remaining qty.');
        $this->assertStringContainsString('BOTOL', $body['msg'], 'Message must name the UOM.');

        $this->assertSame($before, $this->defaultListingCount(), 'The item must still be there.');
        $this->assertContains(self::CODE_STOCK, $this->codesIn($this->listing()), 'Item vanished from the listing.');
    }

    /** (c) a fully reversed document must no longer block deletion. */
    public function test_item_whose_ledger_is_fully_soft_deleted_can_be_deleted(): void
    {
        $sum = DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_ITMCD', self::CODE_REVERSED)->sum('CITRN_ITMQT');
        $this->assertEquals(7, $sum, 'Fixture precondition: raw sum is non-zero.');

        $r = $this->getJson('item/deleteItem/' . self::CODE_REVERSED);

        $this->assertSame(200, $r->getStatusCode(), 'Reversed-ledger item was refused: ' . $r->getContent());
        $this->assertSame('Item Deleted !!', $r->json('msg'));
        $this->assertNotNull(
            DB::connection(self::CG)->table('M_ITM')
                ->where('MITM_ITMCD', self::CODE_REVERSED)->value('deleted_at'),
            'Item was not soft-deleted.'
        );
    }

    /** (b) delete -> hidden from default listing -> visible with flag -> restored intact. */
    public function test_delete_restore_round_trip(): void
    {
        $baseline = $this->defaultListingCount();
        $this->assertContains(self::CODE_EMPTY, $this->codesIn($this->listing()));

        $r = $this->getJson('item/deleteItem/' . self::CODE_EMPTY);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('Item Deleted !!', $r->json('msg'));

        // Hidden by default for every existing caller.
        $this->assertSame($baseline - 1, $this->defaultListingCount());
        $this->assertNotContains(self::CODE_EMPTY, $this->codesIn($this->listing()), 'Deleted row leaked into the default listing.');

        // Visible only when the new flag is set, with deleted_at carried.
        $withTrashed = $this->listing(['withTrashed' => 1]);
        $rows = collect($withTrashed->json('data'))->keyBy('MITM_ITMCD');
        $this->assertArrayHasKey(self::CODE_EMPTY, $rows->all(), 'Deleted row absent with withTrashed=1.');
        $this->assertNotNull($rows[self::CODE_EMPTY]['deleted_at'], 'deleted_at not returned.');
        $this->assertNull($rows[self::CODE_STOCK]['deleted_at'], 'Live row must carry a null deleted_at.');

        // Restore.
        $res = $this->postJson('item/restoreItem', ['id' => self::CODE_EMPTY]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(1, $res->json('restored'));

        $this->assertSame($baseline, $this->defaultListingCount(), 'Restored row did not return to the listing.');
        $row = collect($this->listing()->json('data'))->firstWhere('MITM_ITMCD', self::CODE_EMPTY);
        $this->assertNotNull($row, 'Restored item missing from the default listing.');
        $this->assertSame(self::CODE_EMPTY . ' TEST ITEM', $row['MITM_ITMNMREAL'], 'Restored row lost its name.');
        $this->assertSame('BOTOL', $row['MITM_STKUOM'], 'Restored row lost its UOM.');
        $this->assertSame('ZZ-SPEC', $row['MITM_SPEC'], 'Restored row lost its spec.');
    }

    /** restoreItem must refuse when there is nothing trashed to restore. */
    public function test_restore_unknown_item_is_refused(): void
    {
        $r = $this->postJson('item/restoreItem', ['id' => self::CODE_STOCK]);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertSame(0, $r->json('restored'));
        $this->assertStringContainsString('not deleted', $r->json('msg'));
    }

    /** (d) bulk delete with a mixed selection reports each failure with a reason. */
    public function test_bulk_delete_reports_per_code_failures(): void
    {
        $r = $this->postJson('item/bulkDeleteItem', [
            'ids' => [self::CODE_STOCK, self::CODE_EMPTY],
        ]);

        $this->assertSame(200, $r->getStatusCode());
        $body = $r->json();

        $this->assertFalse($body['status'], 'Partial success must not report status true.');
        $this->assertSame(1, $body['deleted']);
        $this->assertCount(1, $body['failed']);
        $this->assertSame(self::CODE_STOCK, $body['failed'][0]['code']);
        $this->assertStringContainsString(self::CODE_STOCK, $body['failed'][0]['msg']);
        $this->assertStringContainsString('11', $body['failed'][0]['msg']);
    }
}
