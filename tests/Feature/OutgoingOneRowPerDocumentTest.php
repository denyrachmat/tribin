<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The owner's rule: a split SJ exists only in the printout, it must never break
 * the list apart. Both Outgoing lists therefore show ONE row per document. The
 * only thing that keeps children of the same base number on separate rows is a
 * perpanjangan, i.e. more than one invoice number in the family.
 *
 * Fixtures are synthetic (SIM-...) and are removed in tearDown; the count of
 * remaining SIM rows is asserted to be zero so a failed run cannot leak them.
 */
class OutgoingOneRowPerDocumentTest extends TestCase
{
    private const CG = 'connect_jos_jatpt';

    private const PATTERN = 'SIM%';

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

    public function test_split_sj_family_is_one_row_in_outgoing_confirmation(): void
    {
        // Two heads, two different products, ONE invoice -- the SP-26-0897/7 shape.
        $this->mk('SIM-98-0001/1', 'SIM/INV/1', ['SIM GENSET 250 KVA' => 3]);
        $this->mk('SIM-98-0001/2', 'SIM/INV/1', ['SIM UANG MAKAN OPERATOR' => 1]);

        $rows = $this->rows('delivery/unconfirmed');

        $this->assertSame(['SIM-98-0001'], $this->docs($rows, 'SIM-98-0001'),
            'A split-SJ family must collapse to its base number, one row.');
        $this->assertSame(1, $this->rowCount($rows, 'SIM-98-0001'),
            'The family must appear exactly once, not once per item.');
    }

    public function test_multi_item_family_is_one_row_in_outgoing_list(): void
    {
        // SP-26-0307 shape: no head at the base number, thirteen children.
        $this->mk('SIM-98-0002/1', 'SIM/INV/2', ['SIM AIR COMPRESSOR' => 1]);
        $this->mk('SIM-98-0002/2', 'SIM/INV/2', ['SIM OPERATOR' => 1]);
        $this->mk('SIM-98-0002/3', 'SIM/INV/2', ['SIM MOBILISASI' => 1]);

        foreach (['delivery/unconfirmed', 'delivery/searchAPI'] as $uri) {
            $rows = $this->rows($uri);
            $this->assertSame(1, $this->rowCount($rows, 'SIM-98-0002'),
                "{$uri}: family must be one row even when no head is named SIM-98-0002.");
            $this->assertSame(['SIM-98-0002'], $this->docs($rows, 'SIM-98-0002'),
                "{$uri}: the row must carry the base number, not a /N child.");
        }
    }

    public function test_perpanjangan_keeps_one_row_per_invoice(): void
    {
        $this->mk('SIM-98-0003/1', 'SIM/INV/3A', ['SIM GENSET 60 KVA' => 1]);
        $this->mk('SIM-98-0003/2', 'SIM/INV/3B', ['SIM GENSET 60 KVA' => 1]);

        $rows = $this->rows('delivery/searchAPI');
        $this->assertSame(['SIM-98-0003/1', 'SIM-98-0003/2'], $this->docs($rows, 'SIM-98-0003'),
            'Two invoices in one family are two deliveries and must stay two rows.');
    }

    public function test_no_two_rows_share_a_document(): void
    {
        $this->mk('SIM-98-0004/1', 'SIM/INV/4', ['SIM ITEM A' => 1]);
        $this->mk('SIM-98-0004/2', 'SIM/INV/4', ['SIM ITEM B' => 2]);

        foreach (['delivery/unconfirmed', 'delivery/searchAPI'] as $uri) {
            $docs = array_column($this->rows($uri), 'TDLVORD_DLVCD');
            $this->assertSame($docs, array_values(array_unique($docs)),
                "{$uri}: the same document must not be listed twice.");
        }
    }

    private function rows(string $uri): array
    {
        $r = $this->postJson($uri, ['searchBy' => '', 'searchValue' => '']);
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        return $r->json('data') ?? [];
    }

    /** Document numbers of the rows that belong to the given base number. */
    private function docs(array $rows, string $base): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (str_starts_with($row['TDLVORD_DLVCD'], $base)) {
                $out[] = $row['TDLVORD_DLVCD'];
            }
        }
        sort($out);

        return $out;
    }

    private function rowCount(array $rows, string $base): int
    {
        return count($this->docs($rows, $base));
    }

    private function mk(string $dlvcd, string $invcd, array $items): void
    {
        $db = DB::connection(self::CG);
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

        $i = 0;
        foreach ($items as $itmcd => $qty) {
            $i++;
            $db->table('T_DLVORDDETA')->insert([
                'created_at' => now(),
                'updated_at' => now(),
                'created_by' => 'SIM',
                'TDLVORDDETA_DLVCD' => $dlvcd,
                'TDLVORDDETA_BRANCH' => '101',
                'TDLVORDDETA_ITMCD' => $itmcd,
                'TDLVORDDETA_ITMQT' => $qty,
                'TDLVORDDETA_PRC' => 1000,
                'TDLVORDDETA_SLOCD' => 'SIM-SO-' . $i,
                'TDLVORDDETA_ITMCD_ACT' => null,
            ]);
        }
    }

    private function wipe(): void
    {
        $db = DB::connection(self::CG);
        $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::PATTERN)->delete();
        $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::PATTERN)->delete();

        $this->assertSame(0, $db->table('T_DLVORDHEAD')->where('TDLVORD_DLVCD', 'like', self::PATTERN)->count());
        $this->assertSame(0, $db->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', 'like', self::PATTERN)->count());
    }
}
