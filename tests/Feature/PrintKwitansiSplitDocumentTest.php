<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Guard for t_be69d02a: printKwitansi carried the same CASE-vs-parameter bug the
 * printSJ fix (t_47a3fbc6) removed. The header query normalised the *column*, so a
 * split number sent verbatim from the SPA (…/3) matched nothing, $RSHeader was null
 * and line 1475 threw "Attempt to read property TDLVORD_REMARK on null". A missing
 * document also 500'd instead of 404'ing.
 */
class PrintKwitansiSplitDocumentTest extends TestCase
{
    private const BRANCH = '101';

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

    public function test_split_document_with_suffix_prints(): void
    {
        $this->assertPdf($this->printKwitansi('connect_jos_jatpt', 'SP-26-0897/3'), 'SP-26-0897/3');
    }

    public function test_split_base_document_prints(): void
    {
        $this->assertPdf($this->printKwitansi('connect_jos_jatpt', 'SP-26-0897'), 'SP-26-0897');
    }

    public function test_unsplit_document_still_prints(): void
    {
        $this->assertPdf($this->printKwitansi('connect_jos_jatpt', 'SP-25-0003'), 'SP-25-0003');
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
            $this->printKwitansi('connect_jos_jatpt', 'NOPE-999/9'),
            'A missing document must abort with 404, not dereference a null header.'
        );
    }
}
