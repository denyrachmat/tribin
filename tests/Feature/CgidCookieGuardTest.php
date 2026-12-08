<?php

namespace Tests\Feature;

use App\Http\Controllers\CompanyGroupController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Crypt;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Guard for CGID cookie reading in HomeController / CompanyGroupController:
 * an unreadable cookie must fall back to the sentinel (no DecryptException),
 * '-' stays the sentinel, and a valid cookie still decrypts to its connection.
 */
class CgidCookieGuardTest extends TestCase
{
    private const CG = 'connect_jos_retail';

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function homeConnection(): string
    {
        return (fn () => $this->dedicatedConnection)->call(new HomeController());
    }

    private function activeConnection(): ?string
    {
        $m = new ReflectionMethod(CompanyGroupController::class, 'activeConnection');
        $m->setAccessible(true);

        return $m->invoke(new CompanyGroupController());
    }

    public function test_malformed_cookie_falls_back_to_sentinel(): void
    {
        $_COOKIE['CGID'] = 'not-a-valid-payload';

        $this->assertSame('-', $this->homeConnection());
        $this->assertNull($this->activeConnection());
    }

    public function test_absent_and_sentinel_cookies_stay_sentinel(): void
    {
        $this->assertSame('-', $this->homeConnection());
        $this->assertNull($this->activeConnection());

        $_COOKIE['CGID'] = '-';
        $this->assertSame('-', $this->homeConnection());
        $this->assertNull($this->activeConnection());
    }

    public function test_valid_cookie_still_decrypts(): void
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);

        $this->assertSame(self::CG, $this->homeConnection());
        $this->assertSame(self::CG, $this->activeConnection());
    }

    /**
     * A cookie written by an older build joined a hash and the connection with
     * a pipe. It must resolve to the real connection, not reach DB::connection()
     * and throw InvalidArgumentException.
     */
    public function test_legacy_pipe_payload_resolves_to_the_connection(): void
    {
        $_COOKIE['CGID'] = Crypt::encryptString('7817ac80f0b1c9d2e3a4455667788990011aabbc|connect_jos_service');

        $this->assertSame('connect_jos_service', $this->homeConnection());
        $this->assertSame('connect_jos_service', $this->activeConnection());
    }

    /** Decryptable but not a configured connection: sentinel, no throw. */
    public function test_decryptable_unknown_connection_falls_back_to_sentinel(): void
    {
        $_COOKIE['CGID'] = Crypt::encryptString('jatpower_jos_service');

        $this->assertSame('-', $this->homeConnection());
        $this->assertNull($this->activeConnection());
    }
}
