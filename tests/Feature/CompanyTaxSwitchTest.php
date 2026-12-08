<?php

namespace Tests\Feature;

use App\Models\CompanyGroup;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guard for the company PPN switch (PUT /company/{id}/tax):
 * root may toggle it, anyone else is refused, the value persists, and a
 * toggle leaves exactly one audit row.
 *
 * Hits the real staging database (phpunit.xml has the sqlite lines commented
 * out), so every mutation is restored in a finally block, NULL included.
 * No identity is named here - users are selected at runtime by query.
 */
class CompanyTaxSwitchTest extends TestCase
{
    private const CG = 'connect_jos_retail';

    protected function setUp(): void
    {
        parent::setUp();

        // The route is a real PUT used by an XHR that sends _token; the test
        // posts none, so skip only the CSRF middleware, not auth.
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function signIn(User $user): self
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);

        $this->actingAs($user);

        return $this;
    }

    /** A live user holding a non-root access row for this company. */
    private function nonRootUser(): User
    {
        return User::where('active', 1)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', self::CG)
                ->whereNotNull('COMPANY_GROUP_ACCESSES.role_name')
                ->where('COMPANY_GROUP_ACCESSES.role_name', '!=', 'root'))
            ->firstOrFail();
    }

    /** A live user holding a root access row for this company. */
    private function rootUser(): User
    {
        return User::where('active', 1)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', self::CG)
                ->where('COMPANY_GROUP_ACCESSES.role_name', 'root'))
            ->firstOrFail();
    }

    private function companyId(): int
    {
        return (int) DB::table('COMPANY_GROUPS')->where('connection', self::CG)->value('id');
    }

    private function currentFlag(): ?int
    {
        $v = DB::table('COMPANY_GROUPS')->where('connection', self::CG)->value('flg_ppn');

        return $v === null ? null : (int) $v;
    }

    private function putTax(int $companyId, int $value)
    {
        return $this->put('company/' . base64_encode((string) $companyId) . '/tax', ['flg_ppn' => $value]);
    }

    public function test_non_root_is_refused_and_value_is_unchanged(): void
    {
        $before = $this->currentFlag();
        $target = $before === 1 ? 0 : 1;

        try {
            $this->signIn($this->nonRootUser());

            $this->putTax($this->companyId(), $target)->assertStatus(403);

            $this->assertSame($before, $this->currentFlag(), 'flg_ppn must not change for a non-root caller.');
        } finally {
            DB::table('COMPANY_GROUPS')->where('connection', self::CG)->update(['flg_ppn' => $before]);
            $this->assertSame($before, $this->currentFlag(), 'flg_ppn was not restored');
        }
    }

    public function test_root_toggle_persists_and_writes_one_audit_row(): void
    {
        $before = $this->currentFlag();
        $target = $before === 1 ? 0 : 1;
        $histBefore = DB::connection(self::CG)->table('approval_histories')->where('form', 'CG_TAX')->count();

        try {
            $this->signIn($this->rootUser());

            $this->putTax($this->companyId(), $target)->assertOk()->assertJson(['msg' => 'OK', 'flg_ppn' => $target]);

            $this->assertSame($target, $this->currentFlag(), 'flg_ppn did not persist.');

            // Count the DELTA, not the absolute total: this test runs against the
            // live staging DB and every previous run leaves its row behind, so an
            // absolute count would pass once and fail forever after.
            $after = DB::connection(self::CG)->table('approval_histories')->where('form', 'CG_TAX')->count();
            $this->assertSame($histBefore + 1, $after, 'Exactly one new CG_TAX audit row expected.');

            $row = DB::connection(self::CG)->table('approval_histories')
                ->where('form', 'CG_TAX')
                ->orderBy('id', 'desc')
                ->first();
            $meta = json_decode($row->meta, true);
            $this->assertSame($before, $meta['flg_ppn']['from']);
            $this->assertSame($target, $meta['flg_ppn']['to']);
            $this->assertSame(
                $histBefore + 1,
                DB::connection(self::CG)->table('approval_histories')->where('form', 'CG_TAX')->count(),
                'Exactly one new CG_TAX audit row expected.'
            );
        } finally {
            DB::table('COMPANY_GROUPS')->where('connection', self::CG)->update(['flg_ppn' => $before]);
            $this->assertSame($before, $this->currentFlag(), 'flg_ppn was not restored');
        }
    }

    public function test_rate_comes_from_data_not_code(): void
    {
        $before = DB::table('M_TAX')->where('MTAX_CODE', 'PPN11')->value('MTAX_AMT');

        try {
            DB::table('M_TAX')->where('MTAX_CODE', 'PPN11')->update(['MTAX_AMT' => 12]);
            $this->assertSame('PPN 12%', \App\Models\M_TAX::ppnLabel(), 'Label must follow MTAX_AMT.');
        } finally {
            DB::table('M_TAX')->where('MTAX_CODE', 'PPN11')->update(['MTAX_AMT' => $before]);
            $this->assertSame($before, DB::table('M_TAX')->where('MTAX_CODE', 'PPN11')->value('MTAX_AMT'), 'MTAX_AMT was not restored');
        }
    }
}
