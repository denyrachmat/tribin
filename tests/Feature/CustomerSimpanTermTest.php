<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_d48fc48d: CustomerController::simpan() handed saveGencode() a flat
 * associative array; gencodeTraits::saveGencode() loops `$request->data as
 * $key => $value` and reads `$value['MGECD_VALUE']` => PHP 8 TypeError
 * "Cannot access offset of type string on string" => HTTP 500 whenever the
 * form posted a term.
 *
 * Every write runs inside a transaction that is rolled back.
 */
class CustomerSimpanTermTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const CODE = 'TERM_LIST_SELECTED';

    private bool $began = false;

    protected function setUp(): void
    {
        parent::setUp();

        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        Auth::login(User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail());

        DB::connection(self::CG)->beginTransaction();
        DB::connection()->beginTransaction();
        $this->began = true;
    }

    protected function tearDown(): void
    {
        if ($this->began) {
            DB::connection()->rollBack();
            DB::connection(self::CG)->rollBack();
        }
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'MCUS_CUSNM' => 'PT TERM ROWS GUARD ' . uniqid(),
            'MCUS_CURCD' => 'IDR',
            'MCUS_TAXREG' => '-',
            'MCUS_ADDR1' => 'Jalan Term Guard',
            'MCUS_TYPE' => '1',
            'MCUS_TELNO' => '021-555' . random_int(1000, 9999),
            // the form always posts these (blade formData.append), NOT NULL cols
            'MCUS_CGCON' => '-',
            'MCUS_GROUP' => '-',
            'MCUS_REFF_MKT' => '-',
            'MCUS_PIC_NAME' => 'Term Guard PIC',
            'MCUS_PIC_TELNO' => '021-5550000',
            'MCUS_EMAIL' => 'termguard@example.test',
            'MCUS_IDCARD' => '-',
        ], $overrides);
    }

    private function request(array $payload): Request
    {
        $request = Request::create('/customer', 'POST', $payload);
        $request->setUserResolver(fn () => Auth::user());

        return $request;
    }

    public function test_simpan_with_term_writes_the_gencode_row_and_returns_ok(): void
    {
        $body = (new CustomerController())->simpan(
            $this->request($this->payload(['term' => '30 Days']))
        );

        $this->assertSame('OK', $body['msg'] ?? null, json_encode($body));
        $cuscd = $body['MCUS_CUSCD'];

        $row = DB::connection()->table('M_GENCODE')
            ->where('MGECD_CODE', self::CODE)
            ->where('MGECD_VALUE', '30 Days')
            ->where('MGECD_DESC', $cuscd)
            ->where('MGECD_CG', self::CG)
            ->where('MGECD_BRANCH', self::BRANCH)
            ->first();

        $this->assertNotNull($row, 'M_GENCODE TERM_LIST_SELECTED row was not written.');
    }

    public function test_simpan_without_term_still_saves_the_customer(): void
    {
        $body = (new CustomerController())->simpan($this->request($this->payload()));

        $this->assertSame('OK', $body['msg'] ?? null, json_encode($body));

        $this->assertSame(1, DB::connection(self::CG)->table('M_CUS')
            ->where('MCUS_CUSCD', $body['MCUS_CUSCD'])
            ->where('MCUS_BRANCH', self::BRANCH)
            ->count(), 'Customer row missing after simpan() without term.');
    }
}
