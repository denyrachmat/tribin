<?php

namespace App\Http\Controllers;

use App\Models\T_SRV_FIXDET;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;
use App\Models\CompanyGroup;
use App\Models\M_TAX;

use App\Models\T_SRV_HEAD;
use App\Models\T_SRV_DET;
use App\Models\T_LOC_REQ;

use App\Traits\LocationTraits;
use App\Traits\gencodeTraits;

class ServiceAdminController extends Controller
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
        return view('tribinapp_layouts', ['routeApp' => 'services']);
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
        $validator = Validator::make($request->all(), [
            'header.SRVH_ISSDT' => 'required',
            'header.SRVH_CUSCD' => 'required',
            'detail.*' => 'required',
            'detail.*.TSRVD_ITMCD' => 'required',
            'detail.*.TSRVD_QTY' => 'required',
            'detail.*.TSRVD_PHOTO' => 'required'
        ], [
            'header.SRVH_ISSDT.required' => 'Issue Date cannot be null !',
            'header.SRVH_CUSCD.required' => 'Customer cannot be null !',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        // $cekHariIni = T_SRV_HEAD::on($this->dedicatedConnection)->whereBetween('created_at', [date('y-m-d 00:00:00'), date('y-m-d 23:59:59')])->orderBy('created_at', 'desc')->first();
        // $IDSPK = 'JAT/SRV/' . date('y/m/d') . '/' . (empty($cekHariIni) ? '0001' : sprintf('%04d', (int) substr($cekHariIni->SRVH_DOCNO, -3) + 1));

        $IDSPK = $this->getGencodeData('srv', $this->dedicatedConnection, true)->getData(true)['data'] ?? null;

        $headerStore = T_SRV_HEAD::on($this->dedicatedConnection)->updateOrCreate([
            'SRVH_DOCNO' => $IDSPK
        ], [
            'SRVH_DOCNO' => $IDSPK,
            'SRVH_CUSCD' => $request->header['SRVH_CUSCD'],
            'SRVH_BRANCH' => Auth::user()->branch,
            'SRVH_ISSDT' => $request->header['SRVH_ISSDT'],
            'created_by' => Auth::user()->nick_name,
            'SRVH_ISINT' => $request->header['SRVH_ISINT'],
        ]);

        $det = [];
        foreach ($request->detail as $key => $value) {
            ini_set('max_execution_time', '300');
            // $nama_file = $req->file->hashName();
            $base64_str = substr($value['TSRVD_PHOTO'], strpos($value['TSRVD_PHOTO'], ",") + 1);

            //decode base64 string
            $base64_image = $base64_str; // your base64 encoded
            @list($type, $file_data) = explode(';', $base64_image);
            @list(, $file_data) = explode(',', $file_data);
            $imageName = $headerStore->id . '/photo_service_' . date('Ymd_his') . '.' . 'jpg';
            Storage::put($imageName, base64_decode($file_data));

            $det[] = T_SRV_DET::on($this->dedicatedConnection)->updateOrCreate([
                'TSRVH_ID' => $headerStore->id,
            ], [
                'TSRVH_ID' => $headerStore->id,
                'TSRVD_ITMCD' => $value['TSRVD_ITMCD'],
                'TSRVD_LINE' => $value['TSRVD_LINE'],
                'TSRVD_CUSTRMK' => $value['TSRVD_CUSTRMK'],
                'TSRVD_QTY' => $value['TSRVD_QTY'],
                'TSRVD_PHOTO' => public_path($imageName),
                'created_by' => Auth::user()->nick_name,
            ]);
        }

        return ['msg' => 'Service Stored !!', 'data' => ['header' => $headerStore, 'det' => $det]];
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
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
        T_SRV_HEAD::on($this->dedicatedConnection)->where('SRVH_DOCNO', base64_decode($id))
            ->update($request->all());

        return ['msg' => 'Data has been updated'];
    }

    public function updateByDet(Request $request, string $id)
    {
        if ($request->has('TSRVD_FLGSTS') && $request->TSRVD_FLGSTS === 3) {
            $listDet = T_SRV_FIXDET::on($this->dedicatedConnection)
                ->join('M_ITM', 'MITM_ITMCD', 'TSRVF_ITMCD')
                ->where('MITM_ITMTYPE', '<>', 3)
                ->where('TSRVD_ID', base64_decode($id))
                ->get();

            $listEmptyStock = [];
            $svcIncLeg = $this->whFor('EVENT_LIST_SERVICE', self::FLAG_INC, $this->dedicatedConnection, Auth::user()->branch);
            $svcIncLoc = $svcIncLeg['MGECD_VALUE'] ?? 'WH-SRV';
            foreach ($listDet as $key => $value) {
                $cekStockonService = DB::connection($this->dedicatedConnection)
                    ->table('V_STOCK_CHECK')
                    ->where('CITRN_ITMCD', $value['TSRVF_ITMCD'])
                    ->where('CITRN_LOCCD', $svcIncLoc)
                    ->first();

                if (empty($cekStockonService) || (!empty($cekStockonService) && $cekStockonService->CITRN_ITMQT < $value['TSRVF_QTY'])) {
                    $listEmptyStock[] = 'Stock Item ' . $value['TSRVF_ITMCD'] . ' on service location is empty or not enough, please request part to warehouse!';
                }
            }

            if (count($listEmptyStock) > 0) {
                return response([
                    'STOK' => $listEmptyStock
                ], 406);
            }
        }

        T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))
            ->update($request->all());

        return ['msg' => 'Data has been updated'];
    }

    public function updateDetByIDHead(Request $request, string $id)
    {
        $dataHead = T_SRV_HEAD::on($this->dedicatedConnection)
            ->where('id', base64_decode($id))
            ->first();

        // Internal service: skip customer confirmation, manager approve advances straight to fix (2)
        $flagsts = $request->TSRVD_FLGSTS;
        if (!empty($dataHead) && $dataHead->SRVH_ISINT == 1 && (int) $request->TSRVD_FLGSTS === 1) {
            $flagsts = 2;
        }

        $dataDet = T_SRV_DET::on($this->dedicatedConnection)
            ->where('TSRVH_ID', base64_decode($id))
            ->update(['TSRVD_FLGSTS' => $flagsts]);

        return ['msg' => 'Data has been updated', 'dataHead' => $dataHead];
    }

    public function confirmDoneItem(Request $request, string $id)
    {
        $hasil = T_SRV_FIXDET::on($this->dedicatedConnection)->where('TSRVD_ID', base64_decode($id));
        if ((clone $hasil)->count() > 0) {
            $cekDataOS = (clone $hasil)->where('TSRVF_ISCONF', 0)->count();
            if ($cekDataOS > 0) {
                $cekData = [];
                foreach ($request->data as $key => $value) {
                    if ($value['STOCK'] > 0 && (int) $value['TSRVF_QTY'] > 0 && $value['STOCK'] >= (int) $value['TSRVF_QTY']) {
                        $cekOld = T_SRV_FIXDET::on($this->dedicatedConnection)->where('id', $value['id'])->where('TSRVF_ISCONF', 0)->first();
                        $cekData[] = ['value' => $value, 'check' => $cekOld, 'status' => true];
                        $createdNew = T_SRV_FIXDET::on($this->dedicatedConnection)->create($cekOld->toArray());
                        T_SRV_FIXDET::on($this->dedicatedConnection)->where('id', $createdNew->id)->update([
                            'TSRVF_ISCONF' => 1
                        ]);

                        T_SRV_FIXDET::on($this->dedicatedConnection)->where('id', $value['id'])->delete();
                    } else {
                        $cekData[] = ['value' => $value, 'check' => 'Stock not enough', 'status' => false];
                    }
                }

                // Prevent doc from being stranded: if this pass confirmed ALL remaining items,
                // auto-advance to the "Service Done Confirmation Approval" stage immediately.
                $cekAllConfirmed = (clone $hasil)->where('TSRVF_ISCONF', 0)->count() === 0;
                if ($cekAllConfirmed) {
                    $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();
                    if (empty($det->TSRVD_DONE_SUBMITTED)) {
                        T_SRV_DET::on($this->dedicatedConnection)->where('id', $det->id)->update([
                            'TSRVD_DONE_SUBMITTED' => now(),
                        ]);
                    }
                    return response([
                        'msg' => count(array_filter($cekData, function ($f) {
                            return !$f['status'];
                        })) > 0 ? 'Some item not updated !' : 'All used parts confirmed, waiting Service Done Confirmation Approval',
                        'data' => $cekData
                    ]);
                }

                return response([
                    'msg' => count(array_filter($cekData, function ($f) {
                        return !$f['status'];
                    })) > 0 ? 'Some item not updated !' : 'Some item has been updated !',
                    'data' => $cekData
                ]);
            } else {
                // All used parts are confirmed. Hold the line here and wait for
                // "Service Done Confirmation Approval" before creating the delivery.
                $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();

                if (empty($det)) {
                    return response()->json('ID Not found, please check again !!', 406);
                }

                if (empty($det->TSRVD_DONE_SUBMITTED)) {
                    T_SRV_DET::on($this->dedicatedConnection)->where('id', $det->id)->update([
                        'TSRVD_DONE_SUBMITTED' => now(),
                    ]);
                }

                return response(['msg' => 'All used parts confirmed, waiting Service Done Confirmation Approval']);
            }
        } else {
            return response()->json('ID Not found, please check again !!', 406);
        }
    }

    /**
     * Repair stranded service-done lines.
     *
     * A line is "stranded" when every used part has been confirmed (TSRVF_ISCONF = 1)
     * but the line never reached the done-confirmation approval stage because
     * TSRVD_DONE_SUBMITTED was never set. Without this, the line silently never
     * produces a delivery / invoice.
     *
     * Optionally restrict to a single T_SRV_DET id (base64) via request->id.
     */
    public function repairStuckDoneSubmission(Request $request)
    {
        $conn = $this->dedicatedConnection;

        // Candidate lines: status Waiting Fix, not yet submitted for done approval.
        $query = T_SRV_DET::on($conn)
            ->where('TSRVD_FLGSTS', 2)
            ->whereNull('TSRVD_DONE_SUBMITTED')
            ->whereNull('TSRVD_DONE_APPRVDT');

        if ($request->has('id') && !empty($request->id)) {
            $query->where('id', base64_decode($request->id));
        }

        $repaired = [];
        foreach ($query->get() as $det) {
            $detailCount = T_SRV_FIXDET::on($conn)->where('TSRVD_ID', $det->id)->count();
            $unconfirmed = T_SRV_FIXDET::on($conn)
                ->where('TSRVD_ID', $det->id)
                ->where('TSRVF_ISCONF', 0)
                ->count();

            // Only treat as stuck when it HAS parts and ALL of them are confirmed.
            if ($detailCount > 0 && $unconfirmed === 0) {
                T_SRV_DET::on($conn)->where('id', $det->id)->update([
                    'TSRVD_DONE_SUBMITTED' => now(),
                ]);
                $det->TSRVD_DONE_SUBMITTED = now();
                $repaired[] = $det;
            }
        }

        return [
            'status' => true,
            'msg' => count($repaired) > 0
                ? 'Repaired ' . count($repaired) . ' stranded service-done line(s).'
                : 'No stranded service-done line found.',
            'repaired' => $repaired,
        ];
    }

    /**
     * Approve a pending "Service Done Confirmation" line and create its delivery.
     * The approver chooses the issue date (TDLVORD_ISSUDT); oldest allowed is H-1.
     */
    public function approveDoneItem(Request $request, string $id)
    {
        $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();

        if (empty($det)) {
            return response()->json(['error' => ['Service line not found !!']], 406);
        }

        if ((int) $det->TSRVD_FLGSTS !== 2) {
            return response()->json(['error' => ['Service line is not in Waiting Fix status !!']], 406);
        }

        if (empty($det->TSRVD_DONE_SUBMITTED) || !empty($det->TSRVD_DONE_APPRVDT)) {
            return response()->json(['error' => ['This service line is not pending done confirmation approval !!']], 406);
        }

        $issueDate = $request->TSRVD_DONE_APPRVDT;
        if (empty($issueDate)) {
            return response()->json(['error' => ['Approval date is required !!']], 406);
        }

        // Oldest allowed date is H-1 (yesterday). Future dates are allowed.
        $minDate = date('Y-m-d', strtotime('-1 day'));
        if ($issueDate < $minDate) {
            return response()->json(['error' => ["Approval date cannot be older than {$minDate} (H-1) !!"]], 406);
        }

        $head = T_SRV_HEAD::on($this->dedicatedConnection)->where('id', $det->TSRVH_ID)->first();
        if (empty($head)) {
            return response()->json(['error' => ['Service header not found !!']], 406);
        }
        $docLine = "{$head->SRVH_DOCNO}-{$det->TSRVD_LINE}";

        $fixItems = T_SRV_FIXDET::on($this->dedicatedConnection)->where('TSRVD_ID', $det->id)->get();

        foreach ($fixItems as $valueDet) {
            // Move Location from service to after service
            $this->runRoute(
                'EVENT_LIST_SERVICE_OK',
                [
                    'ITMCD' => $valueDet->TSRVF_ITMCD,
                    'QTY' => $valueDet->TSRVF_QTY,
                    'DOC' => $docLine,
                    'BC' => $valueDet->TSRVF_BC ?? null
                ],
                $this->dedicatedConnection
            );
        }

        $listForDODet = [];
        foreach ($fixItems as $valueFixedDet) {
            $listForDODet[] = [
                'TSLODETA_ITMCD' => $valueFixedDet->TSRVF_ITMCD,
                'BALQT' => $valueFixedDet->TSRVF_QTY,
                'TSLODETA_PRC' => $valueFixedDet->TSRVF_PRC,
                'TDLVORDDETA_ITMCD_ACT' => $valueFixedDet->TSRVF_ITMCD,
            ];
        }

        $createReq = new Request([
            'TDLVORD_DLVCD' => $docLine,
            'TDLVORD_CUSCD' => $head->SRVH_CUSCD,
            'TDLVORD_ISSUDT' => $issueDate,
            'TDLVORD_REMARK' => 'SERVICE-INTERNAL',
            'typeOutgoing' => 4,
            'SO_DET' => $listForDODet,
            'splitSJ' => 0,
        ]);

        app('App\Http\Controllers\DeliveryController')->save($createReq);

        // Set to done and record the approver + date
        T_SRV_DET::on($this->dedicatedConnection)->where('id', $det->id)->update([
            'TSRVD_FLGSTS' => 3,
            'TSRVD_DONE_APPRVDT' => $issueDate,
            'TSRVD_DONE_APPRVBY' => Auth::user()->nick_name,
        ]);

        return ['msg' => 'Service line has been approved and delivered'];
    }

    public function listDoneApproval()
    {
        $perPage = request()->input('per_page', 12);
        $page = request()->input('page', 1);

        $data = T_SRV_DET::on($this->dedicatedConnection)
            ->select(
                'T_SRV_DET.id',
                'T_SRV_DET.TSRVD_LINE',
                'T_SRV_DET.TSRVD_ITMCD',
                'T_SRV_DET.TSRVD_DONE_SUBMITTED',
                'T_SRV_HEAD.SRVH_DOCNO',
                'T_SRV_HEAD.SRVH_ISSDT',
                'M_CUS.MCUS_CUSNM'
            )
            ->join('T_SRV_HEAD', 'TSRVH_ID', '=', 'T_SRV_HEAD.id')
            ->join('M_CUS', 'MCUS_CUSCD', '=', 'SRVH_CUSCD')
            ->whereNotNull('T_SRV_DET.TSRVD_DONE_SUBMITTED')
            ->whereNull('T_SRV_DET.TSRVD_DONE_APPRVDT')
            ->where('T_SRV_DET.TSRVD_FLGSTS', 2)
            ->orderBy('T_SRV_DET.TSRVD_DONE_SUBMITTED', 'desc')
            ->paginate($perPage, ['*'], 'page', $page);

        return $data;
    }

    public function detailDoneApproval($id)
    {
        $det = T_SRV_DET::on($this->dedicatedConnection)->where('id', base64_decode($id))->first();

        if (empty($det)) {
            return response()->json(['error' => ['Service line not found !!']], 406);
        }

        $items = T_SRV_FIXDET::on($this->dedicatedConnection)
            ->select('TSRVF_ITMCD', 'MITM_ITMNM', 'TSRVF_QTY', 'TSRVF_PRC', 'TSRVF_BC')
            ->leftJoin('M_ITM', 'MITM_ITMCD', '=', 'TSRVF_ITMCD')
            ->where('TSRVD_ID', $det->id)
            ->get();

        return ['det' => $det, 'items' => $items];
    }

    public function viewDoneApproval()
    {
        return view('transaction.service_done_approval');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $getData = T_SRV_HEAD::on($this->dedicatedConnection)->where('SRVH_DOCNO', base64_decode($id))->first();

        if (!empty($getData)) {
            T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $getData->id)->delete();
            T_SRV_HEAD::on($this->dedicatedConnection)->where('SRVH_DOCNO', base64_decode($id))->delete();

            return ['msg' => 'Data has been deleted'];
        }

        return ['msg' => 'Data cannot be found!, delete failed'];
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
                'MCUS_ADDR1',
                'MCUS_TELNO',
                'MCUS_PIC_TELNO',
                'T_SRV_HEAD.created_at',
                'TSRVD_LOC',
                'TSRVD_FLGSTS',
                'TQUO_QUOCD',
                'SRVH_ISINT',
                DB::raw("CONCAT(T_SRV_HEAD.SRVH_DOCNO, ' - ', MCUS_CUSNM) AS LBLDATA"),
                DB::raw("SUM(TSRVF_PRC) AS TOTFIX")
            )
            ->leftjoin('T_SRV_DET', 'TSRVH_ID', 'T_SRV_HEAD.id')
            ->leftjoin('T_SRV_FIXDET', 'TSRVD_ID', 'T_SRV_DET.id')
            ->join('M_CUS', 'MCUS_CUSCD', 'SRVH_CUSCD')
            ->leftjoin('T_QUOHEAD', 'TQUO_SBJCT', 'like', DB::raw("CONCAT('%',SRVH_DOCNO, '%')"))
            ->groupBy(
                'T_SRV_HEAD.id',
                'T_SRV_HEAD.SRVH_DOCNO',
                'T_SRV_HEAD.SRVH_ISSDT',
                'MCUS_CUSNM',
                'MCUS_CUSCD',
                'MCUS_ADDR1',
                'MCUS_TELNO',
                'MCUS_PIC_TELNO',
                'T_SRV_HEAD.created_at',
                'TSRVD_FLGSTS',
                'TSRVD_LOC',
                'TQUO_QUOCD',
                'SRVH_ISINT'
            )
            ->orderBy('created_at', 'desc');

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RSTemp->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        if ($request->has('onlyShowWoQuo') && $request->onlyShowWoQuo == true) {
            $RSTemp->whereNull('TQUO_QUOCD');
        }

        $head = $RSTemp->get()->toArray();

        // return $head;

        $hasil = [];
        foreach ($head as $key => $value) {
            $getDet = T_SRV_DET::on($this->dedicatedConnection)
                ->with([
                    'listFixDet' => function ($j) {
                        $j->select('*', DB::raw('TSRVF_QTY * TSRVF_PRC as SUBTOT_AMT'));
                        $j->join('M_ITM', 'MITM_ITMCD', 'TSRVF_ITMCD');
                        // $j->where('TSRVF_ISCONF', 1);
                    },
                ])
                ->leftjoin('M_ITM', 'MITM_ITMCD', 'TSRVD_ITMCD')
                ->where('TSRVH_ID', $value['id'])
                ->get()
                ->toArray();

            // return $getDet;

            $listPartReq = [];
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
                        'opr' => $getListOPR,
                        'type' => $getListType
                    ]
                );
            }
            $getUnresolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $value['id'])->where('TSRVD_FLGSTS', 0)->get()->toArray();
            $getResolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $value['id'])->where('TSRVD_FLGSTS', 1)->get()->toArray();
            $hasil[] = array_merge($value, ['detail' => $listPartReq, 'unresolve' => $getUnresolve, 'resolve' => $getResolve]);
        }

        return ['data' => $hasil];
    }

    function numberToSentence($nilai)
    {
        $nilai = abs($nilai);
        $huruf = ["", "Satu", "Dua", "Tiga", "Empat", "Lima", "Enam", "Tujuh", "Delapan", "Sembilan", "Sepuluh", "Sebelas"];
        $temp = "";
        if ($nilai < 12) {
            $temp = " " . $huruf[$nilai];
        } else if ($nilai < 20) {
            $temp = $this->numberToSentence($nilai - 10) . " Belas";
        } else if ($nilai < 100) {
            $temp = $this->numberToSentence($nilai / 10) . " Puluh" . $this->numberToSentence($nilai % 10);
        } else if ($nilai < 200) {
            $temp = " seratus" . $this->numberToSentence($nilai - 100);
        } else if ($nilai < 1000) {
            $temp = $this->numberToSentence($nilai / 100) . " Ratus" . $this->numberToSentence($nilai % 100);
        } else if ($nilai < 2000) {
            $temp = " seribu" . $this->numberToSentence($nilai - 1000);
        } else if ($nilai < 1000000) {
            $temp = $this->numberToSentence($nilai / 1000) . " Ribu" . $this->numberToSentence($nilai % 1000);
        } else if ($nilai < 1000000000) {
            $temp = $this->numberToSentence($nilai / 1000000) . " Juta" . $this->numberToSentence($nilai % 1000000);
        } else if ($nilai < 1000000000000) {
            $temp = $this->numberToSentence($nilai / 1000000000) . " Milyar" . $this->numberToSentence(fmod($nilai, 1000000000));
        } else if ($nilai < 1000000000000000) {
            $temp = $this->numberToSentence($nilai / 1000000000000) . " Trilyun" . $this->numberToSentence(fmod($nilai, 1000000000000));
        }
        return $temp;
    }

    public function printInvoicePDF($id)
    {
        $data = $this->search(new Request([
            'searchBy' => 'SRVH_DOCNO',
            'searchValue' => base64_decode($id)
        ]));

        $getCompGroups = CompanyGroup::where('connection', empty($conn) ? $this->dedicatedConnection : base64_decode($conn))->first();

        $total = 0;
        foreach ($data['data'] as $key => $value) {
            foreach ($value['detail'] as $key => $valueDet) {
                if (isset($valueDet['list_fix_det']) && count($valueDet['list_fix_det']) > 0) {
                    $total += array_sum(array_column($valueDet['list_fix_det'], 'SUBTOT_AMT'));
                }
            }
        }

        // return $data['data'];

        $pdf = Pdf::loadView('pdf.spkservice', [
            'data' => $data['data'],
            'total' => $total,
            'isPPN' => $getCompGroups->flg_ppn,
            'ppn' => ($getCompGroups->flg_ppn == 1 ? $total * M_TAX::ppnRate() : 0),
            'terbilang' => $this->numberToSentence($getCompGroups->flg_ppn == 1 ? $total + ($total * M_TAX::ppnRate()) : $total),
            'header' => 'JAYA ABADI TEKNIK',
            'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
            'addr' => 'Jl. Tembus Terminal No. 17 KM. 12 Alang-alang Lebar, Palembang-Indonesia',
            'ppnLabel' => M_TAX::ppnLabel()
        ]);

        return $pdf->stream('invoice.pdf');
    }

    public function printPartRequestPDF($id)
    {
        $data = T_LOC_REQ::on($this->dedicatedConnection)
            ->where('TLOCREQ_DOCNO', base64_decode($id))
            ->where('TLOCREQ_ISREP', 0)
            ->join('M_ITM', 'MITM_ITMCD', 'TLOCREQ_ITMCD')
            ->get()
            ->toArray();

        $splitID = explode('-', base64_decode($id));
        $dataService = T_SRV_HEAD::on($this->dedicatedConnection)
            ->select(
                'T_SRV_HEAD.*',
                'T_SRV_DET.id as iddet',
                'TSRVD_LOC'
            )
            ->join('T_SRV_DET', 'T_SRV_HEAD.id', 'TSRVH_ID')
            ->where('SRVH_DOCNO', $splitID[0])
            ->where('TSRVD_LINE', $splitID[1])
            ->first()
            ->toArray();

        $hasilService = null;
        if (!empty($dataService)) {
            $getListOPR = [];
            $IDCode = "SRV_OPR_TYPE_{$this->dedicatedConnection}_{$dataService['iddet']}";
            foreach ($this->getGencode(base64_encode($IDCode)) as $key => $valueGenCode) {
                $getListOPR[] = "{$valueGenCode['MGECD_DESC']} ({$valueGenCode['MGECD_VALUE']})";
            }

            $getListType = [];
            $IDCodeType = "SRV_TYPE_{$this->dedicatedConnection}_{$dataService['iddet']}";
            foreach ($this->getGencode(base64_encode($IDCodeType)) as $key => $valueGenCode) {
                $getListType[] = $valueGenCode['MGECD_VALUE'];
            }

            $hasilService = array_merge($dataService, [
                'opr' => $getListOPR,
                'type' => $getListType
            ]);
        } else {
            $hasilService = $dataService;
        }

        // return [
        //     'data' => $data,
        //     'header' => 'JAYA ABADI TEKNIK',
        //     'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
        //     'addr' => 'Jl. Tembus Terminal No. 17 KM. 12 Alang-alang Lebar, Palembang-Indonesia',
        //     'service' => $hasilService
        // ];

        $pdf = Pdf::loadView('pdf.partRequestForm', [
            'data' => $data,
            'header' => 'JAYA ABADI TEKNIK',
            'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
            'addr' => 'Jl. Tembus Terminal No. 17 KM. 12 Alang-alang Lebar, Palembang-Indonesia',
            'service' => $hasilService
        ]);

        return $pdf->stream('part-request.pdf');
    }

    public function showListUnapproveMgr()
    {
        $unapproveService = T_SRV_HEAD::on($this->dedicatedConnection)
            ->select('T_SRV_HEAD.*', 'M_CUS.MCUS_CUSNM')
            ->join('T_SRV_DET', 'TSRVH_ID', 'T_SRV_HEAD.id')
            ->join('M_CUS', 'MCUS_CUSCD', 'SRVH_CUSCD')
            ->where('TSRVD_FLGSTS', 5)
            ->get()
            ->toArray();

        return $unapproveService;
    }

    public function viewUnapproveDetail($id)
    {
        $head = T_SRV_HEAD::on($this->dedicatedConnection)->where('SRVH_DOCNO', base64_decode($id))->first()->toArray();
        $unapproveService = T_SRV_DET::on($this->dedicatedConnection)
            ->select(
                'T_SRV_DET.*',
                DB::raw('T_SRV_HEAD.SRVH_ISINT as SRVH_ISINT'),
            )
            ->where('TSRVH_ID', $head['id'])
            ->with('listFixDet', 'header')
            ->join('T_SRV_HEAD', 'TSRVH_ID', '=', 'T_SRV_HEAD.id')
            ->get()
            ->toArray();

        $listPartReq = [];
        foreach ($unapproveService as $keyDet => $valueDet) {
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
                        ->where('TLOCREQ_DOCNO', $head['SRVH_DOCNO'] . '-' . $valueDet['TSRVD_LINE'])
                        ->get()
                        ->toArray(),
                    'opr' => $getListOPR,
                    'type' => $getListType
                ]
            );
        }
        $getUnresolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $head['id'])->where('TSRVD_FLGSTS', 0)->get()->toArray();
        $getResolve = T_SRV_DET::on($this->dedicatedConnection)->where('TSRVH_ID', $head['id'])->where('TSRVD_FLGSTS', 1)->get()->toArray();
        $hasil[] = array_merge($head, ['detail' => $listPartReq, 'unresolve' => $getUnresolve, 'resolve' => $getResolve]);

        return $hasil;
    }

    public function viewUnapproveMgr()
    {
        return view('tribinapp_layouts', ['routeApp' => 'servicesApproval']);
    }
}
