<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_6528f016: getRoleBasedOnCompanyGroup() hands back a RedirectResponse when
 * the CGID cookie names a connection the signed-in user has no
 * COMPANY_GROUP_ACCESSES row for. Every caller must pass that redirect through
 * instead of reading ['code'] off it (which threw "Cannot use object of type
 * Illuminate\Http\RedirectResponse as array" -> HTTP 500).
 *
 * Each probe signs in a real user and points CGID at a connection where that
 * user provably has no access row, so the redirect branch is guaranteed.
 * Read-only: nothing is written, no row counts change.
 */
class RoleResolverRedirectTest extends TestCase
{
    private const CG_NO_ROW_FOR = 'connect_jos_jatpt';

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    /** An active user with no live access row on the target connection. */
    private function userWithoutAccess(string $cg): User
    {
        return User::where('active', 1)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', $cg))
            ->firstOrFail();
    }

    private function assertRedirectedToLogin($response, string $label): void
    {
        $this->assertSame(
            302,
            $response->getStatusCode(),
            $label . ' must redirect, not 500'
        );
        $this->assertSame(route('login'), $response->headers->get('Location'), $label);

        $errors = $response->getSession()->get('errors');
        $this->assertNotNull($errors, $label . ': no validation bag on the session');
        $this->assertStringContainsString('Session expired', (string) $errors->first('message'), $label);
    }

    public function test_stale_company_group_redirects_to_login_not_500(): void
    {
        $cg = self::CG_NO_ROW_FOR;

        // Precondition: this connection really does have no row for the user.
        $user = $this->userWithoutAccess($cg);
        $this->assertFalse(DB::table('COMPANY_GROUP_ACCESSES')
            ->where('nick_name', $user->nick_name)
            ->where('connection', $cg)
            ->whereNull('deleted_at')
            ->exists(), 'fixture precondition: user must have no row on ' . $cg);

        $probes = [
            'HomeController::index' => fn () => $this->get('home'),
            'UserController::getPerCompanyGroup' => fn () => $this->get('user/management'),
            'DeliveryController::notificationsSPK' => fn () => $this->get('approval/spk'),
        ];

        // Sequential: the array session driver is rebuilt per request, so the
        // flashed error bag must be read before the next request runs.
        foreach ($probes as $label => $probe) {
            $_COOKIE['CGID'] = Crypt::encryptString($cg);
            $this->actingAs($this->userWithoutAccess($cg));

            $response = $probe();

            fwrite(STDERR, sprintf(
                "\n[PROBE] %-40s status=%d location=%s auth=%s\n",
                $label,
                $response->getStatusCode(),
                (string) $response->headers->get('Location'),
                Auth::check() ? 'true' : 'false'
            ));

            $this->assertRedirectedToLogin($response, $label);
            $this->assertFalse(Auth::check(), $label . ': user must be logged out');
        }
    }
}
