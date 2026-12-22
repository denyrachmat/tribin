<?php

namespace App\Http\Controllers;

use App\Models\CompanyGroup;
use App\Models\M_COND_GROUP;
use App\Models\M_Condition;
use App\Models\C_SPK;
use App\Models\M_ITM;
use App\Models\M_USAGE;
use App\Models\T_DLVORDDETA;
use App\Models\T_QUOPAYDETA;
use App\Models\T_SLO_DRAFT_DETAIL;
use App\Models\T_SLO_DRAFT_HEAD;
use App\Models\T_SLODETA;
use App\Models\T_SLOHEAD;
use App\Models\T_TAX_MAP;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use charlieuki\ReceiptPrinter\ReceiptPrinter as ReceiptPrinter;
use App\Models\BranchPaymentAccount;
use App\Models\User;
use App\Models\M_CUS;
use App\Support\SalesReportDiscountAllocator;

use App\Traits\gencodeTraits;
use App\Traits\taxesTraits;
use App\Traits\accTraits;
use App\Traits\SalesReportFilterTraits;

class ReceiveOrderController extends Controller
{
    use gencodeTraits, taxesTraits, accTraits, SalesReportFilterTraits;
    protected $dedicatedConnection;
    public function __construct()
    {
        date_default_timezone_set('Asia/Jakarta');
        // Tolerate a missing/unreadable CGID instead of throwing in the
        // constructor: an unauthenticated request must reach the auth
        // middleware (302), not 500 before the pipeline runs.
        $raw = $_COOKIE['CGID'] ?? '';

        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($raw);
    }

    public function testPrint()
    {
        $mid = '123123456';
        $store_name = 'YOURMART';
        $store_address = 'Mart Address';
        $store_phone = '1234567890';
        $store_email = 'yourmart@email.com';
        $store_website = 'yourmart.com';
        $tax_percentage = 10;
        $transaction_id = 'TX123ABC456';
        $currency = 'Rp';
        $image_path = 'logo.png';

        // Set items
        $items = [
            [
                'name' => 'French Fries (tera)',
                'qty' => 2,
                'price' => 65000,
            ],
            [
                'name' => 'Roasted Milk Tea (large)',
                'qty' => 1,
                'price' => 24000,
            ],
            [
                'name' => 'Honey Lime (large)',
                'qty' => 3,
                'price' => 10000,
            ],
            [
                'name' => 'Jasmine Tea (grande)',
                'qty' => 3,
                'price' => 8000,
            ],
        ];

        // Init printer
        $printer = new ReceiptPrinter;
        $printer->init(
            config('receiptprinter.connector_type'),
            config('receiptprinter.connector_descriptor')
        );

        // Set store info
        $printer->setStore($mid, $store_name, $store_address, $store_phone, $store_email, $store_website);

        // Set currency
        $printer->setCurrency($currency);

        // Add items
        foreach ($items as $item) {
            $printer->addItem(
                $item['name'],
                $item['qty'],
                $item['price']
            );
        }
        // Set tax
        $printer->setTax($tax_percentage);

        // Calculate total
        $printer->calculateSubTotal();
        $printer->calculateGrandTotal();

        // Set transaction ID
        $printer->setTransactionID($transaction_id);

        // Set logo
        // Uncomment the line below if $image_path is defined
        //$printer->setLogo($image_path);

        // Set QR code
        $printer->setQRcode([
            'tid' => $transaction_id,
        ]);

        // Print receipt
        $printer->printReceipt();
    }

    public function index()
    {
        return view('tribinapp_layouts', ['routeApp' => 'so']);
        $Usages = M_USAGE::on($this->dedicatedConnection)->get();
        return view('transaction.receive_order', ['usages' => $Usages]);
    }

