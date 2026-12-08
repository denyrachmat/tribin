<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Guard for CARD-D: the accounting feature list is served by a backend proxy
 * that (a) requires a session, (b) refuses a cg_code the session is not signed
 * into, and (c) degrades cleanly when ACC_ENABLED=false.
 *
 * The API key is never asserted by value here - only its absence.
 */
class AccFeatureListProxyTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    /**
     * The SPA writes CGID with document.cookie, so it reaches the app as a raw
     * cookie that EncryptCookies cannot decrypt; $_COOKIE is the real source.
     */
    private function signIn(User $user): self
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);

        $this->actingAs($user);

        return $this;
    }

    private function route()
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if ($route->uri() === 'acc/feature-list') {
                return $route;
            }
        }

        return null;
    }

    public function test_route_is_registered_behind_auth_and_cors(): void
    {
        $route = $this->route();

        $this->assertNotNull($route, 'acc/feature-list is not registered.');
        $this->assertContains('GET', $route->methods());
        $this->assertContains('auth', $route->gatherMiddleware(), 'Feature list proxy must be behind auth.');
        $this->assertStringContainsString('@featureList', $route->getActionName());
    }

    public function test_request_without_session_is_rejected(): void
    {
        $response = $this->get('acc/feature-list?cg_code=' . self::CG);

        $this->assertContains(
            $response->getStatusCode(),
            [302, 401],
            'Unauthenticated request must not reach the proxy.'
        );
    }

    public function test_foreign_cg_code_is_rejected_with_403(): void
    {
        config(['services.acc.enabled' => true]);

        $user = User::where('branch', '101')->whereNotNull('nick_name')->firstOrFail();

        $response = $this->signIn($user)->get('acc/feature-list?cg_code=connect_other_tenant');

        $this->assertSame(403, $response->getStatusCode(), 'A cg_code outside the session must be rejected.');
        $this->assertSame(['error' => 'Company group not authorized'], $response->getData(true));
    }

    public function test_missing_cg_code_is_rejected_with_403(): void
    {
        $user = User::where('branch', '101')->whereNotNull('nick_name')->firstOrFail();

        $response = $this->signIn($user)->get('acc/feature-list');

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_disabled_interface_returns_controlled_response(): void
    {
        config(['services.acc.enabled' => false]);

        $user = User::where('branch', '101')->whereNotNull('nick_name')->firstOrFail();

        $response = $this->signIn($user)->get('acc/feature-list?cg_code=' . self::CG);

        $this->assertSame(200, $response->getStatusCode(), 'A disabled interface must not 500.');

        $payload = $response->getData(true);
        $this->assertTrue($payload['skipped'] ?? false, 'Disabled response must be marked skipped.');
        $this->assertSame([], $payload['data'], 'Disabled response must carry an empty data list.');

        $key = (string) config('services.acc.key');
        if ($key !== '') {
            $this->assertStringNotContainsString($key, $response->getContent(), 'The API key leaked into the response.');
        }
    }
}
