<?php

namespace Tests\Feature;

use App\Support\CompanyConnection;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Guard for CompanyConnection::conn() - the single gate every request-supplied
 * connection name (CGFROM, CGTO, fromConnection, conn, MAP_CG) must pass before
 * it reaches Model::on() / DB::connection().
 *
 * No query and no write: only the gate itself is exercised.
 */
class CompanyConnectionConnTest extends TestCase
{
    /** @return array<int, array{0: mixed}> */
    public static function unresolvable(): array
    {
        return [
            ['not-a-conn'],
            ['101'],                              // branch code
            ['103'],                              // branch code
            ['retail'],                           // alias
            ['jatpower_tribin_stage'],            // raw database name, not a connection key
            ['-'],                                // sentinel must never reach a query
            ['abcdef|connect_jos_service'],       // legacy pipe-joined payload
        ];
    }

    /**
     * @dataProvider unresolvable
     */
    public function test_unresolvable_names_abort_406_before_any_query($name): void
    {
        try {
            CompanyConnection::conn($name, 'fallback');
            $this->fail("conn(" . var_export($name, true) . ') was accepted.');
        } catch (HttpException $e) {
            $this->assertSame(406, $e->getStatusCode());
        }
    }

    public function test_absent_value_yields_the_caller_fallback(): void
    {
        $this->assertSame('fallback', CompanyConnection::conn('', 'fallback'));
        $this->assertSame('fallback', CompanyConnection::conn(null, 'fallback'));
        $this->assertNull(CompanyConnection::conn('', null));
    }

    public function test_configured_name_passes_through_unchanged(): void
    {
        $key = array_key_first(config('database.connections'));

        $this->assertSame($key, CompanyConnection::conn($key, 'fallback'));
    }
}
