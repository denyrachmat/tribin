<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A renewal (SO <base>-NNN, DO <base>/n) is the SAME stock, same customer, on a
 * new period. Nothing enforced that: an operator could open "Re-create", pick a
 * different customer, and the child was saved billing someone else's goods while
 * still carrying a SO number that belongs to the parent's customer.
 *
 * These tests pin the two server-side guards that now reject it.
 */
class CustomerFamilyGuardTest extends TestCase
{
    private const CG   = 'connect_jos_retail';
    private const BASE = 'SP-26-1067';
    private const RENEWAL_SO = '029/PT/SLO/X/2026-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', '101')->firstOrFail());
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    public function test_the_guard_has_something_to_guard(): void
    {
        $db = DB::connection(self::CG);
        $base = $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', self::BASE)
            ->where('TDLVORD_BRANCH', 101)->first();
        $renewal = $db->table('T_SLOHEAD')->where('TSLO_SLOCD', self::RENEWAL_SO)
            ->where('TSLO_BRANCH', 101)->first();

        $this->assertNotNull($base, 'base DO ' . self::BASE . ' missing');
        $this->assertNotNull($renewal, 'renewal SO ' . self::RENEWAL_SO . ' missing');
        $this->assertNotSame($base->TDLVORD_CUSCD, $renewal->TSLO_CUSCD,
            'fixture is pointless when both sides already agree');
    }

    /** The DO guard: a renewal child may not be billed to a different customer. */
    public function test_renewal_delivery_rejects_a_foreign_customer(): void
    {
        $db = DB::connection(self::CG);
        $baseCus = $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', self::BASE)
            ->where('TDLVORD_BRANCH', 101)->value('TDLVORD_CUSCD');
        $wrongCus = $db->table('T_SLOHEAD')->where('TSLO_SLOCD', self::RENEWAL_SO)
            ->where('TSLO_BRANCH', 101)->value('TSLO_CUSCD');

        $r = $this->postJson('delivery', [
            'TDLVORD_CUSCD' => $wrongCus,
            'TDLVORD_ISSUDT' => date('Y-m-d'),
            'TDLVORDDETA_SLOCD' => self::RENEWAL_SO,
            'typeOutgoing' => 1,
            'splitSJ' => false,
            'SO_DET' => [['TSLODETA_ITMCD' => 'X', 'BALQT' => 1, 'TSLODETA_PRC' => 1]],
        ]);

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertArrayHasKey('TDLVORD_CUSCD', $r->json());
        $this->assertStringContainsString($baseCus, $r->json('TDLVORD_CUSCD.0'));
        $this->assertStringContainsString(self::BASE, $r->json('TDLVORD_CUSCD.0'));
    }

    /** The SO guard: "Re-create" may not change the customer either. */
    public function test_renewal_so_rejects_a_foreign_customer(): void
    {
        $db = DB::connection(self::CG);
        $baseCus = $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', self::BASE)
            ->where('TDLVORD_BRANCH', 101)->value('TDLVORD_CUSCD');
        $wrongCus = $db->table('T_SLOHEAD')->where('TSLO_SLOCD', self::RENEWAL_SO)
            ->where('TSLO_BRANCH', 101)->value('TSLO_CUSCD');
        $rootSo = substr(self::RENEWAL_SO, 0, -4);

        $r = $this->postJson('receive-order/saveAPI', [
            'isRecreate' => true,
            'TSLO_SLOCD' => self::RENEWAL_SO,
            'TSLO_CUSCD' => $wrongCus,
            'TSLO_ATTN' => 'x',
            'TSLO_ISSUDT' => date('Y-m-d'),
            'TSLO_PLAN_DLVDT' => date('Y-m-d'),
            'TSLO_ADDRESS_NAME' => 'x',
            'TSLO_ADDRESS_DESCRIPTION' => 'x',
            'TSLO_TYPE' => 1,
            'det' => [],
        ]);

        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertArrayHasKey('TSLO_CUSCD', $r->json());
        $this->assertStringContainsString($baseCus, $r->json('TSLO_CUSCD.0'));
        $this->assertStringContainsString($rootSo, $r->json('TSLO_CUSCD.0'));
    }

    /**
     * Stripping one suffix is not enough: a document that already nested
     * (2026-003-004) keeps '-003' and nests further, -003-005. Only the
     * repeated-suffix form unwinds it back to the original SO.
     */
    public function test_root_so_strips_every_suffix(): void
    {
        $this->assertSame(
            '029/PT/SLO/X/2026',
            preg_replace('/(-\\d{3})+$/', '', '029/PT/SLO/X/2026-003-004'),
            'nested renewals must resolve to the root SO, not to the first layer'
        );
        $this->assertSame('029/PT/SLO/X/2026', preg_replace('/(-\\d{3})+$/', '', '029/PT/SLO/X/2026-003'));
        $this->assertSame('029/PT/SLO/X/2026', preg_replace('/(-\\d{3})+$/', '', '029/PT/SLO/X/2026'));
    }
}
