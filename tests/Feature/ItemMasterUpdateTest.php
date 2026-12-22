<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_d716d13d — Item Master edit must PUT item/{id} (update()), not POST item
 * (simpan(), which now refuses an existing code with 406 "sudah terdaftar").
 *
 * t_dff6dfa2 — an empty Model/Spec is stored as NULL, not '-'; MITM_MODEL is
 * nullable (migration 2026_12_16_000001).
 *
 * (a) update() persists and answers 200, not 406;
 * (b) update() stores a cleared/blank Model/Spec as NULL;
 * (c) create (POST item) stores a blank Model/Spec as NULL;
 * (d) update() enforces the same required fields as simpan() with a 406;
 * (e) create still refuses a duplicate code with 406;
 * (f) update() only touches the caller's branch.
 *
 * Fixture rows are ZZUPD-prefixed and deleted in tearDown().
 */
class ItemMasterUpdateTest extends TestCase
{
    private const CG = 'connect_jos_jatcv';
    private const BRANCH = '101';

    private const CODE = 'ZZUPD-001';
    private const NEW_CODE = 'ZZNEW-001';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        $this->user = User::where('active', 1)
            ->where('branch', self::BRANCH)
            ->firstOrFail();

        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs($this->user);

        $this->cleanup();
        DB::connection(self::CG)->table('M_ITM')->insert([
            'MITM_ITMCD'   => self::CODE,
            'MITM_BRANCH'  => self::BRANCH,
            'MITM_ITMNM'   => 'ZZUPD ORIGINAL NAME',
            'MITM_ITMTYPE' => 1,
            'MITM_STKUOM'  => 'BOTOL',
            'MITM_MODEL'   => 'ZZ-MODEL',
            'MITM_SPEC'    => 'ZZ-SPEC',
            'MITM_BRAND'   => 'ZZ-BRAND',
            'MITM_ITMCAT'  => 'ZZ-CAT',
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function cleanup(): void
    {
        DB::connection(self::CG)->table('M_ITM')
            ->whereIn('MITM_ITMCD', [self::CODE, self::NEW_CODE])
            ->delete();
    }

    private function row(string $code = self::CODE): ?object
    {
        return DB::connection(self::CG)->table('M_ITM')
            ->where('MITM_ITMCD', $code)
            ->where('MITM_BRANCH', self::BRANCH)
            ->first();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'MITM_ITMCD'   => self::CODE,
            'MITM_ITMNM'   => 'ZZUPD RENAMED',
            'MITM_STKUOM'  => 'BOTOL',
            'MITM_ITMTYPE' => 1,
            'MITM_BRAND'   => 'ZZ-BRAND',
            'MITM_MODEL'   => 'ZZ-MODEL-NEW',
            'MITM_SPEC'    => 'ZZ-SPEC-NEW',
            'MITM_ITMCAT'  => 'ZZ-CAT',
            'MITM_COACD'   => null,
        ], $overrides);
    }

    private function putItem($payload, ?string $code = null)
    {
        return $this->putJson('item/' . base64_encode($code ?? self::CODE), $payload);
    }

    /** (a) AC1: a normal edit persists and answers 200, not 406. */
    public function test_edit_persists_via_put(): void
    {
        $r = $this->putItem($this->payload());

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('OK', $r->json('msg'));

        $row = $this->row();
        $this->assertSame('ZZUPD RENAMED', $row->MITM_ITMNM);
        $this->assertSame('ZZ-MODEL-NEW', $row->MITM_MODEL);
        $this->assertSame('ZZ-SPEC-NEW', $row->MITM_SPEC);
    }

    /** (b1) AC2: clearing Model/Spec stores NULL, not '-'. */
    public function test_cleared_model_and_spec_are_stored_as_null(): void
    {
        $r = $this->putItem($this->payload(['MITM_MODEL' => '', 'MITM_SPEC' => '']));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        $row = $this->row();
        $this->assertNull($row->MITM_MODEL, 'Cleared model must be NULL.');
        $this->assertNull($row->MITM_SPEC, 'Cleared spec must be NULL.');
    }

    /** (b2) null and whitespace-only Model/Spec behave like the empty string. */
    public function test_null_and_blank_model_and_spec_are_stored_as_null(): void
    {
        $r = $this->putItem($this->payload(['MITM_MODEL' => null, 'MITM_SPEC' => null]));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertNull($this->row()->MITM_MODEL);
        $this->assertNull($this->row()->MITM_SPEC);

        $r = $this->putItem($this->payload(['MITM_MODEL' => '   ', 'MITM_SPEC' => '   ']));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertNull($this->row()->MITM_MODEL);
        $this->assertNull($this->row()->MITM_SPEC);
    }

    /** (c) create still works and stores a blank Model/Spec as NULL. */
    public function test_create_with_blank_model_and_spec_stores_null(): void
    {
        $r = $this->postJson('item', $this->payload([
            'MITM_ITMCD' => self::NEW_CODE,
            'MITM_ITMNM' => 'ZZNEW ITEM NAME',
            'MITM_MODEL' => '',
            'MITM_SPEC'  => '',
        ]));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('OK', $r->json('msg'));

        $row = $this->row(self::NEW_CODE);
        $this->assertNotNull($row, 'Create did not write the row.');
        $this->assertNull($row->MITM_MODEL, 'New item with blank model must store NULL.');
        $this->assertNull($row->MITM_SPEC, 'New item with blank spec must store NULL.');
    }

    /** (d) missing required field answers 406 with the validator bag. */
    public function test_missing_required_field_is_rejected_with_406(): void
    {
        foreach (['MITM_ITMNM', 'MITM_STKUOM', 'MITM_ITMTYPE', 'MITM_ITMCAT'] as $field) {
            $r = $this->putItem($this->payload([$field => '']));

            $this->assertSame(406, $r->getStatusCode(), "$field empty was accepted: " . $r->getContent());
            $this->assertArrayHasKey($field, $r->json(), "406 body must name $field.");
        }

        // Nothing was written.
        $this->assertSame('ZZUPD ORIGINAL NAME', $this->row()->MITM_ITMNM);
    }

    /** (e) AC3: create keeps refusing a duplicate code with 406. */
    public function test_create_with_existing_code_still_answers_406(): void
    {
        $r = $this->postJson('item', $this->payload());

        $this->assertSame(406, $r->getStatusCode(), $r->getContent());
        $this->assertStringContainsString(self::CODE, $r->json('0.0'), 'Message must name the code.');
        $this->assertStringContainsString('sudah terdaftar', $r->json('0.0'));
    }

    /** (f) another code in the same branch must not be touched by this edit. */
    public function test_update_is_scoped_to_the_encoded_code(): void
    {
        $r = $this->putItem($this->payload(['MITM_ITMCD' => 'ZZUPD-OTHER']));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        // The body's MITM_ITMCD is irrelevant: the id in the URL wins.
        $this->assertSame('ZZUPD RENAMED', $this->row()->MITM_ITMNM);
        $this->assertSame(0, DB::connection(self::CG)->table('M_ITM')
            ->where('MITM_ITMCD', 'ZZUPD-OTHER')->count());
    }
}
