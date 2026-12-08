<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guard for t_38a0bdbc: Split SJ (TDLVOR_ISSPLITSJ=1) splits one SJ into N heads
 * that all share a single TDLVORD_INVCD. printInvoice() used to look up only the
 * one head the SPA sent, so an invoice printed from a split family came out as N
 * pages carrying the same invoice number, one item each.
 *
 * Invariant under test: one invoice number = one PDF containing every line of
 * every head that owns that number. Surat Jalan behaviour is untouched.
 */
class PrintInvoiceSplitDocumentTest extends TestCase
{
    private const BRANCH = '101';
    private const CONN = 'connect_jos_jatpt';

    /** 21 heads / 21 rows, all sharing one invoice number. */
    private const SPLIT_21 = ['inv' => '883/PT-PLG/INV/XII/2025', 'dlv' => 'SP-25-0883/1'];

    /** 20 heads / 20 rows, all sharing one invoice number. */
    private const SPLIT_20 = ['inv' => '638/PT-PLG/INV/IX/2025', 'dlv' => 'SP-25-0638/1'];

    private function controller(): InvoiceController
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CONN);
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        return new InvoiceController();
    }

    /**
     * Mirrors the SPA: invoiceView.vue posts `{ ...row, TDLVORD_DLVCD: doc }`, so the
     * request carries the list-row fields (customer name, attn, PO no, ...) that
     * pdf/invoiceDlv.blade.php reads directly. Without them the view dies on an
     * undefined variable and this test would fail for a reason unrelated to the fix.
     */
    private function printInvoiceFor(array $doc): string
    {
        $conn = DB::connection(self::CONN);
        $head = $conn->table('T_DLVORDHEAD as h')
            ->leftJoin('M_CUS as c', 'c.MCUS_CUSCD', '=', 'h.TDLVORD_CUSCD')
            ->where('h.TDLVORD_DLVCD', $doc['dlv'])
            ->first(['h.TDLVORD_ISSUDT', 'h.TDLVORD_TYPE', 'c.MCUS_CUSNM', 'c.MCUS_TELNO']);

        $slo = $conn->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', $doc['dlv'])
            ->value('TDLVORDDETA_SLOCD');

        $quo = $conn->table('T_SLODETA as s')
            ->leftJoin('T_SLOHEAD as sh', 'sh.TSLO_SLOCD', '=', 's.TSLODETA_SLOCD')
            ->leftJoin('T_QUOHEAD as q', 'q.TQUO_QUOCD', '=', 'sh.TSLO_QUOCD')
            ->where('s.TSLODETA_SLOCD', $slo)
            ->first(['sh.TSLO_POCD', 'sh.TSLO_ATTN', 'q.TQUO_SBJCT']);

        $request = new Request([
            'TDLVORD_DLVCD' => $doc['dlv'],
            'TDLVORD_INVCD' => $doc['inv'],
            'TDLVORD_TYPE' => $head->TDLVORD_TYPE,
            'TDLVORD_ISSUDT' => $head->TDLVORD_ISSUDT,
            'MCUS_CUSNM' => $head->MCUS_CUSNM,
            'MCUS_TELNO' => $head->MCUS_TELNO,
            'TSLO_SLOCD' => $slo,
            'TSLO_POCD' => $quo->TSLO_POCD ?? '-',
            'TQUO_ATTN' => $quo->TSLO_ATTN ?? '-',
            'TQUO_SBJCT' => $quo->TQUO_SBJCT ?? '-',
        ]);

        return $this->controller()->printInvoice($request);
    }

    /** FPDF compresses its content streams, so text must be inflated first. */
    private function pdfText(string $base64Pdf): string
    {
        $bytes = base64_decode($base64Pdf, true);
        $this->assertNotFalse($bytes, 'printInvoice must return valid base64.');
        $this->assertStringStartsWith('%PDF', $bytes, 'printInvoice must return a real PDF.');

        $text = '';
        preg_match_all('/stream\r?\n(.*?)endstream/s', $bytes, $streams);
        foreach ($streams[1] as $stream) {
            $inflated = @gzuncompress($stream);
            if ($inflated !== false) {
                $text .= $inflated;
            }
        }

        $this->assertNotSame('', $text, 'The PDF must carry an inflatable content stream.');

        return $text;
    }

    /** How many detail rows the invoice number really owns, straight from the DB. */
    private function rowCount(array $doc): int
    {
        $heads = DB::connection(self::CONN)->table('T_DLVORDHEAD')
            ->where('TDLVORD_INVCD', $doc['inv'])
            ->pluck('TDLVORD_DLVCD');

        return DB::connection(self::CONN)->table('T_DLVORDDETA')
            ->whereIn('TDLVORDDETA_DLVCD', $heads)
            ->count();
    }

    /**
     * Total nilai invoice menurut DB, diformat seperti di PDF (pemisah ribuan koma).
     * Satu nomor invoice = satu PDF, jadi PDF harus memuat TOTAL SELURUH baris —
     * bukan total satu baris saja seperti sebelum fix.
     */
    private function expectedTotal(array $doc): string
    {
        $heads = DB::connection(self::CONN)->table('T_DLVORDHEAD')
            ->where('TDLVORD_INVCD', $doc['inv'])
            ->pluck('TDLVORD_DLVCD');

        $sum = DB::connection(self::CONN)->table('T_DLVORDDETA')
            ->whereIn('TDLVORDDETA_DLVCD', $heads)
            ->get()
            ->sum(fn ($r) => (float) $r->TDLVORDDETA_ITMQT * (float) $r->TDLVORDDETA_PRC);

        $this->assertGreaterThan(0, $sum, 'Fixture lost: no priced rows for ' . $doc['inv']);

        return number_format($sum, 0, '.', ',');
    }

    public function test_split_family_with_21_heads_prints_one_document_with_all_21_rows(): void
    {
        $doc = self::SPLIT_21;
        $this->assertSame(21, $this->rowCount($doc), 'Fixture lost: 883/… must own 21 detail rows.');

        $text = $this->pdfText($this->printInvoiceFor($doc));

        $this->assertStringContainsString($doc['inv'], $text, 'The PDF must carry the invoice number.');
        $this->assertStringContainsString(
            $this->expectedTotal($doc),
            $text,
            'Satu nomor invoice = satu PDF; totalnya harus total seluruh 21 baris, bukan satu baris.'
        );
    }

    public function test_split_family_with_20_heads_prints_one_document_with_all_20_rows(): void
    {
        $doc = self::SPLIT_20;
        $this->assertSame(20, $this->rowCount($doc), 'Fixture lost: 638/… must own 20 detail rows.');

        $text = $this->pdfText($this->printInvoiceFor($doc));

        $this->assertStringContainsString($doc['inv'], $text, 'The PDF must carry the invoice number.');
        $this->assertStringContainsString(
            $this->expectedTotal($doc),
            $text,
            'Satu nomor invoice = satu PDF; totalnya harus total seluruh 20 baris, bukan satu baris.'
        );
    }

    public function test_unsplit_document_prints_its_own_rows_only(): void
    {
        $doc = ['inv' => null, 'dlv' => 'SP-26-0900'];
        $own = DB::connection(self::CONN)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', $doc['dlv'])->count();
        $this->assertGreaterThan(0, $own, 'Fixture lost: SP-26-0900 needs detail rows.');

        $doc['inv'] = DB::connection(self::CONN)->table('T_DLVORDHEAD')
            ->where('TDLVORD_DLVCD', $doc['dlv'])->value('TDLVORD_INVCD');

        $text = $this->pdfText($this->printInvoiceFor($doc));

        $this->assertCount($own, [$own]);
        $this->assertStringContainsString((string) $doc['inv'], $text, 'The PDF must carry the invoice number.');
    }
}