    public function save(Request $request)
    {
        $monthOfRoma = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        # data quotation header
        $validator = Validator::make($request->all(), [
            'TSLO_CUSCD' => 'required',
            'TSLO_ATTN' => 'required',
            'TSLO_QUOCD' => 'required',
            'TSLO_ISSUDT' => 'required|date',
            'TSLO_PLAN_DLVDT' => 'required',
            'TSLO_ADDRESS_NAME' => 'required',
            'TSLO_ADDRESS_DESCRIPTION' => 'required',
            'TSLO_TYPE' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $LastLine = DB::connection($this->dedicatedConnection)->table('T_SLOHEAD')
            ->whereMonth('created_at', '=', date('m'))
            ->whereYear('created_at', '=', date('Y'))
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->max('TSLO_LINE');

        $quotationHeader = [];
        $newDocumentCode = '';
        $newPOCode = '';
        if (!$LastLine) {
            $LastLine = 1;
            $newDocumentCode = '001/PT/SLO/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
        } else {
            $LastLine++;
            $newDocumentCode = substr('00' . $LastLine, -3) . '/PT/SLO/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
        }

        if ($request->TSLO_POCD == '') {
            $POLastLine = DB::connection($this->dedicatedConnection)->table('T_SLOHEAD')
                ->whereMonth('created_at', '=', date('m'))
                ->whereYear('created_at', '=', date('Y'))
                ->max('TSLO_POLINE');
            if (!$POLastLine) {
                $POLastLine = 1;
                $newPOCode = 'A-' . date('Ym') . '-1';
            } else {
                $POLastLine++;
                $newPOCode = 'A-' . date('Ym') . '-' . $POLastLine;
            }
        } else {
            $POLastLine = 0;
            $newPOCode = $request->TSLO_POCD;
        }

        $quotationHeader = [
            'TSLO_SLOCD' => $newDocumentCode,
            'TSLO_CUSCD' => $request->TSLO_CUSCD,
            'TSLO_LINE' => $LastLine,
            'TSLO_ATTN' => $request->TSLO_ATTN,
            'TSLO_QUOCD' => $request->TSLO_QUOCD,
            'TSLO_POCD' => $newPOCode,
            'TSLO_POLINE' => $POLastLine,
            'TSLO_ISSUDT' => $request->TSLO_ISSUDT,
            'TSLO_PLAN_DLVDT' => $request->TSLO_PLAN_DLVDT,
            'TSLO_ADDRESS_NAME' => $request->TSLO_ADDRESS_NAME,
            'TSLO_ADDRESS_DESCRIPTION' => $request->TSLO_ADDRESS_DESCRIPTION,
            'TSLO_MAP_URL' => $request->TSLO_MAP_URL,
            'TSLO_TYPE' => $request->TSLO_TYPE,
            'TSLO_SERVTRANS_COST' => $request->TSLO_SERVTRANS_COST,
            'created_by' => Auth::user()->nick_name,
            'TSLO_BRANCH' => Auth::user()->branch
        ];


        # data quotation detail item
        $validator = Validator::make($request->all(), [
            'TSLODETA_ITMCD' => 'required|array',
            'TSLODETA_USAGE_DESCRIPTION' => 'required|array',
            'TSLODETA_PRC' => 'required|array',
            'TSLODETA_PRC.*' => 'required|numeric',
            // 'TSLODETA_MOBDEMOB' => 'required|array',
            // 'TSLODETA_MOBDEMOB.*' => 'required|numeric',
            // 'TSLODETA_OPRPRC' => 'required|array',
            // 'TSLODETA_OPRPRC.*' => 'required|numeric',
            // 'TSLODETA_MOBDEMOB' => 'required|array',
            // 'TSLODETA_MOBDEMOB.*' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }
        $countDetail = count($request->TSLODETA_ITMCD);
        $quotationDetail = [];

        $totalAmount = 0;
        for ($i = 0; $i < $countDetail; $i++) {
            $quotationDetail[] = [
                'TSLODETA_SLOCD' => $newDocumentCode,
                'TSLODETA_ITMCD' => $request->TSLODETA_ITMCD[$i],
                'TSLODETA_ITMQT' => $request->TSLODETA_ITMQT[$i],
                'TSLODETA_USAGE_DESCRIPTION' => $request->TSLODETA_USAGE_DESCRIPTION[$i],
                'TSLODETA_USAGE' => 0,
                'TSLODETA_PRC' => $request->TSLODETA_PRC[$i],
                'TSLODETA_OPRPRC' => 0,
                'TSLODETA_MOBDEMOB' => 0,
                'TSLODETA_PERIOD_FR' => $request->TSLODETA_PERIOD_FR[$i],
                'TSLODETA_PERIOD_TO' => $request->TSLODETA_PERIOD_TO[$i],
                'created_by' => Auth::user()->nick_name,
                'created_at' => date('Y-m-d H:i:s'),
                'TSLODETA_BRANCH' => Auth::user()->branch
            ];

            // Tax base is the transaction amount, i.e. QTY * PRC — the same
            // contract saveAPI() already used. Summing PRC alone is only equal
            // when every line has qty 1; with qty > 1 it under-states the base
            // and therefore the tax. Deliberately not kept for "compatibility".
            $totalAmount += $request->TSLODETA_ITMQT[$i] * $request->TSLODETA_PRC[$i];
        }

        T_SLOHEAD::on($this->dedicatedConnection)->create($quotationHeader);
        if (!empty($quotationDetail)) {
            T_SLODETA::on($this->dedicatedConnection)->insert($quotationDetail);
        }

        $tax = null;
        if ($request->has('TAX_CODE') && !empty($request->TAX_CODE)) {
            $tax = $this->storeTaxes(new Request([
                'TTAXM_DOCNO' => $newDocumentCode,
                'TTAXM_CG' => $this->dedicatedConnection,
                'AMOUNT' => $totalAmount,
                'MTAX_CODE' => $request->TAX_CODE,
            ]));
        }

        return [
            'msg' => 'OK',
            'doc' => $newDocumentCode,
            '$RSLast' => $LastLine,
            'quotationHeader' => $quotationHeader,
            'quotationDetail' => $quotationDetail,
            'newPOCode' => $newPOCode,
            'tax' => $tax
        ];
    }

    public function saveAPI(Request $request)
    {
        $monthOfRoma = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
        # data quotation header
        $validator = Validator::make($request->all(), [
            'TSLO_CUSCD' => 'required',
            'TSLO_ATTN' => 'required',
            // 'TSLO_QUOCD' => 'required',
            'TSLO_ISSUDT' => 'required|date',
            'TSLO_PLAN_DLVDT' => 'required',
            'TSLO_ADDRESS_NAME' => 'required',
            'TSLO_ADDRESS_DESCRIPTION' => 'required',
            'TSLO_TYPE' => 'required',
            'det' => 'array',
            'det.*.TSLODETA_ITMCD' => 'required',
            'det.*.TSLODETA_ITMQT' => 'required',
            'det.*.TSLODETA_PRC' => 'required',
            'det.*.TSLODETA_PERIOD_FR' => 'required',
            'det.*.TSLODETA_PERIOD_TO' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $LastLine = DB::connection($this->dedicatedConnection)->table('T_SLOHEAD')
            ->whereMonth('created_at', '=', date('m'))
            ->whereYear('created_at', '=', date('Y'))
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->max('TSLO_LINE');

        $quotationHeader = [];
        $newDocumentCode = '';
        $newPOCode = '';

        if ($request->has('TSLO_SLOCD') && !empty($request->TSLO_SLOCD)) {
            if ($request->isRecreate) {
                // A renewal SO is <base>-NNN. Strip an existing suffix before
                // minting the next one, otherwise re-creating a renewal nests
                // it (2026-004 -> 2026-004-005).
                // NOTE the "+": stripping ONE suffix is not enough. A document
                // that already nested (2026-003-004) keeps "-003" and nests
                // again (-003-005). Only the repeated form unwinds to the base.
                $baseSo = preg_replace('/(-\d{3})+$/', '', $request->TSLO_SLOCD);

                // A renewal may only be issued once every delivery order of the
                // base SO family is confirmed. Otherwise stock still in flight
                // for the old SO gets re-billed by the new one.
                // Two ways a DO counts as confirmed: it has an OUT-SHP /
                // OUT-TRF-SO-CONF ledger, or every active line has ITMCD_ACT
                // filled -- the rule the Outgoing Confirmation menu uses. A
                // renewal child confirmed through the carriedQty path
                // (DeliveryController::confirmOutgoing, moveQty <= 0) writes no
                // ledger, so the ledger check alone left those DOs "unconfirmed"
                // forever. (t_726e0425)
                $unconfirmedDo = DB::connection($this->dedicatedConnection)
                    ->table('T_DLVORDDETA as d')
                    ->join('T_DLVORDHEAD as h', 'h.TDLVORD_DLVCD', '=', 'd.TDLVORDDETA_DLVCD')
                    ->whereNull('d.deleted_at')
                    ->where(function ($q) use ($baseSo) {
                        $q->where('d.TDLVORDDETA_SLOCD', $baseSo)
                            ->orWhere('d.TDLVORDDETA_SLOCD', 'like', $baseSo . '-%');
                    })
                    ->whereIn('h.TDLVORD_TYPE', [1, 2, 3])
                    ->where('h.TDLVORD_BRANCH', Auth::user()->branch)
                    ->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))->from('C_ITRN as c')
                            ->whereColumn('c.CITRN_BRANCH', 'h.TDLVORD_BRANCH')
                            ->whereIn('c.CITRN_FORM', ['OUT-SHP', 'OUT-TRF-SO-CONF'])
                            ->whereNull('c.deleted_at')
                            ->whereColumn('c.CITRN_DOCNO', 'h.TDLVORD_DLVCD');
                    })
                    // Still open line: no actual item yet. A DO whose lines all
                    // carry ITMCD_ACT drops out of the result set entirely.
                    ->whereNull(DB::raw("NULLIF(d.TDLVORDDETA_ITMCD_ACT, '')"))
                    ->distinct()->pluck('h.TDLVORD_DLVCD')->all();
                if (!empty($unconfirmedDo)) {
                    $msg = 'SO ' . $baseSo . ' masih punya DO belum dikonfirmasi: '
                        . implode(', ', $unconfirmedDo) . '. Konfirmasi DO tersebut sebelum Re-create.';
                    // message string + errors map: the shape api_web's 422
                    // branch reads (errors[key].map) and the one the UI showed
                    // before the shape was narrowed to a message map alone.
                    return response()->json([
                        'message' => $msg,
                        'errors' => ['TSLO_SLOCD' => [$msg]],
                    ], 422);
                }

                // A renewal may only bill the customer of the SO it renews.
                // Nothing compared the two before, so "Re-create" let an operator
                // pick a different customer and re-bill another party's stock
                // (SP-26-1067's children were billed to RODAKONSTRUKSI while the
                // base SO belongs to TANAH MAS).
                $rootSo = $baseSo;
                $rootHead = T_SLOHEAD::on($this->dedicatedConnection)
                    ->where('TSLO_SLOCD', $rootSo)
                    ->where('TSLO_BRANCH', Auth::user()->branch)
                    ->first();
                if ($rootHead && trim((string) $request->TSLO_CUSCD) !== trim((string) $rootHead->TSLO_CUSCD)) {
                    $cusMsg = 'Customer must match the renewed SO ' . $rootSo . ' (' . $rootHead->TSLO_CUSCD . ').';
                    return response()->json([
                        'message' => $cusMsg,
                        'errors' => ['TSLO_CUSCD' => [$cusMsg]],
                    ], 422);
                }
                // Order by the document code, not created_at: siblings are
                // saved in the same second, so created_at picks an arbitrary
                // one and the same suffix gets minted twice.
                $lastSuffix = T_SLOHEAD::on($this->dedicatedConnection)
                    ->where('TSLO_SLOCD', 'like', $baseSo . '%')
                    ->where('TSLO_BRANCH', Auth::user()->branch)
                    ->orderBy('TSLO_SLOCD', 'desc')->first();
                $nextSuffix = $lastSuffix && str_contains($lastSuffix->TSLO_SLOCD, '-')
                    ? (int) substr($lastSuffix->TSLO_SLOCD, -3) + 1 : 1;
                $newDocumentCode = $baseSo . '-' . sprintf('%03d', $nextSuffix);
                $LastLine = $lastSuffix ? $lastSuffix->TSLO_LINE : $LastLine;
            } else {
                // Editing an existing SO: keep its own TSLO_LINE, never the
                // monthly max, or the row is written under a different key.
                $newDocumentCode = $request->TSLO_SLOCD;
                $existing = T_SLOHEAD::on($this->dedicatedConnection)
                    ->where('TSLO_SLOCD', $newDocumentCode)
                    ->where('TSLO_BRANCH', Auth::user()->branch)->first();
                if ($existing) {
                    $LastLine = $existing->TSLO_LINE;
                }
            }
        } else {
            if (!$LastLine) {
                $LastLine = 1;
                // $newDocumentCode = '001/PT/SLO/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
            } else {
                $LastLine++;
                // $newDocumentCode = substr('00' . $LastLine, -3) . '/PT/SLO/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
            }

            $newDocumentCode = $this->getGencodeData('so', $this->dedicatedConnection, true)->getData(true)['data'] ?? null;
        }

        if ($request->TSLO_POCD == '') {
            $POLastLine = DB::connection($this->dedicatedConnection)->table('T_SLOHEAD')
                ->whereMonth('created_at', '=', date('m'))
                ->whereYear('created_at', '=', date('Y'))
                ->max('TSLO_POLINE');
            if (!$POLastLine) {
                $POLastLine = 1;
                $newPOCode = 'A-' . date('Ym') . '-1';
            } else {
                $POLastLine++;
                $newPOCode = 'A-' . date('Ym') . '-' . $POLastLine;
            }
        } else {
            $POLastLine = 0;
            $newPOCode = $request->TSLO_POCD;
        }

        $quotationHeader = [
            'TSLO_SLOCD' => $newDocumentCode,
            'TSLO_CUSCD' => $request->TSLO_CUSCD,
            'TSLO_LINE' => $LastLine,
            'TSLO_ATTN' => $request->TSLO_ATTN,
            'TSLO_QUOCD' => $request->TSLO_QUOCD,
            'TSLO_POCD' => $newPOCode,
            'TSLO_POLINE' => $POLastLine,
            'TSLO_ISSUDT' => $request->TSLO_ISSUDT,
            'TSLO_PLAN_DLVDT' => $request->TSLO_PLAN_DLVDT,
            'TSLO_ADDRESS_NAME' => $request->TSLO_ADDRESS_NAME,
            'TSLO_ADDRESS_DESCRIPTION' => $request->TSLO_ADDRESS_DESCRIPTION,
            'TSLO_MAP_URL' => $request->TSLO_MAP_URL,
            'TSLO_TYPE' => $request->TSLO_TYPE,
            'TSLO_SERVTRANS_COST' => $request->TSLO_SERVTRANS_COST,
            'TSLO_ISCON' => (int) $request->TSLO_ISCON,
            'created_by' => Auth::user()->nick_name,
            'TSLO_BRANCH' => Auth::user()->branch
        ];

        // Key on the table's real unique pair. TSLO_LINE is not unique -- two
        // SOs in the same month can share it -- so matching on it made an
        // edit fall through to an INSERT and hit the unique constraint.
        T_SLOHEAD::on($this->dedicatedConnection)->updateOrCreate([
            'TSLO_SLOCD' => $newDocumentCode,
            'TSLO_BRANCH' => Auth::user()->branch,
        ], $quotationHeader);

        T_SLODETA::on($this->dedicatedConnection)->where('TSLODETA_SLOCD', $newDocumentCode)->delete();

        $quotationDetail = [];
        $getTotalAmnt = 0;
        foreach ($request->det as $key => $value) {
            $getTotalAmnt += $value['TSLODETA_ITMQT'] * $value['TSLODETA_PRC'];
            $quotationDetail[] = T_SLODETA::on($this->dedicatedConnection)->create([
                'TSLODETA_SLOCD' => $newDocumentCode,
                'TSLODETA_ITMCD' => $value['TSLODETA_ITMCD'],
                'TSLODETA_ITMQT' => $value['TSLODETA_ITMQT'],
                'TSLODETA_USAGE_DESCRIPTION' => $value['TSLODETA_USAGE_DESCRIPTION'],
                'TSLODETA_USAGE' => 0,
                'TSLODETA_PRC' => $value['TSLODETA_PRC'],
                'TSLODETA_OPRPRC' => 0,
                'TSLODETA_MOBDEMOB' => 0,
                'TSLODETA_PERIOD_FR' => $value['TSLODETA_PERIOD_FR'],
                'TSLODETA_PERIOD_TO' => $value['TSLODETA_PERIOD_TO'],
                'created_by' => Auth::user()->nick_name,
                'TSLODETA_BRANCH' => Auth::user()->branch
            ]);
        }

        // Send to ACC System
        $cekInvoiceAcc = $this->getGencode(
            base64_encode('DEF_CUST_SO'),
            '',
            $_COOKIE['CGID']
        );

        if (count($cekInvoiceAcc) > 0) {
            $hasilAPI = $this->sendACC(
                $this->dedicatedConnection,
                date('Y-m-d'),
                $newDocumentCode,
                count($cekInvoiceAcc) > 0 ? $cekInvoiceAcc[0]['MGECD_VALUE'] : '',
                'Sales Order ' . $newDocumentCode,
                $getTotalAmnt
            );
        } else {
            $hasilAPI = null;
        }

        $tax = null;
        if ($request->has('TAX_CODE') && !empty($request->TAX_CODE)) {
            $tax = $this->storeTaxes(new Request([
                'TTAXM_DOCNO' => $newDocumentCode,
                'TTAXM_CG' => $this->dedicatedConnection,
                'AMOUNT' => $getTotalAmnt,
                'MTAX_CODE' => $request->TAX_CODE,
            ]));
        }

        return [
            'msg' => 'OK',
            'doc' => $newDocumentCode,
            '$RSLast' => $LastLine,
            'quotationHeader' => $quotationHeader,
            'quotationDetail' => $quotationDetail,
            'newPOCode' => $newPOCode,
            'hasilAPI' => $hasilAPI,
            'paramnya' => [
                'cg_code' => $this->dedicatedConnection,
                'date' => date('Y-m-d'),
                'reference_number' => $newDocumentCode,
                'journal_code' => count($cekInvoiceAcc) > 0 ? $cekInvoiceAcc[0]['CODE_VALUE'] : '',
                'description' => 'Sales Order ' . $newDocumentCode,
                'amount' => $getTotalAmnt,
            ],
            'gencode' => $cekInvoiceAcc,
            'tax' => $tax
        ];
    }

    function search(Request $request)
    {
        $columnMap = [
            'TSLO_SLOCD',
            'MCUS_CUSNM',
            'TSLO_POCD',
        ];

        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            "TSLO_SLOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_ISSUDT",
            "TSLO_QUOCD",
            "TSLO_POCD",
            "TSLO_ATTN",
            "TSLO_PLAN_DLVDT",
            "TSLO_ADDRESS_NAME",
            "TSLO_ADDRESS_DESCRIPTION",
            "TSLO_TYPE",
            "TSLO_SERVTRANS_COST",
            'TSLO_MAP_URL',
            'TSLO_ISCON'
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLO_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->get();
        return ['data' => $RS];
    }

    function searchApi(Request $request)
    {
        $columnMap = [
            'TSLO_SLOCD',
            'MCUS_CUSNM',
            'TSLO_POCD',
        ];

        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            "TSLO_SLOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_ISSUDT",
            "TSLO_QUOCD",
            "TSLO_POCD",
            "TSLO_ATTN",
            "TSLO_PLAN_DLVDT",
            "TSLO_ADDRESS_NAME",
            "TSLO_ADDRESS_DESCRIPTION",
            DB::raw("CAST(TSLO_TYPE as UNSIGNED) as TSLO_TYPE"),
            "TSLO_SERVTRANS_COST",
            'TSLO_MAP_URL',
            DB::raw('CAST(TSLO_ISCON AS UNSIGNED) TSLO_ISCON'),
            'TSLO_APPRVDT'
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLO_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->with('dlv')
            // ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->orderBy('TSLO_ISSUDT', 'desc');

        if (!in_array($activeRole['code'], ['root', 'director', 'manager', 'general_manager'])) {
            $RS->where('T_SLOHEAD.created_by', Auth::user()->nick_name);
        }

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RS->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        return ['data' => $RS->orderBy('TSLO_SLOCD', 'DESC')->get()];
    }

    function searchDraft(Request $request)
    {
        $columnMap = [
            'TSLODRAFT_SLOCD',
            'MCUS_CUSNM',
            'TSLODRAFT_POCD',
        ];

        $RS = T_SLO_DRAFT_HEAD::on($this->dedicatedConnection)->select(["TSLODRAFT_SLOCD", "TSLODRAFT_CUSCD", "MCUS_CUSNM", "TSLODRAFT_ISSUDT", "TSLODRAFT_POCD", "TSLODRAFT_ATTN", "MCUS_ADDR1"])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLODRAFT_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLODRAFT_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin("T_SLOHEAD", function ($join) {
                $join->on("TSLODRAFT_SLOCD", "=", "TSLO_QUOCD")
                    ->on('TSLODRAFT_BRANCH', '=', 'TSLO_BRANCH');
            })
            ->whereNull("TSLO_QUOCD")
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('TSLODRAFT_BRANCH', Auth::user()->branch)
            ->get();

        return ['data' => $RS];
    }

    function loadById(Request $request)
    {
        $RS = T_SLODETA::on($this->dedicatedConnection)->select([
            "id",
            "TSLODETA_ITMCD",
            "MITM_ITMNM",
            "TSLODETA_USAGE_DESCRIPTION",
            "TSLODETA_ITMQT",
            "TSLODETA_PRC",
            "TSLODETA_OPRPRC",
            "TSLODETA_MOBDEMOB",
            'TSLODETA_PERIOD_FR',
            'TSLODETA_PERIOD_TO'
        ])
            ->leftJoin("M_ITM", function ($join) {
                $join->on("TSLODETA_ITMCD", "=", "MITM_ITMCD")
                    ->on('TSLODETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TSLODETA_SLOCD', base64_decode($request->id))
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')->get();
        $RSHeader = T_SLOHEAD::on($this->dedicatedConnection)->select('TSLO_TYPE', 'TSLO_SERVTRANS_COST', 'TSLO_ISCON')
            ->where('TSLO_SLOCD', base64_decode($request->id))
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->get();
        return ['dataItem' => $RS, 'dataHeader' => $RSHeader];
    }

    function deleteByID($id, $isDeleteOnly = false)
    {
        $getDeletedDetail = T_SLODETA::on($this->dedicatedConnection)
            ->where('TSLODETA_SLOCD', base64_decode($id))
            ->get();

        $cekInvoiceAcc = $this->getGencode(
            base64_encode('DEF_CUST_SO'),
            '',
            $_COOKIE['CGID']
        );

        $hasilAPI = null;
        if (count($cekInvoiceAcc) > 0) {
            $hasilAPI = $this->deleteACC(
                $this->dedicatedConnection,
                base64_decode($id),
            );

            // return $hasilAPI;
            if (is_object($hasilAPI) && method_exists($hasilAPI, 'getData')) {
                $hasilAPIData = $hasilAPI->getData(true);
                if (isset($hasilAPIData['status']) && $hasilAPIData['status'] == false) {
                    return response()->json([[$hasilAPIData['error']]], 406);
                    return response()->json($hasilAPIData, 406);
                }
            } elseif (is_array($hasilAPI) && isset($hasilAPI['status']) && $hasilAPI['status'] == false) {
                return response()->json([[$hasilAPI['error']]], 406);
                return response()->json($hasilAPI, 406);
            }
        }

        $totalAmount = 0;
        foreach ($getDeletedDetail as $key => $value) {
            $totalAmount += $value->TSLODETA_ITMQT * $value->TSLODETA_PRC;
        }

        $headerDelete = T_SLOHEAD::on($this->dedicatedConnection)
            ->where('TSLO_SLOCD', base64_decode($id))
            ->delete();

        $getDeletedDetail2 = T_SLODETA::on($this->dedicatedConnection)
            ->where('TSLODETA_SLOCD', base64_decode($id))
            ->delete();

        $taxes = $this->deleteTaxes(base64_decode($id), $this->dedicatedConnection);

        return [
            'msg' => 'Delete OK',
            'quotationHeader' => $headerDelete,
            'quotationDetail' => $getDeletedDetail2,
            'hasilApi' => $hasilAPI,
            'taxes' => $taxes
        ];
    }

    function getSLOByIDAPI($id)
    {
        $getData = T_SLOHEAD::on($this->dedicatedConnection)
            ->select(
                'TSLO_SLOCD',
                'TSLO_ISSUDT',
                'TSLO_PLAN_DLVDT',
                'TSLO_QUOCD',
                'TSLO_POCD',
                'TSLO_CUSCD',
                'TSLO_ATTN',
                DB::raw('CAST(TSLO_TYPE AS UNSIGNED) TSLO_TYPE'),
                'TSLO_ADDRESS_NAME',
                'TSLO_ADDRESS_DESCRIPTION',
                'TSLO_SERVTRANS_COST',
                DB::raw('CAST(TSLO_ISCON AS UNSIGNED) TSLO_ISCON')
            )
            ->where('TSLO_SLOCD', base64_decode($id))
            ->with('det', function ($j) {
                $j->select(
                    'TSLODETA_SLOCD',
                    'TSLODETA_ITMCD',
                    'TSLODETA_ITMQT',
                    DB::raw('CONVERT(TSLODETA_USAGE_DESCRIPTION, UNSIGNED) AS TSLODETA_USAGE_DESCRIPTION'),
                    'TSLODETA_PRC',
                    'TSLODETA_PERIOD_FR',
                    'TSLODETA_PERIOD_TO',
                );
            })
            ->with('quot')
            ->with('cust')
            ->first();

        return $getData;
    }

    function loadDraftById(Request $request)
    {
        $RS = T_SLO_DRAFT_DETAIL::on($this->dedicatedConnection)->select(["id", "TSLODRAFTDETA_ITMCD", "MITM_ITMNM", "TSLODRAFTDETA_ITMQT", "TSLODRAFTDETA_ITMPRC_PER"])
            ->leftJoin("M_ITM", function ($join) {
                $join->on("TSLODRAFTDETA_ITMCD", "=", "MITM_ITMCD")
                    ->on('TSLODRAFTDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TSLODRAFTDETA_SLOCD', base64_decode($request->id))
            ->where('TSLODRAFTDETA_BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')->get();
        return ['dataItem' => $RS];
    }

    function deleteItemById(Request $request)
    {
        $affectedRow = T_SLODETA::on($this->dedicatedConnection)
            ->where('id', $request->id)
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->update([
                'deleted_at' => date('Y-m-d H:i:s'),
                'deleted_by' => Auth::user()->nick_name
            ]);
            
        return ['msg' => $affectedRow ? 'OK' : 'could not be deleted', 'affectedRow' => $affectedRow];
    }

    public function update(Request $request)
    {
        # ubah data header
        $affectedRow = T_SLOHEAD::on($this->dedicatedConnection)
            ->where('TSLO_SLOCD', base64_decode($request->id))
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->update([
                'TSLO_CUSCD' => $request->TSLO_CUSCD,
                'TSLO_ATTN' => $request->TSLO_ATTN,
                'TSLO_POCD' => $request->TSLO_POCD,
                'TSLO_ISSUDT' => $request->TSLO_ISSUDT,
                'TSLO_PLAN_DLVDT' => $request->TSLO_PLAN_DLVDT,
                'TSLO_ADDRESS_NAME' => $request->TSLO_ADDRESS_NAME,
                'TSLO_ADDRESS_DESCRIPTION' => $request->TSLO_ADDRESS_DESCRIPTION,
                'TSLO_MAP_URL' => $request->TSLO_MAP_URL,
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }
    public function formReport()
    {
        $Usages = M_USAGE::on($this->dedicatedConnection)->select('MUSAGE_DESCRIPTION')->get();
        return view('report.receive_order', ['Usages' => $Usages]);
    }
    function report(Request $request)
    {
        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select(DB::raw("T_SLOHEAD.*,MCUS_CUSNM,TSLODETA_ITMCD,MITM_ITMNM,TSLODETA_ITMQT,TSLODETA_USAGE_DESCRIPTION,TSLODETA_PRC,TSLODETA_OPRPRC,TSLODETA_MOBDEMOB"))
            ->leftJoin('T_SLODETA', function ($join) {
                $join->on('TSLO_SLOCD', '=', 'TSLODETA_SLOCD')->on('TSLO_BRANCH', '=', 'TSLODETA_BRANCH');
            })
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TSLODETA_ITMCD', '=', 'MITM_ITMCD')->on('TSLODETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->join('M_CUS', function ($join) {
                $join->on('TSLO_CUSCD', '=', 'MCUS_CUSCD')->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->where("TSLO_ISSUDT", ">=", $request->dateFrom)
            ->where("TSLO_ISSUDT", "<=", $request->dateTo)
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->get()->toArray();

        if ($request->fileType === 'json') {
            return ['data' => $RS];
        }

        // Named after THIS report. The previous name (and the JS blob name) was
        // copy-pasted from the sales report, so the downloaded file said
        // "Sales Report" for a Receive Order listing.
        $filename = 'Receive Order Report ' . $request->dateFrom . ' to ' . $request->dateTo;

        if ($request->fileType === 'pdf') {
            $documents = $this->receiveOrderDocuments($RS);

            $grandQty = 0.0;
            $grandAmount = 0.0;
            foreach ($documents as $doc) {
                $grandQty += $doc['qty'];
                $grandAmount += $doc['amount'];
            }

            return Pdf::setPaper('A4', 'portrait')
                ->loadView('pdf.receiveOrderReport', [
                    'documents' => $documents,
                    'grandQty' => $grandQty,
                    'grandAmount' => $grandAmount,
                    'dateFrom' => $request->dateFrom,
                    'dateTo' => $request->dateTo,
                    'printedAt' => date('d M Y H:i'),
                    'header' => CompanyGroup::where('connection', $this->dedicatedConnection)->value('name')
                        ?: 'RECEIVE ORDER REPORT',
                ])
                ->setOptions([
                    'isRemoteEnabled' => false,
                    'dpi' => 96,
                    'defaultFont' => 'Helvetica',
                ])
                ->download($filename . '.pdf');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('RECEIVED-ORDER');
        $sheet->freezePane('A2');

        // A period with no rows has no keys to print; without this the export
        // failed on $RS[0] instead of returning an empty sheet.
        if (!empty($RS)) {
            $sheet->fromArray(array_keys($RS[0]), null, 'A1');
            $sheet->fromArray($RS, null, 'A2');
        }

        foreach (range('A', 'Z') as $r) {
            $sheet->getColumnDimension($r)->setAutoSize(true);
        }

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        header('Content-Type: application/vnd.ms-excel');
        header('Content-Disposition: attachment;filename="' . $filename . '.xlsx"');
        header('Cache-Control: max-age=0');
        $writer->save('php://output');
    }

    /**
     * Report rows grouped per Receive Order document, for the PDF listing.
     *
     * The item lines stay under their own document so the view can print the
     * document columns once and close the document with a Subtotal. Grouping
     * needs each document's lines contiguous, and the report query returns rows
     * in no guaranteed order, so the sort is explicit.
     *
     * @param  array<int,array> $rows report rows (header joined to item + customer)
     * @return array<int,array>        no/doc/date/cust/qty/amount/lines per document
     */
    protected function receiveOrderDocuments(array $rows): array
    {
        usort($rows, function ($a, $b) {
            return [(string) $a['TSLO_ISSUDT'], (string) $a['TSLO_SLOCD']]
                <=> [(string) $b['TSLO_ISSUDT'], (string) $b['TSLO_SLOCD']];
        });

        $documents = [];

        foreach ($rows as $r) {
            // Slocd alone is not unique across branches in T_SLOHEAD.
            $key = $r['TSLO_SLOCD'] . '|' . ($r['TSLO_BRANCH'] ?? '');

            if (!isset($documents[$key])) {
                $documents[$key] = [
                    'no' => count($documents) + 1,
                    'doc' => $r['TSLO_SLOCD'],
                    'date' => $r['TSLO_ISSUDT'],
                    'cust' => $r['MCUS_CUSNM'],
                    'qty' => 0.0,
                    'amount' => 0.0,
                    'lines' => [],
                ];
            }

            // A header with no surviving detail line still prints, with an empty
            // line, so the document does not vanish from the listing.
            $qty = (float) $r['TSLODETA_ITMQT'];
            $price = (float) $r['TSLODETA_PRC'];
            $amount = $qty * $price;

            $documents[$key]['qty'] += $qty;
            $documents[$key]['amount'] += $amount;
            $documents[$key]['lines'][] = [
                'itmcd' => $r['TSLODETA_ITMCD'],
                'itmnm' => $r['MITM_ITMNM'],
                'qty' => $qty,
                'price' => $price,
                'amount' => $amount,
            ];
        }

        return array_values($documents);
    }

    function notificationsDraft()
    {
        $dataTobeUpproved = [];
        $dataPurchaseRequestApproved = [];
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        if (in_array($activeRole['code'], ['marketing', 'marketing_adm'])) {
            # Query untuk data Purchase Order Draft
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_SLO_DRAFT_DETAIL')
                ->selectRaw("COUNT(*) TTLDETAIL, TSLODRAFTDETA_SLOCD")
                ->groupBy("TSLODRAFTDETA_SLOCD")
                ->where('TSLODRAFTDETA_BRANCH', Auth::user()->branch)
                ->whereNull('deleted_at');
            $dataTobeUpproved = T_SLO_DRAFT_HEAD::on($this->dedicatedConnection)->select(DB::raw("TSLODRAFT_SLOCD,max(TTLDETAIL) TTLDETAIL, max(T_SLO_DRAFT_HEAD.created_at) CREATED_AT,max(TSLODRAFT_POCD) TSLODRAFT_POCD"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TSLODRAFT_SLOCD", "=", "TSLODRAFTDETA_SLOCD");
                })
                ->whereNull("TSLODRAFT_APPRVDT")
                ->where('TSLODRAFT_BRANCH', Auth::user()->branch)
                ->groupBy('TSLODRAFT_SLOCD')->get();
        }
        return [
            'data' => $dataTobeUpproved,
            'dataApproved' => $dataPurchaseRequestApproved
        ];
    }

    public function formApprovalDraft()
    {
        return view('transaction.sales_order_draft_status');
    }

    public function updateItem(Request $request)
    {
        $affectedRow = 0;
        # ubah data detail
        $affectedRow = T_SLODETA::on($this->dedicatedConnection)
            ->where('id', $request->id)
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->update([
                'TSLODETA_ITMCD' => $request->TSLODETA_ITMCD,
                'TSLODETA_ITMQT' => $request->TSLODETA_ITMQT,
                'TSLODETA_USAGE_DESCRIPTION' => $request->TSLODETA_USAGE_DESCRIPTION,
                'TSLODETA_PRC' => $request->TSLODETA_PRC,
                'TSLODETA_OPRPRC' => $request->TSLODETA_OPRPRC ? $request->TSLODETA_OPRPRC : 0,
                'TSLODETA_MOBDEMOB' => $request->TSLODETA_MOBDEMOB ? $request->TSLODETA_MOBDEMOB : 0,
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    public function salesReportForm()
    {
        return view('tribinapp_layouts', ['routeApp' => 'salesReport']);
    }

    /**
     * Sales Report with a month picker and a branch filter.
     *
     * Kept as its own form rather than replacing salesReportForm, so the existing
     * report stays untouched for anyone who depends on the plain date range.
     */
    public function monthlySalesReportForm()
    {
        return view('tribinapp_layouts', ['routeApp' => 'monthlySalesReport']);
    }

    /**
     * Branches this user may filter the report by, for the form's dropdown.
     *
     * This method name is also declared on SalesReportFilterTraits; the trait's
     * version was renamed to salesReportBranchOptionList() because a class method
     * always shadows a same-named trait method, which made this one recurse into
     * itself until the memory limit was exhausted.
     */
    public function salesReportBranchOptions()
    {
        return ['data' => $this->salesReportBranchOptionList()];
    }

    public function salesReportByCustForm()
    {
        return view('tribinapp_layouts', ['routeApp' => 'salesReportByCust']);
    }

    public function marketingReport(Request $request)
    {
        set_time_limit(600);

        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        // ==== List kategori ====
        $listCat = [];
        if (is_array($request->itmCat) && count($request->itmCat) > 0) {
            $listCat = $request->itmCat;
        } else {
            $listCat = M_ITM::on($this->dedicatedConnection)
                ->select(DB::raw("COALESCE(MITM_ITMCAT, '-') as MITM_ITMCAT"))
                ->groupBy('MITM_ITMCAT')
                ->pluck('MITM_ITMCAT')
                ->toArray();
        }

        // return $listCat;

        // ==== Output data ====
        $groupByBranch = false;

        $hasilTemp = [];

        // ==== Meta totals (subtotal + grand total), one set per branch bucket ====
        // Same shape the blade has always read ($meta[SECTION]['grand'],
        // $meta['catsub'][SECTION], $meta['sub'][SECTION]), just keyed by branch
        // first: $meta[$bKey][...].
        $emptyMeta = function (): array {
            $zero = ['qty' => 0, 'tax' => 0, 'disc' => 0, 'total' => 0, 'qty_fmt' => 'Rp 0', 'tax_fmt' => 'Rp 0', 'disc_fmt' => 'Rp 0', 'total_fmt' => 'Rp 0'];

            return [
                'BARU' => ['grand' => $zero],
                'PERPANJANGAN' => ['grand' => $zero],
                // per-category rollup: ['catsub'][SECTION][CAT] => qty,tax,disc,total + *_fmt
                'catsub' => ['BARU' => [], 'PERPANJANGAN' => []],
                // subtotal: ['sub'][SECTION][CAT][USAGE] => qty,tax,disc,total + *_fmt
                'sub' => ['BARU' => [], 'PERPANJANGAN' => []],
            ];
        };

        $meta = [];

        // ==== 1 query saja ====
        // Month (mode=month) and branch filtering are optional; without them the
        // resolved period is exactly the manual fdate/ldate the caller sent, and
        // the plain view is queried, so the previous behaviour is preserved.
        $period = $this->resolveSalesReportPeriod($request);

        if ($period === null) {
            return response()->json([
                'error' => ['Pilih bulan laporan, atau isi tanggal awal dan tanggal akhir.'],
            ], 406);
        }

        $filteringByBranch = $this->wantsSalesReportBranch($request);
        $branch = $this->resolveSalesReportBranch($request);
        $reportView = $this->resolveSalesReportView($filteringByBranch);

        // A branch was asked for but could not be honoured: the view may be missing,
        // or (for other company groups) it may exist yet carry no branch column.
        // Service V_SALES_REPORT_TMP does expose TSLO_BRANCH -- its POS leg derives
        // it at query time from the creating user's users.branch
        // (LEFT JOIN users u ON tp.created_by = u.nick_name) -- so branch filtering
        // applies there too. When it genuinely cannot be applied, say so rather than
        // showing every branch as if the filter had applied.
        $branchFilterApplied = $filteringByBranch
            && $branch !== ''
            && $reportView === $this->salesReportBranchView
            && $this->salesReportViewHasBranchColumn($reportView);

        // Show a Cabang column whenever the view can supply a branch code. Branch
        // names are resolved once below rather than per row. This is only the
        // SCHEMA's opinion: whether the fetched rows carry a branch is settled
        // after the buffer, below.
        $showBranchColumn = $this->salesReportViewHasBranchColumn($reportView);

        // Branch-major when the user picked "Semua Cabang": one bucket per branch,
        // so the blade can start each branch on a new page. When a single branch is
        // filtered (or the view has no branch column) there is exactly one bucket
        // under the '' key and the render is unchanged.
        $groupByBranch = $showBranchColumn && !$branchFilterApplied;

        $selectColumns = [
            DB::raw("COALESCE(MITM_ITMCAT, '-') as MITM_ITMCAT"),
            'MUSAGE_ALIAS',
            'TSLO_SLOCD',
            'MITM_ITMCD',
            'MITM_ITMNM',
            'TDLVORDDETA_DLVCD',
            'TQUO_PROJECT_LOCATION',
            'CSPK_PIC_AS',
            'CSPK_PIC_NAME',
            'MCUS_CUSNM',
            'TSLODETA_ITMQT',
            'totalTax',
            'name',
            'TSLODETA_PERIOD_FR',
            'TSLODETA_PERIOD_TO',
        ];

        if ($showBranchColumn) {
            // Only a branch-aware view carries this column.
            $selectColumns[] = 'TSLO_BRANCH';
        }

        // code => name, for the Cabang column.
        $branchNames = $showBranchColumn ? $this->salesReportBranchNames() : [];

        // Safety limit (optional)
        $maxRows = 10000; // sesuaikan

        // The report's own view query costs seconds (measured ~12 s on a 400-day
        // window, ~31 s on two years; on prod a one-month window was 22.1s before
        // the pushdown), so it runs exactly ONCE and its rows are buffered.
        // salesReportRowsForWindow() prefers the pushdown procedure on company DBs
        // that have it and falls back to the view path otherwise; either way the
        // buffer holds the same rows in the same render order. Attribution,
        // allocation and the render loop below walk this one buffer; calling the
        // query twice would pay it twice.
        $buffer = $this->salesReportRowsForWindow(
            $reportView,
            $selectColumns,
            "{$period['fdate']} 00:00:00",
            "{$period['ldate']} 23:59:59",
            $listCat,
            $activeRole,
            $branchFilterApplied,
            $branch,
            $maxRows
        );

        // The fetch path can lose the branch column: on production
        // P_SALES_REPORT_TMP_PUSHDOWN selects no TSLO_BRANCH, so the buffer has the
        // key absent (or empty) on every row even though the view has it. Grouping
        // per branch is only honest when the ROWS carry a branch; otherwise every
        // row lands in the '' bucket and prints under "Tanpa Cabang", and the Cabang
        // column prints a blank cell per row. Ask the buffer, not the schema.
        if (! $this->salesReportRowsCarryBranch($buffer)) {
            $groupByBranch = false;
            $showBranchColumn = false;
        }

        // ==== Per-line discount (quotation snapshot), attributed in PHP ====
        // Not joined into the query or the view: one quotation line fans out into
        // many delivery rows, so a join would repeat the discount once per row and
        // inflate the existing Jumlah/Pajak/Total. See SalesReportDiscountAllocator.
        // The delivery history is looked up with the SAME filters, which is why they
        // are forwarded rather than re-derived.
        $discAt = $this->allocateSalesReportDiscounts($buffer, $period['fdate'], [
            'listCat' => $listCat,
            'activeRole' => $activeRole,
            'branchFilterApplied' => $branchFilterApplied,
            'branch' => $branch,
        ]);

        // ==== Tax: read straight from the row source, one value per row ====
        // The pushdown procedure on prod (P_SALES_REPORT_TMP_PUSHDOWN) already
        // returns the document's tax SPLIT across its rows, so summing the column
        // per row is correct there: 166/PT/SLO/XII/2025 is 21 rows at 297.000 and
        // sums to exactly 8.580.000. Splitting again would divide it a second time.
        foreach ($buffer as $i => $row) {
            $cat = $row['MITM_ITMCAT'] ?? 'UNKNOWN';
            $usage = $row['MUSAGE_ALIAS'] ?? 'UNKNOWN';

            // Branch bucket. '' keeps the pre-existing single-bucket behaviour.
            $bKey = $groupByBranch ? (string) ($row['TSLO_BRANCH'] ?? '') : '';

            if (!isset($meta[$bKey])) {
                $meta[$bKey] = $emptyMeta();
                $hasilTemp[$bKey] = ['BARU' => [], 'PERPANJANGAN' => []];
            }

            $isPerpanjangan = str_contains((string) ($row['TSLO_SLOCD'] ?? ''), '-');
            $section = $isPerpanjangan ? 'PERPANJANGAN' : 'BARU';

            $qty = (float) ($row['TSLODETA_ITMQT'] ?? 0);
            $tax = (float) ($row['totalTax'] ?? 0);

            // SUM of that line's discounts, already applied on the quotation; 0 when
            // the row maps to no line (or to an ambiguous one) and when DISCAMT is NULL.
            $disc = (float) ($discAt[$i] ?? 0);

            // --- Meta: grand total ---
            $meta[$bKey][$section]['grand']['qty'] += $qty;
            $meta[$bKey][$section]['grand']['tax'] += $tax;
            $meta[$bKey][$section]['grand']['disc'] += $disc;

            // --- Meta: subtotal per cat (rollup of the per-usage rows below) ---
            if (!isset($meta[$bKey]['catsub'][$section][$cat])) {
                $meta[$bKey]['catsub'][$section][$cat] = ['qty' => 0, 'tax' => 0, 'disc' => 0, 'total' => 0, 'qty_fmt' => 'Rp 0', 'tax_fmt' => 'Rp 0', 'disc_fmt' => 'Rp 0', 'total_fmt' => 'Rp 0'];
            }
            $meta[$bKey]['catsub'][$section][$cat]['qty'] += $qty;
            $meta[$bKey]['catsub'][$section][$cat]['tax'] += $tax;
            $meta[$bKey]['catsub'][$section][$cat]['disc'] += $disc;

            // --- Meta: subtotal per cat+usage ---
            if (!isset($meta[$bKey]['sub'][$section][$cat][$usage])) {
                $meta[$bKey]['sub'][$section][$cat][$usage] = ['qty' => 0, 'tax' => 0, 'disc' => 0, 'total' => 0, 'qty_fmt' => 'Rp 0', 'tax_fmt' => 'Rp 0', 'disc_fmt' => 'Rp 0', 'total_fmt' => 'Rp 0'];
            }
            $meta[$bKey]['sub'][$section][$cat][$usage]['qty'] += $qty;
            $meta[$bKey]['sub'][$section][$cat][$usage]['tax'] += $tax;
            $meta[$bKey]['sub'][$section][$cat][$usage]['disc'] += $disc;

            // --- Precompute formatting untuk view ---
            $row['disc'] = $disc;
            $row['disc_fmt'] = $this->rupiah($disc);
            $row['qty_fmt'] = $this->rupiah($qty);
            $row['tax_fmt'] = $this->rupiah($tax);
            $row['total'] = ($qty - $disc) + $tax;
            $row['total_fmt'] = $this->rupiah($row['total']);

            $row['period_fr_fmt'] = \App\Support\Formatter::date($row['TSLODETA_PERIOD_FR'] ?? null);

            $row['period_to_fmt'] = \App\Support\Formatter::date($row['TSLODETA_PERIOD_TO'] ?? null);

            $row['driver_name'] = C_SPK::isDriver($row['CSPK_PIC_AS'] ?? '') ? ($row['CSPK_PIC_NAME'] ?? '') : '';
            $row['operator_name'] = C_SPK::isOperator($row['CSPK_PIC_AS'] ?? '') ? ($row['CSPK_PIC_NAME'] ?? '') : '';

            // Cabang: prefer the branch name, fall back to the raw code so a branch
            // missing from M_BRANCH still shows something rather than a blank cell.
            if ($showBranchColumn) {
                $code = (string) ($row['TSLO_BRANCH'] ?? '');
                $row['branch_name'] = $code === ''
                    ? ''
                    : ($branchNames[$code] ?? $code);
            }

            // --- Push ke hasil ---
            $hasilTemp[$bKey][$section][$cat][$usage][] = $row;
        }

        // Finalize meta formatting, per branch bucket: every grand / category /
        // usage subtotal is a per-branch figure, so the same pass runs per bucket.
        foreach ($meta as $bKey => $bucket) {
            foreach (['BARU', 'PERPANJANGAN'] as $sec) {
                $meta[$bKey][$sec]['grand']['total'] = ($meta[$bKey][$sec]['grand']['qty'] - $meta[$bKey][$sec]['grand']['disc']) + $meta[$bKey][$sec]['grand']['tax'];
                $meta[$bKey][$sec]['grand']['qty_fmt'] = $this->rupiah($meta[$bKey][$sec]['grand']['qty']);
                $meta[$bKey][$sec]['grand']['tax_fmt'] = $this->rupiah($meta[$bKey][$sec]['grand']['tax']);
                $meta[$bKey][$sec]['grand']['disc_fmt'] = $this->rupiah($meta[$bKey][$sec]['grand']['disc']);
                $meta[$bKey][$sec]['grand']['total_fmt'] = $this->rupiah($meta[$bKey][$sec]['grand']['total']);

                foreach (($meta[$bKey]['catsub'][$sec] ?? []) as $cat => $cs) {
                    $cst = (($cs['qty'] ?? 0) - ($cs['disc'] ?? 0)) + ($cs['tax'] ?? 0);
                    $meta[$bKey]['catsub'][$sec][$cat]['total'] = $cst;
                    $meta[$bKey]['catsub'][$sec][$cat]['qty_fmt'] = $this->rupiah((float) ($cs['qty'] ?? 0));
                    $meta[$bKey]['catsub'][$sec][$cat]['tax_fmt'] = $this->rupiah((float) ($cs['tax'] ?? 0));
                    $meta[$bKey]['catsub'][$sec][$cat]['disc_fmt'] = $this->rupiah((float) ($cs['disc'] ?? 0));
                    $meta[$bKey]['catsub'][$sec][$cat]['total_fmt'] = $this->rupiah((float) $cst);
                }

                foreach (($meta[$bKey]['sub'][$sec] ?? []) as $cat => $usages) {
                    foreach ($usages as $usage => $st) {
                        $total = (($st['qty'] ?? 0) - ($st['disc'] ?? 0)) + ($st['tax'] ?? 0);
                        $meta[$bKey]['sub'][$sec][$cat][$usage]['total'] = $total;
                        $meta[$bKey]['sub'][$sec][$cat][$usage]['qty_fmt'] = $this->rupiah((float) ($st['qty'] ?? 0));
                        $meta[$bKey]['sub'][$sec][$cat][$usage]['tax_fmt'] = $this->rupiah((float) ($st['tax'] ?? 0));
                        $meta[$bKey]['sub'][$sec][$cat][$usage]['disc_fmt'] = $this->rupiah((float) ($st['disc'] ?? 0));
                        $meta[$bKey]['sub'][$sec][$cat][$usage]['total_fmt'] = $this->rupiah((float) $total);
                    }
                }
            }
        }

        // Branch groups in ascending branch-code order, so page order is stable
        // between renders. A bucket only exists when it holds at least one row, so
        // an empty branch never produces an empty page.
        ksort($hasilTemp);
        ksort($meta);

        $branchGroups = [];
        foreach ($hasilTemp as $bKey => $sections) {
            $bKey = (string) $bKey;
            $branchGroups[] = [
                'key' => $bKey,
                'label' => !$groupByBranch ? ''
                    : ($bKey === '' ? 'Tanpa Cabang' : trim(($branchNames[$bKey] ?? $bKey) . ' (' . $bKey . ')')),
                'data' => $sections,
                'meta' => $meta[$bKey] ?? $emptyMeta(),
            ];
        }

        // Approval Setup
        $companyGroupData = CompanyGroup::where('connection', $this->dedicatedConnection)->first();

        $getApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('marketing_report'),
            $_COOKIE['CGID']
        );

        $hasilApproval = [];
        foreach (json_decode($getApproval['MGECD_DESC'], true) as $value) {
            $hasilApproval[] = [
                'name' => !empty($value['isOwnApproval']) && $value['isOwnApproval']
                    ? Auth::user()->name
                    : ($value['username'] ?? ''),
                'remarks' => $value['remarks'] ?? '',
            ];
        }

        // return $hasilTemp;

        // PDF render
        $pdf = Pdf::setPaper('A4', 'portrait')
            ->loadView('pdf.salesReport', [
                'branchGroups' => $branchGroups,
                'groupByBranch' => $groupByBranch,
                'dateRange' => [$period['fdate'], $period['ldate']],
                'periodLabel' => $this->salesReportPeriodLabel($period),
                'branchLabel' => $this->salesReportBranchLabel($branchFilterApplied, $branch),
                'showBranchColumn' => $showBranchColumn ?? false,
                'header' => $companyGroupData->name,
                'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
                'addr' => $companyGroupData->address,
                'approvalList' => $hasilApproval,

                // set true kalau mau header tabel ulang tiap page (lebih lambat kalau data banyak)
                'repeatTableHeader' => false,
            ])
            ->setOptions([
                'isRemoteEnabled' => false,
                'dpi' => 96,
                'defaultFont' => 'Helvetica',
            ]);

        return base64_encode($pdf->output());
    }

    private function rupiah(float $n): string
    {
        return 'Rp ' . number_format($n, 0, ',', '.');
    }

    /**
     * The report's row query, without a date window and without a select list.
     *
     * Every filter that decides WHICH rows the report shows lives here, so the D-1
     * history lookup (the same rows, an earlier window) cannot silently drift from
     * what is on the page: an extra row counted as "delivered before" would release
     * that much less discount in this period, and the two would disagree with no
     * error anywhere.
     *
     * @param  array<int,string> $listCat
     */
    protected function salesReportRowsQuery(
        string $view,
        array $listCat,
        array $activeRole,
        bool $branchFilterApplied,
        string $branch
    ) {
        return DB::connection($this->dedicatedConnection)
            ->table($view)
            ->when(!empty($listCat), function ($qq) use ($listCat) {
                $qq->whereIn(DB::raw("COALESCE(MITM_ITMCAT, '-')"), $listCat);
            })
            ->when(!in_array($activeRole['code'], ['root', 'accounting', 'director', 'manager', 'general_manager']), function ($qq) {
                $qq->where('created_by', Auth::user()->nick_name);
            })
            ->when($branchFilterApplied, function ($qq) use ($branch) {
                $qq->where('TSLO_BRANCH', $branch);
            });
    }

    /**
     * Per-line discount for the buffered report rows: buffer position => amount.
     *
     * Two small keyed queries plus the pure allocation in
     * {@see \App\Support\SalesReportDiscountAllocator}; the report's own view is
     * neither changed nor joined. Returns [] (every row then prints Rp 0) if the
     * prefetch fails, so a discount lookup can never take the report down.
     *
     * @param  array<int,array> $buffer  report rows in render order
     * @param  string           $fdate   first day of the report period
     * @param  array            $filters the report's own category / role / branch filters,
     *                                   forwarded so the D-1 history counts the same rows
     * @return array<int,float>
     */
    protected function allocateSalesReportDiscounts(array $buffer, string $fdate, array $filters): array
    {
        if (empty($buffer)) {
            return [];
        }

        $slocds = [];
        foreach ($buffer as $r) {
            if (($r['TSLO_SLOCD'] ?? '') !== '') {
                $slocds[(string) $r['TSLO_SLOCD']] = true;
            }
        }
        $slocds = array_keys($slocds);

        if (empty($slocds)) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($slocds), '?'));

        try {
            // P-A: the quotation LINE discount for every document in the buffer.
            // TQUODETA_DISCAMT is already the line's summed-and-once-rounded
            // discount, so nothing is summed here and TQUODETA_DISCDETAIL is
            // deliberately not read.
            //
            // The pool is deliberately NOT keyed per document: one quotation is
            // routinely delivered by several documents (25 share a single QUOCD on
            // jatpt), so a per-document pool would hand every sibling the whole line
            // discount - measured: one line's 3,780,000 came out as 49,140,000. The
            // line id keys the pool, so the line's discount is split over all of its
            // rows, wherever they are.
            $qLines = DB::connection($this->dedicatedConnection)->select(
                "SELECT h.TSLO_SLOCD AS slocd, h.TSLO_QUOCD AS quocd, d.id AS qid,
                        d.TQUODETA_ITMCD AS qitm,
                        COALESCE(d.TQUODETA_DISCAMT, 0) AS disc
                   FROM T_SLOHEAD h
                   JOIN T_QUODETA d
                     ON d.TQUODETA_QUOCD = h.TSLO_QUOCD AND d.deleted_at IS NULL
                  WHERE h.TSLO_SLOCD IN ($ph)",
                $slocds
            );

            // lineKey => [qid => true]. More than one candidate means the document
            // carries two quotation lines under the same item code, which is ambiguous
            // -> the allocator leaves those rows at 0 rather than picking one.
            $candidatesByKey = [];
            $discByQid = [];
            $discountedQuocds = [];

            foreach ($qLines as $x) {
                $candidatesByKey[SalesReportDiscountAllocator::lineKey($x->slocd, $x->qitm)][(int) $x->qid] = true;
                $discByQid[(int) $x->qid] = (float) $x->disc;

                if ((float) $x->disc > 0 && (string) $x->quocd !== '') {
                    $discountedQuocds[(string) $x->quocd] = true;
                }
            }

            // D-1 needs what each DISCOUNTED line already delivered in earlier periods.
            // Two things make that cheap in practice:
            //  - no discount at all (every live line today) -> the history is never
            //    computed, so the plain report pays nothing for the fix;
            //  - the history is fetched per QUOTATION, because a line delivered across
            //    two months is delivered by DIFFERENT SLO documents; the buffer alone
            //    holds only this period's.
            // Only reached when a discount exists, and it stays read-only.
            $historySlocds = [];
            if ($discountedQuocds) {
                $qph = implode(',', array_fill(0, count($discountedQuocds), '?'));
                foreach (DB::connection($this->dedicatedConnection)->select(
                    "SELECT TSLO_SLOCD AS slocd FROM T_SLOHEAD WHERE TSLO_QUOCD IN ($qph)",
                    array_keys($discountedQuocds)
                ) as $s) {
                    $historySlocds[(string) $s->slocd] = true;
                }
            }

            $extraSlocds = array_values(array_diff(array_keys($historySlocds), $slocds));

            // The quotation lines of those SIBLING documents too, into the same maps.
            // Without this the historical rows cannot be attributed at all - the
            // candidate key is (document, item), and the sibling document is not one
            // of the buffer's - which silently returned "delivered before = 0" for
            // every line and released each period's whole delivery (caught by
            // probe_cross_period.php: 21 monthly rows of Rp 6.000.000 each released
            // their full amount instead of telescoping to the line's discount).
            if ($extraSlocds) {
                $eph = implode(',', array_fill(0, count($extraSlocds), '?'));

                foreach (DB::connection($this->dedicatedConnection)->select(
                    "SELECT h.TSLO_SLOCD AS slocd, d.id AS qid, d.TQUODETA_ITMCD AS qitm,
                            COALESCE(d.TQUODETA_DISCAMT, 0) AS disc
                       FROM T_SLOHEAD h
                       JOIN T_QUODETA d
                         ON d.TQUODETA_QUOCD = h.TSLO_QUOCD AND d.deleted_at IS NULL
                      WHERE h.TSLO_SLOCD IN ($eph)",
                    $extraSlocds
                ) as $x) {
                    $candidatesByKey[SalesReportDiscountAllocator::lineKey($x->slocd, $x->qitm)][(int) $x->qid] = true;
                    $discByQid[(int) $x->qid] = (float) $x->disc;
                }
            }

            // P-B: report row -> the ORDERED item code. The view exposes the ACTUAL
            // code (M_ITM is joined on TDLVORDDETA_ITMCD_ACT), while the quotation
            // line is stored under the ordered one. Covers the sibling documents too,
            // so the historical rows can be attributed by the same key.
            $allSlocds = array_values(array_unique(array_merge($slocds, $extraSlocds)));
            $aph = implode(',', array_fill(0, count($allSlocds), '?'));

            $dLines = DB::connection($this->dedicatedConnection)->select(
                "SELECT TDLVORDDETA_SLOCD AS slocd, TDLVORDDETA_DLVCD AS dlvcd,
                        TDLVORDDETA_ITMCD_ACT AS act, TDLVORDDETA_ITMCD AS ordered
                   FROM T_DLVORDDETA
                  WHERE TDLVORDDETA_SLOCD IN ($aph)",
                $allSlocds
            );

            $orderedByKey = SalesReportDiscountAllocator::orderedByRowKey($dLines);

            // P-D: amount each line delivered BEFORE this period, out of the same view
            // with the same filters, grouped so the rows cross the wire summarised.
            $deliveredBeforeByQid = [];

            if ($historySlocds) {
                $history = $this->salesReportRowsQuery(
                    $this->resolveSalesReportView(false),
                    $filters['listCat'],
                    $filters['activeRole'],
                    $filters['branchFilterApplied'],
                    $filters['branch']
                )
                    ->whereIn('TSLO_SLOCD', $allSlocds)
                    ->where('SLODET_DATE', '<', "{$fdate} 00:00:00")
                    ->groupBy('TSLO_SLOCD', 'TDLVORDDETA_DLVCD', 'MITM_ITMCD')
                    ->select(
                        'TSLO_SLOCD as slocd',
                        'TDLVORDDETA_DLVCD as dlvcd',
                        'MITM_ITMCD as act',
                        DB::raw('SUM(TSLODETA_ITMQT) as amt')
                    )
                    ->cursor();

                $deliveredBeforeByQid = $this->attributeDeliveredAmounts(
                    $history,
                    $orderedByKey,
                    $candidatesByKey
                );
            }
        } catch (\Throwable $e) {
            Log::warning('sales-report: discount prefetch failed, reporting Rp 0', [
                'connection' => $this->dedicatedConnection,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $allocation = SalesReportDiscountAllocator::allocate(
            $buffer,
            $orderedByKey,
            $candidatesByKey,
            $discByQid,
            $deliveredBeforeByQid
        );

        // The honest-but-quiet conditions, where a row legitimately has no discount
        // to show. Logged so a silently dropped discount can be noticed instead of
        // only ever reading "Rp 0".
        if (! empty($allocation['carry'])) {
            // D-1: the line has not delivered enough yet to release its whole
            // discount. The remainder is carried forward and the later report
            // periods release it as the delivery lands; nothing is printed for it
            // here, because printing it would put Disc above Jumlah on these rows.
            Log::warning('sales-report: line discount carried forward (not yet delivered)', [
                'connection' => $this->dedicatedConnection,
                'lines' => array_slice($allocation['carry'], 0, 10, true),
                'count' => count($allocation['carry']),
            ]);
        }

        if (! empty($allocation['ambiguous'])) {
            Log::notice('sales-report: rows left at Rp 0 (ambiguous quotation line)', [
                'connection' => $this->dedicatedConnection,
                'documents' => $allocation['ambiguous'],
            ]);
        }

        if (! empty($allocation['unmatched'])) {
            Log::notice('sales-report: rows left at Rp 0 (no matching quotation line)', [
                'connection' => $this->dedicatedConnection,
                'documents' => $allocation['unmatched'],
            ]);
        }

        return $allocation['disc'];
    }

    /**
     * Amount delivered per quotation line from grouped report rows, attributed by
     * exactly the allocator's rule: a row with no ordered code, or one matching more
     * than one candidate line, belongs to no line and contributes to no total.
     *
     * @param  iterable                  $rows            objects carrying slocd/dlvcd/act/amt
     * @param  array<string,string|null> $orderedByKey    from orderedByRowKey()
     * @param  array<string,array>       $candidatesByKey lineKey() => [qid => true]
     * @return array<int,float> qid => delivered amount
     */
    protected function attributeDeliveredAmounts(iterable $rows, array $orderedByKey, array $candidatesByKey): array
    {
        $byQid = [];

        foreach ($rows as $h) {
            $slocd = (string) $h->slocd;
            $ordered = $orderedByKey[SalesReportDiscountAllocator::rowKey($slocd, $h->dlvcd, $h->act)] ?? null;

            if ($ordered === null) {
                continue;
            }

            $candidates = $candidatesByKey[SalesReportDiscountAllocator::lineKey($slocd, $ordered)] ?? [];

            // Never a guess: ambiguous rows are left out, exactly as allocate() does.
            if (count($candidates) !== 1) {
                continue;
            }

            $qid = array_key_first($candidates);
            $byQid[$qid] = ($byQid[$qid] ?? 0.0) + (float) $h->amt;
        }

        return $byQid;
    }


    public function marketingReportByCust(Request $request)
    {
        set_time_limit(600);

        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        $allowedRoles = ['root', 'accounting', 'director', 'manager', 'general_manager', 'pos_adm'];

        // Ambil list customer code
        if (!empty($request->cust) && count($request->cust) > 0) {
            $listCat = $request->cust;
        } else {
            $custQuery = M_CUS::on($this->dedicatedConnection)
                ->select('MCUS_CUSCD')
                ->groupBy('MCUS_CUSCD');

            if ($request->typeCust === '1') {
                $custQuery->where('MCUS_TYPE', '<>', 3);
            } elseif ($request->typeCust === '3') {
                $custQuery->where('MCUS_TYPE', 3);
            }

            $listCat = $custQuery->pluck('MCUS_CUSCD')->toArray();
        }

        // return $listCat;

        if (empty($listCat)) {
            $hasil = [];
        } else {
            $query = DB::connection($this->dedicatedConnection)
                ->table('V_SALES_REPORT as v')
                ->leftJoin('M_CUS as c', 'c.MCUS_CUSCD', '=', 'v.MCUS_CUSCD')
                ->leftJoin('T_DLVORDHEAD as dh', 'dh.TDLVORD_DLVCD', '=', 'v.TDLVORDDETA_DLVCD')
                ->select(
                    'v.*',
                    'c.MCUS_CUSNM',
                    'c.MCUS_TYPE',
                    DB::raw('dh.TDLVORD_TYPE as TDLVORD_TYPE')
                )
                ->whereIn('v.MCUS_CUSCD', $listCat)
                ->whereBetween('v.SLODET_DATE', [
                    $request->input('fdate') . ' 00:00:00',
                    $request->input('ldate') . ' 23:59:59',
                ]);

            if (!in_array($activeRole['code'], $allowedRoles)) {
                $query->where('v.created_by', Auth::user()->nick_name);
            }

            $rows = $query
                ->orderBy('c.MCUS_CUSNM')
                ->orderBy('v.SLODET_DATE')
                ->get();

            // Fix OPR: combine multiple SRV_OPR_TYPE records per service det with "," (was showing as "OPERATOR" per row)
            // V_SALES_REPORT groups by op.MGECD_VALUE/DESC, so 2 OPR types become 2 rows. Combine them.
            $rows = $rows->groupBy(function ($item) {
                // Key that identifies same sales line ignoring OPR differences
                return implode('|', [
                    $item->TSLO_SLOCD ?? '',
                    $item->MITM_ITMCD ?? '',
                    $item->TDLVORDDETA_DLVCD ?? '',
                    $item->SLODET_DATE ?? '',
                    $item->QTY ?? $item->TSLODETA_ITMQT ?? '',
                    $item->PRC ?? '',
                    $item->MCUS_CUSCD ?? '',
                    $item->MUSAGE_ALIAS ?? '',
                ]);
            })->map(function ($group) {
                if ($group->count() > 1) {
                    $first = $group->first();
                    // Combine distinct operator names / AS with comma
                    $names = $group->pluck('CSPK_PIC_NAME')->filter(fn($v) => !empty($v) && $v !== '-')->unique()->values();
                    $asList = $group->pluck('CSPK_PIC_AS')->filter(fn($v) => !empty($v) && $v !== '-')->unique()->values();
                    if ($names->isNotEmpty()) {
                        $first->CSPK_PIC_NAME = $names->implode(', ');
                    }
                    if ($asList->isNotEmpty()) {
                        // If multiple AS (e.g., OPERATOR, DRIVER) combine, else keep single
                        $first->CSPK_PIC_AS = $asList->implode(', ');
                    }
                    // Keep COA/MUSAGE consistent (first)
                    return $first;
                }
                return $group->first();
            })->values();

            // Enrich rows with COA and handle TDLVORD_TYPE fallback for service (service rows have cek/SERVICED_UNIT)
            // Fix OPR display: cek = SRV_OPR_TYPE_connect_jos_service_162 should show "Mekanik (JOKO)" etc, not hardcoded "OPERATOR"
            // Also translate codes like "MCH" -> "Mekanik", "MR" -> "Minor Repair (MR)" via generic lookup
            $rows = $rows->map(function ($item) {
                // Fix OPR: if cek present, fetch all OPR records for that service det and combine with ","
                if (!empty($item->cek)) {
                    $oprRows = DB::connection('mysql')->table('M_GENCODE')
                        ->where('MGECD_CODE', $item->cek)
                        ->where('MGECD_ACTIVE', 1)
                        ->get();
                    if ($oprRows->count() > 0) {
                        $names = $oprRows->pluck('MGECD_DESC')->filter()->unique()->implode(', ');
                        // Translate AS codes to full desc: MCH -> Mekanik, MR -> Minor Repair (MR)
                        $asList = $oprRows->pluck('MGECD_VALUE')->filter()->unique()->map(function ($val) {
                            $lookup = DB::connection('mysql')->table('M_GENCODE')
                                ->where('MGECD_CODE', 'SRV_OPR_TYPE')
                                ->where('MGECD_VALUE', $val)
                                ->first();
                            // If lookup found, use its DESC (full name), else keep original (already full like "Mekanik" or "Service Berkala (SR)")
                            return $lookup ? $lookup->MGECD_DESC : $val;
                        })->filter()->unique()->implode(', ');
                        $item->CSPK_PIC_NAME = $names ?: $item->CSPK_PIC_NAME;
                        $item->CSPK_PIC_AS = $asList ?: $item->CSPK_PIC_AS;
                    }
                }
                $isServiceRow = !empty($item->SERVICED_UNIT) || !empty($item->cek) || (!empty($item->MUSAGE_ALIAS) && $item->MUSAGE_DESC !== null);
                // TDLVORD_TYPE from join may be null for service (view uses SRVH_DOCNO not DLVCD), treat service as 4
                $tdlType = isset($item->TDLVORD_TYPE) && $item->TDLVORD_TYPE !== null ? (int)$item->TDLVORD_TYPE : ($isServiceRow ? 4 : null);
                $item->TDLVORD_TYPE = $tdlType;
                // COA: exclusive for TDLVORD_TYPE = 4, else "-"
                // For service rows, MUSAGE_ALIAS is srv_type.MGECD_VALUE (= COA), add DESC inside "()" if available
                if ((int)$tdlType === 4) {
                    $coaValue = $item->MUSAGE_ALIAS ?? null;
                    $coaDesc = $item->MUSAGE_DESC ?? null;
                    $coa = null;
                    $g = null;
                    // Try to get full gencode row for this service det
                    if (!empty($item->cek) && preg_match('/_(\d+)$/', $item->cek, $m)) {
                        $detId = $m[1];
                        $code = 'SRV_TYPE_' . $this->dedicatedConnection . '_' . $detId;
                        $g = DB::connection('mysql')->table('M_GENCODE')->where('MGECD_CODE', $code)->where('MGECD_ACTIVE',1)->first();
                        if ($g) {
                            $coaValue = $g->MGECD_VALUE ?? $coaValue;
                            $coaDesc = $g->MGECD_DESC ?? $coaDesc;
                        }
                    }
                    // Fallback to MUSAGE_ALIAS if still empty
                    if (empty($coaValue) || $coaValue === '-') {
                        $coaValue = $item->MUSAGE_ALIAS ?? '-';
                    }
                    // Translate short code like "MR" -> "Minor Repair (MR)" via generic SRV_TYPE
                    if (!empty($coaValue) && $coaValue !== '-') {
                        $genericCoa = DB::connection('mysql')->table('M_GENCODE')
                            ->where('MGECD_CODE', 'SRV_TYPE')
                            ->where('MGECD_VALUE', $coaValue)
                            ->first();
                        if ($genericCoa && !empty($genericCoa->MGECD_DESC) && $genericCoa->MGECD_DESC !== '-') {
                            $coaValue = $genericCoa->MGECD_DESC; // e.g., MR -> Minor Repair (MR)
                            $coaDesc = $genericCoa->MGECD_DESC;
                        }
                    }
                    if (empty($coaValue) || $coaValue === '-') {
                        $coa = '-';
                    } else {
                        // Add desc inside "()" if desc exists and not "-" and not already in value
                        if (!empty($coaDesc) && $coaDesc !== '-' && $coaDesc !== $coaValue && stripos($coaValue, $coaDesc) === false) {
                            $coa = $coaValue . ' (' . $coaDesc . ')';
                        } else {
                            $coa = $coaValue;
                        }
                    }
                    $item->COA = $coa ?: '-';
                } else {
                    $item->COA = '-';
                }
                return $item;
            });

            // Group per customer name - split EXTERNAL by TDLVORD_TYPE
            $hasil = $rows->groupBy(function ($item) {
                if ((int)$item->MCUS_TYPE === 3) {
                    return $item->MCUS_CUSNM ?? $item->MCUS_CUSCD ?? 'UNKNOWN CUSTOMER';
                }
                // For EXTERNAL (MCUS_TYPE !=3), split by service vs non-service
                $isService = (int)($item->TDLVORD_TYPE ?? 0) === 4;
                return $isService ? 'JAT SERVICE' : 'EXTERNAL CASH';
            });
        }

        $companyGroupData = CompanyGroup::where('connection', $this->dedicatedConnection)->first();

        $getApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('marketing_report'),
            $_COOKIE['CGID'] ?? null
        );

        $hasilApproval = [];
        $approvalDecoded = json_decode($getApproval['MGECD_DESC'] ?? '[]', true);

        foreach ($approvalDecoded as $value) {
            $hasilApproval[] = [
                'name' => !empty($value['isOwnApproval']) ? Auth::user()->name : ($value['username'] ?? '-'),
                'remarks' => $value['remarks'] ?? '-',
            ];
        }

        $pdf = Pdf::setPaper('A4', 'portrait')->loadView('pdf.salesReportByCust', [
            'data' => $hasil,
            'dateRange' => [$request->fdate, $request->ldate],
            'header' => $companyGroupData->name ?? '',
            'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
            'addr' => $companyGroupData->address ?? '',
            'approvalList' => $hasilApproval,
        ]);

        return base64_encode($pdf->output());
    }

    public function proformaInvReport(Request $request)
    {
        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select(
            DB::raw("
                T_SLOHEAD.*,
                TQUO_SBJCT,
                TQUO_ATTN,
                TQUO_PROJECT_LOCATION,
                TQUO_TYPE,
                MCUS_CUSNM,
                MCUS_PIC_TELNO,
                MCUS_ADDR1,
                MCUS_TELNO
            ")
        )
            ->leftJoin('T_QUOHEAD', function ($join) {
                $join->on('TSLO_QUOCD', '=', 'TQUO_QUOCD');
            })
            ->join('M_CUS', function ($join) {
                $join->on('TSLO_CUSCD', '=', 'MCUS_CUSCD')->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->with([
                'det' => function ($j) {
                    $j->select(
                        'TSLODETA_SLOCD',
                        'TSLODETA_ITMCD',
                        'MITM_ITMNM',
                        'MITM_BRAND',
                        'MITM_MODEL',
                        'TSLODETA_ITMQT',
                        'TSLODETA_USAGE_DESCRIPTION',
                        'TSLODETA_PRC',
                        'TSLODETA_PERIOD_FR',
                        'TSLODETA_PERIOD_TO'
                    )
                        ->leftJoin('M_ITM_GRP', function ($join) {
                            $join->on('TSLODETA_ITMCD', '=', 'MITM_ITMNM')->on('TSLODETA_BRANCH', '=', 'MITM_BRANCH');
                        });
                }
            ])
            ->where("TSLO_SLOCD", $request->TSLO_SLOCD)
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->first()
            ->toArray();

        $companyGroupData = CompanyGroup::where('connection', $this->dedicatedConnection)->first();

        $taxes = $this->getTaxes($request->TSLO_SLOCD, $this->dedicatedConnection);
        $total = 0;
        foreach ($RS['det'] as $key => $value) {
            $total += $value['TSLODETA_ITMQT'] * $value['TSLODETA_PRC'];
        }

        $totalTax = 0;
        foreach ($taxes as $key => $valueTaxes) {
            $totalTax += $valueTaxes['TTAXM_TAXAMT'];
        }

        $checkSetupPayment = T_QUOPAYDETA::on(empty($conn) ? $this->dedicatedConnection : base64_decode($conn))
            ->select(
                'bank_name',
                'bank_account_name',
                'bank_account_number'
            )
            ->join('branch_payment_accounts as bpa', 'bpa.id', 'TQUOPAYDETA_IDPAY')
            ->where('BRANCH', Auth::user()->branch)
            ->where('TQUOPAYDETA_QUOCD', $RS['TSLO_QUOCD'])
            ->get();

        if (count($checkSetupPayment) === 0) {
            $checkSetupPayment = BranchPaymentAccount::on($this->dedicatedConnection)->select(
                'bank_name',
                'bank_account_name',
                'bank_account_number'
            )
                ->where('BRANCH', Auth::user()->branch)
                ->get();
        }

        $getApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('proforma_invoice'),
            empty($conn) ? $_COOKIE['CGID'] : base64_decode($conn)
        );

        $hasilApproval = [];
        foreach (json_decode($getApproval['MGECD_DESC'], true) as $key => $value) {
            $hasilApproval[] = [
                'name' => User::where('id', $value['username'])->first()->name,
                'remarks' => $value['remarks'],
            ];
        }

        $pdf = Pdf::setPaper('A4', 'portrait')->loadView('pdf.proformaInvoice', array_merge($RS, [
            'header' => $companyGroupData->name,
            'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
            'addr' => $companyGroupData->address,
            'telp' => $companyGroupData->phone,
            'total' => $total,
            'totalAll' => $total + $totalTax,
            'taxes' => $taxes,
            'terbilang' => $this->numberToSentence($total + $totalTax),
            'payment' => $checkSetupPayment,
            'approvalList' => $hasilApproval,
        ]));

        return base64_encode($pdf->output());
    }

    public function numberToSentence($nilai)
    {
        $nilai = round(abs($nilai));
        $huruf = ["", "satu", "dua", "tiga", "empat", "lima", "enam", "tujuh", "delapan", "sembilan", "sepuluh", "sebelas"];
        $temp = "";

        if ($nilai < 12) {
            $temp = " " . $huruf[$nilai];
        } else if ($nilai < 20) {
            $temp = $this->numberToSentence($nilai - 10) . " belas";
        } else if ($nilai < 100) {
            $temp = $this->numberToSentence(floor($nilai / 10)) . " puluh" . $this->numberToSentence($nilai % 10);
        } else if ($nilai < 200) {
            $temp = " seratus" . $this->numberToSentence($nilai - 100);
        } else if ($nilai < 1000) {
            $temp = $this->numberToSentence(floor($nilai / 100)) . " ratus" . $this->numberToSentence($nilai % 100);
        } else if ($nilai < 2000) {
            $temp = " seribu" . $this->numberToSentence($nilai - 1000);
        } else if ($nilai < 1000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000)) . " ribu" . $this->numberToSentence($nilai % 1000);
        } else if ($nilai < 1000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000)) . " juta" . $this->numberToSentence($nilai % 1000000);
        } else if ($nilai < 1000000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000000)) . " milyar" . $this->numberToSentence($nilai % 1000000000);
        } else if ($nilai < 1000000000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000000000)) . " trilyun" . $this->numberToSentence($nilai % 1000000000000);
        }

        return $temp;
    }

    public function assignSOEmptyTax()
    {
        $RS = T_SLOHEAD::on($this->dedicatedConnection)
            ->select('TSLO_SLOCD')
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->get();

        $hasil = [];
        foreach ($RS as $key => $value) {
            $checkTax = $this->getTaxes($value->TSLO_SLOCD, $this->dedicatedConnection);

            if (count($checkTax) === 0) {
                $getDetail = T_SLODETA::on($this->dedicatedConnection)
                    ->select('*')
                    ->where('TSLODETA_SLOCD', $value->TSLO_SLOCD)
                    ->get();

                $getTotalAmount = 0;
                foreach ($getDetail as $keyDetail => $valueDetail) {
                    $getTotalAmount += (float) $valueDetail->TSLODETA_ITMQT * $valueDetail->TSLODETA_PRC;
                }

                $getDefault = $this->getGencode(base64_encode('CUST_ACC_LIST'), base64_encode('DEF_CUST_TAX'), $_COOKIE['CGID']);

                if (!empty($getDefault)) {
                    $this->storeTaxes(new Request([
                        'TTAXM_DOCNO' => $value->TSLO_SLOCD,
                        'TTAXM_CG' => $this->dedicatedConnection,
                        'AMOUNT' => $getTotalAmount,
                        'MTAX_CODE' => $getDefault['CODE_VALUE']
                    ]));
                }
            }
        }

        return ['msg' => 'OK', 'data' => $hasil];
    }
}
