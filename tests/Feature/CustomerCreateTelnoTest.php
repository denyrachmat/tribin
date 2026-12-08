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
 * Guard for t_597f7db3: a blank Telephone must be rejected at validation, not
 * reach the NOT NULL M_CUS.MCUS_TELNO column as null.
 *
 * The create form posts MCUS_TELNO as an empty string, and the global
 * ConvertEmptyStringsToNull middleware delivers it as null, so the request here
 * is built with null to match production.
 */
class CustomerCreateTelnoTest extends TestCase
{
    private function controller(): CustomerController
    {
        $_COOKIE['CGID'] = Crypt::encryptString('connect_jos_jatpt');
        Auth::login(User::where('branch', '101')->whereNotNull('nick_name')->firstOrFail());

        return new CustomerController();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'MCUS_CUSNM' => 'PT TELNO GUARD',
            'MCUS_CURCD' => 'IDR',
            'MCUS_TAXREG' => '-',
            'MCUS_ADDR1' => 'Jalan Guard',
            'MCUS_TYPE' => '2',
            'MCUS_TELNO' => null,
        ], $overrides);
    }

    private function request(array $payload): Request
    {
        $request = Request::create('/customer', 'POST', $payload);
        $request->setUserResolver(fn () => Auth::user());

        return $request;
    }

    public function test_blank_phone_is_rejected_before_any_m_cus_insert(): void
    {
        $controller = $this->controller();

        DB::connection('connect_jos_jatpt')->enableQueryLog();

        $response = $controller->simpan($this->request($this->payload()));

        $log = DB::connection('connect_jos_jatpt')->getQueryLog();
        DB::connection('connect_jos_jatpt')->disableQueryLog();

        $inserts = array_filter($log, fn ($q) => str_contains(strtolower($q['query']), 'insert'));

        $this->assertSame(406, $response->getStatusCode(), 'Blank phone must fail validation with 406.');
        $this->assertArrayHasKey('MCUS_TELNO', $response->getData(true), 'MCUS_TELNO must carry a validation error.');
        $this->assertContains('Customer Phone cannot be empty !', $response->getData(true)['MCUS_TELNO']);
        $this->assertSame([], array_values($inserts), 'No INSERT may reach M_CUS when phone is blank.');
    }

    public function test_phone_rule_keeps_both_required_and_unique(): void
    {
        $rules = (new \ReflectionMethod(CustomerController::class, 'simpanRules'));
        $rules->setAccessible(true);

        $resolved = $rules->invoke($this->controller())['MCUS_TELNO'];

        $this->assertContains('required', $resolved, 'required was overwritten by the duplicate array key.');
        $this->assertCount(2, $resolved, 'MCUS_TELNO must keep exactly required + unique.');
    }

    public function test_supplied_phone_passes_validation(): void
    {
        $controller = $this->controller();

        $rules = (new \ReflectionMethod(CustomerController::class, 'simpanRules'));
        $rules->setAccessible(true);

        $validator = \Illuminate\Support\Facades\Validator::make(
            $this->payload(['MCUS_TELNO' => '021-555001']),
            $rules->invoke($controller)
        );

        $this->assertFalse($validator->fails(), 'A supplied phone must still validate: ' . json_encode($validator->errors()->toArray()));
    }
}
