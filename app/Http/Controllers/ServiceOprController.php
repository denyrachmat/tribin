<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

use App\Models\T_SRV_HEAD;
use App\Models\T_SRV_DET;
use App\Models\T_SRV_FIXDET;
use App\Models\T_LOC_REQ;
use App\Models\C_ITRN;
use App\Models\M_GENCODE;

use App\Traits\LocationTraits;
use App\Traits\gencodeTraits;

class ServiceOprController extends Controller
{
    use LocationTraits, gencodeTraits;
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
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('tribinapp_layouts', ['routeApp' => 'servicesOrderList']);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $checkOnlyWithFix = array_filter($request->data, function ($f) {
            return isset($f['listFixDet']);
        });

        $hasil = [];
        foreach ($checkOnlyWithFix as $key => $value) {
            T_SRV_DET::on($this->dedicatedConnection)->where('id', $value['id'])->update([
                'TSRVD_FLGSTS' => $value['TSRVD_FLGSTS'],
                'TSRVD_REMARK' => $value['TSRVD_REMARK'],
                'TSRVD_LOC' => $value['TSRVD_LOC']
            ]);

            if ($value['opr'] && count($value['opr']) > 0) {
                foreach ($value['opr'] as $keyOpr => $valueOpr) {
                    $this->saveGencode(new Request([
                        'data' => [
                            [
                                'MGECD_CODE' => "SRV_OPR_TYPE_{$this->dedicatedConnection}_{$value['id']}",
                                'MGECD_VALUE' => $valueOpr['OPRTYPE'],
                                'MGECD_DESC' => $valueOpr['OPRNAME'],
                                'MGECD_ACTIVE' => 1
                            ]
                        ]
                    ]));
                }
            }

            if ($value['type'] && count($value['type']) > 0) {
                foreach ($value['type'] as $keyType => $valueType) {
                    $this->saveGencode(new Request([
                        'data' => [
                            [
                                'MGECD_CODE' => "SRV_TYPE_{$this->dedicatedConnection}_{$value['id']}",
                                'MGECD_VALUE' => $valueType['OPRNAME'],
                                'MGECD_DESC' => '-',
                                'MGECD_ACTIVE' => 1
                            ]
                        ]
                    ]));
                }
            }

            foreach ($value['listFixDet'] as $key => $valueDet) {
                $hasil[] = T_SRV_FIXDET::on($this->dedicatedConnection)->updateOrCreate([
                    'TSRVD_ID' => $value['id'],
                    'TSRVF_ITMCD' => $valueDet['TSRVF_ITMCD'],
                ], [
                    'TSRVD_ID' => $value['id'],
                    'TSRVF_ITMCD' => $valueDet['TSRVF_ITMCD'],
                    'TSRVF_PRC' => $valueDet['TSRVF_PRC'],
                    'TSRVF_QTY' => $valueDet['TSRVF_QTY'],
                    'TSRVF_BC' => $valueDet['TSRVF_BC'] ?? '',
                    // The column existed but was never written, so requests could not be
                    // attributed to the person who asked for the part.
                    'created_by' => Auth::check() ? Auth::user()->nick_name : null,
                ]);
            }
        }

        return ['msg' => 'Success', 'data' => $hasil];
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function deleteDet(string $id)
    {
        $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();

        if (empty($det)) {
            return response()->json(['error' => ['Service line not found !!']], 406);
        }

        if ((int) $det->TSRVD_FLGSTS !== 2) {
            return response()->json(['error' => ['Line can only be deleted while status is Waiting Fix (2) !!']], 406);
        }

        $head = T_SRV_HEAD::on($this->dedicatedConnection)->where('id', $det->TSRVH_ID)->first();
        $docLine = "{$head->SRVH_DOCNO}-{$det->TSRVD_LINE}";

        $hasPartReq = T_LOC_REQ::on($this->dedicatedConnection)->where('TLOCREQ_DOCNO', $docLine)->exists();
        $hasStock = C_ITRN::on($this->dedicatedConnection)->where('CITRN_DOCNO', $docLine)->exists();

        if ($hasPartReq || $hasStock) {
            return response()->json(['error' => ['Stock has been transferred for this line, delete not allowed !!']], 406);
        }

        T_SRV_FIXDET::on($this->dedicatedConnection)->where('TSRVD_ID', $det->id)->delete();

        M_GENCODE::where('MGECD_CODE', 'like', "SRV_OPR_TYPE_{$this->dedicatedConnection}_{$det->id}%")->delete();
        M_GENCODE::where('MGECD_CODE', 'like', "SRV_TYPE_{$this->dedicatedConnection}_{$det->id}%")->delete();

        T_SRV_DET::on($this->dedicatedConnection)->where('id', $det->id)->delete();

        return ['msg' => 'Service line has been deleted'];
    }

