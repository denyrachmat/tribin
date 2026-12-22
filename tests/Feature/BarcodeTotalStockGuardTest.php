<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_eeac95ee - a barcode may not be scanned while its TOTAL stock across all
 * locations is minus or zero. The rows returned by findStockByBarcode are per
 * location (WH1 -1, WH-SRV 0, WH-SRV-DONE +1), so the first row's STOCK is not
 * the barcode's stock: the guard is SUM(CITRN_ITMQT) for the id_reff.
 *
 * Positive control included: a barcode with a positive total must still 200.
 */
class BarcodeTotalStockGuardTest extends TestCase
{
    private const CG = 'connect_jos_service';
    private const ITM = 'ZZBCTOT-ITM-1';
    private const BC_NEG = 'ZZBCTOT-BC-NEG';
    private const BC_ZERO = 'ZZBCTOT-BC-ZERO';
    private const BC_POS = 'ZZBCTOT-BC-POS';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->firstOrFail());
        $this->cleanup();
        $this->seedMaster();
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
        $db->table('C_ITRN')->where('id_reff', 'like', 'ZZBCTOT%')->delete();
        $db->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZBCTOT%')->delete();
        $db->table('M_ITM')->where('MITM_ITMCD', 'like', 'ZZBCTOT%')->delete();
    }

    private function seedMaster(): void
    {
        DB::connection(self::CG)->table('M_ITM')->insert([
            'MITM_ITMCD' => self::ITM,
            'MITM_ITMNM' => 'ZZBCTOT TEST ITEM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One C_ITRN row per location carrying the given qty, all for one barcode. */
    private function row(string $barcode, string $loc, float $qty): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_DOCNO' => 'ZZBCTOT-' . substr($barcode, -3) . '-' . $loc,
            'CITRN_ITMCD' => self::ITM,
            'CITRN_LOCCD' => $loc,
            'CITRN_ITMQT' => $qty,
            'id_reff' => $barcode,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_negative_total_is_rejected_even_when_one_location_is_positive(): void
    {
        // Staging shape (WH1 -1, WH-SRV 0, WH-SRV-DONE +1) pushed one step
        // further so the NET is negative (-1) while a location is still plus.
        $this->row(self::BC_NEG, 'WH1', -2);
        $this->row(self::BC_NEG, 'WH-SRV', 0);
        $this->row(self::BC_NEG, 'WH-SRV-DONE', 1);

        // Scanning the location that is positive must still be refused.
        $r = $this->getJson('inventory/findStockByBarcode/' . self::BC_NEG . '/WH-SRV-DONE');

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertSame([["Barcode " . self::BC_NEG . " has negative/zero stock (-1)"]], $r->json());
    }

    public function test_total_zero_is_rejected(): void
    {
        $this->row(self::BC_ZERO, 'WH1', 2);
        $this->row(self::BC_ZERO, 'WH-SRV', -2);

        $r = $this->getJson('inventory/findStockByBarcode/' . self::BC_ZERO);

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertSame([["Barcode " . self::BC_ZERO . " has negative/zero stock (0)"]], $r->json());
    }

    public function test_positive_total_still_passes(): void
    {
        $this->row(self::BC_POS, 'WH1', -1);
        $this->row(self::BC_POS, 'WH-SRV-DONE', 3);

        $r = $this->getJson('inventory/findStockByBarcode/' . self::BC_POS);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $body = $r->json();
        $this->assertNotEmpty($body);
        $this->assertSame(self::ITM, $body[0]['CITRN_ITMCD']);
    }
}
