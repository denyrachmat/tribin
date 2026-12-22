<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * confirmOutgoing must reject a line that carries no unit (ITMCD_ACT).
 *
 * The SPA already refuses it (onCheckItem.vue:315-322), but delivery/confirm is
 * a plain POST: anyone can skip the page. This pins the server-side door shut,
 * before any stock row or kwitansi number is written.
 *
 * Fixtures are synthetic (SIM-...) and removed in tearDown.
 */
class ConfirmOutgoingUnitGuardTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    private const PATTERN = 'SIM-99-%';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', '101')->firstOrFail());
        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    public function test_empty_unit_is_rejected_and_nothing_is_written(): void
    {
        $this->mk('SIM-99-0001/1', 'SIM GENSET 250 KVA', 3, '');

        $r = $this->postJson('delivery/confirm', [
            'id' => 'SIM-99-0001',
            'data' => [[
                'TDLVORDDETA_DLVCD' => 'SIM-99-0001/1',
                'TDLVORDDETA_ITMCD' => 'SIM GENSET 250 KVA',
                'TDLVORDDETA_ITMQT' => 1,
                'TDLVORDDETA_PRC' => 1000,
                'TDLVORDDETA_ITMCD_ACT' => '',
                'MITM_ITMNMREAL' => 'SIM GENSET 250 KVA',
            ]],
            'acc' => [],
        ]);

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString('SIM GENSET 250 KVA', $r->getContent(),
            'The message must name the item the user has to fix.');

        $db = DB::connection(self::CG);
        $this->assertSame(0, $db->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', 'SIM-99-0001/1')
            ->whereNotNull('TDLVORDDETA_ITMCD_ACT')->where('TDLVORDDETA_ITMCD_ACT', '!=', '')->count(),
            'A rejected confirm must not close the line.');
    }

    public function test_filled_unit_gets_past_the_guard(): void
    {
        $this->mk('SIM-99-0002/1', 'SIM GENSET 250 KVA', 3, 'GN-SIM-001');

        $r = $this->postJson('delivery/confirm', [
            'id' => 'SIM-99-0002',
            'data' => [[
                'TDLVORDDETA_DLVCD' => 'SIM-99-0002/1',
                'TDLVORDDETA_ITMCD' => 'SIM GENSET 250 KVA',
                'TDLVORDDETA_ITMQT' => 1,
                'TDLVORDDETA_PRC' => 1000,
                'TDLVORDDETA_ITMCD_ACT' => 'GN-SIM-001',
                'MITM_ITMNMREAL' => 'SIM GENSET 250 KVA',
            ]],
            'acc' => [],
        ]);

        // A filled unit must reach the stock check; it may still fail there
        // (no stock in the fixture), but never on the unit guard.
        $this->assertStringNotContainsString('belum diisi', $r->getContent(),
            'A filled unit must not be stopped by the unit guard: ' . $r->getContent());
    }

    private function mk(string $dlvcd, string $itmcd, float $qty, string $unit): void
    {
        $db = DB::connection(self::CG);
        $db->table('T_DLVORDHEAD')->insert([
            'TDLVORD_DLVCD' => $dlvcd,
            'TDLVORD_BRANCH' => '101',
            'TDLVORD_CUSCD' => 'CUST-0692',
            'TDLVORD_LINE' => 1,
            'TDLVORD_ISSUDT' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
            'TDLVORD_INVCD' => 'SIM/INV/99',
            'TDLVORD_REC_NO' => null,
            'TDLVOR_ISSPLITSJ' => 1,
            'TDLVORD_TYPE' => 1,
        ]);

        $db->table('T_DLVORDDETA')->insert([
            'created_at' => now(),
            'updated_at' => now(),
            'created_by' => 'SIM',
            'TDLVORDDETA_DLVCD' => $dlvcd,
            'TDLVORDDETA_BRANCH' => '101',
            'TDLVORDDETA_ITMCD' => $itmcd,
            'TDLVORDDETA_ITMQT' => $qty,
            'TDLVORDDETA_PRC' => 1000,
            'TDLVORDDETA_SLOCD' => 'SIM-SO-99',
            'TDLVORDDETA_ITMCD_ACT' => $unit,
        ]);
    }

    private function wipe(): void
    {
        $db = DB::connection(self::CG);
        $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::PATTERN)->delete();
        $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::PATTERN)->delete();
    }
}
