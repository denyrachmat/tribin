<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * t_1b8292a2 - an ADJ-INC / ADJ-OUT row is not a receiving document, so it must
 * never be offered as a barcode source and a direct POST naming one must fail.
 *
 * Before this the picker only looked at `id_reff IS NULL`, so the 1.026 ADJ rows
 * whose barcodes were stripped in t_3437afbb showed up in the "Tersedia" pool
 * (production: 6.570,43 across 526 pools) and could be labelled a second time
 * from stock that has no physical goods behind it.
 *
 * Three cases, the third being the control: a normal INC-SHP row must still be
 * listed and still be labelable, so the fix is an exclusion and not a blanket
 * outage of direct barcoding.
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
    private function seedPool(string $doc, string $form, string $item, float $qty): void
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
            'id_reff'      => null,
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

    /** AC1: the picker hides ADJ-IN *and* ADJ-OUT pools. */
    public function test_adjustment_pools_are_not_offered(): void
    {
        $this->seedPool('ZZADJBC-INC', 'ADJ-INC', 'ZZADJBC-ITM-1', 5);
        $this->seedPool('ZZADJBC-OUT', 'ADJ-OUT', 'ZZADJBC-ITM-2', 5);

        $docs = $this->pickerDocnos('ZZADJBC');

        $this->assertNotContains('ZZADJBC-INC', $docs, 'ADJ-INC pool still offered: ' . json_encode($docs));
        $this->assertNotContains('ZZADJBC-OUT', $docs, 'ADJ-OUT pool still offered: ' . json_encode($docs));
    }

    /** AC2: a direct POST naming an ADJ source is rejected, not silently accepted. */
    public function test_submitting_an_adjustment_source_is_rejected(): void
    {
        $doc = 'ZZADJBC-SUBMIT';
        $item = 'ZZADJBC-ITM-3';
        $this->seedPool($doc, 'ADJ-INC', $item, 5);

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
        $this->assertSame(0, $bcCount, 'A barcode was written for an ADJ source');

        // The source row is untouched: no split, no labelled row.
        $rows = DB::connection(self::CG)->table('C_ITRN')->where('CITRN_DOCNO', $doc)->get();
        $this->assertCount(1, $rows, 'The ADJ pool row was consumed anyway: ' . json_encode($rows));
        $this->assertNull($rows[0]->id_reff);
        $this->assertSame(5.0, (float) $rows[0]->CITRN_ITMQT);
    }

    /** Control: a real receiving pool is still listed and still labelable. */
    public function test_receiving_pool_still_works(): void
    {
        $doc = 'ZZADJBC-CTRL';
        $item = 'ZZADJBC-ITM-4';
        $this->seedPool($doc, 'INC-SHP', $item, 5);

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
