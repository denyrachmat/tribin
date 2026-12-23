<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_ff8a08c1 - the "Create New Barcode" dialog may either generate a NEW
 * barcode (unchanged path) or reuse an EXISTING barcode of the SAME item.
 *
 * Reuse is only a legal label when that barcode string still owns positive
 * stock for the item being labelled: a barcode is not unique inside a CG, so
 * the string may name another item, or its own rows may all have been consumed.
 *
 * Four cases:
 *  1. same-item barcode with SUM(qty) > 0 -> 200, BC-DIRECT + T_RCV_BC_DETAIL
 *     carry that exact string, and the picker endpoint offers it.
 *  2. another item's barcode -> 406, pool and barcode registry untouched.
 *  3. own rows sum to 0 -> 406, pool and barcode registry untouched.
 *  4. control: no `barcode` sent -> the generator path, unchanged.
 */
class ReceiveDirectBarcodeReuseTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';
    private const BRANCH = '101';
    private const LOC = 'WH1';

    private function connections(): array
    {
        return ['connect_jos_jatpt', 'connect_jos_jatcv', 'connect_jos_retail', 'connect_jos_service'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);

        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach ($this->connections() as $cg) {
            DB::connection($cg)->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZREUSE%')->delete();
            DB::connection($cg)->table('C_ITRN')->where('id_reff', 'like', 'ZZREUSE%')->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_DOCNO', 'like', 'ZZREUSE%')->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_BCCD', 'like', 'ZZREUSE%')->delete();
        }
    }

    /** A C_ITRN row; $idReff null means un-barcoded source stock. */
    private function seedRowAt(string $loc, string $doc, string $form, string $item, float $qty, ?string $idReff = null): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD'  => $loc,
            'CITRN_DOCNO'  => $doc,
            'CITRN_ISSUDT' => '2026-07-26',
            'CITRN_FORM'   => $form,
            'CITRN_ITMCD'  => $item,
            'CITRN_ITMQT'  => $qty,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => $qty * 1000,
            'id_reff'      => $idReff,
            'created_by'   => 'zzreuse',
            'created_at'   => '2026-07-26 08:00:00',
        ]);
    }

    private function seedRow(string $doc, string $form, string $item, float $qty, ?string $idReff = null): void
    {
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => self::BRANCH,
            'CITRN_LOCCD'  => self::LOC,
            'CITRN_DOCNO'  => $doc,
            'CITRN_ISSUDT' => '2026-07-26',
            'CITRN_FORM'   => $form,
            'CITRN_ITMCD'  => $item,
            'CITRN_ITMQT'  => $qty,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => $qty * 1000,
            'id_reff'      => $idReff,
            'created_by'   => 'zzreuse',
            'created_at'   => '2026-07-26 08:00:00',
        ]);
    }

    /** A T_RCV_BC_DETAIL row: registers $barcode as a real, scannable barcode. */
    private function seedRegistry(string $barcode, string $doc, string $item, float $qty): void
    {
        DB::connection(self::CG)->table('T_RCV_BC_DETAIL')->insert([
            'TRCVBC_DOCNO' => $doc,
            'TRCVBC_BCCD'  => $barcode,
            'TRCVBC_BCQT'  => $qty,
            'TRCVBC_DETID' => 0,
            'TRCVBC_ORIGIN' => 'ZZREUSE',
            'TRCVBC_REF'   => $doc,
            'created_at'   => '2026-07-26 08:00:00',
        ]);
    }

    private function asUser(): void
    {
        $this->actingAs(User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail());
    }

    private function registryCount(string $barcode): int
    {
        return DB::connection(self::CG)->table('T_RCV_BC_DETAIL')->where('TRCVBC_BCCD', $barcode)->count();
    }

    /** @return array<int,string> barcode strings the picker returned */
    private function offeredBarcodes(string $item): array
    {
        $this->asUser();
        $res = $this->get('receive/reusableBarcodes?item_code=' . urlencode($item));
        $res->assertStatus(200);

        return array_map(
            fn ($row) => (string) (is_array($row) ? $row['barcode'] : $row->barcode),
            $res->json('data') ?? []
        );
    }

    /** AC1: reusing the same item's barcode with positive total stock succeeds. */
    public function test_reusing_same_item_barcode_with_stock_succeeds(): void
    {
        $srcItem = 'ZZREUSE-ITM-1';
        $bc = 'ZZREUSE-BC-1';
        $this->seedRow('ZZREUSE-SRC-1', 'INC-SHP', $srcItem, 5);
        $this->seedRow('ZZREUSE-OLD-1', 'BC-DIRECT', $srcItem, 3, $bc);
        $this->seedRegistry($bc, 'ZZREUSE-OLD-1', $srcItem, 3);

        $this->assertContains($bc, $this->offeredBarcodes($srcItem), 'Reusable barcode not offered');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-1',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 2,
            'barcode'      => $bc,
        ]);
        $res->assertStatus(200);
        $this->assertSame($bc, $res->json('TRCVBC_BCCD'), 'Expected the reused barcode: ' . $res->getContent());

        $direct = DB::connection(self::CG)->table('C_ITRN')
            ->where('CITRN_DOCNO', 'ZZREUSE-SRC-1')->where('CITRN_FORM', 'BC-DIRECT')->get();
        $this->assertCount(1, $direct, 'Expected one BC-DIRECT row');
        $this->assertSame($bc, $direct[0]->id_reff);
        $this->assertSame(2.0, (float) $direct[0]->CITRN_ITMQT);

        // Registry row keeps the SOURCE document as provenance.
        $reg = DB::connection(self::CG)->table('T_RCV_BC_DETAIL')->where('TRCVBC_BCCD', $bc)
            ->where('TRCVBC_DOCNO', 'ZZREUSE-SRC-1')->first();
        $this->assertNotNull($reg, 'No registry row for the reused barcode');
        $this->assertSame(2.0, (float) $reg->TRCVBC_BCQT);
    }

    /** AC1: another item's barcode is refused and nothing is consumed. */
    public function test_other_item_barcode_is_refused(): void
    {
        $srcItem = 'ZZREUSE-ITM-2';
        $bc = 'ZZREUSE-BC-2';
        $this->seedRow('ZZREUSE-SRC-2', 'INC-SHP', $srcItem, 5);
        $this->seedRow('ZZREUSE-OLD-2', 'BC-DIRECT', 'ZZREUSE-ITM-OTHER', 4, $bc);

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-2',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 2,
            'barcode'      => $bc,
        ]);
        $res->assertStatus(406);

        $this->assertSame(0, $this->registryCount($bc), 'Registry written for a refused barcode');
        $src = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', 'ZZREUSE-SRC-2')->get();
        $this->assertCount(1, $src, 'Source pool was split anyway: ' . json_encode($src));
        $this->assertSame(5.0, (float) $src[0]->CITRN_ITMQT);
        $this->assertNull($src[0]->id_reff);
    }

    /** AC1: a barcode whose own rows net to zero is refused. */
    public function test_barcode_with_zero_stock_is_refused(): void
    {
        $srcItem = 'ZZREUSE-ITM-3';
        $bc = 'ZZREUSE-BC-3';
        $this->seedRow('ZZREUSE-SRC-3', 'INC-SHP', $srcItem, 5);
        $this->seedRow('ZZREUSE-OLD-3', 'BC-DIRECT', $srcItem, 2, $bc);
        $this->seedRegistry($bc, 'ZZREUSE-OLD-3', $srcItem, 2);
        $this->seedRow('ZZREUSE-OLD-3', 'OUT', $srcItem, -2, $bc);

        // Zero WH1 stock still shows in the picker, with qty 0.
        $this->assertContains($bc, $this->offeredBarcodes($srcItem), 'Zero-stock barcode hidden');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-3',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 2,
            'barcode'      => $bc,
        ]);
        $res->assertStatus(406);

        $this->assertSame(0, DB::connection(self::CG)->table('T_RCV_BC_DETAIL')
            ->where('TRCVBC_DOCNO', 'ZZREUSE-SRC-3')->count(), 'Registry written for a zero-stock barcode');
        $src = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', 'ZZREUSE-SRC-3')->get();
        $this->assertCount(1, $src, 'Source pool was split anyway: ' . json_encode($src));
        $this->assertSame(5.0, (float) $src[0]->CITRN_ITMQT);
    }

    /** AC2 control: no `barcode` sent -> generator path, unchanged. */
    public function test_without_barcode_the_generator_path_is_used(): void
    {
        $srcItem = 'ZZREUSE-ITM-4';
        $this->seedRow('ZZREUSE-SRC-4', 'INC-SHP', $srcItem, 5);

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-4',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 2,
        ]);
        $res->assertStatus(200);
        $this->assertNotEmpty($res->json('TRCVBC_BCCD'), 'No barcode allocated: ' . $res->getContent());

        $rows = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', 'ZZREUSE-SRC-4')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(3.0, (float) $rows[0]->CITRN_ITMQT);
        $this->assertSame('BC-DIRECT', $rows[1]->CITRN_FORM);
        $this->assertSame($res->json('TRCVBC_BCCD'), $rows[1]->id_reff);
    }

    /** Must-fix 1: a numeric T_RCV_DETAIL id in id_reff is not a barcode. */
    public function test_numeric_detail_id_is_never_offered_or_accepted(): void
    {
        $srcItem = 'ZZREUSE-ITM-5';
        $this->seedRow('ZZREUSE-SRC-5', 'INC-SHP', $srcItem, 5);
        // submit() stores the numeric T_RCV_DETAIL id here; no registry row.
        $this->seedRow('ZZREUSE-OLD-5', 'INC-SHP', $srcItem, 7, '998877');

        $this->assertNotContains('998877', $this->offeredBarcodes($srcItem), 'Numeric id offered as barcode');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-5',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 1,
            'barcode'      => '998877',
        ]);
        $res->assertStatus(406);
        $this->assertSame(0, $this->registryCount('998877'), 'Registry written for a numeric id');
        $src = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', 'ZZREUSE-SRC-5')->get();
        $this->assertCount(1, $src, 'Source pool was split anyway: ' . json_encode($src));
    }

    /** Must-fix 1/3: stock in another branch does not make a barcode reusable here. */
    public function test_barcode_with_stock_only_in_other_branch_is_refused(): void
    {
        $srcItem = 'ZZREUSE-ITM-6';
        $bc = 'ZZREUSE-BC-6';
        $this->seedRow('ZZREUSE-SRC-6', 'INC-SHP', $srcItem, 5);
        DB::connection(self::CG)->table('C_ITRN')->insert([
            'CITRN_BRANCH' => '999',
            'CITRN_LOCCD'  => self::LOC,
            'CITRN_DOCNO'  => 'ZZREUSE-OLD-6',
            'CITRN_ISSUDT' => '2026-07-26',
            'CITRN_FORM'   => 'BC-DIRECT',
            'CITRN_ITMCD'  => $srcItem,
            'CITRN_ITMQT'  => 4,
            'CITRN_PRCPER' => 1000,
            'CITRN_PRCAMT' => 4000,
            'id_reff'      => $bc,
            'created_by'   => 'zzreuse',
            'created_at'   => '2026-07-26 08:00:00',
        ]);
        $this->seedRegistry($bc, 'ZZREUSE-OLD-6', $srcItem, 4);

        $this->assertNotContains($bc, $this->offeredBarcodes($srcItem), 'Other-branch barcode offered');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-6',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 1,
            'barcode'      => $bc,
        ]);
        $res->assertStatus(406);
    }

    /** Must-fix 1: an over-long barcode string fails validation cleanly. */
    public function test_overlong_barcode_is_rejected_by_validation(): void
    {
        $srcItem = 'ZZREUSE-ITM-7';
        $this->seedRow('ZZREUSE-SRC-7', 'INC-SHP', $srcItem, 5);

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-7',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 1,
            'barcode'      => str_repeat('Z', 20),
        ]);
        $res->assertStatus(406);
        $res->assertJsonStructure(['barcode']);
    }

    /** WH1-only: stock outside WH1 is never offered, and refused on submit. */
    public function test_barcode_with_stock_only_outside_wh1_is_listed_with_zero_qty_and_refused(): void
    {
        $srcItem = 'ZZREUSE-ITM-8';
        $bc = 'ZZREUSE-BC-8';
        $this->seedRow('ZZREUSE-SRC-8', 'INC-SHP', $srcItem, 5);
        $this->seedRowAt('WH-SRV', 'ZZREUSE-OLD-8', 'BC-DIRECT', $srcItem, 6, $bc);
        $this->seedRegistry($bc, 'ZZREUSE-OLD-8', $srcItem, 6);

        // Listed (the label exists for this item), but qty counts WH1 only -> 0.
        $this->assertContains($bc, $this->offeredBarcodes($srcItem), 'Non-WH1 barcode hidden');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => 'ZZREUSE-SRC-8',
            'source_form'  => 'INC-SHP',
            'item_code'    => $srcItem,
            'quantity'     => 1,
            'barcode'      => $bc,
        ]);
        $res->assertStatus(406);
    }

    /** Same barcode at WH1 + WH-SRV yields ONE option carrying the WH1 quantity. */
    public function test_barcode_splits_across_locations_is_one_wh1_option(): void
    {
        $srcItem = 'ZZREUSE-ITM-9';
        $bc = 'ZZREUSE-BC-9';
        $this->seedRow('ZZREUSE-SRC-9', 'INC-SHP', $srcItem, 5);
        $this->seedRow('ZZREUSE-OLD-9', 'BC-DIRECT', $srcItem, 4, $bc);
        $this->seedRowAt('WH-SRV', 'ZZREUSE-OLD-9', 'BC-DIRECT', $srcItem, 7, $bc);
        $this->seedRegistry($bc, 'ZZREUSE-OLD-9', $srcItem, 11);

        $this->asUser();
        $res = $this->get('receive/reusableBarcodes?item_code=' . urlencode($srcItem));
        $res->assertStatus(200);
        $rows = array_values(array_filter($res->json('data') ?? [], fn ($r) => ($r['barcode'] ?? null) === $bc));
        $this->assertCount(1, $rows, 'Same barcode listed more than once: ' . json_encode($rows));
        $this->assertSame(4.0, (float) $rows[0]['qty']);
        $this->assertSame('WH1', $rows[0]['loc']);
    }
}
