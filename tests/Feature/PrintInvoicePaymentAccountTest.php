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
 * Guard for t_bc840b35.
 *
 * T_DLVPAYDETA rows are written under the BASE DO key (SP-25-0083), but the
 * invoice print used to look them up under the FULL DO key (SP-25-0083/1), so a
 * split DO found zero accounts and pdf/invoiceDlv.blade.php invented MANDIRI +
 * MAYBANK. store() deleted with the full key too, so saving the same SJ twice
 * stacked rows instead of replacing them.
 */
class PrintInvoicePaymentAccountTest extends TestCase
{
    private const BRANCH = '101';
    private const CONN = 'connect_jos_jatpt';

    /** split SJ: two heads, both of them share the account rows of SP-25-0083 */
    private const SPLIT_DLV = 'SP-25-0083/1';
    private const SPLIT_BASE = 'SP-25-0083';

    /** plain DO with 2 accounts picked (MANDIRI + MAYBANK) */
    private const PLAIN_DLV = 'SP-25-0020';

    /** plain DO closed with no account picked */
    private const NOACCT_DLV = 'SP-25-0002';

    /**
     * DO lama tanpa baris T_DLVPAYDETA sama sekali, tetapi quotation asalnya
     * (007/PT-PLG/PNW/VI/2025) menyimpan 2 rekening.
     */
    private const QUO_ONLY_DLV = 'SP-25-0524';

    /**
     * DO yang memilih MANDIRI + BCA sendiri, sedangkan quotation-nya hanya
     * menyimpan MANDIRI. Dipakai untuk membuktikan cadangan tidak menimpa.
     */
    private const OWN_CHOICE_DLV = 'SP-25-0134';

    private function controller(): InvoiceController
    {
        $_COOKIE['CGID'] = Crypt::encryptString(self::CONN);
        Auth::login(User::where('branch', self::BRANCH)->where('nick_name', 'ane')->firstOrFail());

        return new InvoiceController();
    }

    /** Accounts the DB really holds for a document, reached the way the SPA reaches them. */
    private function paymentFor(string $doc): array
    {
        $ctrl = $this->controller();
        $method = new \ReflectionMethod($ctrl, 'dataDetail');
        $method->setAccessible(true);

        return $method->invoke(
            $ctrl,
            base64_encode($doc),
            base64_encode(''),
            base64_encode(''),
            ['isPayment' => true]
        )['payment']->toArray();
    }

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

    /** Mirrors invoiceView.vue: `{ ...row, TDLVORD_DLVCD: doc }`, payment taken from the detail API. */
    private function printInvoiceFor(string $doc, array $payment): string
    {
        $conn = DB::connection(self::CONN);
        $head = $conn->table('T_DLVORDHEAD as h')
            ->leftJoin('M_CUS as c', 'c.MCUS_CUSCD', '=', 'h.TDLVORD_CUSCD')
            ->where('h.TDLVORD_DLVCD', $doc)
            ->first(['h.TDLVORD_ISSUDT', 'h.TDLVORD_TYPE', 'h.TDLVORD_INVCD', 'c.MCUS_CUSNM', 'c.MCUS_TELNO']);
        $this->assertNotNull($head, 'Fixture lost: ' . $doc . ' has no head.');

        $slo = $conn->table('T_DLVORDDETA')->where('TDLVORDDETA_DLVCD', $doc)->value('TDLVORDDETA_SLOCD');
        $quo = $conn->table('T_SLODETA as s')
            ->leftJoin('T_SLOHEAD as sh', 'sh.TSLO_SLOCD', '=', 's.TSLODETA_SLOCD')
            ->leftJoin('T_QUOHEAD as q', 'q.TQUO_QUOCD', '=', 'sh.TSLO_QUOCD')
            ->where('s.TSLODETA_SLOCD', $slo)
            ->first(['sh.TSLO_POCD', 'sh.TSLO_ATTN', 'q.TQUO_SBJCT']);

        $request = new Request([
            'TDLVORD_DLVCD' => $doc,
            'TDLVORD_INVCD' => $head->TDLVORD_INVCD,
            'TDLVORD_TYPE' => $head->TDLVORD_TYPE,
            'TDLVORD_ISSUDT' => $head->TDLVORD_ISSUDT,
            'MCUS_CUSNM' => $head->MCUS_CUSNM,
            'MCUS_TELNO' => $head->MCUS_TELNO,
            'TSLO_SLOCD' => $slo,
            'TSLO_POCD' => $quo->TSLO_POCD ?? '-',
            'TQUO_ATTN' => $quo->TSLO_ATTN ?? '-',
            'TQUO_SBJCT' => $quo->TQUO_SBJCT ?? '-',
            'payment' => $payment,
        ]);

        return $this->pdfText($this->controller()->printInvoice($request));
    }

    public function test_split_do_prints_the_accounts_picked_for_its_base_number(): void
    {
        $payment = $this->paymentFor(self::SPLIT_DLV);
        $this->assertCount(
            2,
            $payment,
            'SP-25-0083/1 must resolve the 2 accounts stored under SP-25-0083.'
        );

        $text = $this->printInvoiceFor(self::SPLIT_DLV, $payment);

        $this->assertStringContainsString('113-0008-5858-99', $text, 'MANDIRI is one of the picked accounts.');
        $this->assertStringContainsString('021-7888-551', $text, 'BCA is the other picked account.');
        $this->assertStringNotContainsString(
            '2760-8888-58',
            $text,
            'MAYBANK was never picked for this DO; the printout must not invent it.'
        );
    }

