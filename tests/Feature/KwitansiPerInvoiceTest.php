<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kwitansi belongs to the INVOICE (TDLVORD_INVCD), not to the DO family.
 *
 * confirmOutgoing() used to take TDLVORD_REC_NO per family
 * (SUBSTRING_INDEX(TDLVORD_DLVCD,'/',1)) and stamp it on every head, so a
 * perpanjangan child with its own invoice inherited the original's kwitansi
 * number (SP-26-1374 and SP-26-1374/1 both carried A-0002633).
 *
 * (a) two heads, one family, two different invoices -> two different numbers.
 * (b) split SJ: two heads sharing one invoice -> one number for both.
 *
 * Fixtures are synthetic (SIM-97-… / SIM-96-…) and removed in tearDown.
 */
class KwitansiPerInvoiceTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    private const PATTERN = 'SIM-9%';

    private const ITEM_PREFIX = 'SIM KW ITEM%';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $_COOKIE['CGID'] = Crypt::encryptString(self::CG);
        $this->actingAs(User::where('active', 1)->where('branch', '101')->firstOrFail());
        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        unset($_COOKIE['CGID']);
        parent::tearDown();
    }

    public function test_two_invoices_in_one_family_get_two_kwitansi_numbers(): void
    {
        $this->mkFamily('SIM-97-0001', [
            ['SIM KW ITEM A', 'SIMKIWI/97A'],
            ['SIM KW ITEM B', 'SIMKIWI/97B'],
        ]);

        // Confirm the first head's line, then the second head's line.
        $this->assertSame(200, $this->confirmLine('SIM-97-0001', 'SIM-97-0001/1'), 'confirm head /1');

        $first = $this->recNo('SIM-97-0001/1');
        $this->assertNotEmpty($first, 'Head /1 must get a kwitansi number.');

        $this->assertSame(200, $this->confirmLine('SIM-97-0001', 'SIM-97-0001/2'), 'confirm head /2');

        $second = $this->recNo('SIM-97-0001/2');
        $this->assertNotEmpty($second, 'Head /2 must get a kwitansi number.');
        $this->assertNotSame(
            $first,
            $second,
            'A head with its own invoice must mint its own kwitansi number, not reuse the family number.'
        );
    }

    public function test_split_sj_sharing_one_invoice_keeps_one_kwitansi_number(): void
    {
        $this->mkFamily('SIM-96-0001', [
            ['SIM KW ITEM C', 'SIMKIWI/96'],
            ['SIM KW ITEM D', 'SIMKIWI/96'],
        ]);

        $this->assertSame(200, $this->confirmLine('SIM-96-0001', 'SIM-96-0001/1'), 'confirm head /1');
        $first = $this->recNo('SIM-96-0001/1');
        $this->assertNotEmpty($first, 'Head /1 must get a kwitansi number.');

        $this->assertSame(200, $this->confirmLine('SIM-96-0001', 'SIM-96-0001/2'), 'confirm head /2');
        $second = $this->recNo('SIM-96-0001/2');

        $this->assertSame(
            $first,
            $second,
            'Split SJ heads sharing one invoice must share one kwitansi number.'
        );
    }

    private function recNo(string $dlvcd): ?string
    {
        return DB::connection(self::CG)->table('T_DLVORDHEAD')
            ->where('TDLVORD_DLVCD', $dlvcd)
            ->value('TDLVORD_REC_NO');
    }

    /** Confirm the (single, still-open) line of $lineDlvcd inside family $base. */
    private function confirmLine(string $base, string $lineDlvcd): int
    {
        $line = DB::connection(self::CG)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_DLVCD', $lineDlvcd)
            ->first();

        $r = $this->postJson('delivery/confirm', [
            'id' => $base,
            'data' => [[
                'id' => $line->id,
                'TDLVORDDETA_DLVCD' => $lineDlvcd,
                'TDLVORDDETA_ITMCD' => $line->TDLVORDDETA_ITMCD,
                'TDLVORDDETA_ITMQT' => $line->TDLVORDDETA_ITMQT,
                'TDLVORDDETA_PRC' => $line->TDLVORDDETA_PRC,
                'TDLVORDDETA_ITMCD_ACT' => $line->TDLVORDDETA_ITMCD,
                'MITM_ITMNMREAL' => $line->TDLVORDDETA_ITMCD,
            ]],
            'acc' => [],
        ]);

        $this->assertNotSame(406, $r->getStatusCode(), $r->getContent());

        return $r->getStatusCode();
    }

    /** One detail line per entry, each head carrying its own invoice. */
    private function mkFamily(string $base, array $lines): void
    {
        $db = DB::connection(self::CG);
        foreach ($lines as $i => [$itmcd, $invcd]) {
            $dlvcd = $base . '/' . ($i + 1);

            $db->table('T_DLVORDHEAD')->insert([
                'TDLVORD_DLVCD' => $dlvcd,
                'TDLVORD_BRANCH' => '101',
                'TDLVORD_CUSCD' => 'CUST-0692',
                'TDLVORD_LINE' => 1,
                'TDLVORD_ISSUDT' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
                'TDLVORD_INVCD' => $invcd,
                'TDLVORD_REC_NO' => null,
                'TDLVOR_ISSPLITSJ' => 1,
                'TDLVORD_TYPE' => 1,
            ]);

            $db->table('T_DLVORDDETA')->insert([
                'created_at' => now(),
                'updated_at' => now(),
                'created_by' => 'SIM',
                'TDLVORDDETA_DLVCD' => $dlvcd,
                'TDLVORDDETA_BRANCH' => '101',
                'TDLVORDDETA_ITMCD' => $itmcd,
                'TDLVORDDETA_ITMQT' => 1,
                'TDLVORDDETA_PRC' => 1000,
                'TDLVORDDETA_SLOCD' => 'SIM-SO-KWI-' . ($i + 1),
                'TDLVORDDETA_ITMCD_ACT' => null,
            ]);

            // Stock so the availability check passes at the confirm warehouse.
            $db->table('C_ITRN')->insert([
                'CITRN_BRANCH' => '101',
                'CITRN_LOCCD' => 'WH1',
                'CITRN_DOCNO' => 'SIM-KWI-STOCK-' . ($i + 1),
                'CITRN_ISSUDT' => now()->toDateString(),
                'CITRN_FORM' => 'INC-SIM',
                'CITRN_ITMCD' => $itmcd,
                'CITRN_ITMQT' => 5,
                'CITRN_PRCPER' => 1000,
                'CITRN_PRCAMT' => 5000,
                'created_by' => 'SIM',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function wipe(): void
    {
        $db = DB::connection(self::CG);
        $db->table('C_ITRN')->where('CITRN_ITMCD', 'like', self::ITEM_PREFIX)->delete();
        $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::PATTERN)->delete();
        $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::PATTERN)->delete();
    }
}
