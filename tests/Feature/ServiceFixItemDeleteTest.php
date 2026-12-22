<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_3f97dfba - Service Order Confirm: an item may be deleted from the eye
 * dialog (status 2, Waiting Fix) only while its part request has not been
 * fulfilled. Deleting must also cancel the T_LOC_REQ rows for that
 * docno+item, including the reversal row (TLOCREQ_ISREP = 1).
 *
 * Fixtures use the ZZFIX prefix and are removed in setUp/tearDown.
 */
class ServiceFixItemDeleteTest extends TestCase
{
    private const CG = 'connect_jos_service';
    private const DOC = 'ZZFIX-DOC-1';
    private const DOCLINE = 'ZZFIX-DOC-1-1';
    private const ITM = 'ZZFIX-ITM-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->firstOrFail());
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
        $db = DB::connection(self::CG);
        $db->table('T_LOC_REQ')->where('TLOCREQ_DOCNO', 'like', 'ZZFIX%')->delete();
        $db->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZFIX%')->delete();
        $head = $db->table('T_SRV_HEAD')->where('SRVH_DOCNO', self::DOC)->pluck('id')->all();
        if ($head) {
            $det = $db->table('T_SRV_DET')->whereIn('TSRVH_ID', $head)->pluck('id')->all();
            if ($det) {
                $db->table('T_SRV_FIXDET')->whereIn('TSRVD_ID', $det)->delete();
                $db->table('T_SRV_DET')->whereIn('id', $det)->delete();
            }
            $db->table('T_SRV_HEAD')->whereIn('id', $head)->delete();
        }
    }

    public function seedFixture(): void
    {
        $db = DB::connection(self::CG);
        $headId = $db->table('T_SRV_HEAD')->insertGetId([
            'SRVH_DOCNO' => self::DOC,
            'SRVH_CUSCD' => 'ZZFIX-CUS',
            'SRVH_BRANCH' => '101',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $detId = $db->table('T_SRV_DET')->insertGetId([
            'TSRVH_ID' => $headId,
            'TSRVD_LINE' => 1,
            'TSRVD_FLGSTS' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $db->table('T_SRV_FIXDET')->insert([
            'TSRVD_ID' => $detId,
            'TSRVF_ITMCD' => self::ITM,
            'TSRVF_QTY' => 1,
            'TSRVF_PRC' => 1000,
            'TSRVF_ISCONF' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function fixId(): int
    {
        return (int) DB::connection(self::CG)->table('T_SRV_FIXDET')
            ->where('TSRVF_ITMCD', self::ITM)->value('id');
    }

    private function req(array $extra = []): void
    {
        DB::connection(self::CG)->table('T_LOC_REQ')->insert(array_merge([
            'TLOCREQ_DOCNO' => self::DOCLINE,
            'TLOCREQ_ITMCD' => self::ITM,
            'TLOCREQ_QTY' => 1,
            'TLOCREQ_FRLOC' => 'WH1',
            'TLOCREQ_TOLOC' => 'WH-SRV',
            'TLOCREQ_ISREP' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $extra));
    }

    public function test_pending_request_is_deleted_together_with_the_item(): void
    {
        $this->req();
        $this->req(['TLOCREQ_ISREP' => 1, 'TLOCREQ_FRLOC' => 'WH-SRV', 'TLOCREQ_TOLOC' => 'WH1']);

        $r = $this->delete('servicesOPRs/deleteFixItem/' . base64_encode($this->fixId()));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $db = DB::connection(self::CG);
        $this->assertSame(0, $db->table('T_LOC_REQ')->where('TLOCREQ_DOCNO', self::DOCLINE)->count(),
            'Deleting the item must cancel its part request rows, including the reversal row.');
        $this->assertSame(0, $db->table('T_SRV_FIXDET')->where('TSRVF_ITMCD', self::ITM)->whereNull('deleted_at')->count());
    }

    public function test_no_request_still_deletes_the_item(): void
    {
        $r = $this->delete('servicesOPRs/deleteFixItem/' . base64_encode($this->fixId()));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(0, DB::connection(self::CG)->table('T_SRV_FIXDET')
            ->where('TSRVF_ITMCD', self::ITM)->whereNull('deleted_at')->count());
    }

    public function test_approved_request_blocks_the_delete(): void
    {
        $this->req(['TLOCREQ_APPRVDT' => now(), 'TLOCREQ_APPRVBY' => 'ZZFIX-APR']);

        $r = $this->delete('servicesOPRs/deleteFixItem/' . base64_encode($this->fixId()));

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString('approved', $r->getContent());
        $db = DB::connection(self::CG);
        $this->assertSame(1, $db->table('T_LOC_REQ')->where('TLOCREQ_DOCNO', self::DOCLINE)->count(),
            'A rejected delete must not touch the approved request.');
        $this->assertSame(1, $db->table('T_SRV_FIXDET')->where('TSRVF_ITMCD', self::ITM)->whereNull('deleted_at')->count());
    }

    public function test_moved_stock_blocks_the_delete(): void
    {
        $this->req();
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_DOCNO' => self::DOCLINE,
            'CITRN_ITMCD' => self::ITM,
            'CITRN_LOCCD' => 'WH-SRV',
            'CITRN_ITMQT' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $r = $this->delete('servicesOPRs/deleteFixItem/' . base64_encode($this->fixId()));

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString('transferred', $r->getContent());
        $db = DB::connection(self::CG);
        $this->assertSame(1, $db->table('T_LOC_REQ')->where('TLOCREQ_DOCNO', self::DOCLINE)->count());
        $this->assertSame(1, $db->table('T_SRV_FIXDET')->where('TSRVF_ITMCD', self::ITM)->whereNull('deleted_at')->count());
    }
}
