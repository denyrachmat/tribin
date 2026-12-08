<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cancelling a confirmation must ask which SO/SJ, not clear the whole family.
 * Seeds a throwaway family, cancels one picked document, and asserts the
 * siblings keep their REC_NO and serial numbers.
 */
class DeliveryFamilyCancelScopeTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const P = 'ZZ-CAN-TEST';
    private const C1 = 'ZZ-CAN-TEST/1';
    private const C2 = 'ZZ-CAN-TEST/2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->cleanup();

        $conn = DB::connection(self::CG);
        foreach ([self::P => 'A-9990001', self::C1 => 'A-9990002', self::C2 => 'A-9990003'] as $doc => $rec) {
            $conn->table('T_DLVORDHEAD')->insert([
                'TDLVORD_DLVCD' => $doc,
                'TDLVORD_BRANCH' => self::BRANCH,
                'TDLVORD_CUSCD' => 'ZZTEST',
                'TDLVORD_LINE' => 1,
                'TDLVORD_ISSUDT' => '2026-12-03',
                'TDLVORD_TYPE' => 1,
                'TDLVORD_REC_NO' => $rec,
                'TDLVORD_INVCD' => 'ZZ/INV/' . substr($doc, -1),
            ]);
            $conn->table('T_DLVORDDETA')->insert([
                'created_by' => 'system',
                'TDLVORDDETA_DLVCD' => $doc,
                'TDLVORDDETA_BRANCH' => self::BRANCH,
                'TDLVORDDETA_ITMCD' => 'ZZ-ITEM',
                'TDLVORDDETA_ITMQT' => 1,
                'TDLVORDDETA_PRC' => 1,
                'TDLVORDDETA_SLOCD' => 'ZZ-SLOC',
                'TDLVORDDETA_ITMCD_ACT' => 'SN-' . substr($doc, -1),
            ]);
        }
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
        $conn->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::P . '%')->delete();
        $conn->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::P . '%')->delete();
    }

    private function state(): array
    {
        $conn = DB::connection(self::CG);

        return [
            'rec' => $conn->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::P . '%')
                ->orderBy('TDLVORD_DLVCD')->pluck('TDLVORD_REC_NO', 'TDLVORD_DLVCD')->all(),
            'sn' => $conn->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::P . '%')
                ->orderBy('TDLVORDDETA_DLVCD')->pluck('TDLVORDDETA_ITMCD_ACT', 'TDLVORDDETA_DLVCD')->all(),
        ];
    }

    private function acting(): self
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', self::BRANCH)->firstOrFail());

        return $this;
    }

    public function test_cancelling_one_document_leaves_siblings_confirmed(): void
    {
        $r = $this->acting()->deleteJson('invoices/' . base64_encode(self::P), ['docs' => [self::C1]]);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame([self::C1], $r->json('canceled'));

        $s = $this->state();
        $this->assertSame('', $s['rec'][self::C1], 'Picked document must lose its receipt.');
        $this->assertSame('A-9990001', $s['rec'][self::P], 'Parent must stay confirmed.');
        $this->assertSame('A-9990003', $s['rec'][self::C2], 'Sibling must stay confirmed.');
        $this->assertSame('', $s['sn'][self::C1], 'Picked document must lose its serial.');
        $this->assertSame('SN-2', $s['sn'][self::C2], 'Sibling serial must survive.');
    }

    public function test_no_docs_keeps_whole_family_behaviour(): void
    {
        $r = $this->acting()->deleteJson('invoices/' . base64_encode(self::P));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        $s = $this->state();
        $this->assertSame(['', '', ''], array_values($s['rec']), 'Whole family cleared without a pick.');
    }

    public function test_unconfirmed_pick_is_refused(): void
    {
        DB::connection(self::CG)->table('T_DLVORDHEAD')
            ->where('TDLVORD_DLVCD', self::C2)->update(['TDLVORD_REC_NO' => null]);

        $r = $this->acting()->deleteJson('invoices/' . base64_encode(self::P), ['docs' => [self::C2]]);

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString(self::C2, $r->json('message'));
        $this->assertSame('A-9990002', $this->state()['rec'][self::C1], 'Nothing may change.');
    }

    public function test_foreign_pick_is_refused(): void
    {
        $r = $this->acting()->deleteJson('invoices/' . base64_encode(self::P), ['docs' => ['ZZ-NOT-MINE/9']]);

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('ZZ-NOT-MINE/9', $r->json('message'));
    }

    public function test_cancel_docs_lists_the_family(): void
    {
        $r = $this->acting()->getJson('invoices/cancel-docs/' . base64_encode(self::P));

        $this->assertSame(200, $r->getStatusCode());
        $rows = collect($r->json('data'))->keyBy('TDLVORD_DLVCD');

        $this->assertCount(3, $rows);
        $this->assertTrue($rows[self::C1]['can_cancel']);
        $this->assertStringContainsString('A-9990002', $rows[self::C1]['reason']);
    }
}