    public function deleteFixItem(string $id)
    {
        $fix = T_SRV_FIXDET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();

        if (empty($fix)) {
            return response()->json(['error' => ['Item line not found !!']], 406);
        }

        $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', $fix->TSRVD_ID)->first();

        if (empty($det)) {
            return response()->json(['error' => ['Service line not found !!']], 406);
        }

        if ((int) $det->TSRVD_FLGSTS !== 2) {
            return response()->json(['error' => ['Item can only be deleted while the line status is Waiting Fix (2) !!']], 406);
        }

        $head = T_SRV_HEAD::on($this->dedicatedConnection)->where('id', $det->TSRVH_ID)->first();
        $docLine = "{$head->SRVH_DOCNO}-{$det->TSRVD_LINE}";

        $svcIncLeg = $this->whFor('EVENT_LIST_SERVICE', self::FLAG_INC, $this->dedicatedConnection, Auth::user()->branch);
        $svcIncLoc = $svcIncLeg['MGECD_VALUE'] ?? 'WH-SRV';

        // Only allowed while no stock has moved for this docno+item
        // (i.e. the part request has not been fulfilled / transferred yet).
        $stockMoved = C_ITRN::on($this->dedicatedConnection)
            ->where('CITRN_ITMCD', $fix->TSRVF_ITMCD)
            ->where('CITRN_DOCNO', $docLine)
            ->exists();

        if ($stockMoved) {
            return response()->json(['error' => ['Stock has already been transferred for this item, delete not allowed !!']], 406);
        }

        // A request the warehouse already approved must not be cancelled silently.
        $approvedReq = T_LOC_REQ::on($this->dedicatedConnection)
            ->where('TLOCREQ_DOCNO', $docLine)
            ->where('TLOCREQ_ITMCD', $fix->TSRVF_ITMCD)
            ->whereNotNull('TLOCREQ_APPRVDT')
            ->exists();

        if ($approvedReq) {
            return response()->json(['error' => ['Part request has been approved by warehouse, cancel it there first, delete not allowed !!']], 406);
        }

        // Cancel the part request (transfer request) for this item, if any.
        T_LOC_REQ::on($this->dedicatedConnection)
            ->where('TLOCREQ_DOCNO', $docLine)
            ->where('TLOCREQ_ITMCD', $fix->TSRVF_ITMCD)
            ->delete();

        T_SRV_FIXDET::on($this->dedicatedConnection)->where('id', $fix->id)->delete();

        return ['msg' => 'Item and its part request have been deleted'];
    }