    public function test_saving_the_same_sj_twice_does_not_add_payment_rows(): void
    {
        $countRows = function () {
            return DB::connection(self::CONN)->table('T_DLVPAYDETA')
                ->where('TDLVPAYDETA_DLVCD', self::SPLIT_BASE)->count();
        };

        $backup = DB::connection(self::CONN)->table('T_DLVPAYDETA')
            ->where('TDLVPAYDETA_DLVCD', self::SPLIT_BASE)->get();
        $this->assertGreaterThan(0, $backup->count(), 'Fixture lost: no accounts on ' . self::SPLIT_BASE);

        $payload = [
            'TDLVSJDETA_DLVCD' => self::SPLIT_BASE,
            'TDLVSJDETA_TYPE' => '1',
            'TDLVSJDETA_CONDGRP' => 'x',
            'TDLVSJDETA_STARTDT' => '2026-12-01',
            'TDLVSJDETA_ENDDT' => '2026-12-31',
            'TDLVSJDETA_ISSPLITSJ' => 1,
            'condition' => [],
            'payment' => $backup->map(fn ($r) => ['TDLVPAYDETA_IDPAY' => $r->TDLVPAYDETA_IDPAY])->all(),
        ];

        try {
            $this->controller()->store(new Request($payload));
            $afterFirst = $countRows();
            $this->controller()->store(new Request($payload));
            $afterSecond = $countRows();

            $this->assertSame($backup->count(), $afterFirst, 'First save must replace, not stack.');
            $this->assertSame($afterFirst, $afterSecond, 'Second save must not add rows.');

            $keys = DB::connection(self::CONN)->table('T_DLVPAYDETA')
                ->where('TDLVPAYDETA_DLVCD', self::SPLIT_BASE)->pluck('TDLVPAYDETA_IDPAY')->sort()->values()->all();
            $this->assertSame($backup->pluck('TDLVPAYDETA_IDPAY')->sort()->values()->all(), $keys, 'Picked accounts must survive the round trip.');
        } finally {
            DB::connection(self::CONN)->table('T_DLVPAYDETA')->where('TDLVPAYDETA_DLVCD', self::SPLIT_BASE)->delete();
            foreach ($backup as $row) {
                DB::connection(self::CONN)->table('T_DLVPAYDETA')->insert([
                    'TDLVPAYDETA_DLVCD' => $row->TDLVPAYDETA_DLVCD,
                    'TDLVPAYDETA_IDPAY' => $row->TDLVPAYDETA_IDPAY,
                ]);
            }
        }
    }

    public function test_plain_do_prints_only_its_own_picked_accounts_and_none_when_unset(): void
    {
        $payment = $this->paymentFor(self::PLAIN_DLV);
        $this->assertCount(2, $payment, 'Fixture lost: SP-25-0020 must carry 2 accounts.');

        $text = $this->printInvoiceFor(self::PLAIN_DLV, $payment);
        foreach ($payment as $row) {
            $this->assertStringContainsString($row['bank_account_number'], $text, 'Picked account missing from the printout.');
        }

        $empty = $this->printInvoiceFor(self::NOACCT_DLV, []);
        $numbers = DB::connection(self::CONN)->table('branch_payment_accounts')->pluck('bank_account_number');
        foreach ($numbers as $number) {
            $this->assertStringNotContainsString($number, $empty, 'A DO with no account picked must print no account at all.');
        }
        $this->assertStringNotContainsString('113-0008-5858-99', $empty, 'Hardcoded MANDIRI must be gone.');
        $this->assertStringNotContainsString('2760-8888-58', $empty, 'Hardcoded MAYBANK must be gone.');
    }

    /**
     * Rekening quotation adalah CADANGAN, bukan pengganti pilihan user.
     *  - DO tanpa rekening terpilih  -> pakai rekening quotation
     *  - DO yang sudah punya rekening -> quotation tidak boleh menimpanya
     *  - tidak ada di keduanya        -> cetak kosong
     */
    public function test_quotation_accounts_are_used_only_when_the_do_has_none(): void
    {
        $ownRows = DB::connection(self::CONN)->table('T_DLVPAYDETA')
            ->where('TDLVPAYDETA_DLVCD', self::QUO_ONLY_DLV)->count();
        $this->assertSame(0, $ownRows, 'Fixture lost: SP-25-0524 must have no payment rows of its own.');

        $fallback = $this->paymentFor(self::QUO_ONLY_DLV);
        $this->assertCount(2, $fallback, 'Quotation 007/PT-PLG/PNW/VI/2025 must supply 2 accounts.');

        $numbers = array_column($fallback, 'bank_account_number');
        $this->assertContains('113-0008-5858-99', $numbers);
        $this->assertContains('021-7888-551', $numbers);

        $text = $this->printInvoiceFor(self::QUO_ONLY_DLV, $fallback);
        foreach ($numbers as $number) {
            $this->assertStringContainsString($number, $text, 'Quotation account missing from the printout.');
        }

        // Pilihan user menang: SP-25-0134 memilih MANDIRI + BCA, quotation-nya
        // hanya MANDIRI. Yang tercetak harus tetap dua rekening pilihan user.
        $own = $this->paymentFor(self::OWN_CHOICE_DLV);
        $ownNumbers = array_column($own, 'bank_account_number');
        sort($ownNumbers);
        $this->assertSame(
            ['021-7888-551', '113-0008-5858-99'],
            $ownNumbers,
            'Quotation must not overwrite a DO that already picked accounts.'
        );

        // Tidak ada di invoice, tidak ada di quotation -> kosong.
        $this->assertCount(0, $this->paymentFor(self::NOACCT_DLV), 'No accounts anywhere must print nothing.');
    }
}
