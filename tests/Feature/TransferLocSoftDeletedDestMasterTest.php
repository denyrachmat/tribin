<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_ec145ccb - a cross-CG transfer used to 500 when the DESTINATION company
 * already held the item master as a SOFT-DELETED row.
 *
 * transferLoc() looked the destination master up through M_ITM's SoftDeletes
 * scope (so a trashed row was invisible), then inserted a fresh row - which the
 * plain unique index m_itm_mitm_itmcd_mitm_branch_unique rejects with 1062,
 * because that index knows nothing about deleted_at.
 *
 * The reproducer seeds exactly that shape on staging and drives the real route.
 * Every fixture row this file writes is removed in tearDown(); the codes are
 * prefixed ZZTLOC so they can never collide with real data.
 */
class TransferLocSoftDeletedDestMasterTest extends TestCase
{
    private const CG_FROM = 'connect_jos_service';
    private const CG_TO = 'connect_jos_jatcv';
    private const BRANCH = '101';
    private const LOC = 'WH1';

    /** Trashed destination master - the reported failure. */
    private const CODE_TRASHED = 'ZZTLOC-TRASHED';
    /** No destination master row at all - must still be created. */
    private const CODE_ABSENT = 'ZZTLOC-ABSENT';
    /** Destination master alive - must be left alone. */
    private const CODE_ALIVE = 'ZZTLOC-ALIVE';

    private const CODES = [self::CODE_TRASHED, self::CODE_ABSENT, self::CODE_ALIVE];

