<?php

namespace App\Http\Controllers;

use App\Models\ApprovalHistory;
use App\Models\BranchPaymentAccount;
use App\Models\C_ITRN;
use App\Models\C_SPK;
use App\Models\COMPANY_BRANCH;
use App\Models\CompanyGroup;
use App\Models\M_BRANCH;
use App\Models\M_TAX;
use App\Models\M_DISTANCE_PRICE;
use App\Models\M_SUP;
use App\Models\T_DLVACCESSORY;
use App\Models\T_DLVORDDETA;
use App\Models\T_DLVORDHEAD;
use App\Models\T_DLVPAYDETA;
use App\Models\T_PCHORDDETA;
use App\Models\T_PCHORDHEAD;
use App\Models\T_QUOHEAD;
use App\Models\T_SLODETA;
use App\Models\T_SLOHEAD;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Codedge\Fpdf\Fpdf\Fpdf;
use App\Traits\accTraits;
use App\Traits\ApprovalLogTraits;
use App\Traits\gencodeTraits;
use App\Traits\ItemMappingTraits;
use App\Traits\LocationTraits;
use App\Traits\SpkFuelTraits;
use App\Support\Solar\SolarRateResolver;
use App\Models\hrm\HRMEmployee;

use Barryvdh\DomPDF\Facade\Pdf;
use Milon\Barcode\Facades\DNS1DFacade as DNS1D;

class DeliveryController extends Controller
{
    use accTraits, ApprovalLogTraits, gencodeTraits, LocationTraits, ItemMappingTraits, SpkFuelTraits;
    protected $dedicatedConnection;
    protected $fpdf;
    protected $monthOfRoma = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    public function __construct()
    {
        date_default_timezone_set('Asia/Jakarta');

        $raw = $_COOKIE['CGID'] ?? '';

        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($raw);
        $this->fpdf = new Fpdf;
    }

    function index()
    {
        return view('tribinapp_layouts', ['routeApp' => 'outgoing']);
        return view('transaction.delivery');
    }

    function outstandingWarehouse(Request $request)
    {
        $columnMap = [
            'TSLO_SLOCD',
            'MCUS_CUSNM',
            'TSLO_POCD',
        ];

        $RSDelivery = T_DLVORDDETA::on($this->dedicatedConnection)->selectRaw('TDLVORDDETA_SLOCD,TDLVORDDETA_BRANCH,TDLVORDDETA_ITMCD, sum(TDLVORDDETA_ITMQT) TTLDLVQT')
            ->whereNull('deleted_at')
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_SLOCD', 'TDLVORDDETA_BRANCH', 'TDLVORDDETA_ITMCD');
            
        $SalesDetail = T_SLODETA::on($this->dedicatedConnection)->selectRaw('TSLODETA_SLOCD,TSLODETA_BRANCH,TSLODETA_ITMCD,sum(TSLODETA_ITMQT) SALESQT, TSLODETA_PRC')
            ->whereNull('deleted_at')
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->groupBy('TSLODETA_SLOCD', 'TSLODETA_BRANCH', 'TSLODETA_ITMCD', 'TSLODETA_PRC');

        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            "TSLO_SLOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_PLAN_DLVDT",
            DB::raw("SUM(SALESQT) SALESQT"),
            DB::raw("IFNULL(SUM(TTLDLVQT),0) AS TTLDLVQT", 'TSLODETA_PRC')
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLO_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->joinSub($SalesDetail, 'V1', function ($join) {
                $join->on('TSLO_SLOCD', '=', 'TSLODETA_SLOCD')->on('TSLO_BRANCH', '=', 'TSLODETA_BRANCH');
            })
            ->leftJoinSub($RSDelivery, 'V2', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')->on('TSLODETA_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->on('TSLODETA_ITMCD', '=', 'TDLVORDDETA_ITMCD');
            })
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->whereRaw("SALESQT>IFNULL(TTLDLVQT,0)")
            ->groupBy("TSLO_SLOCD", "TSLO_CUSCD", "MCUS_CUSNM", "TSLO_PLAN_DLVDT", 'TSLODETA_PRC');

