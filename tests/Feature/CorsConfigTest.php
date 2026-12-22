<?php

namespace Tests\Feature;

use Fruitcake\Cors\CorsService;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Guard for env-driven CORS config: one config/cors.php must be correct in both
 * staging and prod.
 *
 * The allowlist comes from CORS_ALLOWED_ORIGINS (comma separated) and falls
 * back to the APP_URL host. The generated exact-match patterns are not
 * cosmetic: with a single allowed origin and no patterns, fruitcake/php-cors
 * takes its "single origin allowed" shortcut and emits Access-Control-Allow-Origin
 * for EVERY request, foreign Origins included.
 */
class CorsConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['CORS_ALLOWED_ORIGINS'], $_SERVER['CORS_ALLOWED_ORIGINS']);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function corsConfig(?string $env): array
    {
        unset($_ENV['CORS_ALLOWED_ORIGINS'], $_SERVER['CORS_ALLOWED_ORIGINS']);

        if ($env !== null) {
            $_ENV['CORS_ALLOWED_ORIGINS'] = $env;
            $_SERVER['CORS_ALLOWED_ORIGINS'] = $env;
        }

        return require base_path('config/cors.php');
    }

    private function service(array $config): CorsService
    {
        return new CorsService($config);
    }

    private function actualRequestHeaders(CorsService $service, string $origin): array
    {
        $request = Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => $origin]);
        $response = $service->addActualRequestHeaders(new \Symfony\Component\HttpFoundation\Response(), $request);

        return $response->headers->all();
    }

    public function test_two_env_origins_are_allowed_and_others_are_not(): void
    {
        $config = $this->corsConfig('https://a.example.test,https://b.example.test');

        $this->assertSame(
            ['https://a.example.test', 'https://b.example.test'],
            $config['allowed_origins']
        );
        $this->assertCount(2, $config['allowed_origins_patterns']);

        $service = $this->service($config);

        $this->assertTrue($service->isOriginAllowed(
            Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://a.example.test'])
        ));
        $this->assertTrue($service->isOriginAllowed(
            Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://b.example.test'])
        ));
        $this->assertFalse($service->isOriginAllowed(
            Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example.test'])
        ));

        // A foreign Origin must get no Access-Control-Allow-Origin at all.
        $this->assertArrayNotHasKey(
            'access-control-allow-origin',
            $this->actualRequestHeaders($service, 'https://evil.example.test')
        );
        $this->assertSame(
            ['https://a.example.test'],
            $this->actualRequestHeaders($service, 'https://a.example.test')['access-control-allow-origin']
        );
    }

    public function test_env_is_trimmed_and_trailing_slashes_dropped(): void
    {
        $config = $this->corsConfig(' https://a.example.test/ , https://b.example.test ');

        $this->assertSame(
            ['https://a.example.test', 'https://b.example.test'],
            $config['allowed_origins']
        );
    }

    public function test_empty_env_falls_back_to_the_app_url_host_only(): void
    {
        config(['app.url' => 'https://jos.jatpowerindo.co.id']);

        // '' is what an unset/empty CORS_ALLOWED_ORIGINS in .env resolves to.
        $config = $this->corsConfig('');

        $this->assertSame(['https://jos.jatpowerindo.co.id'], $config['allowed_origins']);

        $service = $this->service($config);

        $this->assertTrue($service->isOriginAllowed(
            Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://jos.jatpowerindo.co.id'])
        ));
        $this->assertFalse($service->isOriginAllowed(
            Request::create('/api/ping', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://jos.idprofitsol.com'])
        ));

        // The fallback must still not leak ACAO to a foreign Origin (the
        // single-origin shortcut the patterns exist to prevent).
        $this->assertArrayNotHasKey(
            'access-control-allow-origin',
            $this->actualRequestHeaders($service, 'https://jos.idprofitsol.com')
        );
    }

    /** AC 1: no origin literal in the executable code, only in comments. */
    public function test_no_origin_is_hardcoded_in_the_config_file(): void
    {
        $code = '';

        foreach (token_get_all(file_get_contents(base_path('config/cors.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertDoesNotMatchRegularExpression('/https?:\/\//i', $code);
    }
}
