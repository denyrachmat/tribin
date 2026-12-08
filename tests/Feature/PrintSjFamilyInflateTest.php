<?php
namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Guard for t_ccb97d43: one printed SJ must carry one DO.
 *
 * Before the fix the header and the detail were both joined on a document number
 * stripped back to the family base, so a family of N heads produced N x N rows
 * (qty 1.00 printed as 7.00 over three heads) and a child number printed nothing.
 */
class PrintSjFamilyInflateTest extends TestCase
{
    private const BRANCH = '101';

    private function text(string $doc): string
    {
        $_COOKIE['CGID'] = Crypt::encryptString('connect_jos_jatpt');
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        $pdf = base64_decode((new InvoiceController())->printSJ(base64_encode($doc)));

        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $m);
        $text = '';
        foreach ($m[1] as $stream) {
            $inflated = @gzuncompress($stream);
            if ($inflated !== false) {
                $text .= $inflated;
            }
        }

        return $text;
    }

    public function test_base_document_prints_only_itself(): void
    {
        $t = $this->text('SP-25-0042');

        $this->assertStringContainsString('NO : SP-25-0042', $t);
        $this->assertStringContainsString('31-Jan-2025', $t, 'Header must be the base document, not a renewal child.');
        $this->assertSame(1, substr_count($t, 'Halaman 1 / 1'), 'Exactly one header block.');
        $this->assertSame(1, substr_count($t, 'GENSET 30 KVA'), 'Exactly one item line, not one per family member.');

        $this->assertStringNotContainsString('NO : SP-25-0042/1', $t);
        $this->assertStringNotContainsString('NO : SP-25-0042/2', $t);
        $this->assertStringNotContainsString('03-Dec-2026', $t, 'Renewal issue date must not leak into the base document.');
        $this->assertStringNotContainsString('02-Dec-2026', $t);
    }

    public function test_child_document_prints_itself_not_blank(): void
    {
        $t = $this->text('SP-25-0042/2');

        $this->assertStringContainsString('NO : SP-25-0042/2', $t, 'Child must print, labelled with its own number.');
        $this->assertStringContainsString('03-Dec-2026', $t, 'Child must print its own issue date.');
        $this->assertSame(1, substr_count($t, 'Halaman 1 / 1'), 'Exactly one header block for the child.');

        $this->assertStringNotContainsString('31-Jan-2025', $t, 'Parent issue date must not appear.');
        $this->assertStringNotContainsString('NO : SP-25-0042/1', $t, 'Sibling must not appear.');
    }

    public function test_each_real_split_child_prints_only_itself(): void
    {
        $t1 = $this->text('SP-25-0565/1');
        $t2 = $this->text('SP-25-0565/2');

        $this->assertStringContainsString('NO : SP-25-0565/1', $t1);
        $this->assertStringContainsString('NO : SP-25-0565/2', $t2);
        $this->assertStringNotContainsString('NO : SP-25-0565/2', $t1, 'Sibling split must not appear in /1.');
        $this->assertStringNotContainsString('NO : SP-25-0565/1', $t2, 'Sibling split must not appear in /2.');
    }
}