    private string $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG_FROM);

        $this->user = User::where('active', 1)->value('nick_name');
        $this->assertNotEmpty($this->user, 'No active user to act as.');

        $this->cleanup();
        $this->seedFixture();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    /** Remove every row this test could have written, live or trashed. */
    private function cleanup(): void
    {
        foreach ([self::CG_FROM, self::CG_TO] as $cg) {
            DB::connection($cg)->table('C_ITRN')->whereIn('CITRN_ITMCD', self::CODES)->delete();
            DB::connection($cg)->table('M_ITM')->whereIn('MITM_ITMCD', self::CODES)->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_DOCNO', 'like', 'ZZTLOC%')->delete();
        }
    }

    private function seedFixture(): void
    {
        foreach (self::CODES as $code) {
            DB::connection(self::CG_FROM)->table('M_ITM')->insert([
                'MITM_ITMCD'  => $code,
                'MITM_BRANCH' => self::BRANCH,
                'MITM_ITMNM'  => $code . ' TEST ITEM',
                'MITM_ITMTYPE' => 1,
                'MITM_STKUOM' => 'BOTOL',
                'MITM_MODEL'  => '-',
            ]);
            DB::connection(self::CG_FROM)->table('C_ITRN')->insert([
                'CITRN_BRANCH' => self::BRANCH,
                'CITRN_LOCCD'  => self::LOC,
                'CITRN_DOCNO'  => 'ZZTLOC-SRC-' . $code,
                'CITRN_ISSUDT' => date('Y-m-d H:i:s'),
                'CITRN_FORM'   => 'INC-ADJ',
                'CITRN_ITMCD'  => $code,
                'CITRN_ITMQT'  => 4,
                'CITRN_PRCPER' => 1000,
                'CITRN_PRCAMT' => 4000,
                'created_by'   => $this->user,
                'id_reff'      => 'ZZBC-' . $code,
            ]);
        }

        // Destination company: one soft-deleted master, one trashed. This is the
        // shape prod holds (SP-00003/101 deleted 2025-03-26) and what used to 500.
        DB::connection(self::CG_TO)->table('M_ITM')->insert([
            'MITM_ITMCD'  => self::CODE_TRASHED,
            'MITM_BRANCH' => self::BRANCH,
            'MITM_ITMNM'  => self::CODE_TRASHED . ' OLD NAME',
            'MITM_ITMTYPE' => 2,
            'MITM_STKUOM' => 'UNIT',
            'MITM_MODEL'  => '-',
            'deleted_at'  => '2025-03-26 07:23:33',
        ]);
        DB::connection(self::CG_TO)->table('M_ITM')->insert([
            'MITM_ITMCD'  => self::CODE_ALIVE,
            'MITM_BRANCH' => self::BRANCH,
            'MITM_ITMNM'  => self::CODE_ALIVE . ' TEST ITEM',
            'MITM_ITMTYPE' => 1,
            'MITM_STKUOM' => 'BOTOL',
            'MITM_MODEL'  => '-',
        ]);
    }

    private function payload(string $code, string $doc, array $overrides = []): array
    {
        return array_merge([
            'DOC'     => $doc,
            'TRFTYPE' => 'cg',
            'CGFROM'  => self::CG_FROM,
            'CGTO'    => self::CG_TO,
            'LOCFROM' => self::LOC,
            'LOCTO'   => self::LOC,
            'ITMCD'   => [[
                'MITM_ITMCD'   => $code,
                'MITM_BRANCH'  => self::BRANCH,
                'MITM_ITMCAT'  => null,
                'MITM_ITMTYPE' => 1,
                'MITM_STKUOM'  => 'BOTOL',
                'QTY'          => 2,
                'LATEST_PRC'   => 1000,
                'BARCODES'     => [['barcode' => 'ZZBC-' . $code, 'qty' => 2]],
            ]],
        ], $overrides);
    }

    private function postTransfer(array $payload)
    {
        $this->actingAs(User::where('nick_name', $this->user)->firstOrFail());

        return $this->post('inventory/transferLoc', $payload);
    }

    private function destMasterRows(string $code): array
    {
        return DB::connection(self::CG_TO)->table('M_ITM')
            ->where('MITM_ITMCD', $code)
            ->where('MITM_BRANCH', self::BRANCH)
            ->get()
            ->all();
    }

    /**
     * The reported failure: a trashed destination master must be restored, not
     * duplicated, and a second transfer for the same item must stay idempotent
     * on the master table.
     */
    public function test_trashed_destination_master_is_restored_and_the_transfer_succeeds(): void
    {
        $response = $this->postTransfer($this->payload(self::CODE_TRASHED, 'ZZTLOC-DOC-1'));

        $this->assertSame(200, $response->getStatusCode(), 'Transfer failed: ' . $response->getContent());

        $masters = $this->destMasterRows(self::CODE_TRASHED);
        $this->assertCount(1, $masters, 'Destination master row was duplicated.');
        $this->assertNull($masters[0]->deleted_at, 'Destination master row was not restored.');

        $this->assertSame(1, DB::connection(self::CG_TO)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZTLOC-DOC-1')->count(), 'Receive ledger rows written more than once.');
        $this->assertSame(1, DB::connection(self::CG_FROM)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZTLOC-DOC-1')->count(), 'Issue ledger rows written more than once.');
        $this->assertSame(1, DB::connection(self::CG_TO)->table('T_RCV_BC_DETAIL')
            ->where('TRCVBC_DOCNO', 'ZZTLOC-DOC-1')->count(), 'Barcode registry row missing or duplicated.');

        // A second identical transfer must not mint a second master row either.
        $second = $this->postTransfer($this->payload(self::CODE_TRASHED, 'ZZTLOC-DOC-2'));
        $this->assertSame(200, $second->getStatusCode(), 'Second transfer failed: ' . $second->getContent());
        $this->assertCount(1, $this->destMasterRows(self::CODE_TRASHED), 'Second transfer duplicated the master row.');
    }

    public function test_item_genuinely_absent_in_destination_still_gets_a_master_row(): void
    {
        $response = $this->postTransfer($this->payload(self::CODE_ABSENT, 'ZZTLOC-DOC-3'));

        $this->assertSame(200, $response->getStatusCode(), 'Transfer failed: ' . $response->getContent());
        $this->assertCount(1, $this->destMasterRows(self::CODE_ABSENT), 'Missing destination master was not created.');
    }

    public function test_live_destination_master_is_untouched(): void
    {
        $response = $this->postTransfer($this->payload(self::CODE_ALIVE, 'ZZTLOC-DOC-4'));

        $this->assertSame(200, $response->getStatusCode(), 'Transfer failed: ' . $response->getContent());
        $masters = $this->destMasterRows(self::CODE_ALIVE);
        $this->assertCount(1, $masters, 'Live destination master was duplicated.');
        $this->assertSame(self::CODE_ALIVE . ' TEST ITEM', $masters[0]->MITM_ITMNM, 'Live destination master was rewritten.');
    }

    /** Regression: same-CG (loc) transfers are unchanged. */
    public function test_same_cg_loc_transfer_is_unchanged(): void
    {
        $payload = $this->payload(self::CODE_ALIVE, 'ZZTLOC-DOC-6', [
            'TRFTYPE' => 'loc',
            'CGTO'    => self::CG_FROM,
            'LOCTO'   => 'WH2',
        ]);
        // No barcode requirement on a plain loc move; drop the BARCODES hint so
        // the historic "draw from any barcoded batch" path is used.
        unset($payload['ITMCD'][0]['BARCODES']);

        $response = $this->postTransfer($payload);

        $this->assertSame(200, $response->getStatusCode(), 'Loc transfer failed: ' . $response->getContent());
        $this->assertSame(1, DB::connection(self::CG_FROM)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZTLOC-DOC-6')->where('CITRN_FORM', 'OUT-TRF-LOC')->count(),
            'Loc transfer did not write exactly one issue row.');
        $this->assertSame(1, DB::connection(self::CG_FROM)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZTLOC-DOC-6')->where('CITRN_FORM', 'INC-TRF-LOC')->count(),
            'Loc transfer did not write exactly one receive row.');
        // A same-CG move must never mint a new master or registry row.
        $this->assertCount(1, $this->destMasterRows(self::CODE_ALIVE), 'Loc transfer touched the item master.');
        $this->assertSame(0, DB::connection(self::CG_FROM)->table('T_RCV_BC_DETAIL')
            ->where('TRCVBC_DOCNO', 'ZZTLOC-DOC-6')->count(), 'Loc transfer minted a barcode.');
    }

    /** Regression: the conflicting-barcode 409 gate is unchanged. */
    public function test_barcode_already_in_destination_still_returns_409(): void
    {
        DB::connection(self::CG_TO)->table('T_RCV_BC_DETAIL')->insert([
            'TRCVBC_BCCD'  => 'ZZBC-' . self::CODE_ALIVE,
            'TRCVBC_DOCNO' => 'ZZTLOC-EXISTING',
            'TRCVBC_BCQT'  => 1,
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->postTransfer($this->payload(self::CODE_ALIVE, 'ZZTLOC-DOC-5'))->assertStatus(409);
        $this->assertSame(0, DB::connection(self::CG_TO)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZTLOC-DOC-5')->count(), 'A refused transfer still wrote ledger rows.');
    }
}