    public function search(Request $request)
    {
        $RSTemp = T_SRV_HEAD::on($this->dedicatedConnection)
            ->select(
                'T_SRV_HEAD.id',
                'T_SRV_HEAD.SRVH_DOCNO',
                'T_SRV_HEAD.SRVH_ISSDT',
                'MCUS_CUSNM',
                'MCUS_CUSCD',
                'T_SRV_HEAD.created_at',
                'SRVH_ISINT'
            )
            ->join('M_CUS', 'MCUS_CUSCD', 'SRVH_CUSCD')
            ->where(DB::raw('(
            SELECT COUNT(*) FROM T_SRV_DET WHERE TSRVH_ID = T_SRV_HEAD.id
            and TSRVD_FLGSTS = 3
        )'), '=', 0)
            ->orderBy('created_at', 'desc');
        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RSTemp->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        // return $request->allFixed;

        $svcIncLeg = $this->whFor('EVENT_LIST_SERVICE', self::FLAG_INC, $this->dedicatedConnection, Auth::user()->branch);
        $svcIncLoc = $svcIncLeg['MGECD_VALUE'] ?? 'WH-SRV';

        $build = function ($value) use ($request, $svcIncLoc) {
            $getDet = T_SRV_DET::on($this->dedicatedConnection)
                ->with([
                    'listFixDet' => function ($j) use ($request, $svcIncLoc) {
                        $j->select(
                            '*',
                            DB::raw('TSRVF_QTY * TSRVF_PRC as SUBTOT_AMT'),
                            DB::raw("(
                            SELECT COALESCE(SUM(CITRN_ITMQT),0) AS STOCK
                            FROM C_ITRN
                            WHERE CITRN_ITMCD = TSRVF_ITMCD
                            AND CITRN_LOCCD = '{$svcIncLoc}'
                        ) as STOCK_BENGKEL"),
                            DB::raw('1 as SAVED_DATA')
                        );
                        $j->join('M_ITM', 'MITM_ITMCD', 'TSRVF_ITMCD');
                        if (($request->has('allFixed') && $request->allFixed == 1)) {
                            $j->where('TSRVF_ISCONF', 0);
                        }
                    }
                ])
                ->where('TSRVH_ID', $value['id'])
                ->get()
                ->toArray();

            $checkDataFlagApproved = array_filter($getDet, function ($f) {
                return $f['TSRVD_FLGSTS'] === 2;
            });

            $listPartReq = [];
            $svcIncLeg = $this->whFor('EVENT_LIST_SERVICE', self::FLAG_INC, $this->dedicatedConnection, Auth::user()->branch);
            $svcIncLoc = $svcIncLeg['MGECD_VALUE'] ?? 'WH-SRV';
            $svcIncForm = $svcIncLeg['MGECD_DESC'] ?? 'INC-TRF-LOC';
            foreach ($getDet as $keyDet => $valueDet) {
                $getListOPR = [];
                $IDCode = "SRV_OPR_TYPE_{$this->dedicatedConnection}_{$valueDet['id']}";
                foreach ($this->getGencode(base64_encode($IDCode)) as $key => $valueGenCode) {
                    $getListOPR[] = [
                        'OPRTYPE' => $valueGenCode['MGECD_VALUE'],
                        'OPRNAME' => $valueGenCode['MGECD_DESC'],
                    ];
                }

                $getListType = [];
                $IDCodeType = "SRV_TYPE_{$this->dedicatedConnection}_{$valueDet['id']}";
                foreach ($this->getGencode(base64_encode($IDCodeType)) as $key => $valueGenCode) {
                    $getListType[] = [
                        'OPRNAME' => $valueGenCode['MGECD_VALUE'],
                    ];
                }

                $listPartReq[] = array_merge(
                    $valueDet,
                    [
                        'partReq' => T_LOC_REQ::on($this->dedicatedConnection)
                            ->where('TLOCREQ_DOCNO', $value['SRVH_DOCNO'] . '-' . $valueDet['TSRVD_LINE'])
                            ->get()
                            ->toArray(),
                        'listBarcode' => C_ITRN::on($this->dedicatedConnection)
                            ->select(
                                DB::raw('id_reff as TSRVF_BC'),
                                DB::raw('CITRN_ITMCD as MITM_ITMCD'),
                                DB::raw('SUM(CITRN_ITMQT) as STOCK')
                            )
                            ->where('CITRN_DOCNO', $value['SRVH_DOCNO'] . '-' . $valueDet['TSRVD_LINE'])
                            ->where('CITRN_LOCCD', $svcIncLoc)
                            ->where('CITRN_FORM', $svcIncForm)
                            ->groupBy('id_reff', 'CITRN_ITMCD')
                            ->get()
                            ->toArray(),
                        'opr' => $getListOPR,
                        'type' => $getListType
                    ]
                );
            }

            $getUnresolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $value['id'])->where('TSRVD_FLGSTS', count($checkDataFlagApproved) > 0 ? 2 : 0)->get()->toArray();
            $getResolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $value['id'])->where('TSRVD_FLGSTS', count($checkDataFlagApproved) > 0 ? 3 : 1)->get()->toArray();
            return array_merge($value, [
                'detail' => $listPartReq,
                'unresolve' => $getUnresolve,
                'resolve' => $getResolve,
                'svc_inc_loc' => $svcIncLoc,
                'svc_inc_form' => $svcIncForm,
            ]);
        };

        if ($request->has('paginate') && !empty($request->paginate)) {
            $perPage = $request->paginate['rowsPerPage'] ?? 20;
            $page = $request->paginate['page'] ?? 1;
            $paginated = $RSTemp->paginate($perPage, ['*'], 'page', $page);

            return [
                'data' => array_map($build, $paginated->getCollection()->toArray()),
                'total' => $paginated->total(),
                'per_page' => $paginated->perPage(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
            ];
        }

        $hasil = array_map($build, $RSTemp->get()->toArray());
        return ['data' => $hasil];
    }

