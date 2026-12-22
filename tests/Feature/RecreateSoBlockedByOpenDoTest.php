<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_d5fc73e4 — Re-create (perpanjangan) SO must be refused while the base SO
 * still has a delivery order without an OUT-SHP / OUT-TRF-SO-CONF ledger.
 *
 * Both cases use synthetic fixtures (SIM-99-*) created in setUp and removed in
 * tearDown; nothing in staging data is touched.
 */
class RecreateSoBlockedByOpenDoTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const PATTERN = 'SIM-99-9%';
    private const BASE_SO = 'SIM-99-9001';
    private const DO = 'SIM-99-9001/1';
    private const CUST = 'CUST-0692';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', self::BRANCH)->firstOrFail());
        $this->wipe();
        $this->mkBaseSo();
        $this->mkDo();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    public function test_recreate_is_refused_and_names_the_unconfirmed_do(): void
    {
        $r = $this->postJson('receive-order/saveAPI', $this->payload());

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString(self::DO, (string) (json_decode($r->getContent())->message ?? ''),
            'The 422 message must name the DO that is not confirmed yet.');

        $db = DB::connection(self::CG);
        $this->assertSame(0, $db->table('T_SLOHEAD')
            ->where('TSLO_SLOCD', 'like', self::BASE_SO . '%')
            ->where('TSLO_SLOCD', '!=', self::BASE_SO)->count(),
            'A refused Re-create must not mint a renewal SO.');
    }

    public function test_recreate_passes_once_the_do_has_a_ledger(): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'created_at' => now(),
            'updated_at' => now(),
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD' => 'SIM-LOC',
            'CITRN_DOCNO' => self::DO,
            'CITRN_ISSUDT' => now()->toDateString(),
            'CITRN_FORM' => 'OUT-SHP',
            'CITRN_ITMCD' => 'SIM ITEM',
            'CITRN_ITMQT' => -1,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => -1000,
            'created_by' => 'SIM',
        ]);

        $r = $this->postJson('receive-order/saveAPI', $this->payload());

        $this->assertStringNotContainsString('belum dikonfirmasi', $r->getContent(),
            'A ledgers-complete family must not be stopped by the DO guard: ' . $r->getContent());
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        // Any suffix is fine: the base code itself contains a dash, so the
        // first renewal mints -002, not -001.
        $this->assertSame(1, DB::connection(self::CG)->table('T_SLOHEAD')
            ->where('TSLO_SLOCD', 'like', self::BASE_SO . '-%')->count(),
            'The renewal SO must be minted once the guard lets it through.');
    }

    private function payload(): array
    {
        return [
            'TSLO_SLOCD' => self::BASE_SO,
            'TSLO_CUSCD' => self::CUST,
            'TSLO_ATTN' => 'SIM ATTN',
            'TSLO_QUOCD' => 'SIM-QUO-99',
            'TSLO_POCD' => 'SIM-PO-99',
            'TSLO_ISSUDT' => now()->toDateString(),
            'TSLO_PLAN_DLVDT' => now()->addDay()->toDateString(),
            'TSLO_ADDRESS_NAME' => 'SIM ADDRESS',
            'TSLO_ADDRESS_DESCRIPTION' => 'SIM ADDRESS DESC',
            'TSLO_MAP_URL' => '',
            'TSLO_TYPE' => 1,
            'TSLO_SERVTRANS_COST' => 0,
            'TSLO_ISCON' => 0,
            'isRecreate' => true,
            'det' => [[
                'TSLODETA_ITMCD' => 'SIM ITEM',
                'TSLODETA_ITMQT' => 1,
                'TSLODETA_PRC' => 1000,
                'TSLODETA_USAGE_DESCRIPTION' => 'SIM USAGE',
                'TSLODETA_PERIOD_FR' => now()->toDateString(),
                'TSLODETA_PERIOD_TO' => now()->addMonth()->toDateString(),
            ]],
        ];
    }

    private function mkBaseSo(): void
    {
        DB::connection(self::CG)->table('T_SLOHEAD')->insert([
            'TSLO_SLOCD' => self::BASE_SO,
            'TSLO_BRANCH' => self::BRANCH,
            'TSLO_CUSCD' => self::CUST,
            'TSLO_LINE' => 9991,
            'TSLO_ATTN' => 'SIM ATTN',
            'TSLO_QUOCD' => 'SIM-QUO-99',
            'TSLO_POCD' => 'SIM-PO-98',
            'TSLO_POLINE' => 9991,
            'TSLO_ISSUDT' => now()->toDateString(),
            'TSLO_PLAN_DLVDT' => now()->toDateString(),
            'TSLO_ADDRESS_NAME' => 'SIM ADDRESS',
            'TSLO_ADDRESS_DESCRIPTION' => 'SIM ADDRESS DESC',
            'TSLO_TYPE' => 1,
            'created_by' => 'SIM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * t_726e0425 -- a renewal child confirmed through the carriedQty path
     * (DeliveryController::confirmOutgoing, moveQty <= 0) fills ITMCD_ACT but
     * writes no C_ITRN ledger. The guard must accept it: the Outgoing
     * Confirmation menu shows only lines with an empty ITMCD_ACT, so such a DO
     * can never be confirmed again.
     */
    public function test_recreate_passes_when_every_line_has_an_actual_item(): void
    {
        DB::connection(self::CG)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', self::DO)
            ->update(['TDLVORDDETA_ITMCD_ACT' => 'SIM ITEM ACT']);

        $r = $this->postJson('receive-order/saveAPI', $this->payload());

        $this->assertStringNotContainsString('belum dikonfirmasi', $r->getContent(),
            'ITMCD_ACT terisi tanpa ledger harus lolos guard: ' . $r->getContent());
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, DB::connection(self::CG)->table('T_SLOHEAD')
            ->where('TSLO_SLOCD', 'like', self::BASE_SO . '-%')->count(),
            'A complete-ITMCD_ACT family must let the renewal SO through.');
    }

    /**
     * t_726e0425 -- the guard must still block while one active line has an
     * empty ITMCD_ACT, with the same message as before.
     */
    public function test_recreate_still_blocks_on_a_line_without_actual_item(): void
    {
        DB::connection(self::CG)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', self::DO)
            ->update(['TDLVORDDETA_ITMCD_ACT' => '']);
        // second, already-confirmed line: one open line must be enough to block
        DB::connection(self::CG)->table('T_DLVORDDETA')->insert([
            'created_at' => now(),
            'updated_at' => now(),
            'created_by' => 'SIM',
            'TDLVORDDETA_DLVCD' => self::DO,
            'TDLVORDDETA_BRANCH' => self::BRANCH,
            'TDLVORDDETA_ITMCD' => 'SIM ITEM',
            'TDLVORDDETA_ITMQT' => 1,
            'TDLVORDDETA_PRC' => 1000,
            'TDLVORDDETA_SLOCD' => self::BASE_SO,
            'TDLVORDDETA_ITMCD_ACT' => 'SIM ITEM ACT',
        ]);

        $r = $this->postJson('receive-order/saveAPI', $this->payload());

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString(
            'masih punya DO belum dikonfirmasi: ' . self::DO,
            (string) (json_decode($r->getContent())->message ?? ''));
    }

    private function mkDo(): void
    {
        $db = DB::connection(self::CG);
        $db->table('T_DLVORDHEAD')->insert([
            'TDLVORD_DLVCD' => self::DO,
            'TDLVORD_BRANCH' => self::BRANCH,
            'TDLVORD_CUSCD' => self::CUST,
            'TDLVORD_LINE' => 9991,
            'TDLVORD_ISSUDT' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
            'TDLVOR_ISSPLITSJ' => 1,
            'TDLVORD_TYPE' => 1,
        ]);
        $db->table('T_DLVORDDETA')->insert([
            'created_at' => now(),
            'updated_at' => now(),
            'created_by' => 'SIM',
            'TDLVORDDETA_DLVCD' => self::DO,
            'TDLVORDDETA_BRANCH' => self::BRANCH,
            'TDLVORDDETA_ITMCD' => 'SIM ITEM',
            'TDLVORDDETA_ITMQT' => 1,
            'TDLVORDDETA_PRC' => 1000,
            'TDLVORDDETA_SLOCD' => self::BASE_SO,
        ]);
    }

    private function wipe(): void
    {
        $db = DB::connection(self::CG);
        $db->table('C_ITRN')->where('CITRN_DOCNO', 'like', self::PATTERN)->delete();
        $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::PATTERN)->delete();
        $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::PATTERN)->delete();
        $db->table('T_SLODETA')->where('TSLODETA_SLOCD', 'like', self::PATTERN)->delete();
        $db->table('T_SLOHEAD')->where('TSLO_SLOCD', 'like', self::PATTERN)->delete();
    }
}
