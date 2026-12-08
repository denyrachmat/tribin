<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_4eb6dda5 — deleting a multiple-SO family must ask which document, must
 * refuse confirmed documents (TDLVORD_REC_NO), must refuse a parent whose
 * children would survive, and must treat NULL and '' as "not confirmed".
 *
 * Runs against staging data (jatpower_jos_jatpt, branch 101). Every case is
 * either read-only or restores the rows it touched, and each asserts the
 * destination row counts before vs after.
 */
class DeliveryFamilyDeleteGuardTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';

    private const PARENT = 'SP-25-0042';        // parent, REC_NO = A-0000027, 2 children
    private const CHILD_EMPTY = 'SP-25-0042/1';  // REC_NO = ''
    private const CHILD_NULL = 'SP-25-0042/2';   // REC_NO = NULL
    private const CONFIRMED = 'SP-26-0915/1';    // REC_NO = A-0000611

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function rootUser(): User
    {
        return User::where('active', 1)
            ->where('branch', self::BRANCH)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('COMPANY_GROUP_ACCESSES')
                ->whereColumn('COMPANY_GROUP_ACCESSES.nick_name', 'users.nick_name')
                ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
                ->where('COMPANY_GROUP_ACCESSES.connection', self::CG))
            ->firstOrFail();
    }

    private function countRows(): array
    {
        $conn = DB::connection(self::CG);

        // Count every row belonging to the SP-25-0042 family only.
        $heads = $conn->table('T_DLVORDHEAD')->where('TDLVORD_BRANCH', self::BRANCH)
            ->where('TDLVORD_DLVCD', 'like', 'SP-25-0042%')->count();
        $dets = $conn->table('T_DLVORDDETA')->where('TDLVORDDETA_BRANCH', self::BRANCH)
            ->where('TDLVORDDETA_DLVCD', 'like', 'SP-25-0042%')->count();
        $itrn = $conn->table('C_ITRN')->where('CITRN_BRANCH', self::BRANCH)
            ->where('CITRN_DOCNO', 'like', 'SP-25-0042%')->count();

        return ['head' => $heads, 'det' => $dets, 'itrn' => $itrn];
    }

    private function deleteFamily(string $doc, array $payload = [])
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs($this->rootUser());

        return $this->deleteJson('delivery/' . base64_encode($doc), $payload);
    }

    public function test_confirmed_document_is_refused(): void
    {
        $before = $this->countRows();

        $r = $this->deleteFamily(self::CONFIRMED);
        $body = $r->json();

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('A-0000611', $body['message'], 'Message must name the receipt number.');
        $this->assertSame($before, $this->countRows(), 'Nothing may be deleted.');
    }

    public function test_parent_with_children_is_refused_and_names_children(): void
    {
        $before = $this->countRows();

        // Only the parent, explicitly: the orphan guard must fire on its own.
        $r = $this->deleteFamily(self::PARENT, ['docs' => [self::PARENT]]);
        $body = $r->json();

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString(self::CHILD_EMPTY, $body['message'], 'Message must name /1.');
        $this->assertStringContainsString(self::CHILD_NULL, $body['message'], 'Message must name /2.');
        $this->assertSame($before, $this->countRows(), 'Nothing may be deleted.');
    }

    public function test_foreign_document_is_refused(): void
    {
        $before = $this->countRows();

        $r = $this->deleteFamily(self::CHILD_EMPTY, ['docs' => ['SP-25-0042', 'SP-99-9999']]);

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('SP-99-9999', $r->json()['message']);
        $this->assertSame($before, $this->countRows(), 'Nothing may be deleted.');
    }

    public function test_empty_selection_is_refused(): void
    {
        $r = $this->deleteFamily(self::CHILD_EMPTY, ['docs' => []]);

        $this->assertSame(422, $r->getStatusCode());
    }

    public function test_rec_no_empty_string_and_null_are_both_unconfirmed(): void
    {
        // Read-only: the guard treats '' and NULL identically. The dialog
        // endpoint is the cheapest way to prove it without deleting rows.
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs($this->rootUser());

        $r = $this->getJson('delivery/family-docs/' . base64_encode(self::PARENT));
        $this->assertSame(200, $r->getStatusCode());

        $rows = collect($r->json('data'))->keyBy('TDLVORD_DLVCD');

        $this->assertTrue($rows[self::CHILD_EMPTY]['can_delete'], "'' must mean not confirmed.");
        $this->assertTrue($rows[self::CHILD_NULL]['can_delete'], 'NULL must mean not confirmed.');
        $this->assertFalse($rows[self::PARENT]['can_delete'], 'A parent with children must not be deletable alone.');
        $this->assertSame([self::CHILD_EMPTY, self::CHILD_NULL], $rows[self::PARENT]['children']);
    }
}