    function saveTransferLocDraft(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'TLOCREQ_DOCNO' => 'required',
            'TLOCREQ_FRLOC' => 'required',
            'TLOCREQ_TOLOC' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        // If add new item, ask manager again & customer again
        if ($request->has('add_items') && $request->add_items == 1) {
            $splitID = explode('-', $request->TLOCREQ_DOCNO);
            $getDoc = $splitID[0];
            $getLine = $splitID[1];

            $cekHead = T_SRV_HEAD::on($this->dedicatedConnection)->where('SRVH_DOCNO', $getDoc)->first();
            if (!empty($cekHead)) {
                $getDetailID = T_SRV_DET::on($this->dedicatedConnection)
                    ->where('TSRVH_ID', $cekHead->id)
                    ->where('TSRVD_LINE', $getLine)
                    ->first();

                if (!empty($getDetailID)) {
                    T_SRV_DET::on($this->dedicatedConnection)->where('id', $getDetailID->id)->update([
                        'TSRVD_FLGSTS' => 0,
                        // 'TSRVD_REMARK' => $getDetailID->TSRVD_REMARK. ' - Additional items.'
                    ]);

                    $hasil = [];
                    foreach ($request->detail as $key => $valueDet) {
                        if ($valueDet['SAVED_DATA'] == 0) {
                            $hasil[] = T_SRV_FIXDET::on($this->dedicatedConnection)->updateOrCreate([
                                'TSRVD_ID' => $getDetailID->id,
                                'TSRVF_ITMCD' => $valueDet['TLOCREQ_ITMCD'],
                            ], [
                                'TSRVD_ID' => $getDetailID->id,
                                'TSRVF_ITMCD' => $valueDet['TLOCREQ_ITMCD'],
                                'TSRVF_PRC' => $valueDet['TLOCREQ_PRC'],
                                'TSRVF_QTY' => $valueDet['TLOCREQ_QTY'],
                                'TSRVF_BC' => $valueDet['TSRVF_BC'] ?? '',
                                // The column existed but was never written, so requests could not be
                                // attributed to the person who asked for the part.
                                'created_by' => Auth::check() ? Auth::user()->nick_name : null,
                            ]);
                        }
                    }

                    return ['msg' => 'OK', 'DATA' => $hasil];
                }
            }
        }

        // One row per (DOCNO, ITMCD, FRLOC, TOLOC, ISREP). A repeated save of the
        // same request line must update the qty, not append a second row: this
        // endpoint used to plain-create() and double-clicking save produced two
        // identical rows (see T_LOC_REQ id 791/792, JAT/SRV/26/12/02/0347-1).
        // FRLOC/TOLOC/ISREP stay in the key because the reversal row below shares
        // docno+item with its normal row by design.
        $create = DB::connection($this->dedicatedConnection)->transaction(function () use ($request) {
            $saved = [];
            $by = Auth::check() ? Auth::user()->nick_name : null;

            foreach ($request->detail as $key => $value) {
                $saved[] = T_LOC_REQ::on($this->dedicatedConnection)->updateOrCreate([
                    'TLOCREQ_DOCNO' => $request->TLOCREQ_DOCNO,
                    'TLOCREQ_ITMCD' => $value['TLOCREQ_ITMCD'],
                    'TLOCREQ_FRLOC' => $request->TLOCREQ_FRLOC,
                    'TLOCREQ_TOLOC' => $request->TLOCREQ_TOLOC,
                    'TLOCREQ_ISREP' => 0,
                ], [
                    'TLOCREQ_QTY' => $value['TLOCREQ_QTY'],
                    'TLOCREQ_CREATEDBY' => $by,
                ]);

                if ($value['TLOCREQ_ISREP'] == 1) {
                    $saved[] = T_LOC_REQ::on($this->dedicatedConnection)->updateOrCreate([
                        'TLOCREQ_DOCNO' => $request->TLOCREQ_DOCNO,
                        'TLOCREQ_ITMCD' => $value['TLOCREQ_ITMCD'],
                        'TLOCREQ_FRLOC' => $request->TLOCREQ_TOLOC,
                        'TLOCREQ_TOLOC' => $request->TLOCREQ_FRLOC,
                        'TLOCREQ_ISREP' => $value['TLOCREQ_ISREP'],
                    ], [
                        'TLOCREQ_QTY' => $value['TLOCREQ_QTY'],
                        'TLOCREQ_CREATEDBY' => $by,
                    ]);
                }
            }

            return $saved;
        });

        return ['msg' => 'OK', 'DATA' => $create];
    }
}
