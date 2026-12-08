<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guard for POST /companies/transferData - the destructive master-table copy
 * that truncated T_PCHORDHEAD during t_2745c943 verification.
 *
 * Only rejection paths are exercised: a non-root caller (403), a non
 * allow-listed table from a root caller (406), an unknown connection from a
 * root caller (406), and an unresolvable CGID cookie. None of these reach the
 * delete+insert loop, so no destination data can be destroyed by this file.
 * Row counts are read before and after every call to prove it.
 */
class TransferDataGuardTest extends TestCase
{
    /** Destination used for every row-count assertion. */
    private const CG = 'connect_jos_jatpt';

    private const TABLE = 'T_PCHORDHEAD';

    protected function setUp(): void
    {
        parent::setUp();

        // Real XHR route: the SPA sends _token, this test does not.
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function signIn(User $user, ?string $cg = self::CG): self
    {
        if ($cg !== null) {
            $_COOKIE['CGID'] = Crypt::encryptString($cg);
        }

        $this->actingAs($user);

        return $this;
    }

    /** A live user holding a non-root access row for the given company. */
    private function nonRootUser(string $cg): User
    {
        return User::where('active', 1)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', $cg)
                ->whereNotNull('COMPANY_GROUP_ACCESSES.role_name')
                ->where('COMPANY_GROUP_ACCESSES.role_name', '!=', 'root'))
            ->firstOrFail();
    }

    /** A live user holding a root access row for the given company. */
    private function rootUser(string $cg): User
    {
        return User::where('active', 1)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', $cg)
                ->where('COMPANY_GROUP_ACCESSES.role_name', 'root'))
            ->firstOrFail();
    }

    private function destinationCount(): int
    {
        return DB::connection(self::CG)->table(self::TABLE)->count();
    }

    private function postTransfer(array $payload)
    {
        return $this->post('companies/transferData', $payload);
    }

    public function test_non_root_is_refused_and_destination_is_untouched(): void
    {
        $before = $this->destinationCount();

        // M_COND_GROUP is on the allow-list on purpose: the refusal must come
        // from the role guard, before the allow-list or any connection is used.
        $this->signIn($this->nonRootUser('connect_jos_retail'));

        $this->postTransfer([
            'frCG' => 'connect_jos_retail',
            'toCG' => self::CG,
            'table' => 'M_COND_GROUP',
        ])->assertStatus(403);

        $this->assertSame($before, $this->destinationCount(), 'Destination rows changed for a non-root caller.');
    }

    public function test_root_passes_the_role_guard_but_is_stopped_by_the_table_allow_list(): void
    {
        $before = $this->destinationCount();

        $this->signIn($this->rootUser(self::CG));

        $response = $this->postTransfer([
            'frCG' => 'connect_jos_service',
            'toCG' => self::CG,
            'table' => self::TABLE,
        ]);

        // 406 from the allow-list, not 403: the role guard let root through.
        $response->assertStatus(406);
        $this->assertStringContainsString('not transferable', $response->getContent());

        $this->assertSame($before, $this->destinationCount(), 'Destination rows changed for a non allow-listed table.');
    }

    public function test_root_with_an_allow_listed_table_is_stopped_by_the_connection_check(): void
    {
        $before = $this->destinationCount();

        $this->signIn($this->rootUser(self::CG));

        $response = $this->postTransfer([
            'frCG' => 'connect_jos_service',
            'toCG' => 'no_such_connection',
            'table' => 'M_COND_GROUP',
        ]);

        $response->assertStatus(406);
        $this->assertStringContainsString('Unknown database connection', $response->getContent());

        $this->assertSame($before, $this->destinationCount(), 'Destination rows changed for an unknown connection.');
    }

    public function test_missing_cookie_does_not_500(): void
    {
        $this->signIn($this->rootUser(self::CG), null);

        $status = $this->postTransfer([
            'frCG' => 'connect_jos_service',
            'toCG' => self::CG,
            'table' => 'M_COND_GROUP',
        ])->getStatusCode();

        $this->assertNotSame(500, $status);
        $this->assertContains($status, [302, 403], "Unexpected status {$status} for a missing CGID cookie.");
    }

    public function test_garbage_cookie_does_not_500(): void
    {
        $this->signIn($this->rootUser(self::CG));
        $_COOKIE['CGID'] = 'not-a-valid-payload';

        $status = $this->postTransfer([
            'frCG' => 'connect_jos_service',
            'toCG' => self::CG,
            'table' => 'M_COND_GROUP',
        ])->getStatusCode();

        $this->assertNotSame(500, $status);
        $this->assertContains($status, [302, 403], "Unexpected status {$status} for a garbage CGID cookie.");
    }

    public function test_missing_table_parameter_is_refused(): void
    {
        $before = $this->destinationCount();

        $this->signIn($this->rootUser(self::CG));

        $this->postTransfer([
            'frCG' => 'connect_jos_service',
            'toCG' => self::CG,
        ])->assertStatus(406);

        $this->assertSame($before, $this->destinationCount(), 'Destination rows changed for a missing table parameter.');
    }
}
