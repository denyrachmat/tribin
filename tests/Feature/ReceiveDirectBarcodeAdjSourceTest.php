<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_f2ce946b - ADJ stock IS a legal barcode source (pre-system stock enters the
 * ledger through ADJ), except a row that already has a barcoded ADJ twin at the
 * same docno+item+location: t_3437afbb nulled id_reff on 732 such duplicates, so
 * opening ADJ blindly would re-run the double-count of t_1b8292a2.
 *
 * Three cases:
 *  1. ADJ-INC with NO barcoded twin -> offered by the picker AND accepted on POST.
 *  2. ADJ-INC WITH a barcoded twin    -> rejected, 406, source row untouched.
 *  3. Control: INC-SHP still offered and still labelable (partial labelling is a
 *     normal flow for non-ADJ forms, so the twin rule must not touch it).
 */
class ReceiveDirectBarcodeAdjSourceTest extends TestCase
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
            DB::connection($cg)->table('C_ITRN')->where('CITRN_DOCNO', 'like', 'ZZADJBC%')->delete();
            DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_DOCNO', 'like', 'ZZADJBC%')->delete();
        }
    }

    /** An un-barcoded WH1 pool row owned by a document of the given form. */
    private function seedPool(string $doc, string $form, string $item, float $qty, ?string $idReff = null): void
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
            'created_by'   => 'zzadjbc',
            'created_at'   => '2026-07-26 08:00:00',
        ]);
    }

    private function asUser(): void
    {
        $this->actingAs(User::where('branch', self::BRANCH)->where('active', 1)->firstOrFail());
    }

    /** @return array<int,string> source_docno values the picker returned */
    private function pickerDocnos(string $term): array
    {
        $this->asUser();
        $res = $this->get('receive/unbarcodedSourcePools?q=' . urlencode($term) . '&per_page=500');
        $res->assertStatus(200);

        return array_map(
            fn ($row) => (string) (is_array($row) ? $row['source_docno'] : $row->source_docno),
            $res->json('data') ?? []
        );
    }

    /** AC1: an ADJ-INC pool with no barcoded twin is offered and can be labelled. */
    public function test_adjustment_pool_without_twin_is_offered_and_labelable(): void
    {
        $doc = 'ZZADJBC-INC';
        $item = 'ZZADJBC-ITM-1';
        $this->seedPool($doc, 'ADJ-INC', $item, 5);

        $this->assertContains(
            $doc,
            $this->pickerDocnos('ZZADJBC'),
            'ADJ-INC pool with no barcoded twin must be offered'
        );

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => $doc,
            'source_form'  => 'ADJ-INC',
            'item_code'    => $item,
            'quantity'     => 2,
        ]);
        $res->assertStatus(200);
        $this->assertNotEmpty($res->json('TRCVBC_BCCD'), 'No barcode allocated: ' . $res->getContent());

        // 2 labelled off the pool, 3 left un-barcoded on the source row.
        $rows = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', $doc)->orderBy('id')->get();
        $this->assertCount(2, $rows, 'Expected one source remainder + one BC-DIRECT row: ' . json_encode($rows));
        $this->assertSame(3.0, (float) $rows[0]->CITRN_ITMQT);
        $this->assertNull($rows[0]->id_reff);
        $this->assertSame('BC-DIRECT', $rows[1]->CITRN_FORM);
        $this->assertSame(2.0, (float) $rows[1]->CITRN_ITMQT);
        $this->assertSame($res->json('TRCVBC_BCCD'), $rows[1]->id_reff);
    }

    /** AC2: an ADJ-INC pool shadowed by a barcoded twin is hidden and rejected. */
    public function test_adjustment_pool_with_barcoded_twin_is_hidden_and_rejected(): void
    {
        $doc = 'ZZADJBC-TWIN';
        $item = 'ZZADJBC-ITM-2';
        $this->seedPool($doc, 'ADJ-INC', $item, 5);
        // the barcoded twin t_3437afbb left behind: same docno+item+location
        $this->seedPool($doc, 'ADJ-INC', $item, 5, 'ZZADJBC-BC-1');

        $docs = $this->pickerDocnos('ZZADJBC');
        $this->assertNotContains($doc, $docs, 'ADJ-INC pool with a barcoded twin still offered: ' . json_encode($docs));

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => $doc,
            'source_form'  => 'ADJ-INC',
            'item_code'    => $item,
            'quantity'     => 1,
        ]);
        $res->assertStatus(406);

        $bcCount = DB::connection(self::CG)->table('T_RCV_BC_DETAIL')
            ->where('TRCVBC_DOCNO', 'like', 'ZZADJBC%')->count();
        $this->assertSame(0, $bcCount, 'A barcode was written for a shadowed ADJ source');

        // No split: still exactly the two seeded rows, the NULL one still 5 qty.
        $rows = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', $doc)->orderBy('id')->get();
        $this->assertCount(2, $rows, 'The shadowed ADJ pool was consumed anyway: ' . json_encode($rows));
        $this->assertNull($rows[0]->id_reff);
        $this->assertSame(5.0, (float) $rows[0]->CITRN_ITMQT);
    }

    /** Control: a real receiving pool is still listed and still labelable. */
    public function test_receiving_pool_still_works(): void
    {
        $doc = 'ZZADJBC-CTRL';
        $item = 'ZZADJBC-ITM-3';
        $this->seedPool($doc, 'INC-SHP', $item, 5);
        // A barcoded sibling at the same key must NOT disqualify a non-ADJ form:
        // that is exactly what partial labelling leaves behind.
        $this->seedPool($doc, 'INC-SHP', $item, 5, 'ZZADJBC-BC-2');

        $this->assertContains($doc, $this->pickerDocnos('ZZADJBC'), 'Receiving pool went missing from the picker');

        $this->asUser();
        $res = $this->post('receive/saveDirectBarcode', [
            'source_docno' => $doc,
            'source_form'  => 'INC-SHP',
            'item_code'    => $item,
            'quantity'     => 2,
        ]);
        $res->assertStatus(200);
        $this->assertNotEmpty($res->json('TRCVBC_BCCD'), 'No barcode allocated: ' . $res->getContent());
    }
}
