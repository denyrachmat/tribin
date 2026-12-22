<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Guard for t_be69d02a: printKwitansi carried the same CASE-vs-parameter bug the
 * printSJ fix (t_47a3fbc6) removed. The header query normalised the *column*, so a
 * split number sent verbatim from the SPA (…/3) matched nothing, $RSHeader was null
 * and line 1475 threw "Attempt to read property TDLVORD_REMARK on null". A missing
 * document also 500'd instead of 404'ing.
 *
 * t_9fb62349: SP-26-0796/4 carries its own TDLVORD_INVCD (041/XII/2026) while
 * /1../3 belong to 040/IX/2026, so a suffixed number must resolve its own head
 * and print only its own items. A base number whose family holds >1 invoice is
 * ambiguous and is now rejected (409).
 */
class PrintKwitansiSplitDocumentTest extends TestCase
{
    private const BRANCH = '101';
    private const CONN = 'connect_jos_jatpt';

    /** Family under test for AC1; the /4 head has its own invoice number. */
    private const AC1_FRAME = 'SP-26-0796/4';
    private const AC1_INV = '041/PT-PLG/INV/XII/2026';

    /** SO behind the /4 lines — seeded here so the test needs no staging row. */
    private const AC1_SO = '365/PT/SLO/IX/2026-004';

    protected function tearDown(): void
    {
        $this->wipeAc1Frame();
        parent::tearDown();
    }

    private function controller(string $connection): InvoiceController
    {
        $_COOKIE['CGID'] = Crypt::encryptString($connection);
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        return new InvoiceController();
    }

    /** @return string|null base64 PDF, or null when the endpoint 404s */
    private function printKwitansi(string $connection, string $doc): ?string
    {
        try {
            return $this->controller($connection)->printKwitansi(base64_encode($doc));
        } catch (NotFoundHttpException $e) {
            return null;
        }
    }

    private function assertPdf(?string $payload, string $doc): void
    {
        $this->assertNotNull($payload, "{$doc} must print (200), not 500/404.");

        $bytes = base64_decode($payload, true);
        $this->assertNotFalse($bytes, "{$doc} payload must be valid base64.");
        $this->assertStringStartsWith('%PDF', $bytes, "{$doc} must return a real PDF payload.");
    }

