<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Guard for t_47a3fbc6: printSJ must resolve a split SJ whose number arrives with
 * its `/N` suffix (the SPA sends the detail row's TDLVORD_DLVCD verbatim), and must
 * never dereference a null header. Before the fix every `/N` case was a 500
 * "Attempt to read property TDLVORD_REMARK on null".
 */
class PrintSjSplitDocumentTest extends TestCase
{
    private const BRANCH = '101';

    private function controller(string $connection): InvoiceController
    {
        $_COOKIE['CGID'] = Crypt::encryptString($connection);
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        return new InvoiceController();
    }

    /** @return string|null base64 PDF, or null when the endpoint 404s */
    private function printSj(string $connection, string $doc): ?string
    {
        try {
            return $this->controller($connection)->printSJ(base64_encode($doc));
        } catch (NotFoundHttpException $e) {
            return null;
        }
    }

    public function test_split_sj_with_suffix_prints(): void
    {
        $pdf = $this->printSj('connect_jos_jatpt', 'SP-25-0003/2');

        $this->assertNotNull($pdf, 'SP-25-0003/2 must print (200), not 500/404.');
        $this->assertStringStartsWith('%PDF', base64_decode($pdf), 'Response must be a PDF.');
    }

    public function test_base_document_number_prints(): void
    {
        $pdf = $this->printSj('connect_jos_jatpt', 'SP-25-0003');

        $this->assertNotNull($pdf, 'SP-25-0003 must print (200).');
    }

    public function test_unsplit_document_still_prints(): void
    {
        $pdf = $this->printSj('connect_jos_jatpt', 'SP-26-0900');

        $this->assertNotNull($pdf, 'SP-26-0900 has no split suffix and must keep printing.');
    }

    public function test_service_document_with_real_dash_suffix_prints(): void
    {
        // Here the "-1" is part of the real document number, so the exact-number
        // attempt must win; stripping up front would break this one.
        $pdf = $this->printSj('connect_jos_service', 'JAT/SRV/26/10/10/0299-1');

        $this->assertNotNull($pdf, 'JAT/SRV/26/10/10/0299-1 must print (200).');
    }

    public function test_unknown_document_is_404_not_500(): void
    {
        $pdf = $this->printSj('connect_jos_jatpt', 'NOPE-999/9');

        $this->assertNull($pdf, 'A missing document must abort with 404, not dereference a null header.');
    }

    public function test_split_document_pdf_carries_only_that_splits_items(): void
    {
        $doc = 'SP-26-0897/3';

        $pdf = $this->printSj('connect_jos_jatpt', $doc);
        $this->assertNotNull($pdf, "{$doc} must print.");

        $items = DB::connection('connect_jos_jatpt')
            ->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', $doc)
            ->pluck('TDLVORDDETA_ITMCD_ACT')
            ->all();

        $baseItems = DB::connection('connect_jos_jatpt')
            ->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', 'like', 'SP-26-0897%')
            ->where('TDLVORDDETA_DLVCD', '<>', $doc)
            ->pluck('TDLVORDDETA_ITMCD_ACT')
            ->all();

        $this->assertNotEmpty($items, 'Fixture lost: SP-26-0897/3 needs detail rows.');

        // FPDF compresses its content streams, so a raw-bytes search can neither find
        // nor prove absence of a label. Decompress every stream first.
        $text = '';
        preg_match_all('/stream\r?\n(.*?)endstream/s', base64_decode($pdf), $streams);
        foreach ($streams[1] as $stream) {
            $inflated = @gzuncompress($stream);
            if ($inflated !== false) {
                $text .= $inflated;
            }
        }
        $this->assertNotSame('', $text, 'The PDF must carry an inflatable content stream.');

        $this->assertStringContainsString($doc, $text, 'The PDF must be labelled with the requested split number.');

        // The other splits' part numbers must not leak into this split's page.
        foreach (array_diff($baseItems, $items) as $other) {
            $this->assertStringNotContainsString(
                $other,
                $text,
                "Item {$other} belongs to another split of SP-26-0897 and must not appear in {$doc}'s print."
            );
        }
    }
}
