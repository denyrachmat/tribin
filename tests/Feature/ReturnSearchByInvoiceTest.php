<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One search box must find a document by either its invoice number or its SP
 * (delivery) number -- the two numbers the customer quotes on the phone.
 */
class ReturnSearchByInvoiceTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    private const INVOICE_NO = '610/PT-PLG/INV/IX/2025';

    private const SP_NO = 'SP-25-0610';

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

    public function test_finds_the_row_by_invoice_number(): void
    {
        $this->assertFindsSp(self::INVOICE_NO);
    }

    public function test_finds_the_row_by_sp_number(): void
    {
        $this->assertFindsSp(self::SP_NO);
    }

    private function assertFindsSp(string $searchValue): void
    {
        // The staging data set must really hold it, else the assertion proves nothing.
        $exists = DB::connection(self::CG)->table('V_INVOICE_DATA')
            ->where('TDLVORD_INVCD', self::INVOICE_NO)
            ->where('TDLVORD_DLVCD', self::SP_NO)
            ->exists();
        $this->assertTrue($exists, "Staging V_INVOICE_DATA has no row {$searchValue} -> " . self::SP_NO);

        $r = $this->postJson('invoices/search', [
            'searchBy' => 'DLVCD_OR_INVCD',
            'searchValue' => $searchValue,
        ]);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        $found = collect($r->json())->pluck('TDLVORD_DLVCD')->all();
        $this->assertContains(self::SP_NO, $found, "searchBy=DLVCD_OR_INVCD on '{$searchValue}' did not return " . self::SP_NO);
    }
}
