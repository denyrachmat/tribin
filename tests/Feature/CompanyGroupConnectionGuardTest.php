<?php

namespace Tests\Feature;

use App\Models\BranchPaymentAccount;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_3a50bf36: '-' is a data sentinel for "no company group selected", never a
 * connection name. These seven endpoints used to resolve the CGID cookie with
 * a `?? '-'` fallback and feed it to Model::on(), which threw
 * "Database connection [-] not configured" (HTTP 500). They must now refuse
 * the request before any query runs, and must not fall back to the default
 * connection (which belongs to another company group).
 *
 * Writes are only exercised on the rejection path, where the guard aborts
 * before the query, so nothing is created or updated by this file.
 */
class CompanyGroupConnectionGuardTest extends TestCase
{
    private const CG = 'connect_jos_retail';

    protected function setUp(): void
    {
        parent::setUp();

        // Real XHR routes: the SPA sends _token, this test does not.
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    /** A live user with an access row on CG, on a branch this CG has a record for. */
    private function userOnCg(): User
    {
        $branch = DB::connection(self::CG)->table('COMPANY_BRANCHES')
            ->where('connection', self::CG)
            ->value('BRANCH');

        return User::where('active', 1)
            ->where('branch', $branch)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', self::CG))
            ->firstOrFail();
    }

    private function signIn(?string $cgid): self
    {
        if ($cgid !== null) {
            $_COOKIE['CGID'] = $cgid;
        }

        $this->actingAs($this->userOnCg());

        return $this;
    }

    /** @return array<string, callable> the seven endpoints from the card, plus payload */
    private function endpoints(): array
    {
        return [
            'formAPI' => fn () => $this->get('company/management-form-api'),
            'form' => fn () => $this->get('company/management-form'),
            'updateBranch' => fn () => $this->put('company/management-form/999999', [
                'name' => 'probe', 'address' => 'probe', 'phone' => '0', 'fax' => '0',
            ]),
            'savePaymentAccount' => fn () => $this->post('payment-account/form', [
                'id' => 999999, 'bank_name' => 'probe', 'bank_account_name' => 'probe',
                'bank_account_number' => '0000',
            ]),
            'deletePaymentAccountCompanyBranch' => fn () => $this->delete('payment-account/form/999999'),
            'getPaymentAccountCompanyBranch' => fn () => $this->get('payment-account'),
            'sendAccToCOA' => fn () => $this->post('payment-account/sendAccToCOA', [
                'bank_name' => 'probe', 'bank_account_name' => 'probe', 'bank_account_number' => '0000',
            ]),
        ];
    }

    public function test_unresolvable_cookie_is_refused_instead_of_500(): void
    {
        $log = storage_path('logs/laravel.log');
        $sizeBefore = file_exists($log) ? filesize($log) : 0;

        foreach (['absent' => null, 'garbage' => 'not-a-valid-payload', 'sentinel' => '-'] as $label => $cookie) {
            foreach ($this->endpoints() as $name => $probe) {
                $this->signIn($cookie);
                $response = $probe();

                fwrite(STDERR, sprintf(
                    "\n[PROBE] cookie=%-8s %-36s status=%d\n",
                    $label,
                    $name,
                    $response->getStatusCode()
                ));

                $this->assertSame(
                    400,
                    $response->getStatusCode(),
                    $name . ' with a ' . $label . ' CGID must be refused, not 500'
                );
            }
        }

        $appended = file_exists($log) && filesize($log) > $sizeBefore
            ? (string) file_get_contents($log, false, null, $sizeBefore)
            : '';

        $this->assertStringNotContainsString(
            'not configured',
            $appended,
            'no "Database connection [...] not configured" line may be added'
        );
    }

    public function test_valid_cookie_still_returns_the_same_rows(): void
    {
        $this->signIn(Crypt::encryptString(self::CG));
        $response = $this->get('payment-account');

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->json();

        $expected = BranchPaymentAccount::on(self::CG)
            ->where('BRANCH', $this->userOnCg()->branch)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $returned = array_map(fn ($row) => $row['id'], $payload['data']);
        sort($returned);

        fwrite(STDERR, sprintf(
            "\n[REGRESSION] getPaymentAccountCompanyBranch valid CGID: expected=%d returned=%d ids_match=%s\n",
            count($expected),
            count($returned),
            $expected === $returned ? 'yes' : 'no'
        ));

        $this->assertSame($expected, $returned, 'the working path must return the same rows as before');
    }
}