    /** FPDF compresses content streams, so text must be inflated first. */
    private function kwitansiText(string $connection, string $doc): string
    {
        $pdf = base64_decode((string) $this->printKwitansi($connection, $doc), true);
        $this->assertStringStartsWith('%PDF', (string) $pdf, "{$doc} must return a real PDF.");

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

    /**
     * AC1 fixture: staging has SP-26-0796/1../3 on invoice 040/IX/2026 but no /4.
     * Insert the /4 head on its own invoice number with the report's two items
     * (5.500.000 + 1.125.000) AND the SO (head + details) those lines point at —
     * printKwitansi reads the SO row to decide the printed price, so the fixture
     * carries its own SO instead of borrowing staging data. tearDown removes both.
     */
    private function seedAc1Frame(): void
    {
        $db = DB::connection(self::CONN);
        $this->wipeAc1Frame();

        $db->table('T_DLVORDHEAD')->insert([
            'TDLVORD_DLVCD' => self::AC1_FRAME,
            'TDLVORD_BRANCH' => self::BRANCH,
            'TDLVORD_CUSCD' => '114138',
            'TDLVORD_LINE' => 798,
            'TDLVORD_ISSUDT' => '2026-12-15',
            'created_at' => now(),
            'updated_at' => now(),
            'TDLVORD_REMARK' => 'Sungai Lilin',
            'TDLVORD_INVCD' => self::AC1_INV,
            'TDLVORD_REC_NO' => 'A-0001405',
            'TDLVOR_ISSPLITSJ' => 0,
            'TDLVORD_TYPE' => 1,
        ]);

        $db->table('T_SLOHEAD')->insert([
            'TSLO_SLOCD' => self::AC1_SO,
            'TSLO_BRANCH' => self::BRANCH,
            'TSLO_CUSCD' => '114138',
            'TSLO_LINE' => 9992,
            'TSLO_ATTN' => 'AC1 ATTN',
            'TSLO_QUOCD' => 'AC1-QUO',
            'TSLO_POCD' => 'A-202612-1',
            'TSLO_ISSUDT' => '2026-12-15',
            'TSLO_ADDRESS_NAME' => 'AC1 ADDRESS',
            'TSLO_ADDRESS_DESCRIPTION' => 'Sungai Lilin',
            'TSLO_TYPE' => '1',
            'created_by' => 'SIM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['GENSET 60 KVA' => 5500000, 'OPERATOR' => 1125000] as $item => $prc) {
            $db->table('T_DLVORDDETA')->insert([
                'created_at' => now(),
                'updated_at' => now(),
                'created_by' => 'SIM',
                'TDLVORDDETA_DLVCD' => self::AC1_FRAME,
                'TDLVORDDETA_BRANCH' => self::BRANCH,
                'TDLVORDDETA_ITMCD' => $item,
                'TDLVORDDETA_ITMQT' => 1,
                'TDLVORDDETA_PRC' => $prc,
                'TDLVORDDETA_SLOCD' => self::AC1_SO,
                'TDLVORDDETA_ITMCD_ACT' => $item,
            ]);

            $db->table('T_SLODETA')->insert([
                'TSLODETA_SLOCD' => self::AC1_SO,
                'TSLODETA_BRANCH' => self::BRANCH,
                'TSLODETA_ITMCD' => $item,
                'TSLODETA_ITMQT' => 1,
                'TSLODETA_USAGE' => 1,
                'TSLODETA_PRC' => $prc,
                'TSLODETA_OPRPRC' => 0,
                'TSLODETA_MOBDEMOB' => 0,
                'TSLODETA_USAGE_DESCRIPTION' => 'AC1',
                'TSLODETA_PERIOD_FR' => '2026-12-15 00:00:00',
                'TSLODETA_PERIOD_TO' => '2027-01-14 00:00:00',
                'created_by' => 'SIM',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(1, $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', self::AC1_FRAME)->count());
        $this->assertSame(2, $db->table('T_SLODETA')->where('TSLODETA_SLOCD', self::AC1_SO)->count());
    }

    private function wipeAc1Frame(): void
    {
        $db = DB::connection(self::CONN);
        $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', self::AC1_FRAME)->delete();
        $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', self::AC1_FRAME)->delete();
        $db->table('T_SLODETA')->where('TSLODETA_SLOCD', self::AC1_SO)->delete();
        $db->table('T_SLOHEAD')->where('TSLO_SLOCD', self::AC1_SO)->delete();
    }

    public function test_split_document_with_suffix_prints(): void
    {
        $this->assertPdf($this->printKwitansi(self::CONN, 'SP-26-0897/3'), 'SP-26-0897/3');
    }

    public function test_split_base_document_with_many_invoices_is_rejected(): void
    {
        // SP-26-0897 owns 2 different invoice numbers, so the base number may no
        // longer silently pick the first head — the operator must use a suffix.
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('lebih dari satu nomor invoice');

        $this->controller(self::CONN)->printKwitansi(base64_encode('SP-26-0897'));
    }

    public function test_suffixed_document_uses_its_own_invoice_and_items(): void
    {
        $this->seedAc1Frame();

        $text = $this->kwitansiText(self::CONN, self::AC1_FRAME);

        $this->assertStringContainsString(
            self::AC1_INV,
            $text,
            'Kwitansi /4 harus mencetak nomor invoice miliknya sendiri (041/XII/2026).'
        );
        $this->assertStringNotContainsString(
            '040/PT-PLG/INV/IX/2026',
            $text,
            'Kwitansi /4 tidak boleh membawa nomor invoice head /1..3 (040/IX/2026).'
        );
        $this->assertStringContainsString('Total', $text, 'Sanity: layout PDF berubah, cek nilai di bawah.');
        // Kwitansi hanya mencetak total, bukan rincian baris: 5.500.000 + 1.125.000
        // = 6.625.000; PPN 11% = 728.750; total 7.353.750.
        foreach (['6,625,000', '728,750', '7,353,750'] as $amount) {
            $this->assertStringContainsString($amount, $text, "Kwitansi /4 harus memuat nilai {$amount}.");
        }
        // Head /1..3 items (10jt / 4jt / 2,25jt) must NOT leak in.
        $this->assertStringNotContainsString('16,250,000', $text, 'Kwitansi /4 tidak boleh menotal head /1..3.');
    }

    public function test_unsplit_document_still_prints(): void
    {
        $this->assertPdf($this->printKwitansi(self::CONN, 'SP-25-0003'), 'SP-25-0003');
    }

    public function test_service_document_with_real_dash_suffix_prints(): void
    {
        // The "-1" is part of the real document number; the exact-match attempt must win.
        $this->assertPdf(
            $this->printKwitansi('connect_jos_service', 'JAT/SRV/26/10/10/0299-1'),
            'JAT/SRV/26/10/10/0299-1'
        );
    }

    public function test_unknown_document_is_404_not_500(): void
    {
        $this->assertNull(
            $this->printKwitansi(self::CONN, 'NOPE-999/9'),
            'A missing document must abort with 404, not dereference a null header.'
        );
    }
}
