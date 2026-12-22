<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guard for t_54cfba96: printKwitansi() filtered details by the single split
 * number (TDLVORDDETA_DLVCD = 'SP-…/1'), so a split SJ (TDLVOR_ISSPLITSJ=1)
 * whose heads share ONE TDLVORD_INVCD printed one head's qty and value while
 * the invoice printed all of them. The kwitansi must total every head owning
 * the invoice number.
 *
 * Fixture: SP-26-0891/1 + SP-26-0891/2, both TDLVORD_INVCD
 * 001/JAT-PLG/INV/IX/2026, branch 101, retail (flg_ppn = 0).
 */
class PrintKwitansiSplitSiblingsTest extends TestCase
{
    private const BRANCH = '101';
    private const CONN = 'connect_jos_retail';
    private const DOC = 'SP-26-0891/1';
    private const INV = '001/JAT-PLG/INV/IX/2026';

    private function kwitansiText(string $doc): string
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CONN);
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        $pdf = base64_decode((new InvoiceController())->printKwitansi(base64_encode($doc)), true);
        $this->assertStringStartsWith('%PDF', (string) $pdf, "{$doc} must return a real PDF.");

        // FPDF compresses content streams; the totals are only visible inflated.
        $text = '';
        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $inflated = @gzuncompress($stream);
            if ($inflated !== false) {
                $text .= $inflated;
            }
        }
        $this->assertNotSame('', $text, 'The PDF must carry an inflatable content stream.');

        return $text;
    }

    /** Total of every detail row owned by the invoice number, as printed (1,234,567). */
    private function invoiceTotal(): string
    {
        $conn = DB::connection(self::CONN);
        $heads = $conn->table('T_DLVORDHEAD')
            ->where('TDLVORD_INVCD', self::INV)
            ->where('TDLVORD_BRANCH', self::BRANCH)
            ->whereIn('TDLVORD_TYPE', [1, 2, 3])
            ->pluck('TDLVORD_DLVCD');

        $this->assertCount(2, $heads, 'Fixture lost: invoice ' . self::INV . ' must own 2 heads.');

        $sum = $conn->table('T_DLVORDDETA')->whereIn('TDLVORDDETA_DLVCD', $heads)->get()
            ->sum(fn ($r) => (float) $r->TDLVORDDETA_ITMQT * (float) $r->TDLVORDDETA_PRC);

        $this->assertGreaterThan(0, $sum, 'Fixture lost: no priced rows for ' . self::INV);

        return number_format($sum, 0, '.', ',');
    }

    public function test_kwitansi_split_sj_totals_every_head_of_the_invoice(): void
    {
        $text = $this->kwitansiText(self::DOC);

        $this->assertStringContainsString(self::INV, $text, 'The kwitansi must carry the invoice number.');
        $this->assertStringContainsString(
            'Total',
            $text,
            'Sanity: the PDF layout changed, values below are meaningless.'
        );
        $this->assertStringContainsString(
            $this->invoiceTotal(),
            $text,
            'Kwitansi split SJ harus menjumlah semua head satu invoice, bukan satu split saja.'
        );
    }

    public function test_second_split_prints_the_same_total(): void
    {
        $this->assertStringContainsString(
            $this->invoiceTotal(),
            $this->kwitansiText('SP-26-0891/2'),
            'Kwitansi dari split /2 harus memberi total keluarga yang sama.'
        );
    }
}
