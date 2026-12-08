<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_4eb6dda5 happy path — the guard must not block legitimate deletes, and a
 * child delete must take ONLY that child. Seeds a throwaway family so no real
 * document is at risk, then removes every seeded row in tearDown.
 */
class DeliveryFamilyDeleteHappyPathTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const P = 'ZZ-DEL-TEST';
    private const C1 = 'ZZ-DEL-TEST/1';
    private const C2 = 'ZZ-DEL-TEST/2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->cleanup();
        foreach ([self::P => null, self::C1 => '', self::C2 => null] as $doc => $rec) {
            DB::connection(self::CG)->table('T_DLVORDHEAD')->insert([
                'TDLVORD_DLVCD' => $doc,
                'TDLVORD_BRANCH' => self::BRANCH,
                'TDLVORD_CUSCD' => 'ZZTEST',
                'TDLVORD_LINE' => 1,
                'TDLVORD_ISSUDT' => '2026-12-03',
                'TDLVORD_TYPE' => 1,
                'TDLVORD_REC_NO' => $rec,
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $conn = DB::connection(self::CG);
        foreach (['T_DLVORDDETA' => 'TDLVORDDETA_DLVCD', 'T_DLVACCESSORY' => 'TDLVACCESSORY_DLVCD', 'T_DLVORDHEAD' => 'TDLVORD_DLVCD'] as $t => $col) {
            $conn->table($t)->where($col, 'like', self::P . '%')->delete();
        }
    }

    private function docs(): array
    {
        return DB::connection(self::CG)->table('T_DLVORDHEAD')
            ->where('TDLVORD_BRANCH', self::BRANCH)
            ->where('TDLVORD_DLVCD', 'like', self::P . '%')
            ->orderBy('TDLVORD_DLVCD')->pluck('TDLVORD_DLVCD')->all();
    }

    private function acting(): self
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $u = User::where('active', 1)->where('branch', self::BRANCH)->firstOrFail();
        $this->actingAs($u);

        return $this;
    }

    public function test_child_delete_removes_only_that_child(): void
    {
        $this->assertSame([self::P, self::C1, self::C2], $this->docs());

        $r = $this->acting()->deleteJson('delivery/' . base64_encode(self::C1), ['docs' => [self::C1]]);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame([self::P, self::C2], $this->docs(), 'Parent and sibling must survive.');
        $this->assertSame([self::C1], $r->json('deleted'));
    }

    public function test_parent_delete_takes_children_when_all_selected(): void
    {
        $r = $this->acting()->deleteJson('delivery/' . base64_encode(self::P), [
            'docs' => [self::P, self::C1, self::C2],
        ]);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame([], $this->docs());
    }

    public function test_parent_without_docs_keeps_backward_compatible_family_delete(): void
    {
        $r = $this->acting()->deleteJson('delivery/' . base64_encode(self::C1));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame([], $this->docs(), 'No docs payload keeps the old whole-family behaviour.');
    }
}