        return ['data' => $RS->get()];
    }

    function outstandingWarehouseAPI(Request $request)
    {
        $columnMap = [
            'TSLO_SLOCD',
            'MCUS_CUSNM',
            'TSLO_POCD',
        ];

        $RSDelivery = T_DLVORDDETA::on($this->dedicatedConnection)->selectRaw('TDLVORDDETA_SLOCD,TDLVORDDETA_BRANCH,TDLVORDDETA_ITMCD, sum(TDLVORDDETA_ITMQT) TTLDLVQT')
            ->whereNull('deleted_at')
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_SLOCD', 'TDLVORDDETA_BRANCH', 'TDLVORDDETA_ITMCD');
        $SalesDetail = T_SLODETA::on($this->dedicatedConnection)->selectRaw('TSLODETA_SLOCD,TSLODETA_BRANCH,TSLODETA_ITMCD,sum(TSLODETA_ITMQT) SALESQT, TSLODETA_PRC')
            ->whereNull('deleted_at')
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->groupBy('TSLODETA_SLOCD', 'TSLODETA_BRANCH', 'TSLODETA_ITMCD', 'TSLODETA_PRC');

        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            "TSLO_SLOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_PLAN_DLVDT",
            DB::raw("SUM(SALESQT) SALESQT"),
            DB::raw("IFNULL(SUM(TTLDLVQT),0) AS TTLDLVQT"),
            DB::raw("SUM(SALESQT * TSLODETA_PRC) TSLODETA_PRC")
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLO_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->joinSub($SalesDetail, 'V1', function ($join) {
                $join->on('TSLO_SLOCD', '=', 'TSLODETA_SLOCD')
                    ->on('TSLO_BRANCH', '=', 'TSLODETA_BRANCH');
            })
            ->leftJoinSub($RSDelivery, 'V2', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')
                    ->on('TSLODETA_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->on('TSLODETA_ITMCD', '=', 'TDLVORDDETA_ITMCD');
            });

        if (!empty($request->searchBy)) {
            $RS->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        $RS->where('TSLO_BRANCH', Auth::user()->branch)
            ->whereRaw("SALESQT > IFNULL(TTLDLVQT,0)")
            ->groupBy(
                "TSLO_SLOCD",
                "TSLO_CUSCD",
                "MCUS_CUSNM",
                "TSLO_PLAN_DLVDT",
                // 'TSLODETA_PRC'
            )
            ->orderByRaw('MAX(T_SLOHEAD.created_at) desc');

        return ['data' => $RS->get()];
    }

    function outstandingWarehousePerDocument($id)
    {
        $RSDelivery = T_DLVORDDETA::on($this->dedicatedConnection)->selectRaw('TDLVORDDETA_SLOCD,TDLVORDDETA_BRANCH,TDLVORDDETA_ITMCD, sum(TDLVORDDETA_ITMQT) TTLDLVQT')
            ->whereNull('deleted_at')
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_SLOCD', 'TDLVORDDETA_BRANCH', 'TDLVORDDETA_ITMCD');

        $SalesDetail = T_SLODETA::on($this->dedicatedConnection)->selectRaw('TSLODETA_SLOCD,TSLODETA_BRANCH,TSLODETA_ITMCD,sum(TSLODETA_ITMQT) SALESQT, TSLODETA_PRC')
            ->whereNull('deleted_at')
            ->where('TSLODETA_BRANCH', Auth::user()->branch)
            ->groupBy('TSLODETA_SLOCD', 'TSLODETA_BRANCH', 'TSLODETA_ITMCD', 'TSLODETA_PRC');

        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            "TSLO_SLOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_PLAN_DLVDT",
            "TSLODETA_ITMCD",
            "MITM_ITMNM",
            DB::raw("SUM(SALESQT) - IFNULL(SUM(TTLDLVQT),0) BALQT"),
            'TSLODETA_PRC',
            DB::raw("SUM(SALESQT)"),
            DB::raw("IFNULL(SUM(TTLDLVQT),0)")
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TSLO_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->joinSub($SalesDetail, 'V1', function ($join) {
                $join->on('TSLO_SLOCD', '=', 'TSLODETA_SLOCD')->on('TSLO_BRANCH', '=', 'TSLODETA_BRANCH');
            })
            ->leftJoinSub($RSDelivery, 'V2', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')
                    ->on('TSLODETA_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->on('TSLODETA_ITMCD', '=', 'TDLVORDDETA_ITMCD');
            })
            ->leftJoin("M_ITM_GRP", function ($join) {
                $join->on('TSLODETA_ITMCD', '=', 'MITM_ITMNM')->on('TSLODETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TSLO_SLOCD', base64_decode($id))
            ->where('TSLO_BRANCH', Auth::user()->branch)
            // ->whereRaw("SALESQT > IFNULL(TTLDLVQT,0)")
            ->groupBy("TSLO_SLOCD", "TSLO_CUSCD", "MCUS_CUSNM", "TSLO_PLAN_DLVDT", "TSLODETA_ITMCD", "MITM_ITMNM", 'TSLODETA_PRC');
        // ->havingRaw("SUM(SALESQT) - IFNULL(SUM(TTLDLVQT),0) > 0");
        return ['data' => $RS->get()];
    }

    public function updateDODetail(Request $request)
    {
        # ubah data header
        $affectedRow = T_DLVORDDETA::on($this->dedicatedConnection)
            ->where('id', $request->id)
            ->update([
                'TDLVORDDETA_ITMQT' => $request->TDLVORDDETA_ITMQT
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    public function updateDODetailActual(Request $request)
    {
        # ubah data header
        $affectedRow = T_DLVORDDETA::on($this->dedicatedConnection)
            ->where('id', base64_decode($request->id))
            ->update([
                'TDLVORDDETA_ITMCD_ACT' => $request->TDLVORDDETA_ITMCD_ACT
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    public function updateSPK(Request $request)
    {
        $RangePrice = NULL;
        $UANG_JALAN = 0;
        if (C_SPK::isDriver($request->CSPK_PIC_AS)) {
            $RangePrice = M_DISTANCE_PRICE::on($this->dedicatedConnection)->select('*')
                ->where('RANGE2', '>=', $request->CSPK_KM)
                ->where('BRANCH', Auth::user()->branch)
                ->orderBy('RANGE1', 'ASC')
                ->first();

            if (!$RangePrice) {
                return response()->json([['Distance out of range, please register on distance price master']], 406);
            }
            $UANG_JALAN = $request->CSPK_WHEELS == 10 ? $RangePrice->PRICE_WHEEL_10 : $RangePrice->PRICE_WHEEL_4_AND_6;
        }

        # ubah data header
        $solar = SolarRateResolver::resolve(
            $request->CSPK_SUPPLIER,
            $request->CSPK_LITER,
            $this->dedicatedConnection,
            Auth::user()->branch
        );

        $affectedRow = C_SPK::on($this->dedicatedConnection)
            ->where('id', base64_decode($request->id))
            ->update([
                'CSPK_PIC_AS' => $request->CSPK_PIC_AS,
                'CSPK_PIC_NAME' => $request->CSPK_PIC_NAME,
                'CSPK_KM' => $request->CSPK_KM ?? 0,
                'CSPK_WHEELS' => $request->CSPK_WHEELS,
                'CSPK_UANG_JALAN' => $UANG_JALAN,
                'CSPK_SUPPLIER' => $request->CSPK_SUPPLIER,
                'CSPK_LITER_EXISTING' => $request->CSPK_LITER_EXISTING,
                'CSPK_LITER' => $request->CSPK_LITER,
                'CSPK_UANG_SOLAR' => $solar['amount'],
                'CSPK_UANG_MAKAN' => $request->CSPK_UANG_MAKAN,
                'CSPK_UANG_MANDAH' => $request->CSPK_UANG_MANDAH,
                'CSPK_UANG_PENGINAPAN' => $request->CSPK_UANG_PENGINAPAN,
                'CSPK_UANG_PENGAWALAN' => $request->CSPK_UANG_PENGAWALAN,
                'CSPK_UANG_LAIN2' => $request->CSPK_UANG_LAIN2,
                'CSPK_LEAVEDT' => $request->CSPK_LEAVEDT,
                'CSPK_BACKDT' => $request->CSPK_BACKDT,
                'CSPK_VEHICLE_TYPE' => $request->CSPK_VEHICLE_TYPE ?? '',
                'CSPK_VEHICLE_REGNUM' => $request->CSPK_VEHICLE_REGNUM,
                'CSPK_JOBDESK' => $request->CSPK_JOBDESK,
                'updated_by' => Auth::user()->nick_name,
                'submitted_by' => null,
                'submitted_at' => null,
            ]);

        if ($affectedRow) {
            ApprovalHistory::on($this->dedicatedConnection)->create([
                'created_by' => Auth::user()->nick_name,
                'form' => 'SPK',
                'code' => base64_decode($request->id),
                'type' => '2',
                'action' => self::APRV_REVISED,
                'remark' => 'EDITED',
                'note' => 'Edited',
                'branch' => Auth::user()->branch,
            ]);
        }
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    public function save(Request $request)
    {
        $monthOfRoma = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        $connection = $request->has('cg') && !empty($request->cg) ? Crypt::decryptString($request->cg) : $this->dedicatedConnection;
        # data quotation header
        $validator = Validator::make($request->all(), [
            'TDLVORD_CUSCD' => 'required',
            'TDLVORD_ISSUDT' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $Company = COMPANY_BRANCH::on($connection)->select(
            'invoice_letter_id'
        )
            ->where('connection', $connection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        $checkLine = T_DLVORDHEAD::on($connection)
            ->whereYear('created_at', '=', date('Y'))
            // ->whereMonth('created_at', '=', date('m'))
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->orderBy('TDLVORD_LINE', 'desc')
            ->first();

        $LastLine = empty($checkLine) ? 0 : $checkLine->TDLVORD_LINE;

        # Rental extension (t_e50f23bf): a DO raised for a renewal SO -- the SO
        # number carries the -NNN suffix ReceiveOrderController::saveAPI() mints
        # -- extends the ORIGINAL delivery instead of minting a plain number. It
        # becomes <base>/<n> under the base DO whose lines already went out, and
        # keeps the fresh invoice number generated above so every period is
        # invoiced on its own number instead of inheriting the base one.
        # Resolved BEFORE the gencode below, so a renewal does not burn a plain
        # DO number and leave a permanent gap in the series.
        $renewal = null;
        if ($this->isRenewalSlocd($request->TDLVORDDETA_SLOCD ?? '')) {
            $renewal = $this->renewalChildDoc($connection, $request->TDLVORDDETA_SLOCD);
        }

        // The customer is copied into every head of the family, so it must be the
        // one the renewal SO belongs to. A renewal hangs off the ORIGINAL DO, and
        // a child carrying a different customer silently re-attributes stock that
        // already left under the parent's name (SP-26-0915/1, SP-26-0918/1).
        if (!empty($renewal) && trim((string) $request->TDLVORD_CUSCD) !== trim((string) $renewal['cus'])) {
            return response()->json([
                'TDLVORD_CUSCD' => [
                    'Customer must match the base delivery ' . $renewal['base'] . ' (' . $renewal['cus'] . ').',
                ],
            ], 422);
        }

        if ((empty($request->TDLVORD_INVCD) && $request->typeOutgoing == 1) || (!empty($request->TDLVORD_INVCD) && $request->typeOutgoing == 2 || (empty($request->TDLVORD_INVCD) && $request->typeOutgoing == 3))) {
            $quotationHeader = [];
            $newQuotationCode = '';
            $newInvoiceCode = '';

            if ($request->typeOutgoing == 2) {
                // $getLatestDOData = T_DLVORDHEAD::on($connection)->where('TDLVORD_DLVCD', 'like', $request->TDLVORD_DLVCD.'%')->orderBy('TDLVORD_DLVCD', 'desc')->first()->TDLVORD_DLVCD;
                // $getLatestDO = explode('/', $getLatestDOData);
                // if (count($getLatestDO) > 1) {
                //     $newQuotationCode = $getLatestDO[0] . '/' . ((int)$getLatestDO[1] + 1);
                //     $newInvoiceCode = $request->TDLVORD_INVCD;
                // } else {
                //     $newQuotationCode = $getLatestDO[0] . '/1';
                //     $newInvoiceCode = $request->TDLVORD_INVCD;
                // }

                if (empty($LastLine)) {
                    $LastLine = 1;
                    // $newQuotationCode = 'SP-' . date('y') . '-0001';
                } else {
                    $LastLine++;
                    // $newQuotationCode = 'SP-' . date('y') . '-' . substr('000' . $LastLine, -4);
                }
                $newInvoiceCode = $request->TDLVORD_INVCD;
            } else {
                if (empty($LastLine)) {
                    $LastLine = 1;
                    // $newQuotationCode = 'SP-' . date('y') . '-0001';
                    // $newInvoiceCode = $LastLine . '/' . $Company->invoice_letter_id . '/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
                } else {
                    $LastLine++;
                    // $newQuotationCode = 'SP-' . date('y') . '-' . substr('000' . $LastLine, -4);
                    // $newInvoiceCode = $LastLine . '/' . $Company->invoice_letter_id . '/' . $monthOfRoma[date('n') - 1] . '/' . date('Y');
                }

                $newInvoiceCode = $this->getGencodeData('inv', $connection, true)->getData(true)['data'] ?? null;
            }

            $newQuotationCode = empty($renewal)
                ? ($this->getGencodeData('do', $connection, true)->getData(true)['data'] ?? null)
                : $renewal['doc'];
        } else {
            $newQuotationCode = $request->TDLVORD_DLVCD;
            $newInvoiceCode = $request->TDLVORD_INVCD;

            // Editing an existing outgoing rebuilds its own rows: no selection
            // guard and no confirmation guard here, the document is not gone.
            $this->delete(base64_encode($newQuotationCode), false, false);
        }

        $quotationHeader = [
            'TDLVORD_DLVCD' => $newQuotationCode,
            'TDLVORD_CUSCD' => $request->TDLVORD_CUSCD,
            'TDLVORD_LINE' => $LastLine,
            'TDLVORD_ISSUDT' => $request->TDLVORD_ISSUDT,
            'TDLVORD_REMARK' => $request->TDLVORD_REMARK,
            'TDLVORD_INVCD' => $newInvoiceCode,
            'TDLVORD_BRANCH' => Auth::user()->branch,
            'TDLVOR_ISSPLITSJ' => $request->splitSJ,
            'TDLVORD_TYPE' => $request->typeOutgoing
        ];

        # data quotation detail item
        $validator = Validator::make($request->all(), [
            'SO_DET.*' => 'required|array',
            // 'TDLVORDDETA_ITMQT' => 'required|array',
            // 'TDLVORDDETA_ITMQT.*' => 'required|numeric',
            // 'TDLVORDDETA_PRC' => 'required|array',
            // 'TDLVORDDETA_PRC.*' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $dataDLVHead = [];
        if ($request->splitSJ) {
            $idAuto = 1;
            $idAutoIDX = 0;
            foreach ($request->SO_DET as $keySODet => $valueSODetHeader) {
                // A renewal already carries its own /n suffix from
                // renewalChildDoc(); appending another yields SP-26-0209/1/1 and
                // the family lookups that split on the first "/" then miss it.
                $quotationHeader['TDLVORD_DLVCD'] = empty($renewal)
                    ? $newQuotationCode . "/{$idAuto}"
                    : $newQuotationCode;
                $dataDLVHead[$idAutoIDX]['HEAD'] = T_DLVORDHEAD::on($connection)->updateOrCreate([
                    'TDLVORD_DLVCD' => $newQuotationCode
                ], $quotationHeader);
                $dataDLVHead[$idAutoIDX]['DET'] = [$valueSODetHeader];
                $idAuto++;

                $idAutoIDX++;
            }
        } else {
            $dataDLVHead = [
                [
                    'HEAD' => T_DLVORDHEAD::on($connection)
                        ->updateOrCreate([
                            'TDLVORD_DLVCD' => $newQuotationCode
                        ], $quotationHeader),
                    'DET' => $request->SO_DET
                ]
            ];
        }

        $getData = [];
        foreach ($dataDLVHead as $keyHeader => $valueHeader) {
            foreach ($valueHeader['DET'] as $keySODet => $valueSODet) {
                $sloCD = isset($request->TDLVORDDETA_SLOCD) && !empty($request->TDLVORDDETA_SLOCD) ? $request->TDLVORDDETA_SLOCD : '';

                $getData[] = T_DLVORDDETA::on($connection)->create([
                    'TDLVORDDETA_DLVCD' => $valueHeader['HEAD']->TDLVORD_DLVCD,
                    'TDLVORDDETA_ITMCD' => $valueSODet['TSLODETA_ITMCD'],
                    'TDLVORDDETA_ITMQT' => $valueSODet['BALQT'],
                    'TDLVORDDETA_PRC' => $valueSODet['TSLODETA_PRC'],
                    'created_by' => Auth::user()->nick_name,
                    'created_at' => date('Y-m-d H:i:s'),
                    'TDLVORDDETA_BRANCH' => Auth::user()->branch,
                    'TDLVORDDETA_SLOCD' => $sloCD,
                    'TDLVORDDETA_ITMCD_ACT' => isset($valueSODet['TDLVORDDETA_ITMCD_ACT']) && !empty($valueSODet['TDLVORDDETA_ITMCD_ACT']) ? $valueSODet['TDLVORDDETA_ITMCD_ACT'] : ''
                ]);
            }
        }

        if ($request->typeOutgoing == 3 || $request->typeOutgoing == 5) {
            $this->confirmOutgoing(new Request([
                'data' => $getData,
                'id' => $newQuotationCode,
                'acc' => []
            ]));
        }

        return [
            'msg' => 'OK',
            'doc' => $newQuotationCode,
            'docInvoice' => $newInvoiceCode,
        ];
    }

    /**
     * The multiple-SO / split-SJ family of $docNo, with everything the delete
     * dialog and the delete guards need. One entry per T_DLVORDHEAD row.
     *
     * Children and payment-account names are resolved in PHP from the family
     * rows already loaded: no GROUP_CONCAT (three families exceed 1024 bytes)
     * and no extra query per document.
     *
     * @return array<int,array<string,mixed>>
     */
    private function deliveryFamily($docNo)
    {
        $conn = $this->dedicatedConnection;

        // A child number resolves to its family through the base document:
        // the CASE below compares against the base, so `SP-25-0042/1` must be
        // looked up as `SP-25-0042`. Type 4/5 documents never carry a slash.
        $base = explode('/', $docNo)[0];

        $headers = T_DLVORDHEAD::on($conn)
            ->where(DB::raw("
                CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVORD_DLVCD
                    ELSE substring_index(TDLVORD_DLVCD, '/', 1)
                END"), $base)
            ->orderBy('TDLVORD_DLVCD')
            ->get();

        if ($headers->isEmpty()) {
            return [];
        }

        $names = $headers->pluck('TDLVORD_DLVCD')->all();
        $bases = array_values(array_unique(array_map(function ($d) {
            return explode('/', $d)[0];
        }, $names)));

        // T_DLVPAYDETA is keyed by the base SO/SJ number, never by the split
        // suffix, so a child inherits the base document's payment accounts.
        $payments = [];
        $payRows = T_DLVPAYDETA::on($conn)
            ->join('branch_payment_accounts', 'branch_payment_accounts.id', 'TDLVPAYDETA_IDPAY')
            ->whereIn(DB::raw("SUBSTRING_INDEX(TDLVPAYDETA_DLVCD, '/', 1)"), $bases)
            ->get(['TDLVPAYDETA_DLVCD', 'branch_payment_accounts.bank_name']);

        foreach ($payRows as $row) {
            $base = explode('/', $row->TDLVPAYDETA_DLVCD)[0];
            $payments[$base][$row->bank_name] = true;
        }

        $family = [];
        foreach ($headers as $header) {
            $doc = $header->TDLVORD_DLVCD;

            $children = [];
            if (strpos($doc, '/') === false) {
                foreach ($names as $name) {
                    if (strpos($name, $doc . '/') === 0) {
                        $children[] = $name;
                    }
                }
            }

            $family[] = [
                'TDLVORD_DLVCD' => $doc,
                'TDLVORD_ISSUDT' => $header->TDLVORD_ISSUDT,
                'TDLVORD_INVCD' => $header->TDLVORD_INVCD,
                'TDLVORD_REC_NO' => $header->TDLVORD_REC_NO,
                // NULL and '' both mean "not confirmed"; only a real receipt is.
                'confirmed' => trim((string) $header->TDLVORD_REC_NO) !== '',
                'children' => $children,
                'banks' => array_keys($payments[explode('/', $doc)[0]] ?? []),
            ];
        }

        return $family;
    }

    private function deleteRejected(array $messages)
    {
        return response()->json([
            'message' => implode(' ', $messages),
            'errors' => ['docs' => $messages],
        ], 422);
    }

    /**
     * Family members for the "which SO do you want to delete?" dialog.
     * Read-only: the dialog must show why a row cannot be picked, and the
     * delete endpoint re-checks every rule server-side.
     */
    function familyDocs($id)
    {
        $docNo = base64_decode($id);
        $family = $this->deliveryFamily($docNo);

        if (empty($family)) {
            return response()->json(['msg' => 'Header not found'], 404);
        }

        $warnings = [];
        $rows = [];

        foreach ($family as $row) {
            $banks = implode(', ', $row['banks']);

            if ($row['confirmed']) {
                $canDelete = false;
                $reason = 'Sudah dikonfirmasi (kwitansi ' . $row['TDLVORD_REC_NO'] . ')';
            } elseif (!empty($row['children'])) {
                $canDelete = false;
                $reason = 'Induk — masih punya ' . count($row['children']) . ' anak';
            } else {
                $canDelete = true;
                $reason = 'Belum dikonfirmasi';
            }

            if ($canDelete && $banks !== '') {
                $warnings[] = ['doc' => $row['TDLVORD_DLVCD'], 'banks' => $row['banks']];
            }

            $rows[] = [
                'TDLVORD_DLVCD' => $row['TDLVORD_DLVCD'],
                'TDLVORD_ISSUDT' => $row['TDLVORD_ISSUDT'],
                'TDLVORD_INVCD' => $row['TDLVORD_INVCD'],
                'TDLVORD_REC_NO' => $row['TDLVORD_REC_NO'],
                'banks' => $row['banks'],
                'children' => $row['children'],
                'can_delete' => $canDelete,
                'reason' => $reason,
            ];
        }

        return ['data' => $rows, 'warnings' => $warnings];
    }

    /**
     * Delete whole family by default; delete only the documents named in the
     * optional `docs` array when the caller picked them explicitly.
     *
     * Confirmed documents (TDLVORD_REC_NO filled) and parents whose children
     * would survive are refused before any row is touched. Everything is
     * re-checked against the database: `docs` from the client is only a
     * selection, never a permission.
     */
    public function delete($id, $reverseStock = true, $guard = true)
    {
        $docNo = base64_decode($id);
        $family = $this->deliveryFamily($docNo);

        if (empty($family)) {
            return response()->json(['msg' => 'Header not found'], 404);
        }

        $byDoc = [];
        foreach ($family as $row) {
            $byDoc[$row['TDLVORD_DLVCD']] = $row;
        }

        $all = array_keys($byDoc);
        $requested = $guard ? request()->input('docs') : null;

        if ($requested === null) {
            $targets = $all;   // no selection: keep the old whole-family behaviour
        } else {
            if (!is_array($requested)) {
                $requested = [$requested];
            }

            $requested = array_values(array_unique(array_filter(
                array_map(function ($d) {
                    return trim((string) $d);
                }, $requested),
                function ($d) {
                    return $d !== '';
                }
            )));

            if (empty($requested)) {
                return $this->deleteRejected(['Pilih minimal satu dokumen yang akan dihapus.']);
            }

            $unknown = array_values(array_diff($requested, $all));
            if (!empty($unknown)) {
                return $this->deleteRejected([
                    'Dokumen berikut bukan bagian dari ' . $docNo . ': ' . implode(', ', $unknown) . '. Tidak ada yang dihapus.'
                ]);
            }

            $targets = $requested;
        }

        $errors = [];

        foreach ($targets as $doc) {
            if ($byDoc[$doc]['confirmed']) {
                $errors[] = $doc . ' sudah dikonfirmasi (kwitansi ' . $byDoc[$doc]['TDLVORD_REC_NO']
                    . '). Batalkan konfirmasi dulu di Outgoing Confirmation.';
            }
        }

        // A parent may only go together with its children: deleting it alone
        // would orphan documents that point at it with a `/N` suffix.
        $survivors = array_values(array_diff($all, $targets));
        foreach ($targets as $doc) {
            $orphaned = array_values(array_intersect($byDoc[$doc]['children'], $survivors));
            if (!empty($orphaned)) {
                $errors[] = $doc . ' masih punya DO anak (' . implode(', ', $orphaned)
                    . '). Hapus atau pilih anaknya bersama induk.';
            }
        }

        if (!empty($errors)) {
            return $this->deleteRejected($errors);
        }

        // Documents that only have a destination bank account but no receipt
        // are still deletable; the caller is warned so it can confirm twice.
        $warnings = [];
        foreach ($targets as $doc) {
            if (!$byDoc[$doc]['confirmed'] && !empty($byDoc[$doc]['banks'])) {
                $warnings[] = ['doc' => $doc, 'banks' => $byDoc[$doc]['banks']];
            }
        }

        $conn = $this->dedicatedConnection;
        $counts = DB::connection($conn)->transaction(function () use ($conn, $targets, $reverseStock) {
            $counts = ['itrn' => 0, 'det' => 0, 'acc' => 0, 'head' => 0];

            if ($reverseStock) {
                $counts['itrn'] = C_ITRN::on($conn)
                    ->where('CITRN_BRANCH', Auth::user()->branch)
                    ->where(function ($q) use ($targets) {
                        $q->whereIn('CITRN_DOCNO', $targets)
                            ->orWhereIn(DB::raw("SUBSTRING_INDEX(CITRN_DOCNO, '/', 1)"), $targets);
                    })
                    ->delete();
            }

            $counts['det'] = T_DLVORDDETA::on($conn)
                ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
                ->whereIn('TDLVORDDETA_DLVCD', $targets)
                ->delete();

            $counts['acc'] = T_DLVACCESSORY::on($conn)
                ->whereIn('TDLVACCESSORY_DLVCD', $targets)
                ->delete();

            $counts['head'] = T_DLVORDHEAD::on($conn)
                ->where('TDLVORD_BRANCH', Auth::user()->branch)
                ->whereIn('TDLVORD_DLVCD', $targets)
                ->delete();

            return $counts;
        });

        return [
            'msg' => 'OK',
            'data' => $counts,
            'deleted' => $targets,
            'warnings' => $warnings,
        ];
    }

    function update(Request $request)
    {
        # ubah data header
        $affectedRow = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', base64_decode($request->id))
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->update([
                'TDLVORD_REMARK' => $request->TDLVORD_REMARK,
                'TDLVORD_ISSUDT' => $request->TDLVORD_ISSUDT,
                'updated_by' => Auth::user()->nick_name,
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    function loadByDocument(Request $request)
    {
        $DONUM = base64_decode($request->id);
        $OrderDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'T_DLVORDDETA.id',
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_ITMQT',
            'ITM.MITM_ITMNM',
            'TDLVORDDETA_SLOCD',
            'TDLVORDDETA_ITMCD_ACT',
            'ITMACT.MITM_ITMNM AS ITMNM_ACT',
        )
            ->leftJoin("M_ITM AS ITM", function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'ITM.MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'ITM.MITM_BRANCH');
            })
            ->leftJoin("M_ITM AS ITMACT", function ($join) {
                $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'ITMACT.MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'ITMACT.MITM_BRANCH');
            })
            ->where('TDLVORDDETA_DLVCD', $DONUM)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)->get();
        $SalesOrderNumber = NULL;
        foreach ($OrderDetail as $r) {
            $SalesOrderNumber = $r->TDLVORDDETA_SLOCD;
            break;
        }
        $SalesOrder = T_SLOHEAD::on($this->dedicatedConnection)->select('TSLO_ADDRESS_NAME', 'TSLO_ADDRESS_DESCRIPTION', 'TSLO_MAP_URL')
            ->where('TSLO_SLOCD', $SalesOrderNumber)
            ->where('TSLO_BRANCH', Auth::user()->branch)
            ->get();

        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        return [
            'data' => $OrderDetail,
            'input' => base64_decode($request->id),
            'SalesOrder' => $SalesOrder,
            'SPK' => C_SPK::on($this->dedicatedConnection)
                ->leftJoin('users', 'CSPK_PIC_NAME', '=', 'nick_name')
                ->where('CSPK_REFF_DOC', $DONUM)
                ->where('CSPK_BRANCH', Auth::user()->branch)
                ->whereNull('deleted_at')
                ->select(
                    'C_SPK.id',
                    'CSPK_PIC_NAME',
                    'CSPK_PIC_AS',
                    'CSPK_PIC_NAME',
                    'CSPK_KM',
                    'CSPK_WHEELS',
                    'CSPK_UANG_JALAN',
                    'CSPK_SUPPLIER',
                    'CSPK_LITER_EXISTING',
                    'CSPK_LITER',
                    'CSPK_UANG_SOLAR',
                    'CSPK_UANG_MAKAN',
                    'CSPK_UANG_MANDAH',
                    'CSPK_UANG_PENGINAPAN',
                    'CSPK_UANG_PENGAWALAN',
                    'CSPK_UANG_LAIN2',
                    'CSPK_LEAVEDT',
                    'CSPK_BACKDT',
                    'CSPK_VEHICLE_TYPE',
                    'CSPK_VEHICLE_REGNUM',
                    'CSPK_JOBDESK',
                    'CSPK_JOBDESK',
                    'submitted_by',
                    'submitted_at',
                )
                ->get(),
            'is_allowed_approve_spk' => $activeRole['code'] == 'ga_manager' || $activeRole['code'] == 'ga_spv' || $activeRole['code'] == 'root'
        ];
    }

    function search(Request $request)
    {
        $columnMap = [
            'TDLVORD_DLVCD',
            'MCUS_CUSNM',
        ];
        $RSSub = T_DLVORDDETA::on($this->dedicatedConnection)->select('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH', DB::raw('MAX(TDLVORDDETA_SLOCD) TDLVORDDETA_SLOCD'))
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH');
        $RS = T_DLVORDHEAD::on($this->dedicatedConnection)->select([
            "TDLVORD_DLVCD",
            "TDLVORD_CUSCD",
            "TDLVORD_ISSUDT",
            "MCUS_CUSNM",
            'TDLVORDDETA_SLOCD',
            'TDLVORD_REMARK',
            'TDLVORD_INVCD'
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TDLVORD_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoinSub($RSSub, 'V1', function ($join) {
                $join->on('TDLVORD_DLVCD', '=', 'TDLVORDDETA_DLVCD')
                    ->on('TDLVORD_BRANCH', '=', 'TDLVORDDETA_BRANCH');
            })
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->get();
        return ['data' => $RS];
    }

    function searchAPI(Request $request)
    {
        $RSSub = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select(
                DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '') as TDLVORDDETA_ITMCD_ACT"),
                'TDLVORDDETA_ITMCD',
                'TDLVORDDETA_DLVCD',
                'TDLVORDDETA_BRANCH',
                DB::raw('SUM(TDLVORDDETA_ITMQT) TDLVORDDETA_ITMQT'),
                DB::raw('MAX(TDLVORDDETA_SLOCD) TDLVORDDETA_SLOCD')
            )
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_ITMCD_ACT', 'TDLVORDDETA_ITMCD', 'TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH');

        // Family = documents sharing the same base number (SP-xx-nnnn) before the
        // first '/'. One row for the whole family only when the children are the
        // same delivery: one invoice AND one product. More than one invoice is a
        // perpanjangan (each child is a separate delivery), and more than one
        // product means summing the qty would mix unrelated items -- both keep one
        // row per child. A single head is always one row, however many items it has.
        // Classification counts EVERY head of the family, recorded or not. Scoping
        // it to unrecorded heads hid already-delivered perpanjangan children and
        // made them look like a 1-invoice split (broken SP-25-0042 / SP-26-1022).
        $RSFamily = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) AS TDLVORD_BASE"),
                DB::raw('COUNT(DISTINCT TDLVORD_INVCD) AS NINV'),
                DB::raw('COUNT(DISTINCT TDLVORD_DLVCD) AS NHEAD'),
                DB::raw('COUNT(DISTINCT TDLVORDDETA_ITMCD) AS NITM')
            )
            ->leftJoin('T_DLVORDDETA', function ($join) {
                $join->on('TDLVORDDETA_DLVCD', '=', 'T_DLVORDHEAD.TDLVORD_DLVCD')
                    ->on('TDLVORDDETA_BRANCH', '=', 'T_DLVORDHEAD.TDLVORD_BRANCH')
                    ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"));
            })
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->whereIn('TDLVORD_TYPE', [1, 2, 3])
            ->groupBy(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"));

        // SO number, two sources. V3 is the strict one: the SO recorded on that
        // exact document. V4 is the family fallback: when a family collapses onto
        // a base number that has no head of its own, no exact row exists, so take
        // the smallest SO of its members. V3 wins because a perpanjangan child
        // owns a different SO than its siblings and must show its own.
        $RSSloc = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH', DB::raw('MAX(TDLVORDDETA_SLOCD) AS TDLVORD_SLOC'))
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH');

        $RSSlocBase = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select(
                DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) AS TDLVORD_BASE"),
                'TDLVORDDETA_BRANCH',
                DB::raw('MIN(TDLVORDDETA_SLOCD) AS TDLVORD_SLOC')
            )
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), 'TDLVORDDETA_BRANCH');

        // Same condition three times: the collapsed form of the document number,
        // of the SLOC and of the item must all agree on which rows merge.
        $isCollapsed = "(IFNULL(V2.NINV, 1) <= 1)";

        $docKey = DB::raw("CASE WHEN $isCollapsed
                    THEN SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                    ELSE TDLVORD_DLVCD
                END");

        // SLOC only separates rows for a perpanjangan, where each child is its own
        // delivery. In a split-SJ family the children are one delivery, so their
        // SLOC strings must collapse -- otherwise the merged row reappears once per
        // SLOC and the duplicate comes back from a different column.
        $slocKey = DB::raw("CASE WHEN $isCollapsed
                    THEN ''
                    ELSE TDLVORDDETA_SLOCD
                END");


        $RSTemp = T_DLVORDHEAD::on($this->dedicatedConnection)->select([
            DB::raw("CASE WHEN $isCollapsed
                    THEN SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                    ELSE TDLVORD_DLVCD
                END AS TDLVORD_DLVCD"),
            "TDLVORD_CUSCD",
            DB::raw("MAX(TDLVORD_ISSUDT) AS TDLVORD_ISSUDT"),
            "MCUS_CUSNM",
            DB::raw('MAX(TDLVORDDETA_SLOCD) AS TDLVORDDETA_SLOCD'),
            DB::raw('MIN(IFNULL(V3.TDLVORD_SLOC, V4.TDLVORD_SLOC)) AS TDLVORD_SLOC'),
            'TDLVORD_REMARK',
            'TDLVORD_INVCD',
            DB::raw('SUM(TDLVORDDETA_ITMQT) AS SUMDETQT'),
            'TDLVOR_ISSPLITSJ'
        ])
            ->leftJoin("M_CUS", function ($join) {
                $join->on("TDLVORD_CUSCD", "=", "MCUS_CUSCD")
                    ->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoinSub($RSFamily, 'V2', function ($join) {
                $join->on(DB::raw("SUBSTRING_INDEX(T_DLVORDHEAD.TDLVORD_DLVCD, '/', 1)"), '=', DB::raw('V2.TDLVORD_BASE'));
            })
            ->leftJoinSub($RSSub, 'V1', function ($join) {
                $join->on('TDLVORD_DLVCD', '=', 'TDLVORDDETA_DLVCD')
                    ->on('TDLVORD_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"));
            })
            ->leftJoinSub($RSSloc, 'V3', function ($join) {
                $join->on('TDLVORD_DLVCD', '=', 'V3.TDLVORDDETA_DLVCD')
                    ->on('TDLVORD_BRANCH', '=', 'V3.TDLVORDDETA_BRANCH');
            })
            ->leftJoinSub($RSSlocBase, 'V4', function ($join) {
                $join->on(DB::raw("SUBSTRING_INDEX(T_DLVORDHEAD.TDLVORD_DLVCD, '/', 1)"), '=', DB::raw('V4.TDLVORD_BASE'))
                    ->on('TDLVORD_BRANCH', '=', 'V4.TDLVORDDETA_BRANCH');
            })
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->whereNull('TDLVORD_REC_NO')
            ->whereIn('TDLVORD_TYPE', [1, 2, 3])
            ->orderBy(DB::raw('MAX(T_DLVORDHEAD.created_at)'), 'desc')
            ->groupBy(
                $docKey,
                "TDLVORD_CUSCD",
                "MCUS_CUSNM",
                $slocKey,
                'TDLVORD_REMARK',
                'TDLVORD_INVCD',
                'TDLVOR_ISSPLITSJ'
            );

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RSTemp->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        $hasil = [];

        $rsRows = $RSTemp->get()->toArray();

        // The list shows one row per document, so the warehouse has to be able to
        // read what is inside that row without opening it. One grouped query for
        // the whole page -- not one query per row.
        $bases = array_values(array_unique(array_map(function ($r) {
            return explode('/', $r['TDLVORD_DLVCD'])[0];
        }, $rsRows)));

        $summaryMap = [];
        if (!empty($bases)) {
            $sumRows = T_DLVORDDETA::on($this->dedicatedConnection)
                ->select(
                    DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) AS TDLVORD_BASE"),
                    'TDLVORDDETA_ITMCD',
                    DB::raw('SUM(TDLVORDDETA_ITMQT) AS QTY')
                )
                ->whereIn(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), $bases)
                ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
                ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"))
                ->groupBy(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), 'TDLVORDDETA_ITMCD')
                ->orderBy('TDLVORDDETA_ITMCD')
                ->get()
                ->toArray();

            foreach ($sumRows as $s) {
                $qty = (float) $s['QTY'];
                $qty = rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
                $summaryMap[$s['TDLVORD_BASE']][] = $s['TDLVORDDETA_ITMCD'] . ' x' . $qty;
            }
        }

        foreach ($rsRows as $keySODet => $valueSODet) {
            $itemDet = [];
            // $itemDet = T_DLVORDDETA::on($this->dedicatedConnection)
            //     ->select(
            //         DB::raw('T_DLVORDDETA.id as id'),
            //         DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) as TDLVORDDETA_DLVCD"),
            //         'TDLVORDDETA_BRANCH',
            //         'TDLVORDDETA_SLOCD',
            //         DB::raw('TDLVORDDETA_ITMCD as TSLODETA_ITMCD'),
            //         'MITM_ITMNM',
            //         DB::raw('TDLVORDDETA_ITMQT as ORIQT'),
            //         DB::raw('TDLVORDDETA_ITMQT as BALQT'),
            //         DB::raw('CASE WHEN TSLODETA_PRC IS NULL THEN TDLVORDDETA_PRC ELSE TSLODETA_PRC END AS TSLODETA_PRC')
            //     )
            //     // ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            //     ->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), $valueSODet['TDLVORD_DLVCD'])
            //     // ->where(DB::raw("TDLVORDDETA_DLVCD"), $valueSODet['TDLVORD_DLVCD'])
            //     ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"))
            //     ->leftJoin("M_ITM_GRP", function ($join) {
            //         $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM')
            //             ->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            //     })
            //     ->leftJoin('T_SLODETA', function ($join) {
            //         $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')
            //             ->on('TSLODETA_BRANCH', '=', 'TDLVORDDETA_BRANCH')
            //             ->on('TSLODETA_ITMCD', '=', 'TDLVORDDETA_ITMCD')
            //             ->on('TSLODETA_PRC', '=', 'TDLVORDDETA_PRC');
            //     })
            //     ->groupBy(
            //         DB::raw('T_DLVORDDETA.id'),
            //         'TDLVORDDETA_DLVCD',
            //         'TDLVORDDETA_BRANCH',
            //         'TDLVORDDETA_SLOCD',
            //         'TDLVORDDETA_ITMCD',
            //         'MITM_ITMNM',
            //         'TDLVORDDETA_ITMQT',
            //         'TSLODETA_PRC',
            //         'TDLVORDDETA_PRC'
            //     )
            //     ->get()
            //     ->toArray();

            $base = explode('/', $valueSODet['TDLVORD_DLVCD'])[0];

            $hasil[] = array_merge(
                $valueSODet,
                [
                    'listItems' => $itemDet,
                    'itemSummary' => implode(', ', $summaryMap[$base] ?? [])
                ]
            );

            // $hasil[] = array_merge(
            //     $valueSODet,
            //     [
            //         'listItems' => $itemDet
            //     ]
            // );
        }

        return ['data' => $hasil];
    }

    function getDetailAPI($dlvcd)
    {
        $itemDet = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select(
                DB::raw('T_DLVORDDETA.id as id'),
                DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) as TDLVORDDETA_DLVCD"),
                'TDLVORDDETA_BRANCH',
                'TDLVORDDETA_SLOCD',
                DB::raw('TDLVORDDETA_ITMCD as TSLODETA_ITMCD'),
                'MITM_ITMNM',
                DB::raw('TDLVORDDETA_ITMQT as ORIQT'),
                DB::raw('TDLVORDDETA_ITMQT as BALQT'),
                DB::raw('CASE WHEN TSLODETA_PRC IS NULL THEN TDLVORDDETA_PRC ELSE TSLODETA_PRC END AS TSLODETA_PRC')
            )
            // ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), explode('/', $dlvcd)[0])
            // ->where(DB::raw("TDLVORDDETA_DLVCD"), $valueSODet['TDLVORD_DLVCD'])
            ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"))
            ->leftJoin("M_ITM_GRP", function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM')
                    ->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->leftJoin('T_SLODETA', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')
                    ->on('TSLODETA_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->on('TSLODETA_ITMCD', '=', 'TDLVORDDETA_ITMCD')
                    ->on('TSLODETA_PRC', '=', 'TDLVORDDETA_PRC');
            })
            ->groupBy(
                DB::raw('T_DLVORDDETA.id'),
                'TDLVORDDETA_DLVCD',
                'TDLVORDDETA_BRANCH',
                'TDLVORDDETA_SLOCD',
                'TDLVORDDETA_ITMCD',
                'MITM_ITMNM',
                'TDLVORDDETA_ITMQT',
                'TSLODETA_PRC',
                'TDLVORDDETA_PRC'
            )
            ->get()
            ->toArray();

        return $itemDet;
    }

    function toPDF(Request $request)
    {
        $doc = base64_decode($request->id);
        // Tax policy comes from the active connection, never from the request.
        $ppnEnabled = CompanyGroup::ppnEnabled($this->dedicatedConnection);
        $ppnLabel = M_TAX::ppnLabel();
        $RSHeader = T_DLVORDHEAD::on($this->dedicatedConnection)->select('TDLVORD_ISSUDT', 'MCUS_CUSNM', 'MCUS_ADDR1', 'TDLVORD_REMARK', 'MCUS_TELNO', 'TDLVORD_INVCD', 'TDLVORD_LINE')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->where("TDLVORD_DLVCD", $doc)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->first();
        $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');
        $branchPaymentAccount = BranchPaymentAccount::on($this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->get();
        $Branch = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();
        $Company = COMPANY_BRANCH::on($this->dedicatedConnection)->select(
            'name',
            'COMPANY_BRANCHES.address',
            'COMPANY_BRANCHES.phone',
            'invoice_letter_id'
        )
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();
        $RSDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_ITMQT',
            'MITM_ITMNM',
            'MITM_STKUOM',
            'created_by',
            'TDLVORDDETA_SLOCD',
            'MITM_ITMNM',
            'MITM_MODEL',
            'MITM_BRAND',
        )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TDLVORDDETA_DLVCD', $doc)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)->get();

        $Dibuat = NULL;
        $Attn = NULL;
        $Subject = NULL;

        $Usage = NULL;
        $HargaSewa = NULL;
        foreach ($RSDetail as $r) {
            $Dibuat = User::where('nick_name', $r->created_by)->select('name')->first();
            $Attn = T_SLOHEAD::on($this->dedicatedConnection)->select('TSLO_ATTN', 'TSLO_QUOCD', 'TSLO_POCD', 'TSLO_ADDRESS_DESCRIPTION')
                ->where('TSLO_SLOCD', $r->TDLVORDDETA_SLOCD)
                ->where('TSLO_BRANCH', Auth::user()->branch)
                ->first();

            $Subject = T_QUOHEAD::on($this->dedicatedConnection)->select('TQUO_SBJCT')
                ->where('TQUO_QUOCD', $Attn->TSLO_QUOCD)
                ->where('TQUO_BRANCH', Auth::user()->branch)
                ->first();
            break;
        }
        if (substr($_COOKIE['JOS_PRINT_FORM'], 0, 1) == '1') {
            $this->fpdf->AddPage("P", 'A5');
            $this->fpdf->SetAutoPageBreak(true, 0);
            $this->fpdf->SetFont('Arial', 'B', 12);
            $this->fpdf->SetXY(3, 5);
            $this->fpdf->Cell(45, 5, $Company->name, 0, 0, 'L');
            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->SetXY(3, 10);
            $this->fpdf->MultiCell(70, 4, $Company->address . ' Telp.' . $Company->phone, 0, 'L');

            $this->fpdf->SetFont('Arial', '', 8);
            $this->fpdf->SetXY(150, 5);
            $this->fpdf->Cell(45, 5, $Branch->MBRANCH_NM . ', ' . $DOIssuDate, 0, 0, 'L');
            $this->fpdf->SetFont('Arial', '', 8);
            $this->fpdf->SetXY(150, 10);
            $this->fpdf->MultiCell(55, 4, 'Kepada ' . $RSHeader->MCUS_CUSNM, 0, 'L');
            $this->fpdf->SetXY(150, 15);
            $this->fpdf->MultiCell(55, 4, $RSHeader->MCUS_ADDR1, 0, 'L');
            $this->fpdf->SetXY(150, 20);
            $this->fpdf->MultiCell(55, 4, $RSHeader->MCUS_REFF_MKT, 0, 'L');
            $this->fpdf->SetXY(150, 30);
            $this->fpdf->MultiCell(55, 4, $RSHeader->MCUS_TELNO, 0, 'L');

            $this->fpdf->SetFont('Arial', 'U', 10);
            $this->fpdf->SetXY(90, 15);
            $this->fpdf->Cell(29, 5, 'SURAT JALAN', 0, 0, 'C');
            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->SetXY(90, 20);
            $this->fpdf->Cell(29, 5, 'NO : ' . $doc, 0, 0, 'C');

            $this->fpdf->SetFont('Arial', '', 9);
            $this->fpdf->SetXY(3, 30);
            $this->fpdf->Cell(29, 5, 'Dengan kendaraan No. Pol: , kami kirimkan barang-barang di bawah ini :', 0, 0, 'L');
            $this->fpdf->Line(3, 35, 205, 35);
            $this->fpdf->Line(3, 36, 205, 36);
            $this->fpdf->Line(3, 42, 205, 42);
            $this->fpdf->Line(3, 43, 205, 43);

            # body
            $nomor = 1;
            $Y = 45;
            foreach ($RSDetail as $r) {
                $this->fpdf->SetXY(3, $Y);
                $this->fpdf->Cell(12, 5, $nomor++, 0, 0, 'L');
                $this->fpdf->Cell(40, 5, $r->TDLVORDDETA_ITMCD, 0, 0, 'L');
                $this->fpdf->Cell(67, 5, $r->MITM_ITMNM, 0, 0, 'L');
                $this->fpdf->Cell(20, 5, $r->TDLVORDDETA_ITMQT . ' ' . $r->MITM_STKUOM, 0, 0, 'R');
                $Y += 5;
            }

            # baris bawah
            $this->fpdf->Line(3, 90, 205, 90);
            $this->fpdf->Line(3, 91, 205, 91);
            $this->fpdf->Line(3, 97, 205, 97);
            $this->fpdf->Line(3, 98, 205, 98);
            $this->fpdf->SetXY(3, 36.5);
            $this->fpdf->Cell(29, 5, 'No', 0, 0, 'L');
            $this->fpdf->SetXY(15, 36.5);
            $this->fpdf->Cell(29, 5, 'Part Number', 0, 0, 'L');
            $this->fpdf->SetXY(55, 36.5);
            $this->fpdf->Cell(29, 5, 'Nama Barang', 0, 0, 'L');
            $this->fpdf->SetXY(135, 36.5);
            $this->fpdf->Cell(29, 5, 'Qty', 0, 0, 'L');
            $this->fpdf->SetXY(150, 36.5);
            $this->fpdf->Cell(29, 5, 'Lokasi Barang', 0, 0, 'L');

            $this->fpdf->SetXY(3, 92);
            // $this->fpdf->Cell(29, 5, 'Ket:' . $RSHeader->TDLVORD_REMARK, 0, 0, 'L');
            $this->fpdf->Cell(29, 5, $RSHeader->TQUO_PROJECT_LOCATION, 0, 0, 'L');


            $this->fpdf->SetFont('Arial', '', 7);
            $this->fpdf->SetXY(3, 107);
            $this->fpdf->Cell(29, 5, '- Jam Kerja (08:00-16:00), di luar jam kerja ditambah biaya lembur 50% (forklift)', 0, 0, 'L');
            $this->fpdf->SetXY(3, 110);
            $this->fpdf->Cell(29, 5, '- Bila terjadi sesuatu kecelakaan/kerusakan barang di waktu kerja, semuanya ditanggung oleh penyewa', 0, 0, 'L');

            $this->fpdf->SetFont('Arial', '', 9);
            $this->fpdf->SetXY(10, 115);
            $this->fpdf->Cell(52, 5, 'Penerima', 0, 0, 'L');
            $this->fpdf->Cell(48, 5, 'Sopir', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Ks. Gudang', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Dibuat Oleh', 0, 0, 'L');
            $this->fpdf->SetXY(9, 138);
            $this->fpdf->Cell(50, 2, '(                   )', 0, 0, 'L');
            $this->fpdf->Cell(50, 2, '(                   )', 0, 0, 'L');
            $this->fpdf->Cell(50, 2, '(                       )', 0, 0, 'L');
            $this->fpdf->Cell(5, 2, '(' . $Dibuat->name . ')', 0, 0, 'L');
        }

        $subjek = ucwords(trim(str_replace('penawaran', '', strtolower($Subject->TQUO_SBJCT))));

        if (substr($_COOKIE['JOS_PRINT_FORM'], 1, 1) == '1') {
            $this->fpdf->AddPage("P", 'A4');
            $this->fpdf->SetFont('Arial', 'B', 17);
            $this->fpdf->SetXY(7, 5);
            $this->fpdf->Cell(0, 8, $Company->name, 0, 0, 'C');
            $this->fpdf->SetFont('Arial', '', 11);
            $this->fpdf->SetXY(7, 11);
            $this->fpdf->Cell(0, 7, "Alamat Kantor : " . $Company->address, 0, 0, 'C');
            $this->fpdf->Line(3, 19, 205, 19);

            $this->fpdf->SetFont('Arial', 'B', 17);
            $this->fpdf->SetXY(7, 20);
            $this->fpdf->Cell(0, 8, 'INVOICE', 0, 0, 'C');

            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->SetXY(7, 27);
            $this->fpdf->Cell(20, 5, 'To', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $RSHeader->MCUS_CUSNM, 0, 0, 'L');
            $this->fpdf->SetXY(7, 32);
            $this->fpdf->Cell(20, 5, 'Attn.', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $Attn->TSLO_ATTN, 0, 0, 'L');
            $this->fpdf->SetXY(7, 37);
            $this->fpdf->Cell(20, 5, 'Telp. / Fax', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $RSHeader->MCUS_TELNO, 0, 0, 'L');
            $this->fpdf->SetXY(7, 42);
            $this->fpdf->Cell(20, 5, 'Subject', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $subjek, 0, 0, 'L');
            $this->fpdf->SetXY(7, 47);
            $this->fpdf->Cell(20, 5, 'Lokasi', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $Attn->TSLO_ADDRESS_DESCRIPTION, 0, 0, 'L');

            $this->fpdf->SetXY(130, 27);
            $this->fpdf->Cell(20, 5, 'No', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $RSHeader->TDLVORD_INVCD, 0, 0, 'L');
            $this->fpdf->SetXY(130, 32);
            $this->fpdf->Cell(20, 5, 'Date.', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $DOIssuDate, 0, 0, 'L');
            $this->fpdf->SetXY(130, 37);
            $this->fpdf->Cell(20, 5, 'Telp. / Fax', 0, 0, 'L');
            $this->fpdf->Cell(20, 5, ': ' . $Company->phone, 0, 0, 'L');

            $this->fpdf->SetXY(7, 60);
            $this->fpdf->Cell(20, 5, 'Dengan hormat,', 0, 0, 'L');
            $this->fpdf->SetXY(7, 65);
            $this->fpdf->MultiCell(195, 5, 'Bersama ini kami lakukan penagihan atas ' . $subjek . ' dengan rincian sebagai berikut :');
            $Yfocus = $this->fpdf->GetY();
            $Yfocus += 5;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->Cell(50, 5, 'NO. PR', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, ': ' . $Attn->TSLO_POCD, 0, 0, 'L');
            $Yfocus += 5;
            $this->fpdf->SetXY(6, $Yfocus);
            $this->fpdf->SetFont('Arial', 'B', 10);
            $this->fpdf->Cell(30, 5, 'Merk', 1, 0, 'C');
            $this->fpdf->Cell(45, 5, 'Capacity / Model', 1, 0, 'C');
            $this->fpdf->Cell(70, 5, 'Pemakaian / Periode', 1, 0, 'C');
            $this->fpdf->Cell(10, 5, 'Qty', 1, 0, 'C');
            $this->fpdf->Cell(45, 5, 'Total Harga Sewa', 1, 0, 'C');
            $Yfocus += 5;
            $this->fpdf->SetFont('Arial', '', 10);
            $totalHargaSewa = 0;
            foreach ($RSDetail as $r) {
                $Usage = T_SLODETA::on($this->dedicatedConnection)->select(
                    'TSLODETA_USAGE_DESCRIPTION',
                    'TSLODETA_PRC',
                    'TSLODETA_OPRPRC',
                    'TSLODETA_MOBDEMOB',
                    'TSLODETA_PERIOD_FR',
                    'TSLODETA_PERIOD_TO',
                )
                    ->where('TSLODETA_SLOCD', $r->TDLVORDDETA_SLOCD)
                    ->where('TSLODETA_ITMCD', $r->TDLVORDDETA_ITMCD)
                    ->where('TSLODETA_BRANCH', Auth::user()->branch)
                    ->first();
                $HargaSewa = ($Usage->TSLODETA_PRC * $r->TDLVORDDETA_ITMQT) + $Usage->TSLODETA_OPRPRC + $Usage->TSLODETA_MOBDEMOB;
                $PeriodFrom = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_FR ?? null, 'd-M-Y');
                $PeriodTo = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_TO ?? null, 'd-M-Y');
                $this->fpdf->SetXY(6, $Yfocus);
                $this->fpdf->Cell(30, 10, $r->MITM_BRAND, 1, 0, 'C');
                $this->fpdf->Cell(45, 10, '', 1, 0, 'C');
                $this->fpdf->Text(37, $Yfocus + 4, $r->MITM_ITMNM);
                $this->fpdf->Text(37, $Yfocus + 8, $r->MITM_MODEL);

                $this->fpdf->Cell(70, 10, '', 1, 0, 'C');
                $ttlwidth = $this->fpdf->GetStringWidth($Usage->TSLODETA_USAGE_DESCRIPTION);
                if ($ttlwidth > 70) {
                    $ukuranfont = 9.5;
                    while ($ttlwidth > 70) {
                        $this->fpdf->SetFont('Arial', '', $ukuranfont);
                        $ttlwidth = $this->fpdf->GetStringWidth($Usage->TSLODETA_USAGE_DESCRIPTION);
                        $ukuranfont = $ukuranfont - 0.5;
                    }
                }
                $this->fpdf->Text(82, $Yfocus + 3, $Usage->TSLODETA_USAGE_DESCRIPTION);

                $this->fpdf->SetFont('Arial', '', 10);
                $this->fpdf->Text(82, $Yfocus + 8, $PeriodFrom . ' s/d ' . $PeriodTo);

                $this->fpdf->SetXY(151, $Yfocus);
                $this->fpdf->Cell(10, 10, $r->TDLVORDDETA_ITMQT, 1, 0, 'C');
                $this->fpdf->Cell(45, 10, number_format($HargaSewa), 1, 0, 'C');
                $Yfocus += 10;
                $totalHargaSewa += $HargaSewa;
            }
            $Yfocus += 5;
            $this->fpdf->SetFont('Arial', 'B', 10);
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Total', 0, 0, 'L');
            $this->fpdf->Cell(3, 5, ':', 0, 0, 'L');
            $this->fpdf->Cell(25, 5, ' ' . number_format($totalHargaSewa), 0, 0, 'R');

            $Yfocus += 5;
            $this->fpdf->SetXY(7, $Yfocus);
            if ($ppnEnabled) {
                $PPNAmount = $totalHargaSewa * M_TAX::ppnRate();
                $this->fpdf->Cell(50, 5, $ppnLabel, 0, 0, 'L');
            } else {
                $PPNAmount = 0;
                $this->fpdf->Cell(50, 5, 'PPN 0%', 0, 0, 'L');
            }

            $this->fpdf->Cell(3, 5, ':', 0, 0, 'L');
            $this->fpdf->Cell(25, 5, ' ' . number_format($PPNAmount), 0, 0, 'R');

            $Yfocus += 5;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Total Tagihan', 0, 0, 'L');
            $this->fpdf->Cell(3, 5, ':', 0, 0, 'L');
            $this->fpdf->Cell(25, 5, ' ' . number_format($PPNAmount + $totalHargaSewa), 0, 0, 'R');

            $Yfocus += 5;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Terbilang', 0, 0, 'L');
            $this->fpdf->Cell(3, 5, ':', 0, 0, 'L');
            $terbilang = ucwords(rtrim($this->numberToSentence($PPNAmount + $totalHargaSewa)));
            $this->fpdf->Cell(0, 5, '( ' . $terbilang . ' Rupiah )', 0, 0, 'L');

            $this->fpdf->SetFont('Arial', '', 10);
            $Yfocus += 10;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->MultiCell(195, 5, 'Invoice/tagihan tersebut agar dapat ditransfer ke rekening kami sebagai berikut :');

            $Yfocus += 10;
            $this->fpdf->SetFont('Arial', 'B', 10);
            $this->fpdf->SetXY(6, $Yfocus);
            $this->fpdf->Cell(80, 5, 'BANK', 1, 0, 'C');
            $this->fpdf->Cell(70, 5, 'Atas Nama', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, 'Nomor Rekening', 1, 0, 'C');
            $Yfocus += 5;
            $this->fpdf->SetFont('Arial', '', 10);
            foreach ($branchPaymentAccount as $r) {
                $this->fpdf->SetXY(6, $Yfocus);
                $this->fpdf->Cell(80, 5, $r->bank_name, 1, 0, 'C');
                $this->fpdf->Cell(70, 5, $r->bank_account_name, 1, 0, 'C');
                $this->fpdf->Cell(50, 5, $r->bank_account_number, 1, 0, 'C');
                $Yfocus += 5;
            }

            $Yfocus += 10;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->MultiCell(195, 5, 'Pada keterangan slip transfer mohon diisi sejelas-jelasnya, seperti nama penyewa, periode, nomor invoice dan sebagainya.');
            $Yfocus += 5;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->MultiCell(195, 5, 'Untuk Pembayaran yang menggunakan Bilyet Giro/Cheque, dianggap lunas jika dana sudah masuk ke rekening kami.');
            $Yfocus += 10;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->MultiCell(195, 5, 'Demikian Invoice kami buat, atas perhatian dan kerjasama yang baik kami sampaikan terima kasih.');
            $Yfocus += 20;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->MultiCell(195, 5, 'Hormat kami,');
            $Yfocus += 20;
            $this->fpdf->SetXY(7, $Yfocus);
            $this->fpdf->SetFont('Arial', 'U', 10);
            $this->fpdf->MultiCell(195, 5, '( Syapril, S.T )');
            $Yfocus += 5;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->Cell(10, 5, 'Direktur');
        }

        if (substr($_COOKIE['JOS_PRINT_FORM'], 2, 1) == '1') {
            $totalHargaSewa = 0;
            foreach ($RSDetail as $r) {
                $Usage = T_SLODETA::on($this->dedicatedConnection)->select(
                    'TSLODETA_USAGE_DESCRIPTION',
                    'TSLODETA_PRC',
                    'TSLODETA_OPRPRC',
                    'TSLODETA_MOBDEMOB',
                    'TSLODETA_PERIOD_FR',
                    'TSLODETA_PERIOD_TO',
                )
                    ->where('TSLODETA_SLOCD', $r->TDLVORDDETA_SLOCD)
                    ->where('TSLODETA_ITMCD', $r->TDLVORDDETA_ITMCD)
                    ->where('TSLODETA_BRANCH', Auth::user()->branch)
                    ->first();
                $HargaSewa = ($Usage->TSLODETA_PRC * $r->TDLVORDDETA_ITMQT) + $Usage->TSLODETA_OPRPRC + $Usage->TSLODETA_MOBDEMOB;
                $PeriodFrom = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_FR ?? null, 'd-M-Y');
                $PeriodTo = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_TO ?? null, 'd-M-Y');
                $totalHargaSewa += $HargaSewa;
                $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');
            }
            if ($ppnEnabled) {
                $PPNAmount = $totalHargaSewa * M_TAX::ppnRate();
            } else {
                $PPNAmount = 0;
            }
            $terbilang = ucwords(rtrim($this->numberToSentence($PPNAmount + $totalHargaSewa)));
            $this->fpdf->AddPage("P", 'A4');
            $this->fpdf->SetFont('Arial', 'B', 10);
            $this->fpdf->SetXY(7, 5);
            $this->fpdf->Cell(0, 8, $Company->name, 0, 0, 'L');
            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->SetXY(7, 12);
            $this->fpdf->MultiCell(95, 4, $Company->address, 0, 'L');
            $this->fpdf->SetFont('Arial', 'B', 14);
            $this->fpdf->SetXY(7, 20);
            $this->fpdf->Cell(0, 8, 'K W I T A N S I', 0, 0, 'C');
            $this->fpdf->SetFont('Arial', '', 10);
            $this->fpdf->SetXY(7, 30);
            $this->fpdf->Cell(15, 5, 'Nomor', 0, 0, 'L');
            $this->fpdf->Cell(15, 5, ': ' . $RSHeader->TDLVORD_INVCD, 0, 0, 'L');
            $this->fpdf->SetXY(7, 35);
            $this->fpdf->Cell(195, 110, '', 1, 0, 'L');
            $this->fpdf->SetXY(10, 40);
            $this->fpdf->Cell(50, 5, 'Sudah terima dari', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, ': ' . $RSHeader->MCUS_CUSNM, 0, 0, 'L');
            $this->fpdf->Line(63, 46, 180, 46);
            $this->fpdf->SetXY(10, 50);
            $this->fpdf->Cell(50, 5, 'Alamat', 0, 0, 'L');
            $this->fpdf->Cell(2, 5, ':');
            $this->fpdf->MultiCell(138, 5, $RSHeader->MCUS_ADDR1);
            $this->fpdf->Line(63, $this->fpdf->GetY() + 2, 180, $this->fpdf->GetY() + 2);
            $Yfocus = $this->fpdf->GetY() + 5;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Terbilang', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, ': ' . $terbilang . ' Rupiah', 0, 0, 'L');
            $this->fpdf->Line(63, $Yfocus + 7, 180, $Yfocus + 7);

            $Yfocus += 10;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Untuk Pembayaran', 0, 0, 'L');
            $this->fpdf->Cell(2, 5, ':');
            $this->fpdf->MultiCell(138, 5, $subjek . ' Periode ' . $PeriodFrom . ' s/d ' . $PeriodTo);
            $Yfocus = $this->fpdf->GetY() + 5;
            $this->fpdf->Line(63, $Yfocus - 3, 180, $Yfocus - 3);

            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, ' Total', 0, 0, 'L');
            $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, number_format($totalHargaSewa), 0, 0, 'R');
            $Yfocus += 5;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
            if ($ppnEnabled) {
                $this->fpdf->Cell(40, 5, ' ' . $ppnLabel, 0, 0, 'L');
            } else {
                $this->fpdf->Cell(40, 5, ' PPN 0%', 0, 0, 'L');
            }
            $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, number_format($PPNAmount), 0, 0, 'R');
            $this->fpdf->Line(62, $Yfocus + 5, 100, $Yfocus + 5);
            $this->fpdf->Line(110, $Yfocus + 5, 150, $Yfocus + 5);
            $Yfocus += 6;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, ' Total Yang Dibayar', 0, 0, 'L');
            $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, number_format($PPNAmount + $totalHargaSewa), 0, 0, 'R');
            $Yfocus += 6;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Lokasi', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, ': ' . $Attn->TSLO_ADDRESS_DESCRIPTION, 0, 0, 'L');
            $this->fpdf->Line(63, $Yfocus + 5, 150, $Yfocus + 5);
            $Yfocus += 5;
            $this->fpdf->SetXY(110, $Yfocus);
            $this->fpdf->Cell(50, 5, $Branch->MBRANCH_NM . ', ' . $DOIssuDate, 0, 0, 'L');
            $Yfocus += 10;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Jumlah', 0, 0, 'L');
            $this->fpdf->Cell(50, 5, ': Rp. ' . number_format($PPNAmount + $totalHargaSewa), 0, 0, 'L');
            $Yfocus += 25;
            $this->fpdf->SetXY(120, $Yfocus);
            $this->fpdf->Cell(50, 5, 'Syapril, S.T', 0, 0, 'L');
            $Yfocus += 9;
            $this->fpdf->SetXY(6, $Yfocus);
            $this->fpdf->SetFont('Arial', '', 8);
            $this->fpdf->Cell(50, 5, 'Note: Pembayaran dengan Giro/Cheque/Transfer dianggap sah apabila dan sudah masuk ke rekening kami', 0, 0, 'L');
        }

        $this->fpdf->Output('delivery documents ' . $doc . '.pdf', 'I');
        exit;
    }

    function toNewPDF(Request $request)
    {
        $doc = base64_decode($request->id);
        $RSHeader = T_DLVORDHEAD::on($this->dedicatedConnection)->select('TDLVORD_ISSUDT', 'MCUS_CUSNM', 'MCUS_ADDR1', 'TDLVORD_REMARK', 'MCUS_TELNO', 'TDLVORD_INVCD', 'TDLVORD_LINE')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->where("TDLVORD_DLVCD", $doc)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->first();
        $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');
        $branchPaymentAccount = BranchPaymentAccount::on($this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->get();
        $Branch = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();
        $Company = COMPANY_BRANCH::on($this->dedicatedConnection)->select(
            'name',
            'COMPANY_BRANCHES.address',
            'COMPANY_BRANCHES.phone',
            'invoice_letter_id'
        )
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();
        $RSDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_ITMQT',
            'MITM_ITMNM',
            'MITM_STKUOM',
            'created_by',
            'TDLVORDDETA_SLOCD',
            'MITM_ITMNM',
            'MITM_MODEL',
            'MITM_BRAND',
        )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TDLVORDDETA_DLVCD', $doc)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)->get();

        return view('pdf.invoice', [
            'header' => $RSHeader,
            'iss_date' => $DOIssuDate,
            'payment_acc' => $branchPaymentAccount,
            'branch' => $Branch,
            'company' => $Company,
            'det' => $RSDetail,
            'ppnLabel' => \App\Models\M_TAX::ppnLabel()
        ]);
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

    function formDriverAssignment()
    {
        return view('tribinapp_layouts', ['routeApp' => 'unassignedDriver']);

        $getUsers = HRMEmployee::select('employee_id as nick_name', 'full_name as name', 'job_position')
            ->whereIn('job_position', ['MEKANIK', 'MEKANIK CAT & BODY REPAIR', 'MEKANIK DINAMO', 'OP BACKHOE LOADER', 'OP EXCAVATOR', 'OP FORKLIFT', 'OP GENSET', 'SUPIR'])
            ->get();

        return view(
            'transaction.delivery_assignment',
            [
                'PICs' => $getUsers
            ]
        );
    }

    public function getHREmployee(Request $request)
    {
        $getGencode = collect($this->getGencode(base64_encode('JOS_JOB_POS_MAP'), '', '', '', true));

        $getListPos = $getGencode->pluck('MGECD_VALUE')->toArray();

        $getUsers = HRMEmployee::select('employee_id as nick_name', 'full_name as name', 'job_position')
            ->whereIn('job_position', $getListPos);

        // Boundary: the SPA sends the apiOpt "filter" descriptor through
        // unchanged (value is often {method,search_by,search_value}, applied
        // client-side). Only a scalar value is a real server-side filter;
        // interpolating an array here raised "Array to string conversion".
        $allowedFields = ['employee_id', 'full_name', 'job_position'];
        foreach ((array) $request->input('filter', []) as $field => $criteria) {
            if (!in_array($field, $allowedFields, true)) {
                abort(422, "Unsupported filter field: {$field}");
            }

            $op = is_array($criteria) ? ($criteria['op'] ?? 'like') : '=';
            $val = is_array($criteria) ? ($criteria['value'] ?? null) : $criteria;

            if (is_array($val) || $val === null || $val === '') {
                continue; // client-side filter descriptor, not a server filter
            }

            if (!in_array($op, ['like', '=', '<>', '>', '<', '>=', '<='], true)) {
                abort(422, "Unsupported filter operator: {$op}");
            }

            if ($op === 'like') {
                $getUsers->where($field, 'like', '%' . $val . '%');
            } else {
                $getUsers->where($field, $op, $val);
            }
        }

        return $getUsers->get();
    }

    function emptyDriver(Request $request)
    {
        $data = T_DLVORDHEAD::on($this->dedicatedConnection)->select('MCUS_CUSNM', 'TDLVORD_DLVCD', 'TDLVORD_BRANCH', 'T_DLVORDHEAD.created_at', 'MCUS_ADDR1')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->whereNull('TDLVORD_DELIVERED_BY')
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->get();

        return ['data' => $data];
    }

    public function listUnassignedDriver(Request $request)
    {
        $data = T_DLVORDHEAD::on($this->dedicatedConnection)->select(
            'MCUS_CUSNM',
            'TDLVORD_DLVCD',
            'TDLVORD_BRANCH',
            'T_DLVORDHEAD.created_at',
            'MCUS_ADDR1'
        )
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->with('spk')
            // Menu assign driver hanya untuk DO yang sudah dikonfirmasi keluar
            // (REC_NO terisi). Anak split SJ yang belum confirm masih kosong
            // ITMCD_ACT-nya (harga 0), jadi jangan ikut tampil di sini.
            ->whereNotNull(DB::raw("NULLIF(TDLVORD_REC_NO, '')"))
            ->groupBy(
                'MCUS_CUSNM',
                'TDLVORD_DLVCD',
                'TDLVORD_BRANCH',
                'T_DLVORDHEAD.created_at',
                'MCUS_ADDR1'
            )
            ->orderBy('T_DLVORDHEAD.created_at', 'desc');


        if ($request->has('status') && !empty($request->status)) {
            if ($request->status === 'approved') {
                $data->whereHas('spk', function ($query) {
                    $query->whereNotNull('submitted_at');
                })->whereDoesntHave('spk', function ($query) {
                    $query->whereNull('submitted_at');
                });
            } else {
                $data->where(function ($query) {
                    $query->whereHas('spk', function ($query) {
                        $query->whereNull('submitted_at');
                    })->orWhereDoesntHave('spk');
                });
            }
        }

        if (!empty($request->searchBy)) {
            $data->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        if ($request->has('pagination') && !empty($request->pagination)) {
            $pagination = $request->pagination;
            $page = $pagination['page'] ?? 1;
            $rowsPerPage = $pagination['rowsPerPage'] ?? 10;
            $data = $data->paginate($rowsPerPage, ['*'], 'page', $page);
        } else {
            $data = $data->get();
        }

        // Hoisted out of the transform closure (t_6528f016): a redirect cannot
        // be returned from inside it, and it must not be dereferenced at all.
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        $data->transform(function ($item) use ($activeRole) {
            $item->created_at_formatted = \App\Support\Formatter::date($item->created_at ?? null, 'd-M-Y H:i:s');
            $item->is_allowed_approve_spk = $activeRole['code'] == 'ga_manager' || $activeRole['code'] == 'ga_spv' || $activeRole['code'] == 'root';
            return $item;
        });

        return ['data' => $data];
    }

    function assignDriver(Request $request)
    {
        $DOCNUM = base64_decode($request->id);
        # data quotation header
        $validator = Validator::make($request->all(), [
            'TDLVORD_JALAN_COST' => 'numeric'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $SPK = C_SPK::on($this->dedicatedConnection)->select('CSPK_PIC_NAME')
            ->where('CSPK_REFF_DOC', $DOCNUM)
            ->whereIn('CSPK_PIC_AS', C_SPK::DRIVER_VALUES)
            ->first();

        $affectedRow = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', $DOCNUM)
            ->where('TDLVORD_BRANCH', $request->TDLVORD_BRANCH)
            ->update([
                'TDLVORD_DELIVERED_BY' => $SPK ? $SPK->CSPK_PIC_NAME : NULL,
                'TDLVORD_MEKANIK' => $request->TDLVORD_MEKANIK,
                'TDLVORD_JALAN_COST' => $request->TDLVORD_JALAN_COST,
                'TDLVORD_VEHICLE_REGNUM' => $request->TDLVORD_VEHICLE_REGNUM,
            ]);
        $message = $affectedRow ? 'Assigned' : 'Something wrong please contact admin';
        return ['message' => $message];
    }

    function confirmDelivery(Request $request)
    {
        $affectedRow = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', $request->id)
            ->where('TDLVORD_BRANCH', $request->TDLVORD_BRANCH)
            ->where('TDLVORD_DELIVERED_BY', Auth::user()->nick_name)
            ->update([
                'TDLVORD_DELIVERED_AT' => date('Y-m-d H:i:s'),
            ]);

        $message = $affectedRow ? 'Assigned' : 'Something wrong please contact admin';
        return ['message' => $message];
    }

    function deleteSPK(Request $request)
    {
        $spkId = base64_decode($request->id);
        $spk = C_SPK::on($this->dedicatedConnection)->where('id', $spkId)->first();

        $affectedRow = C_SPK::on($this->dedicatedConnection)
            ->where('id', $spkId)
            ->whereNull('deleted_at')
            ->update([
                'deleted_at' => date('Y-m-d H:i:s'),
                'deleted_by' => Auth::user()->nick_name
            ]);
        $message = $affectedRow ? 'Deleted' : 'Something wrong please contact admin';

        # Soft-deleted SPK: return the fuel to the fuel location (if it was deducted).
        if ($affectedRow && $spk && $this->spkUsesOwnFuel($spk)) {
            $reversed = $this->reverseSpkFuel($spk, $this->dedicatedConnection, Auth::user()->branch);
            if ($reversed) {
                $message .= ' (fuel stock reversed)';
            }
        }

        return ['message' => $message];
    }

    function formDeliveryConfirmation()
    {
        return view(
            'transaction.delivery_confirmation'
        );
    }

    function emptyDeliveryDateTime(Request $request)
    {
        $data = T_DLVORDHEAD::on($this->dedicatedConnection)->select('MCUS_CUSNM', 'MCUS_ADDR1', 'TDLVORD_DLVCD', 'TDLVORD_BRANCH', 'T_DLVORDHEAD.created_at')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->whereNull('TDLVORD_DELIVERED_AT')
            ->where('TDLVORD_DELIVERED_BY', Auth::user()->nick_name)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->get();
        return ['data' => $data];
    }

    function emptyOutgoingConfirmation()
    {
        $RSDeliverySub = T_DLVORDDETA::select('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH', DB::raw('COUNT(*) TTLROW'))
            ->whereNull('deleted_at')
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy('TDLVORDDETA_DLVCD', 'TDLVORDDETA_BRANCH');
        $RSITRN = C_ITRN::select('CITRN_BRANCH', 'CITRN_DOCNO')
            ->whereNull('deleted_at')
            ->groupBy('CITRN_DOCNO')
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->groupBy('CITRN_BRANCH', 'CITRN_DOCNO');
        $RSDelivery = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoinSub($RSDeliverySub, 'V1', function ($join) {
                $join->on('TDLVORD_BRANCH', '=', 'TDLVORDDETA_BRANCH')
                    ->on('TDLVORD_DLVCD', '=', 'TDLVORDDETA_DLVCD');
            })
            ->leftJoin($RSITRN, 'V2', function ($join) {
                $join->on('TDLVORD_BRANCH', '=', 'CITRN_BRANCH')
                    ->on('TDLVORD_DLVCD', '=', 'CITRN_DOCNO');
            })
            ->select('MCUS_CUSNM', 'TDLVORD_DLVCD')
            ->whereRaw('IFNULL(TTLROW,0)>0')
            ->whereNull('CITRN_DOCNO');
        return ['data' => $RSDelivery->get()];
    }

    public function saveSPK(Request $request)
    {
        # Validasi General
        $validator = Validator::make($request->all(), [
            'CSPK_REFF_DOC' => 'required',
            'CSPK_PIC_AS' => 'required',
            'CSPK_PIC_NAME' => 'required',
            'CSPK_JOBDESK' => 'required',
            'CSPK_BACKDT' => 'required',
            'CSPK_LEAVEDT' => 'required',
            'CSPK_UANG_MAKAN' => 'required|numeric',
            'CSPK_UANG_MANDAH' => 'required|numeric',
            'CSPK_UANG_PENGINAPAN' => 'required|numeric',
            'CSPK_UANG_PENGAWALAN' => 'required|numeric',
            'CSPK_UANG_LAIN2' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $RangePrice = NULL;

        # Validasi Driver
        $UANG_JALAN = 0;
        if (C_SPK::isDriver($request->CSPK_PIC_AS)) {
            $RangePrice = M_DISTANCE_PRICE::on($this->dedicatedConnection)->select('*')
                ->where('RANGE2', '>=', $request->CSPK_KM)
                ->where('BRANCH', Auth::user()->branch)
                ->orderBy('RANGE1', 'ASC')
                ->first();
            if (!$RangePrice) {
                return response()->json([['Distance out of range, please register on distance price master']], 406);
            }

            $validator = Validator::make($request->all(), [
                'CSPK_VEHICLE_TYPE' => 'required',
                'CSPK_VEHICLE_REGNUM' => 'required',
                'CSPK_KM' => 'required|numeric',
                'CSPK_WHEELS' => 'required|numeric',
                'CSPK_SUPPLIER' => 'required',
                'CSPK_LITER' => 'required|numeric',
                'CSPK_LITER_EXISTING' => 'required|numeric',
            ]);

            $UANG_JALAN = $request->CSPK_WHEELS == 10 ? $RangePrice->PRICE_WHEEL_10 : $RangePrice->PRICE_WHEEL_4_AND_6;

            if ($validator->fails()) {
                return response()->json($validator->errors(), 406);
            }
        }

        $LastLine = DB::connection($this->dedicatedConnection)->table('C_SPK')
            ->whereYear('created_at', '=', date('Y'))
            ->where('CSPK_BRANCH', Auth::user()->branch)
            ->max('CSPK_DOCNO_ORDER');
        $newDocCode = '';
        if (!$LastLine) {
            $LastLine = 1;
            $newDocCode = date('Y') . '-00001';
        } else {
            $LastLine++;
            $newDocCode = date('Y') . '-' . substr('0000' . $LastLine, -5);
        }
        $solar = SolarRateResolver::resolve(
            $request->CSPK_SUPPLIER,
            $request->CSPK_LITER ? $request->CSPK_LITER : 0,
            $this->dedicatedConnection,
            Auth::user()->branch
        );

        $PreparedData = [
            'CSPK_REFF_DOC' => $request->CSPK_REFF_DOC,
            'CSPK_PIC_AS' => $request->CSPK_PIC_AS,
            'CSPK_PIC_NAME' => $request->CSPK_PIC_NAME,
            'CSPK_KM' => $request->CSPK_KM ?? 0,
            'CSPK_WHEELS' => $request->CSPK_WHEELS,
            'CSPK_UANG_JALAN' => $UANG_JALAN,
            'CSPK_SUPPLIER' => $request->CSPK_SUPPLIER,
            'CSPK_LITER_EXISTING' => $request->CSPK_LITER_EXISTING ? $request->CSPK_LITER_EXISTING : 0,
            'CSPK_LITER' => $request->CSPK_LITER ? $request->CSPK_LITER : 0,
            'CSPK_UANG_SOLAR' => $solar['amount'],
            'CSPK_UANG_MAKAN' => $request->CSPK_UANG_MAKAN,
            'CSPK_UANG_MANDAH' => $request->CSPK_UANG_MANDAH,
            'CSPK_UANG_PENGINAPAN' => $request->CSPK_UANG_PENGINAPAN,
            'CSPK_UANG_PENGAWALAN' => $request->CSPK_UANG_PENGAWALAN,
            'CSPK_UANG_LAIN2' => $request->CSPK_UANG_LAIN2,
            'CSPK_BRANCH' => Auth::user()->branch,
            'created_by' => Auth::user()->nick_name,
            'CSPK_LEAVEDT' => $request->CSPK_LEAVEDT,
            'CSPK_BACKDT' => $request->CSPK_BACKDT,
            'CSPK_VEHICLE_TYPE' => $request->CSPK_VEHICLE_TYPE ?? '',
            'CSPK_VEHICLE_REGNUM' => $request->CSPK_VEHICLE_REGNUM ? $request->CSPK_VEHICLE_REGNUM : '',
            'CSPK_JOBDESK' => $request->CSPK_JOBDESK,
            'CSPK_DOCNO' => $newDocCode,
            'CSPK_DOCNO_ORDER' => $LastLine,
        ];
        $responseOfCreate = C_SPK::on($this->dedicatedConnection)->create($PreparedData);
        return ['message' => 'OK', 'data' => $RangePrice];
    }

    public function getSPKByDO(Request $request)
    {
        $SPKs = C_SPK::on($this->dedicatedConnection)->where('CSPK_REFF_DOC', base64_decode($request->id))->get();
        return ['data' => $SPKs];
    }

    function autoPurchaseToSparepart($ParamData)
    {
        # Which item counts as "fuel" for this company/branch (Master > Item Mapping, role SPK_FUEL)
        $fuelItem = $this->mappedItemCode('SPK_FUEL', $this->dedicatedConnection, Auth::user()->branch) ?? 'SOLAR';

        # Periksa apakah sparepart sudah diregistrasi sebagai supplier
        $Supplier = M_SUP::on($this->dedicatedConnection)
            ->where('MSUP_CGCON', 'connect_jos_service')
            ->where('MSUP_BRANCH', Auth::user()->branch)
            ->first();

        if (!empty($Supplier)) {

            if (
                T_PCHORDHEAD::on($this->dedicatedConnection)
                    ->where('TPCHORD_BRANCH', Auth::user()->branch)
                    ->where('TPCHORD_REMARK', $ParamData['DOC'])->count() > 0
            ) {
                return true;
            }

            # Generate Nomor PO
            $RSAlias = CompanyGroup::select('alias_code')
                ->where('connection', $this->dedicatedConnection)
                ->first();

            $LastLine = DB::connection($this->dedicatedConnection)->table('T_PCHORDHEAD')
                ->whereMonth('created_at', '=', date('m'))
                ->whereYear('created_at', '=', date('Y'))
                ->whereYear('TPCHORD_BRANCH', '=', Auth::user()->branch)
                ->max('TPCHORD_LINE');

            $newPOCode = '';
            if (!$LastLine) {
                $LastLine = 1;
                // $newPOCode = '001/' . $RSAlias->alias_code . '-PO/' . $this->monthOfRoma[date('n') - 1] . '/' . date('y');
            } else {
                $LastLine++;
                // $newPOCode = substr('00' . $LastLine, -3) . '/' . $RSAlias->alias_code . '-PO/' . $this->monthOfRoma[date('n') - 1] . '/' . date('y');
            }
            $newPOCode = $this->getGencodeData('poprch', $this->dedicatedConnection, true)->getData(true)['data'] ?? null;

            $headerTable = [
                'TPCHORD_PCHCD' => $newPOCode,
                'TPCHORD_ATTN' => '-',
                'TPCHORD_SUPCD' => $Supplier->MSUP_SUPCD,
                'TPCHORD_LINE' => $LastLine,
                'TPCHORD_ISSUDT' => date('Y-m-d'),
                'TPCHORD_APPRVBY' => Auth::user()->nick_name,
                'TPCHORD_APPRVDT' => date('Y-m-d H:i:s'),
                'created_by' => Auth::user()->nick_name,
                'TPCHORD_BRANCH' => Auth::user()->branch,
                'TPCHORD_REMARK' => $ParamData['DOC'],
                'TPCHORD_REQCD' => '',
            ];

            $detailTable = [];

            $detailTable[] = [
                'TPCHORDDETA_PCHCD' => $newPOCode,
                'TPCHORDDETA_ITMCD' => $fuelItem,
                'TPCHORDDETA_ITMQT' => $ParamData['QTY'],
                'TPCHORDDETA_ITMPRC_PER' => 0,
                'created_by' => Auth::user()->nick_name,
                'created_at' => date('Y-m-d H:i:s'),
                'TPCHORDDETA_BRANCH' => Auth::user()->branch,
            ];

            $checkIfAlreadyExist = T_PCHORDDETA::on($this->dedicatedConnection)
                ->where('TPCHORDDETA_BRANCH', Auth::user()->branch)
                ->where('TPCHORDDETA_PCHCD', $newPOCode)
                ->where('TPCHORDDETA_ITMCD', $fuelItem)
                ->count();

            if ($checkIfAlreadyExist > 0) {
                return true;
            }

            # Simpan data ke Tabel PO Header
            T_PCHORDHEAD::on($this->dedicatedConnection)->create($headerTable);

            # Simpan data ke Tabel PO Detail
            T_PCHORDDETA::on($this->dedicatedConnection)->insert($detailTable);

            return true;
        } else {
            return false;
        }
    }

    function SPKtoPDF(Request $request)
    {
        $doc = base64_decode($request->id);
        $Data = C_SPK::on($this->dedicatedConnection)->where('id', $doc)->first();

        if (empty($Data)) {
            return 'something wrong happen';
        }

        if (!$Data->CSPK_GA_MGR_APPROVED_BY) {
            return ['message' => 'GA Manager Approval is required'];
        }

        $PICMenugaskan = User::where('nick_name', $Data->created_by)->first();
        // $PICDitugaskan = User::where('nick_name', $Data->CSPK_PIC_NAME)->first();
        $PICDitugaskan = HRMEmployee::select('employee_id as nick_name', 'full_name as name', 'job_position')
            ->where('employee_id', $Data->CSPK_PIC_NAME)
            ->first();

        $Tujuan = T_DLVORDDETA::on($this->dedicatedConnection)
            ->leftJoin('T_SLOHEAD', function ($join) {
                $join->on('TDLVORDDETA_SLOCD', '=', 'TSLO_SLOCD')->on('TDLVORDDETA_BRANCH', '=', 'TSLO_BRANCH');
            })->where('TDLVORDDETA_DLVCD', $Data->CSPK_REFF_DOC)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->select('TSLO_ADDRESS_NAME', 'TSLO_ADDRESS_DESCRIPTION')->first();

        $this->fpdf->AddPage("P", 'A5');
        $this->fpdf->SetAutoPageBreak(true, 0);
        $this->fpdf->SetFont('Arial', 'B', 12);
        $this->fpdf->SetXY(3, 5);
        $this->fpdf->Cell(45, 5, 'SPK DELIVERY BARANG', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(3, 20);
        $this->fpdf->Cell(45, 5, 'ID SPK', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_DOCNO, 0, 0, 'L');
        $this->fpdf->SetXY(3, 25);
        $this->fpdf->Cell(45, 5, 'Tanggal', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . date('Y-m-d'), 0, 0, 'L');
        $this->fpdf->SetXY(3, 30);
        $this->fpdf->Cell(45, 5, 'PIC Yang Menugaskan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $PICMenugaskan->name, 0, 0, 'L');
        $this->fpdf->SetXY(3, 35);
        $this->fpdf->Cell(45, 5, 'PIC Yang Ditugaskan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $PICDitugaskan->name, 0, 0, 'L');
        $this->fpdf->SetXY(3, 40);
        $this->fpdf->Cell(45, 5, 'Posisi', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_PIC_AS, 0, 0, 'L');
        $this->fpdf->SetXY(3, 45);
        $this->fpdf->Cell(45, 5, 'Tujuan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Tujuan->TSLO_ADDRESS_NAME, 0, 0, 'L');
        $this->fpdf->SetXY(3, 50);
        $this->fpdf->Cell(45, 5, '', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Tujuan->TSLO_ADDRESS_DESCRIPTION, 0, 0, 'L');


        $this->fpdf->SetXY(3, 60);
        $this->fpdf->Cell(45, 5, 'Tanggal Berangkat', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_LEAVEDT . ' s/d ' . $Data->CSPK_BACKDT, 0, 0, 'L');
        $this->fpdf->SetXY(3, 65);
        $this->fpdf->Cell(45, 5, 'Jenis Kendaraan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_VEHICLE_TYPE, 0, 0, 'L');
        $this->fpdf->SetXY(3, 70);
        $this->fpdf->Cell(45, 5, 'Nomor Referensi', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_REFF_DOC, 0, 0, 'L');
        $this->fpdf->SetXY(3, 75);
        $this->fpdf->Cell(45, 5, 'Tugas', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_JOBDESK, 0, 0, 'L');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(3, 85);
        $this->fpdf->Cell(45, 5, 'Biaya', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', 'B', 10);
        $this->fpdf->SetXY(3, 90);
        $this->fpdf->Cell(10, 5, 'No', 1, 0, 'C');
        $this->fpdf->Cell(75, 5, 'Item', 1, 0, 'C');
        $this->fpdf->Cell(50, 5, 'Jumlah', 1, 0, 'C');
        $this->fpdf->SetFont('Arial', '', 10);
        $TotalPrice = $Data->CSPK_UANG_JALAN + $Data->CSPK_UANG_SOLAR + $Data->CSPK_UANG_MAKAN
            + $Data->CSPK_UANG_MANDAH + $Data->CSPK_UANG_PENGINAPAN + $Data->CSPK_UANG_PENGAWALAN
            + $Data->CSPK_UANG_LAIN2;

        if (C_SPK::isDriver($Data->CSPK_PIC_AS)) {
            if ($Data->CSPK_SUPPLIER !== 'SPBU') {
                $resultPurchase = $this->autoPurchaseToSparepart(['QTY' => $Data->CSPK_LITER, 'DOC' => $Data->CSPK_DOCNO]);
            }
            $this->fpdf->SetXY(3, 95);
            $this->fpdf->Cell(10, 5, '1', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Jalan', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_JALAN), 1, 0, 'C');
            $this->fpdf->SetXY(3, 100);
            $this->fpdf->Cell(10, 5, '2', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Solar', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_SOLAR), 1, 0, 'C');
            $this->fpdf->SetXY(3, 105);
            $this->fpdf->Cell(10, 5, '3', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Makan', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_MAKAN), 1, 0, 'C');
            $this->fpdf->SetXY(3, 110);
            $this->fpdf->Cell(10, 5, '4', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Mandah', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_MANDAH), 1, 0, 'C');
            $this->fpdf->SetXY(3, 115);
            $this->fpdf->Cell(10, 5, '5', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Penginapan', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_PENGINAPAN), 1, 0, 'C');
            $this->fpdf->SetXY(3, 120);
            $this->fpdf->Cell(10, 5, '6', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Pengawalan', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_PENGAWALAN), 1, 0, 'C');
            $this->fpdf->SetXY(3, 125);
            $this->fpdf->Cell(10, 5, '7', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang lain - lain', 1, 0, 'L');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($Data->CSPK_UANG_LAIN2), 1, 0, 'C');
            $this->fpdf->SetXY(3, 130);
            $this->fpdf->Cell(85, 5, 'Total', 1, 0, 'L');
            // $this->fpdf->Cell(75, 5, '', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, 'Rp ' . number_format($TotalPrice), 1, 0, 'C');
            $this->fpdf->SetXY(3, 140);
            $this->fpdf->Cell(10, 5, 'Terbilang', 0, 0, 'L');
            $this->fpdf->SetXY(3, 145);
            $this->fpdf->MultiCell(140, 5, ucwords(trim($this->numberToSentence($TotalPrice))) . ' Rupiah', 1, 'C');

            $this->fpdf->SetXY(3, 160);
            $this->fpdf->Cell(10, 5, 'PIC yang ditugaskan', 0, 0, 'L');
            $this->fpdf->SetXY(100, 160);
            $this->fpdf->Cell(10, 5, 'PIC yang menugaskan', 0, 0, 'L');

            // $this->fpdf->SetXY(3, 100);
            // $this->fpdf->Cell(10, 5, '1', 1, 0, 'C');
            // $this->fpdf->Cell(75, 5, 'Total', 1, 0, 'C');
            // $this->fpdf->Cell(50, 5, number_format($TotalPrice), 1, 0, 'C');
            // $this->fpdf->SetXY(3, 105);
            // $this->fpdf->Cell(10, 5, 'Terbilang', 0, 0, 'L');
            // $this->fpdf->SetXY(3, 110);
            // $this->fpdf->MultiCell(140, 5, ucwords(trim($this->numberToSentence($TotalPrice))), 1, 'C');
            // $this->fpdf->SetXY(3, 120);
            // $this->fpdf->Cell(10, 5, 'PIC yang ditugaskan', 0, 0, 'L');
            // $this->fpdf->SetXY(100, 120);
            // $this->fpdf->Cell(10, 5, 'PIC yang menugaskan', 0, 0, 'L');

            $this->fpdf->SetXY(3, 185);
            $this->fpdf->Cell(10, 5, ucwords($PICDitugaskan->name) . ' - ' . $Data->CSPK_PIC_AS, 0, 0, 'L');
            $this->fpdf->SetXY(100, 185);
            $this->fpdf->Cell(10, 5, ucwords($PICMenugaskan->name), 0, 0, 'L');
        } else {
            $this->fpdf->SetXY(3, 95);
            $this->fpdf->Cell(10, 5, '1', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Jalan', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_JALAN), 1, 0, 'R');
            $this->fpdf->SetXY(3, 100);
            $this->fpdf->Cell(10, 5, '2', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Solar', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_SOLAR), 1, 0, 'R');
            $this->fpdf->SetXY(3, 105);
            $this->fpdf->Cell(10, 5, '3', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Makan', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_MAKAN), 1, 0, 'R');
            $this->fpdf->SetXY(3, 110);
            $this->fpdf->Cell(10, 5, '4', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Mandah', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_MANDAH), 1, 0, 'R');
            $this->fpdf->SetXY(3, 115);
            $this->fpdf->Cell(10, 5, '5', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Penginapan', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_PENGINAPAN), 1, 0, 'R');
            $this->fpdf->SetXY(3, 120);
            $this->fpdf->Cell(10, 5, '6', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang Pengawalan', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_PENGAWALAN), 1, 0, 'R');
            $this->fpdf->SetXY(3, 125);
            $this->fpdf->Cell(10, 5, '7', 1, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Uang lain - lain', 1, 0, 'C');
            $this->fpdf->Cell(50, 5, number_format($Data->CSPK_UANG_LAIN2), 1, 0, 'R');
            $this->fpdf->SetXY(3, 130);
            $this->fpdf->Cell(10, 5, '', 0, 0, 'C');
            $this->fpdf->Cell(75, 5, 'Total', 0, 0, 'R');
            $this->fpdf->Cell(50, 5, number_format($TotalPrice), 1, 0, 'R');
            $this->fpdf->SetXY(3, 140);
            $this->fpdf->Cell(10, 5, 'Terbilang', 0, 0, 'L');
            $this->fpdf->SetXY(3, 145);
            $this->fpdf->MultiCell(140, 5, ucwords(trim($this->numberToSentence($TotalPrice))), 1, 'C');

            $this->fpdf->SetXY(3, 155);
            $this->fpdf->Cell(10, 5, 'PIC yang ditugaskan', 0, 0, 'L');
            $this->fpdf->SetXY(100, 155);
            $this->fpdf->Cell(10, 5, 'PIC yang menugaskan', 0, 0, 'L');
        }

        $this->fpdf->AddPage("P", 'A5');
        $this->fpdf->SetAutoPageBreak(true, 0);
        $this->fpdf->SetFont('Arial', 'B', 12);
        $this->fpdf->SetXY(3, 5);
        $this->fpdf->Cell(45, 5, 'REALISASI DELIVERY BARANG', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(3, 20);
        $this->fpdf->Cell(45, 5, 'ID SPK', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_DOCNO, 0, 0, 'L');
        $this->fpdf->SetXY(3, 25);
        $this->fpdf->Cell(45, 5, 'Tanggal', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . date('Y-m-d'), 0, 0, 'L');
        $this->fpdf->SetXY(3, 30);
        $this->fpdf->Cell(45, 5, 'PIC Yang Menugaskan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $PICMenugaskan->name, 0, 0, 'L');
        $this->fpdf->SetXY(3, 35);
        $this->fpdf->Cell(45, 5, 'PIC Yang Ditugaskan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $PICDitugaskan->name, 0, 0, 'L');
        $this->fpdf->SetXY(3, 40);
        $this->fpdf->Cell(45, 5, 'Posisi', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_PIC_AS, 0, 0, 'L');
        $this->fpdf->SetXY(3, 45);
        $this->fpdf->Cell(45, 5, 'Tujuan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Tujuan->TSLO_ADDRESS_NAME, 0, 0, 'L');
        $this->fpdf->SetXY(3, 50);
        $this->fpdf->Cell(45, 5, '', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Tujuan->TSLO_ADDRESS_DESCRIPTION, 0, 0, 'L');


        $this->fpdf->SetXY(3, 60);
        $this->fpdf->Cell(45, 5, 'Tanggal Berangkat', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_LEAVEDT . ' s/d ' . $Data->CSPK_BACKDT, 0, 0, 'L');
        $this->fpdf->SetXY(3, 65);
        $this->fpdf->Cell(45, 5, 'Jenis Kendaraan', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_VEHICLE_TYPE, 0, 0, 'L');
        $this->fpdf->SetXY(3, 70);
        $this->fpdf->Cell(45, 5, 'Nomor Referensi', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_REFF_DOC, 0, 0, 'L');
        $this->fpdf->SetXY(3, 75);
        $this->fpdf->Cell(45, 5, 'Tugas', 0, 0, 'L');
        $this->fpdf->Cell(45, 5, ': ' . $Data->CSPK_JOBDESK, 0, 0, 'L');

        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(3, 85);
        $this->fpdf->Cell(45, 5, 'Biaya', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', 'B', 10);
        $this->fpdf->SetXY(3, 90);
        $this->fpdf->Cell(10, 5, 'No', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, 'Item', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, 'Jumlah Diserahkan', 1, 0, 'C');
        $this->fpdf->Cell(30, 5, 'Jumlah Aktual', 1, 0, 'C');
        $this->fpdf->SetFont('Arial', '', 10);

        $this->fpdf->SetXY(3, 95);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 100);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 105);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 110);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 115);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 120);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 125);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 130);
        $this->fpdf->Cell(10, 5, '', 1, 0, 'C');
        $this->fpdf->Cell(58, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 135);
        $this->fpdf->Cell(10, 5, '', 0, 0, 'C');
        $this->fpdf->Cell(58, 5, 'Total', 0, 0, 'R');
        $this->fpdf->Cell(40, 5, '', 1, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 140);
        $this->fpdf->Cell(10, 5, '', 0, 0, 'C');
        $this->fpdf->Cell(58, 5, 'Selisih', 0, 0, 'R');
        $this->fpdf->Cell(40, 5, '', 0, 0, 'R');
        $this->fpdf->Cell(30, 5, '', 1, 0, 'R');
        $this->fpdf->SetXY(3, 150);
        $this->fpdf->Cell(10, 5, 'Terbilang selisih', 0, 0, 'L');
        $this->fpdf->SetXY(3, 155);
        $this->fpdf->MultiCell(140, 5, '', 1, 'C');

        $this->fpdf->SetXY(3, 165);
        $this->fpdf->Cell(10, 5, 'PIC yang ditugaskan', 0, 0, 'L');
        $this->fpdf->SetXY(100, 165);
        $this->fpdf->Cell(10, 5, 'PIC yang menugaskan', 0, 0, 'L');

        $this->fpdf->SetXY(3, 190);
        $this->fpdf->Cell(10, 5, ucwords($PICDitugaskan->name) . ' - ' . $Data->CSPK_PIC_AS, 0, 0, 'L');
        $this->fpdf->SetXY(100, 190);
        $this->fpdf->Cell(10, 5, ucwords($PICMenugaskan->name), 0, 0, 'L');

        $this->fpdf->Output('SPK ' . $doc . '.pdf', 'I');
        exit;
    }

    function submitSPK(Request $request)
    {
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        $ColumnFocusName = '';
        $ColumnFocusTime = '';
        switch ($activeRole['code']) {
            case 'ga_manager':
                $ColumnFocusName = 'CSPK_GA_MGR_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_MGR_APPROVED_AT';
                break;
            case 'ga_spv':
                $ColumnFocusName = 'CSPK_GA_SPV_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_SPV_APPROVED_AT';
                break;
            case 'root':
                $ColumnFocusName = 'CSPK_GA_MGR_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_MGR_APPROVED_AT';
                break;
        }

        # This action is the approval step => validate fuel stock BEFORE writing
        # anything, so an SPK that would drive the fuel location minus is refused.
        $spk = C_SPK::on($this->dedicatedConnection)->where('id', base64_decode($request->id))->first();
        if (empty($spk)) {
            return ['message' => 'SPK not found'];
        }
        if ($ColumnFocusName === 'CSPK_GA_MGR_APPROVED_BY' && $this->spkUsesOwnFuel($spk)) {
            [$ok, $msg] = $this->validateSpkFuelStock(
                $spk->CSPK_LITER,
                $this->dedicatedConnection,
                $spk->CSPK_BRANCH ?? Auth::user()->branch
            );
            if (!$ok) {
                return response()->json([[$msg]], 406);
            }
        }

        $affectedRow = C_SPK::on($this->dedicatedConnection)
            ->where('id', base64_decode($request->id))
            ->update([
                'submitted_by' => Auth::user()->nick_name,
                'submitted_at' => date('Y-m-d H:i:s')
            ]);

        if ($affectedRow) {
            ApprovalHistory::on($this->dedicatedConnection)->create([
                'created_by' => Auth::user()->nick_name,
                'form' => 'SPK',
                'code' => base64_decode($request->id),
                'type' => '1',
                'action' => self::APRV_SUBMITTED,
                'remark' => '',
                'note' => 'Submitted',
                'branch' => Auth::user()->branch,
            ]);

            C_SPK::on($this->dedicatedConnection)
                ->where('id', base64_decode($request->id))
                ->update([
                    $ColumnFocusName => Auth::user()->nick_name,
                    $ColumnFocusTime => date('Y-m-d H:i:s')
                ]);

            # Record the approval as its own event (this action performs it)
            if (!empty($ColumnFocusName)) {
                $this->approvalLog(
                    'SPK',
                    base64_decode($request->id),
                    self::APRV_APPROVED,
                    'Approved at ' . ($ColumnFocusName === 'CSPK_GA_MGR_APPROVED_BY' ? 'GA Manager' : 'GA SPV') . ' level',
                    ['column' => $ColumnFocusName],
                    $this->dedicatedConnection,
                    Auth::user()->branch,
                    '3'
                );
            }

            # Final approval (GA Manager / root) => deduct the fuel now.
            $fuelNote = null;
            if ($ColumnFocusName === 'CSPK_GA_MGR_APPROVED_BY') {
                $fresh = C_SPK::on($this->dedicatedConnection)->where('id', base64_decode($request->id))->first();
                if ($fresh && !empty($fresh->CSPK_GA_MGR_APPROVED_BY)) {
                    $branch = $fresh->CSPK_BRANCH ?? Auth::user()->branch;
                    $cfg = $this->spkFuelConfig($this->dedicatedConnection, $branch);
                    if ($this->spkUsesOwnFuel($fresh)) {
                        if (empty($cfg['item']) || empty($cfg['loc'])) {
                            $fuelNote = 'Approved, but fuel stock NOT deducted: Item Mapping role SPK_FUEL or EVENT_LIST_SPK_FUEL route not configured.';
                        } elseif ($this->deductSpkFuel($fresh, $this->dedicatedConnection, $branch)) {
                            $fuelNote = 'Fuel deducted: ' . rtrim(rtrim(number_format((float) $fresh->CSPK_LITER, 2, '.', ''), '0'), '.') .
                                ' ' . $cfg['item'] . ' from ' . $cfg['loc'] . '.';
                        }
                    } else {
                        $fuelNote = 'Supplier is SPBU - no stock deduction.';
                    }
                }
            }
            return ['message' => 'Submitted', 'fuel' => $fuelNote];
        }

        return ['message' => 'Submitted'];
    }

    function formApprovalSPK()
    {
        return view('transaction.spk_approval');
    }

    function notificationsSPK()
    {
        $currentDBName = DB::getDatabaseName();

        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        $SPK = C_SPK::on($this->dedicatedConnection)->selectRaw('C_SPK.*, A.name AS USER_PIC_NAME')
            ->leftJoin($currentDBName . '.users AS A', 'C_SPK.CSPK_PIC_NAME', '=', 'A.nick_name')
            ->whereNotNull('submitted_at');

        if ($activeRole['code'] === 'ga_manager') {
            $SPK->whereNull('CSPK_GA_MGR_APPROVED_AT');
        }

        if ($activeRole['code'] === 'ga_spv') {
            $SPK->whereNull('CSPK_GA_SPV_APPROVED_AT');
        }
        $UnApprovedSPK = $SPK->get();
        $UnApprovedSPK = json_decode(json_encode($UnApprovedSPK), true);

        $data = [];

        $ArrayUniqueDO = [];
        foreach ($UnApprovedSPK as $r) {
            if (!in_array($r['CSPK_REFF_DOC'], $ArrayUniqueDO)) {
                $ArrayUniqueDO[] = $r['CSPK_REFF_DOC'];
            }
        }

        $data = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select('MCUS_CUSNM', 'TDLVORD_DLVCD', 'TDLVORD_BRANCH', 'T_DLVORDHEAD.created_at', 'MCUS_ADDR1')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->whereIn('TDLVORD_DLVCD', $ArrayUniqueDO)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->get();

        foreach ($UnApprovedSPK as &$r) {
            $r['USER_PIC_NAME'] = HRMEmployee::where('employee_id', $r['CSPK_PIC_NAME'])->value('full_name') ?? $r['USER_PIC_NAME'];
            foreach ($data as $d) {
                if ($r['CSPK_REFF_DOC'] === $d['TDLVORD_DLVCD']) {
                    $r['MCUS_CUSNM'] = $d['MCUS_CUSNM'];
                    $r['MCUS_ADDR1'] = $d['MCUS_ADDR1'];
                    break;
                }
            }
        }
        unset($r);

        return ['data' => $UnApprovedSPK];
    }

    public function approveSPK(Request $request)
    {
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        $ColumnFocusName = '';
        $ColumnFocusTime = '';
        switch ($activeRole['code']) {
            case 'ga_manager':
                $ColumnFocusName = 'CSPK_GA_MGR_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_MGR_APPROVED_AT';
                break;
            case 'ga_spv':
                $ColumnFocusName = 'CSPK_GA_SPV_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_SPV_APPROVED_AT';
                break;
            case 'root':
                $ColumnFocusName = 'CSPK_GA_MGR_APPROVED_BY';
                $ColumnFocusTime = 'CSPK_GA_MGR_APPROVED_AT';
                break;
        }
        # Final approval (GA Manager / root) => validate fuel stock first, then deduct.
        # SPKs are submitted freely; the check happens here so a minus stock
        # can never be approved. Idempotent: deductSpkFuel() always replaces
        # a previous row for the same document.
        if ($ColumnFocusName === 'CSPK_GA_MGR_APPROVED_BY') {
            $spk = C_SPK::on($this->dedicatedConnection)->where('id', $request->id)->first();
            if ($spk && $this->spkUsesOwnFuel($spk)) {
                [$ok, $msg] = $this->validateSpkFuelStock(
                    $spk->CSPK_LITER,
                    $this->dedicatedConnection,
                    $spk->CSPK_BRANCH ?? Auth::user()->branch
                );
                if (!$ok) {
                    return response()->json([[$msg]], 406);
                }
            }
        }

        # ubah data header
        $affectedRow = C_SPK::on($this->dedicatedConnection)
            ->where('id', $request->id)
            ->update([
                $ColumnFocusName => Auth::user()->nick_name,
                $ColumnFocusTime => date('Y-m-d H:i:s')
            ]);

        $fuelNote = null;
        if ($affectedRow && $ColumnFocusName === 'CSPK_GA_MGR_APPROVED_BY') {
            $spk = C_SPK::on($this->dedicatedConnection)->where('id', $request->id)->first();
            if ($spk && !empty($spk->CSPK_GA_MGR_APPROVED_BY)) {
                $cfg = $this->spkFuelConfig($this->dedicatedConnection, Auth::user()->branch);
                if ($this->spkUsesOwnFuel($spk)) {
                    if (empty($cfg['item']) || empty($cfg['loc'])) {
                        $fuelNote = 'SPK approved, but fuel stock was NOT deducted: ' .
                            'Item Mapping role SPK_FUEL or the EVENT_LIST_SPK_FUEL route is not configured.';
                    } elseif ($this->deductSpkFuel($spk, $this->dedicatedConnection, Auth::user()->branch)) {
                        $fuelNote = 'Fuel deducted: ' . rtrim(rtrim(number_format((float) $spk->CSPK_LITER, 2, '.', ''), '0'), '.') .
                            ' ' . $cfg['item'] . ' from ' . $cfg['loc'] . '.';
                    }
                } else {
                    $fuelNote = 'Supplier is SPBU - no stock deduction.';
                }
            }
        }

        return ['msg' => $affectedRow ? 'OK' : 'No changes', 'fuel' => $fuelNote];
    }

    function searchSPK(Request $request)
    {
        $currentDBName = DB::getDatabaseName();
        $columnMap = [
            'CSPK_DOCNO',
            'A.name',
        ];
        $RS = C_SPK::on($this->dedicatedConnection)->select([
            "CSPK_DOCNO",
            DB::raw("A.name AS USER_PIC_NAME"),
            DB::raw("CSPK_UANG_JALAN + CSPK_UANG_SOLAR + CSPK_UANG_MAKAN
            + CSPK_UANG_MANDAH + CSPK_UANG_PENGINAPAN + CSPK_UANG_PENGAWALAN
            + CSPK_UANG_LAIN2 AS TOTAL_AMOUNT")
        ])
            ->leftJoin($currentDBName . '.users AS A', 'C_SPK.CSPK_PIC_NAME', '=', 'A.nick_name')
            ->where('CSPK_BRANCH', Auth::user()->branch)
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->get();
        return ['data' => $RS];
    }

    function formUnconfirmed()
    {
        return view('tribinapp_layouts', ['routeApp' => 'outgoingConfirm']);
        return view(
            'transaction.outgoing_confirmation'
        );
    }

    function unconfirmed(Request $request)
    {

        $ITRN = C_ITRN::on($this->dedicatedConnection)
            ->select('CITRN_DOCNO', 'CITRN_BRANCH')
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->groupBy('CITRN_DOCNO', 'CITRN_BRANCH');

        // SO of the family base. The join below only keeps detail rows without a
        // serial, so the parent of a split family (all units serialised) is absent
        // from it -- without this subquery the row showed a child's -NNN extension
        // SO instead of the SO the whole family belongs to.
        $RSSloc = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select(
                DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) AS TDLVORD_BASE"),
                DB::raw('TDLVORDDETA_BRANCH AS TDLVORD_BASE_BRANCH'),
                DB::raw('MIN(TDLVORDDETA_SLOCD) AS TDLVORD_SLOC')
            )
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->groupBy(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), 'TDLVORDDETA_BRANCH');

        $Data = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) as TDLVORD_DLVCD"), 'TDLVORD_BRANCH', DB::raw('MAX(MCUS_CUSNM) AS MCUS_CUSNM'))
            // SO number shown next to the DO, so the user knows which Sales Order
            // the confirmation belongs to.
            ->addSelect(DB::raw('MIN(IFNULL(V3.TDLVORD_SLOC, TDLVORDDETA_SLOCD)) AS TDLVORD_SLOC'))
            ->leftJoinSub($RSSloc, 'V3', function ($join) {
                $join->on(DB::raw("SUBSTRING_INDEX(T_DLVORDHEAD.TDLVORD_DLVCD, '/', 1)"), '=', DB::raw('V3.TDLVORD_BASE'))
                    ->on('T_DLVORDHEAD.TDLVORD_BRANCH', '=', 'V3.TDLVORD_BASE_BRANCH');
            })
            ->join('T_DLVORDDETA', function ($join) {
                $join->on('T_DLVORDHEAD.TDLVORD_DLVCD', '=', 'T_DLVORDDETA.TDLVORDDETA_DLVCD')
                    ->on('T_DLVORDHEAD.TDLVORD_BRANCH', '=', 'T_DLVORDDETA.TDLVORDDETA_BRANCH')
                    ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"));
            })
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin('M_ITM_GRP', function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM');
            })
            ->leftJoinSub($ITRN, 'V2', function ($join) {
                $join->on('TDLVORD_DLVCD', '=', 'CITRN_DOCNO')
                    ->on('TDLVORD_BRANCH', '=', 'CITRN_BRANCH');
            })
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->whereIn('TDLVORD_TYPE', [1, 2, 3])
            ->whereNull('T_DLVORDDETA.deleted_at')
            // ->where(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"), '=', '')
            // ->where('MITM_ITMTYPE', '!=', '3')
            ->groupBy(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), 'TDLVORD_BRANCH')
            // ->whereNull('CITRN_DOCNO')
            ->orderBy(DB::raw('MAX(T_DLVORDHEAD.created_at)'), 'desc');

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $Data->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        $hasil = $Data->get()->map(function ($dlv) {

            $getDet = [];
            $dlv->dlvdet = $getDet;

            return $dlv;
        })->toArray();

        return [
            'data' => array_values(array_filter($hasil, function ($f) {
                if (isset($f['dlvdet'])) {
                    return $f;
                }
            })),
            'sql' => $Data->toSql()
        ];
    }

    /**
     * t_0b7f7dc4 -- one family (base number) can hold several child DOs
     * (SP-26-0897/7 and /8) that are still unconfirmed. unconfirmed() groups by
     * base, so the user cannot tell which DO they are confirming. This returns
     * the still-pending child DOs of one family so the SPA can ask which one
     * before the Item Check dialog. One row per DO: number, date, invoice, SO
     * and how many open lines it has.
     */
    function unconfirmedDocs($dlvcd)
    {
        $base = base64_decode($dlvcd);

        $rows = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                'TDLVORD_DLVCD',
                'TDLVORD_ISSUDT',
                'TDLVORD_INVCD',
                DB::raw('MIN(TDLVORDDETA_SLOCD) AS TDLVORD_SLOC'),
                DB::raw('COUNT(*) AS OPEN_LINES')
            )
            ->join('T_DLVORDDETA', function ($join) {
                $join->on('T_DLVORDHEAD.TDLVORD_DLVCD', '=', 'T_DLVORDDETA.TDLVORDDETA_DLVCD')
                    ->on('T_DLVORDHEAD.TDLVORD_BRANCH', '=', 'T_DLVORDDETA.TDLVORDDETA_BRANCH')
                    ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"));
            })
            ->where('T_DLVORDHEAD.TDLVORD_BRANCH', Auth::user()->branch)
            // same head types as unconfirmed(): service/POS never reach this
            // screen, so the picker must not offer them either.
            ->whereIn('TDLVORD_TYPE', [1, 2, 3])
            ->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), '=', $base)
            ->whereNull('T_DLVORDDETA.deleted_at')
            ->groupBy('TDLVORD_DLVCD', 'TDLVORD_ISSUDT', 'TDLVORD_INVCD')
            ->orderBy('TDLVORD_DLVCD')
            ->get();

        return ['data' => $rows];
    }

    function getDetailUnconfirm($dlvcd, Request $request)
    {
        // t_0b7f7dc4 -- ?exact=1 narrows the family to ONE child DO (the number
        // the user picked). Old callers pass no flag and keep the family scope.
        $exactDoc = $request->boolean('exact') ? base64_decode($dlvcd) : null;
        $getDet = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'T_DLVORDDETA.id',
            'T_DLVORDDETA.TDLVORDDETA_DLVCD',
            'T_DLVORDDETA.TDLVORDDETA_SLOCD',
            'T_DLVORDDETA.TDLVORDDETA_ITMCD',
            'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
            'T_DLVORDDETA.TDLVORDDETA_ITMQT',
            'T_DLVORDDETA.TDLVORDDETA_PRC',
            'MITM_ITMNM',
            'MITM_ITMNMREAL'
        )->groupBy(
                'T_DLVORDDETA.id',
                'T_DLVORDDETA.TDLVORDDETA_DLVCD',
                'T_DLVORDDETA.TDLVORDDETA_SLOCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
                'T_DLVORDDETA.TDLVORDDETA_ITMQT',
                'T_DLVORDDETA.TDLVORDDETA_PRC',
                'MITM_ITMNM',
                'MITM_ITMNMREAL'
            )
            ->join("M_ITM_GRP", function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM')
                    ->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->leftJoin(DB::raw("(SELECT SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) as TDLVORD_DLVCD, TDLVORD_BRANCH FROM T_DLVORDHEAD) as TDLVORDHEAD_ALIAS"), function ($join) {
                $join->on('T_DLVORDDETA.TDLVORDDETA_DLVCD', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_DLVCD')
                    ->on('T_DLVORDDETA.TDLVORDDETA_BRANCH', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_BRANCH');
            })
            ->where(function ($q) use ($dlvcd, $exactDoc) {
                if ($exactDoc !== null) {
                    // A child DO carries its own full number (SP-26-0897/7), so
                    // exact means the whole DLVCD, not the base.
                    $q->where('TDLVORDDETA_DLVCD', '=', $exactDoc);
                } else {
                    $q->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), '=', base64_decode($dlvcd));
                }
            })
            ->whereNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"))
            ->get();

        // t_2a1d7ec7 -- renewal lines only: propose the item code the parent SO
        // actually shipped for the same item NAME, so the user cannot pick a
        // wrong code. Only when the parent shipped exactly one code for that
        // name AND that code still has carried qty. Two codes = the user must
        // choose; guessing here would silently mis-bill a different unit.
        $base = base64_decode($dlvcd);
        $rows = $getDet->toArray();
        $carriedCache = [];
        foreach ($rows as &$row) {
            $row['DEFAULT_ITMCD_ACT'] = null;
            $row['LOCKED_ITMCD_ACT'] = false;

            $slocd = $row['TDLVORDDETA_SLOCD'] ?? null;
            if (!$this->isRenewalSlocd($slocd)) {
                continue;
            }

            if (!array_key_exists($slocd, $carriedCache)) {
                $carriedCache[$slocd] = $this->carriedQty($this->dedicatedConnection, $slocd, $base);
            }
            $carried = $carriedCache[$slocd];

            $parentSo = preg_replace('/-\d{3}$/', '', $slocd);
            $codes = DB::connection($this->dedicatedConnection)->table('T_DLVORDDETA')
                ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
                ->where('TDLVORDDETA_SLOCD', $parentSo)
                ->where('TDLVORDDETA_ITMCD', $row['TDLVORDDETA_ITMCD'])
                ->whereRaw("NULLIF(TDLVORDDETA_ITMCD_ACT, '') IS NOT NULL")
                ->distinct()
                ->pluck('TDLVORDDETA_ITMCD_ACT');

            if ($codes->count() !== 1) {
                continue;
            }
            $code = $codes->first();

            // Always propose the code the parent SO shipped - even after the
            // stock came back - so the field is never blank. It is only LOCKED
            // while that code still has carried qty (not yet returned).
            $row['DEFAULT_ITMCD_ACT'] = $code;
            $row['LOCKED_ITMCD_ACT'] = array_key_exists($code, $carried) && $carried[$code] > 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * t_e50f23bf -- a renewal SO is the original SO number plus a -NNN suffix,
     * minted by ReceiveOrderController::saveAPI() line 324. Any other shape is a
     * first-period SO and must keep the plain-DO path untouched.
     */
    private function isRenewalSlocd(?string $slocd): bool
    {
        return (bool) preg_match('/-\d{3}$/', (string) $slocd);
    }

    /**
     * Resolve the child DO number a renewal should be filed under, plus the DO
     * it extends. <base> is the base number of the ORIGINAL delivery (the one
     * the parent SO's goods actually left on) with any /n suffix stripped, and
     * <n> is MAX(existing suffix)+1 so a renewal never overloads a sibling.
     *
     * The original delivery is found through the parent SO number, not through
     * the renewal SO, because the renewal SO has no DO of its own yet: its lines
     * reference the parent by TDLVORDDETA_SLOCD. Returns null when there is no
     * original delivery to extend (goods never went out), so the caller falls
     * back to the ordinary plain-DO path.
     */
    private function renewalChildDoc(string $connection, string $slocd): ?array
    {
        // The ORIGINAL delivery was raised for the parent SO, so its lines carry
        // the parent SO number (without the -NNN the renewal added).
        $parentSo = preg_replace('/-\d{3}$/', '', $slocd);

        $origin = T_DLVORDHEAD::on($connection)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->where('TDLVORD_TYPE', 1)
            ->whereExists(function ($q) use ($parentSo) {
                $q->select(DB::raw(1))
                    ->from('T_DLVORDDETA')
                    ->whereColumn('TDLVORDDETA_DLVCD', 'TDLVORD_DLVCD')
                    ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
                    ->where('TDLVORDDETA_SLOCD', '=', $parentSo)
                    ->whereNotNull(DB::raw("NULLIF(TDLVORDDETA_ITMCD_ACT, '')"));
            })
            ->orderBy('TDLVORD_DLVCD')
            ->first();

        // Fall back to "any DO raised for the parent SO" when the lines were
        // never confirmed (TDLVORDDETA_ITMCD_ACT empty): no double-out risk there
        // either, and the child still needs a base to hang from.
        $origin ??= T_DLVORDHEAD::on($connection)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->where('TDLVORD_TYPE', 1)
            ->whereExists(function ($q) use ($parentSo) {
                $q->select(DB::raw(1))
                    ->from('T_DLVORDDETA')
                    ->whereColumn('TDLVORDDETA_DLVCD', 'TDLVORD_DLVCD')
                    ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
                    ->where('TDLVORDDETA_SLOCD', '=', $parentSo);
            })
            ->orderBy('TDLVORD_DLVCD')
            ->first();

        if (!$origin) {
            return null;
        }

        // Strip an existing /n suffix first: SP-26-0897/3 extends SP-26-0897.
        $base = explode('/', $origin->TDLVORD_DLVCD)[0];

        $maxSuffix = 0;
        $siblings = T_DLVORDHEAD::on($connection)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->where('TDLVORD_DLVCD', 'like', $base . '/%')
            ->pluck('TDLVORD_DLVCD');
        foreach ($siblings as $sibling) {
            $parts = explode('/', $sibling);
            $maxSuffix = max($maxSuffix, (int) end($parts));
        }

        // Renewal lines are copies of stock already handed over, so the child is
        // always a split doc -- that is the flag the print and list paths already
        // use to collapse a child back to its base number.
        return [
            'doc' => $base . '/' . ($maxSuffix + 1),
            'base' => $base,
            // The base delivery's customer: the only one a renewal may bill.
            'cus' => (string) $origin->TDLVORD_CUSCD,
        ];
    }

    /**
     * t_e50f23bf -- the renewal SO, and the DO the confirmed lines actually sit
     * on, resolved from the detail ids the client posted.
     *
     * Deliberately NOT resolved from the header number: confirmOutgoing() looks
     * its header up through
     *   CASE WHEN TYPE IN (4,5) THEN DLVCD ELSE substring_index(DLVCD,'/',1) END
     * so for a split family that lookup matches EVERY child and returns an
     * arbitrary one (SP-25-0011/1 when the confirmation is for .../7). That
     * sibling's lines point at the PARENT SO, which reads as "not a renewal" and
     * silently empties the carried budget -- the double-deduct this feature
     * exists to prevent. The posted detail rows carry the SO the confirmation is
     * really for, so read it there.
     */
    private function renewalLinesOf(string $connection, $lines): array
    {
        $ids = [];
        foreach ((array) $lines as $line) {
            if (isset($line['id']) && is_numeric($line['id'])) {
                $ids[] = (int) $line['id'];
            }
        }

        if (empty($ids)) {
            return ['slocd' => '', 'doc' => ''];
        }

        $rows = T_DLVORDDETA::on($connection)
            ->whereIn('id', $ids)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->get(['TDLVORDDETA_SLOCD', 'TDLVORDDETA_DLVCD']);

        $doc = (string) ($rows->first()->TDLVORDDETA_DLVCD ?? '');
        foreach ($rows as $row) {
            if ($this->isRenewalSlocd($row->TDLVORDDETA_SLOCD)) {
                return ['slocd' => (string) $row->TDLVORDDETA_SLOCD, 'doc' => (string) $row->TDLVORDDETA_DLVCD];
            }
        }

        return ['slocd' => '', 'doc' => $doc];
    }

    /**
     * t_e50f23bf -- per item, the qty that is already physically out and may be
     * re-billed without moving stock.
     *
     * $dlvcd is the BASE number of the DO family (the family root), not the child
     * being confirmed: confirmOutgoing() resolves its head through
     * substring_index(TDLVORD_DLVCD,'/'), so what it hands over is always the base.
     * Passing a child here is a bug, not a variant.
     *
     * Populations are split by the SO on the line, never by the DO number: in this
     * database a split family has no bare base head row -- every family root exists
     * only as /1../n children -- so filtering the origin by "doc is not a child"
     * drops the very lines that make up the budget.
     *   budget          = SUM(qty) for TDLVORDDETA_SLOCD = <parentSo>, on a base doc
     *                     or on a child alike (ACT filled = goods really went out)
     *   already re-billed = SUM(qty) on the same family whose SLOCD is itself a
     *                     renewal SO, excluding this renewal's own lines
     *   carried         = budget - re-billed, floored at 0.
     * Excluding this renewal by SO (not by doc number) is what keeps the child
     * being confirmed from subtracting itself and landing back at zero.
     */
    private function carriedQty(string $connection, string $renewalSlocd, string $dlvcd): array
    {
        $parentSo = preg_replace('/-\d{3}$/', '', $renewalSlocd);
        $base = explode('/', (string) $dlvcd)[0];

        $origin = DB::connection($connection)->table('T_DLVORDDETA as d')
            ->join('T_DLVORDHEAD as h', function ($j) {
                $j->on('d.TDLVORDDETA_DLVCD', '=', 'h.TDLVORD_DLVCD')
                    ->on('d.TDLVORDDETA_BRANCH', '=', 'h.TDLVORD_BRANCH');
            })
            ->where('d.TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->where('h.TDLVORD_TYPE', 1)
            ->where('d.TDLVORDDETA_SLOCD', $parentSo)
            // A line whose stock already came back sits in the warehouse again,
            // so it is no longer "budget already shipped to the customer": the
            // renewal must bill it as a fresh movement and the item code must
            // stay pickable. Excluding it here is what makes Return open the
            // Outgoing Confirmation lock, since DEFAULT_ITMCD_ACT is only set
            // for codes that still carry qty.
            ->whereNull('d.returned_at')
            ->whereRaw("NULLIF(d.TDLVORDDETA_ITMCD_ACT, '') IS NOT NULL")
            // pluck() does NOT add a SELECT: with groupBy in place the builder
            // still emits `select *`, so pluck(DB::raw('SUM(...)')) reads a
            // column that was never selected and throws on the first row.
            // Select the aggregate explicitly, then pluck the alias.
            ->selectRaw('d.TDLVORDDETA_ITMCD_ACT as itm, SUM(d.TDLVORDDETA_ITMQT) as qty')
            ->groupBy('d.TDLVORDDETA_ITMCD_ACT')
            ->pluck('qty', 'itm');

        $carried = [];
        foreach ($origin as $itm => $qty) {
            $carried[$itm] = (float) $qty;
        }

        // Subtract what the sibling renewal children already re-billed, so two
        // renewals of the same period cannot both skip stock for the same unit.
        $rebilled = DB::connection($connection)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->where(function ($q) use ($base) {
                $q->where('TDLVORDDETA_DLVCD', $base)
                    ->orWhere('TDLVORDDETA_DLVCD', 'like', $base . '/%');
            })
            ->whereRaw("TDLVORDDETA_SLOCD REGEXP ?", ['-[0-9]{3}$'])
            ->where('TDLVORDDETA_SLOCD', '!=', $renewalSlocd)
            ->whereRaw("NULLIF(TDLVORDDETA_ITMCD_ACT, '') IS NOT NULL")
            ->selectRaw('TDLVORDDETA_ITMCD_ACT as itm, SUM(TDLVORDDETA_ITMQT) as qty')
            ->groupBy('TDLVORDDETA_ITMCD_ACT')
            ->pluck('qty', 'itm');

        foreach ($rebilled as $itm => $qty) {
            if (isset($carried[$itm])) {
                $carried[$itm] = max(0.0, $carried[$itm] - (float) $qty);
            }
        }

        return $carried;
    }

    function confirmOutgoing(Request $request)
    {
        ini_set('max_execution_time', 300);
        if (count($request->data) > 0) {
            // t_0b7f7dc4 -- `id` may now be a child DO (SP-26-0897/7) so the
            // confirmation lands on the chosen document. Resolve the exact head
            // first and fall back to the family lookup the old base-number
            // callers rely on. $dlvBase is the family key for everything below
            // that is still family-scoped (kwitansi guard, repeat detection).
            $getInv = T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where('TDLVORD_DLVCD', $request->id)
                ->first();

            $dlvBase = explode('/', (string) $request->id)[0];

            $getInv ??= T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVORD_DLVCD
                    ELSE substring_index(TDLVORD_DLVCD, '/', 1)
                END"), $dlvBase)
                ->first();

            $dlvType = (int) ($getInv->TDLVORD_TYPE ?? 1);
            $confirmEvent = match ($dlvType) {
                4 => 'EVENT_LIST_SERVICE_CONF',
                2 => 'EVENT_LIST_OUT_FO_CONF',
                3 => 'EVENT_LIST_OUT_RTN_CONF',
                default => 'EVENT_LIST_OUT_SO_CONF',
            };
            $bookingEvent = match ($dlvType) {
                1 => 'EVENT_LIST_OUT_SO',
                2 => 'EVENT_LIST_OUT_FO',
                3 => 'EVENT_LIST_OUT_RTN',
                default => null,
            };

            // Guard: every line that goes out must carry its actual unit (or, for
            // service/POS, its item code -- those flows fill it at creation).
            // The SPA already blocks an empty unit; this closes the same door for
            // direct POSTs to delivery/confirm, before anything is written.
            $emptyUnit = [];
            foreach ($request->data as $rUnit) {
                if (empty($rUnit['TDLVORDDETA_ITMCD_ACT'])) {
                    $label = $rUnit['MITM_ITMNMREAL'] ?? ($rUnit['TDLVORDDETA_ITMCD'] ?? 'item');
                    $emptyUnit[] = $label;
                }
            }
            if (!empty($emptyUnit)) {
                return response()->json([[
                    'Unit / item code belum diisi untuk: ' . implode(', ', array_unique($emptyUnit))
                ]], 406);
            }
            // Resolved here so validation reads the very location the stock rows
            // below are written to, instead of a hardcoded one.
            $outLeg = $this->whFor($confirmEvent, self::FLAG_OUT, $this->dedicatedConnection, Auth::user()->branch);
            $outLoc = $outLeg['MGECD_VALUE'] ?? 'WH1';
            $outForm = $outLeg['MGECD_DESC'] ?? 'OUT-SHP';

            // Availability is checked per item (per barcode when one is chosen)
            // against $outLoc only, and before anything is written. sum() is 0 for
            // an item with no rows, so a zero or negative balance is compared like
            // any other - no HAVING that would drop the row and hide the shortage.
            // Quantities of repeated items are summed first, so two lines of the
            // same item cannot each pass on the same stock.
            // t_e50f23bf -- a renewal child re-bills goods that are ALREADY out.
            // Those lines must not deduct C_ITRN again and must not be blocked by
            // the WH1 check, while lines the user added on the same DO are real
            // physical movements and must be deducted and checked normally. The
            // split is resolved per line, at confirm time, from the data already
            // on the document -- no schema change:
            //   available[item] = qty confirmed out on the original DO family
            //                   - qty already re-billed on sibling children
            // and each line consumes that budget in order; whatever a line cannot
            // cover is a new movement. Resolving per line (not per document) is
            // what stops an added item from leaving the warehouse untracked.
            $renewalLine = $this->renewalLinesOf($this->dedicatedConnection, $request->data);
            $renewalSlocd = $renewalLine['slocd'];
            $carried = [];
            if (!empty($renewalSlocd)) {
                // carriedQty() wants the family ROOT (see its docblock). Take it
                // from the doc the confirmed lines sit on, not from $getInv --
                // that lookup resolves a split family to an arbitrary child.
                $carried = $this->carriedQty(
                    $this->dedicatedConnection,
                    $renewalSlocd,
                    explode('/', (string) $renewalLine['doc'])[0]
                );
            }

            $need = [];
            $carriedByLine = [];
            foreach ($request->data as $idxCheck => $rCheck) {
                if (empty($rCheck['TDLVORDDETA_ITMCD_ACT'])) {
                    continue;
                }

                $qty = (float) $rCheck['TDLVORDDETA_ITMQT'];
                $itm = $rCheck['TDLVORDDETA_ITMCD_ACT'];
                $skipTotal = 0;

                // Consume the already-out budget for this item first; only the
                // uncovered remainder is a new physical movement.
                if (!empty($carried[$itm])) {
                    $skip = min($carried[$itm], $qty);
                    $carried[$itm] -= $skip;
                    $qty -= $skip;
                    $skipTotal += $skip;
                }

                $carriedByLine[$idxCheck] = $skipTotal;

                if ($qty <= 0) {
                    continue;
                }

                $key = $itm . '|' . ($rCheck['BC'] ?? '');
                $need[$key] = ($need[$key] ?? 0) + $qty;
            }

            $hasilKurang = [];
            foreach ($need as $key => $qty) {
                [$itmcd, $bc] = explode('|', $key, 2);

                $stock = C_ITRN::on($this->dedicatedConnection)
                    ->where('CITRN_BRANCH', Auth::user()->branch)
                    ->where('CITRN_LOCCD', $outLoc)
                    ->where('CITRN_ITMCD', $itmcd);
                if (!empty($bc)) {
                    $stock->where('id_reff', $bc);
                }
                $stock = (float) $stock->sum('CITRN_ITMQT');

                if ($stock < $qty) {
                    $hasilKurang[] = 'Stock ' . $outLoc . ' for item ' . $itmcd
                        . (!empty($bc) ? ' barcode ' . $bc : '')
                        . ' is ' . $stock . ', required ' . $qty . '. Confirmation cancelled.';
                }
            }

            if (count($hasilKurang) > 0) {
                return response()->json([$hasilKurang], 406);
            }

            // t_9c974804 -- a repeat confirm must not re-mint the kwitansi number.
            // getGencodeData('autoinv', ..., true) increments AND SAVES the counter
            // as a side effect, so a re-confirm burns a number even if the result is
            // discarded: the call itself has to be skipped, not just its output.
            // The family is keyed exactly like the UPDATE further down, so the guard
            // and the write look at the same rows.
            $familyRecNo = T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), $dlvBase)
                ->whereNotNull('TDLVORD_REC_NO')
                ->where('TDLVORD_REC_NO', '!=', '')
                ->value('TDLVORD_REC_NO');

            // Partial confirmation of an already-numbered family is a real flow
            // (the unconfirmed list only returns lines with an empty ITMCD_ACT),
            // so it keeps the existing number. Only a family with nothing left to
            // confirm is a pure repeat and is rejected here -- before the ACC post
            // below, so a repeat cannot post the invoice a second time either.
            if (!empty($familyRecNo)) {
                $stillOpen = T_DLVORDDETA::on($this->dedicatedConnection)
                    ->whereIn('TDLVORDDETA_DLVCD', function ($q) use ($dlvBase) {
                        $q->select('TDLVORD_DLVCD')
                            ->from('T_DLVORDHEAD')
                            ->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), $dlvBase);
                    })
                    ->where(function ($q) {
                        $q->whereNull('TDLVORDDETA_ITMCD_ACT')
                            ->orWhere('TDLVORDDETA_ITMCD_ACT', '');
                    })
                    ->exists();

                if (!$stillOpen) {
                    return response()->json([[
                        'Delivery order ' . $request->id . ' is already confirmed (kwitansi '
                            . $familyRecNo . '). Nothing left to confirm.'
                    ]], 409);
                }
            }

            // Kwitansi belongs to the INVOICE of the head being confirmed, not to
            // the DO family: a renewal child carries its own TDLVORD_INVCD and must
            // mint its own number. The head is resolved from the line being
            // confirmed (TDLVORDDETA_DLVCD) -- keying on the family base
            // (SUBSTRING_INDEX) always returned the first child's invoice, so head
            // /2 reused head /1's number. Only heads sharing that INVCD (split SJ)
            // reuse one number.
            $lineDlvcd = collect($request->data)
                ->pluck('TDLVORDDETA_DLVCD')
                ->filter()
                ->first();

            $invCd = $lineDlvcd ? T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where('TDLVORD_DLVCD', $lineDlvcd)
                ->whereNotNull('TDLVORD_INVCD')
                ->where('TDLVORD_INVCD', '!=', '')
                ->value('TDLVORD_INVCD') : null;

            $invRecNo = $invCd ? T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where('TDLVORD_INVCD', $invCd)
                ->whereNotNull('TDLVORD_REC_NO')
                ->where('TDLVORD_REC_NO', '!=', '')
                ->value('TDLVORD_REC_NO') : null;


            // return env('ACC_URL');

            // Start Interface ACC
            $getTotalAmnt = 0;
            foreach ($request->data as $rAcc) {
                $getTotalAmnt += $rAcc['TDLVORDDETA_ITMQT'] * $rAcc['TDLVORDDETA_PRC'];
            }

            $cekInvoiceAcc = $this->getGencode(
                base64_encode('DEF_CUST_INVOICE'),
                '',
                $_COOKIE['CGID']
            );

            // return env('ACC_URL');

            if (count($cekInvoiceAcc) > 0) {
                $hasilAPI = $this->sendACC(
                    $this->dedicatedConnection,
                    date('Y-m-d'),
                    $request->id,
                    count($cekInvoiceAcc) > 0 ? $cekInvoiceAcc[0]['MGECD_VALUE'] : '',
                    'Inv : ' . $getInv->TDLVORD_DLVCD,
                    $getTotalAmnt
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

            // End Interface ACC

            // t_9c974804 -- keep the number the family already carries. Calling
            // getGencodeData() here would advance the stored counter even when its
            // result is thrown away, so it is only reached for a family that has no
            // number yet. $cek is the legacy "latest exhausted number" lookup and is
            // unused; left in place, allocation is via GEN_REF_autoinv.
            $cek = T_DLVORDHEAD::on($this->dedicatedConnection)
                ->orderBy('updated_at', 'desc')
                ->whereNotNull('TDLVORD_REC_NO')
                ->where('TDLVORD_REC_NO', '!=', '')
                ->first();

            if (empty($invRecNo)) {
                $IDKwitansi = $this->getGencodeData('autoinv', $this->dedicatedConnection, true)->getData(true)['data'] ?? null;
            } else {
                $IDKwitansi = $invRecNo;
            }

            // Write the number to this invoice's heads only; a family without INVCD
            // (legacy rows) keeps the old family-wide write.
            $recNoQuery = T_DLVORDHEAD::on($this->dedicatedConnection);
            if ($invCd) {
                $recNoQuery->where('TDLVORD_INVCD', $invCd);
            } else {
                $recNoQuery->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), $dlvBase);
            }
            $recNoQuery->update([
                'TDLVORD_REC_NO' => $IDKwitansi
            ]);

            $getTotalAmnt = 0;
            foreach ($request->data as $idxR => $r) {
                $dataDeta = T_DLVORDDETA::on($this->dedicatedConnection)
                    ->where('id', $r['id'])
                    ->update([
                        'TDLVORDDETA_ITMCD_ACT' => $r['TDLVORDDETA_ITMCD_ACT']
                    ]);

                // t_e50f23bf -- only the qty this line could NOT cover from the
                // already-out budget leaves the warehouse. The budget is consumed
                // BEFORE booking, because runRoute() below with $mimic is what
                // writes the OUT-SHP row: gating only the C_ITRN call further
                // down left a fully-covered line deducting stock anyway.
                $moveQty = (float) $r['TDLVORDDETA_ITMQT'] - (float) ($carriedByLine[$idxR] ?? 0);
                if ($moveQty <= 0) {
                    $getTotalAmnt += $r['TDLVORDDETA_ITMQT'] * $r['TDLVORDDETA_PRC'];
                    continue;
                }

                if (!empty($bookingEvent) && !empty($r['TDLVORDDETA_ITMCD_ACT'])) {
                    $res = $this->runRoute($bookingEvent, [
                        'DOC' => $r['TDLVORDDETA_DLVCD'],
                        'ITMCD' => $r['TDLVORDDETA_ITMCD_ACT'],
                        'QTY' => $moveQty,
                    ], $this->dedicatedConnection, Auth::user()->branch, true);

                    if (is_array($res) && isset($res['status']) && $res['status'] === false) {
                        return response()->json([[$res['error'] ?? 'Booking failed']], 406);
                    }
                }

                C_ITRN::on($this->dedicatedConnection)->updateorcreate([
                    'CITRN_BRANCH' => Auth::user()->branch,
                    'CITRN_LOCCD' => $outLoc,
                    'CITRN_DOCNO' => $r['TDLVORDDETA_DLVCD'],
                    'CITRN_FORM' => $outForm,
                    'CITRN_ITMCD' => $r['TDLVORDDETA_ITMCD_ACT'],
                ], [
                    'CITRN_BRANCH' => Auth::user()->branch,
                    'CITRN_LOCCD' => $outLoc,
                    'CITRN_DOCNO' => $r['TDLVORDDETA_DLVCD'],
                    'CITRN_ISSUDT' => date('Y-m-d'),
                    'CITRN_FORM' => $outForm,
                    'CITRN_ITMCD' => $r['TDLVORDDETA_ITMCD_ACT'],
                    'CITRN_ITMQT' => $moveQty * -1,
                    'CITRN_PRCPER' => 0,
                    'CITRN_PRCAMT' => 0,
                    'created_by' => Auth::user()->nick_name,
                ]);

                $getTotalAmnt += $r['TDLVORDDETA_ITMQT'] * $r['TDLVORDDETA_PRC'];
            }
        } else {
            return response()->json([['Data cannot empty !!']], 406);
        }

        if (count($request->acc) > 0) {
            foreach ($request->acc as $key => $valueAcc) {
                $this->saveAccessory(
                    new Request([
                        'TDLVACCESSORY_DLVCD' => $request->id,
                        'TDLVACCESSORY_ITMCD' => $valueAcc['TDLVACCESSORY_ITMCD'],
                        'TDLVACCESSORY_ITMQT' => $valueAcc['TDLVACCESSORY_ITMQT'],
                    ])
                );
            }
        }

        return ['msg' => 'Confirmed !'];
    }

    function saveAccessory(Request $request)
    {
        # data quotation detail item
        $validator = Validator::make($request->all(), [
            'TDLVACCESSORY_DLVCD' => 'required',
            'TDLVACCESSORY_ITMCD' => 'required',
            'TDLVACCESSORY_ITMQT' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        T_DLVACCESSORY::on($this->dedicatedConnection)->create([
            'TDLVACCESSORY_DLVCD' => $request->TDLVACCESSORY_DLVCD,
            'TDLVACCESSORY_ITMCD' => $request->TDLVACCESSORY_ITMCD,
            'TDLVACCESSORY_ITMQT' => $request->TDLVACCESSORY_ITMQT,
            'created_by' => Auth::user()->nick_name,
            'TDLVACCESSORY_BRANCH' => Auth::user()->branch
        ]);

        $dlvHead = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVORD_DLVCD
                    ELSE substring_index(TDLVORD_DLVCD, '/', 1)
                END"), $request->TDLVACCESSORY_DLVCD)
            ->first();
        $accDlvType = (int) ($dlvHead->TDLVORD_TYPE ?? 1);
        $accConfirmEvent = match ($accDlvType) {
            4 => 'EVENT_LIST_SERVICE_CONF',
            2 => 'EVENT_LIST_OUT_FO_CONF',
            3 => 'EVENT_LIST_OUT_RTN_CONF',
            default => 'EVENT_LIST_OUT_SO_CONF',
        };
        $outLeg = $this->whFor($accConfirmEvent, self::FLAG_OUT, $this->dedicatedConnection, Auth::user()->branch);
        $outLoc = $outLeg['MGECD_VALUE'] ?? 'WH1';
        $outForm = $outLeg['MGECD_DESC'] ?? 'OUT-SHP';

        C_ITRN::on($this->dedicatedConnection)->updateorcreate([
            'CITRN_BRANCH' => Auth::user()->branch,
            'CITRN_LOCCD' => $outLoc,
            'CITRN_DOCNO' => $request->TDLVACCESSORY_DLVCD,
            'CITRN_FORM' => $outForm,
            'CITRN_ITMCD' => $request->TDLVACCESSORY_ITMCD,
        ], [
            'CITRN_BRANCH' => Auth::user()->branch,
            'CITRN_LOCCD' => $outLoc,
            'CITRN_DOCNO' => $request->TDLVACCESSORY_DLVCD,
            'CITRN_ISSUDT' => date('Y-m-d'),
            'CITRN_FORM' => $outForm,
            'CITRN_ITMCD' => $request->TDLVACCESSORY_ITMCD,
            'CITRN_ITMQT' => $request->TDLVACCESSORY_ITMQT * -1,
            'CITRN_PRCPER' => 0,
            'CITRN_PRCAMT' => 0,
            'created_by' => Auth::user()->nick_name,
        ]);
        return [
            'message' => 'OK.'
        ];
    }

    function loadAccessoryById(Request $request)
    {
        $data = T_DLVACCESSORY::on($this->dedicatedConnection)
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVACCESSORY_ITMCD', '=', 'MITM_ITMCD')->on('TDLVACCESSORY_BRANCH', '=', 'MITM_BRANCH');
            })
            ->select('id', 'MITM_ITMCD', 'TDLVACCESSORY_ITMQT', 'MITM_ITMNM')
            ->where('TDLVACCESSORY_DLVCD', base64_decode($request->id))
            ->where('TDLVACCESSORY_BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->get();
        return ['data' => $data];
    }

    function deleteAccessoryById(Request $request)
    {
        $affectedRow = T_DLVACCESSORY::on($this->dedicatedConnection)->where('id', $request->id)
            ->update([
                'deleted_at' => date('Y-m-d H:i:s'),
                'deleted_by' => Auth::user()->nick_name
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'could not be deleted', 'affectedRow' => $affectedRow];
    }

    function updateAccessoryById(Request $request)
    {
        $affectedRow = T_DLVACCESSORY::on($this->dedicatedConnection)->where('id', $request->id)
            ->update([
                'TDLVACCESSORY_ITMCD' => $request->TDLVACCESSORY_ITMCD,
                'TDLVACCESSORY_ITMQT' => $request->TDLVACCESSORY_ITMQT,
                'updated_by' => Auth::user()->nick_name
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'could not be deleted', 'affectedRow' => $affectedRow];
    }

    function unreturnedItem()
    {
        $data = C_ITRN::on($this->dedicatedConnection)
            ->leftJoin('T_DLVORDDETA', function ($join) {
                $join->on('CITRN_DOCNO', '=', 'TDLVORDDETA_DLVCD')
                    ->on('CITRN_ITMCD', '=', 'TDLVORDDETA_ITMCD_ACT')
                    ->on('CITRN_BRANCH', '=', 'TDLVORDDETA_BRANCH');
            })->leftJoin('T_SLODETA', function ($join) {
                $join->on('TDLVORDDETA_SLOCD', '=', 'TSLODETA_SLOCD')
                    ->on('TDLVORDDETA_ITMCD', '=', 'TSLODETA_ITMCD')
                    ->on('TDLVORDDETA_BRANCH', '=', 'TSLODETA_BRANCH');
            })->leftJoin('T_SLOHEAD', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TSLO_SLOCD')
                    ->on('TSLODETA_BRANCH', '=', 'TSLO_BRANCH');
            })->leftJoin('T_QUOHEAD', function ($join) {
                $join->on('TSLO_QUOCD', '=', 'TQUO_QUOCD')
                    ->on('TSLO_BRANCH', '=', 'TQUO_BRANCH');
            })->where('TQUO_TYPE', '1')
            ->whereNull('returned_at')
            ->get();
        return ['data' => $data];
    }

    /**
     * Print Form Return (outgoing Return, TDLVORD_TYPE = 3) PDF for one document.
     *
     * Sources: T_DLVORDHEAD (document, keyed by No. DO Return TDLVORD_DLVCD),
     * T_DLVORDDETA (items), M_ITM (item name/UOM; TDLVORDDETA_ITMCD holds the
     * item NAME, the real code sits in TDLVORDDETA_ITMCD_ACT), M_SUP via
     * TDLVORD_CUSCD (return docs store the supplier code in the party column).
     * No T_RCV_* table is read: the outgoing Return document is self-contained.
     */
    /**
     * Options for the Print Form Return autocomplete: outgoing Return documents
     * (TDLVORD_TYPE = 3) of the user's branch, optionally narrowed by q on the
     * document number or the supplier name.
     */
    function formReturnOptions(Request $request)
    {
        $q = trim((string) $request->q);

        $query = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                'TDLVORD_DLVCD',
                'TDLVORD_ISSUDT',
                'TDLVORD_CUSCD',
                'MSUP_SUPNM'
            )
            ->leftJoin('M_SUP', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MSUP_SUPCD')
                    ->on('TDLVORD_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->where('TDLVORD_TYPE', 3);

        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('TDLVORD_DLVCD', 'like', "%{$q}%")
                    ->orWhere('MSUP_SUPNM', 'like', "%{$q}%");
            });
        }

        $rows = $query->orderBy('TDLVORD_ISSUDT', 'desc')
            ->limit(50)
            ->get();

        return ['data' => $rows->map(fn ($r) => [
            'value' => $r->TDLVORD_DLVCD,
            'label' => $r->TDLVORD_DLVCD,
            'date' => $r->TDLVORD_ISSUDT,
            'supplier' => $r->MSUP_SUPNM,
        ])->values()];
    }

    function formReturnForm()
    {
        return view('tribinapp_layouts', ['routeApp' => 'formReturn']);
    }

    function formReturn($doc)
    {
        $header = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', $doc)
            ->where('TDLVORD_TYPE', 3)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->first();

        if (!$header) {
            abort(404, 'Return document not found');
        }

        $supplier = M_SUP::on($this->dedicatedConnection)
            ->where('MSUP_SUPCD', $header->TDLVORD_CUSCD)
            ->where('MSUP_BRANCH', $header->TDLVORD_BRANCH)
            ->first();

        $items = T_DLVORDDETA::on($this->dedicatedConnection)
            ->select(
                'TDLVORDDETA_ITMCD_ACT',
                'TDLVORDDETA_ITMCD',
                'MITM_ITMNM',
                'MITM_STKUOM',
                'TDLVORDDETA_ITMQT',
                'TDLVORDDETA_PRC',
                'T_DLVORDDETA.created_by'
            )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'MITM_ITMCD')
                    ->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->where('TDLVORDDETA_DLVCD', $doc)
            ->where('TDLVORDDETA_BRANCH', $header->TDLVORD_BRANCH)
            ->whereNull('T_DLVORDDETA.deleted_at')
            ->orderBy('T_DLVORDDETA.id')
            ->get();

        $barcode = DNS1D::getBarcodePNG($header->TDLVORD_DLVCD, 'C39+', 1, 40);

        // Signature names come from the Return Supp. Form Approval block in
        // Company > Company Profile (M_GENCODE APPROVAL_SETUP_RETURN_SUPP_FORM) -
        // same mechanism the old Debit Order used for Receipt Approval.
        // isOwnApproval resolves to whoever created the document; a username
        // entry or the supplier is the receiver. No setup row = both lines blank.
        $returnApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('return_supp_form'),
            Crypt::encryptString($this->dedicatedConnection)
        );

        $signPembuat = '';
        $signPenerima = '';
        $signRemarks = '';
        foreach (json_decode($returnApproval['MGECD_DESC'] ?? '[]', true) ?: [] as $entry) {
            if (!empty($entry['isEmptyApproval'])) {
                continue; // deliberately unsigned
            }

            if (!empty($entry['isOwnApproval'])) {
                if ($signPembuat === '') {
                    $creatorNick = optional($items->first())->created_by ?: $header->updated_by;
                    $signPembuat = optional(User::where('nick_name', $creatorNick)->first())->name
                        ?: ($creatorNick ?? '');
                }
                continue;
            }

            $approverName = null;
            if (!empty($entry['isSupplierOrCustApproval'])) {
                $approverName = $supplier->MSUP_SUPNM ?? '';
            } elseif (!empty($entry['username'])) {
                $approverName = optional(User::where('id', $entry['username'])->first())->name;
            }

            if (!empty($approverName) && $signPenerima === '') {
                $signPenerima = $approverName;
                $signRemarks = $entry['remarks'] ?? '';
            }
        }

        $pdf = Pdf::loadView('pdf.formReturn', [
            'header' => $header,
            'items' => $items,
            'barcode' => $barcode,
            'partyLabel' => 'Supplier',
            'vendorName' => $supplier->MSUP_SUPNM ?? '',
            'vendorAddress' => array_values(array_filter(
                preg_split('/\r?\n/', (string) ($supplier->MSUP_ADDR1 ?? '')) ?: []
            )),
            'vendorTel' => $supplier->MSUP_TELNO ?? '',
            'vendorFax' => $supplier->MSUP_FAXNO ?? '',
            'purchaseRep' => optional($items->first())->created_by ?: '',
            'signPembuat' => $signPembuat,
            'signPenerima' => $signPenerima,
            'signRemarks' => $signRemarks,
            'scheduleDate' => $header->TDLVORD_ISSUDT,
            'page' => '1',
            'printedAt' => date('d-m-Y H:i'),
            'fillerRows' => 0,
        ])->setPaper('a4');

        $pdf->render();
        $pageCount = $pdf->getDomPDF()->getCanvas()->get_page_count();

        return $pdf->download('form-return-' . preg_replace('/[^A-Za-z0-9]+/', '-', $header->TDLVORD_DLVCD) . '.pdf')
            ->header('X-PDF-Pages', (string) $pageCount);
    }

}
