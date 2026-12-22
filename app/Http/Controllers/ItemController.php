<?php

namespace App\Http\Controllers;

use App\Models\CompanyGroup;
use App\Models\M_BRANCH;
use App\Models\M_COA;
use App\Models\M_ITM;
use App\Models\M_UOM;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\master\itemMasterExport;

class ItemController extends Controller
{
    protected $dedicatedConnection;

    public function __construct()
    {
        // Tolerate a missing/unreadable CGID instead of throwing in the
        // constructor: an unauthenticated request must reach the auth
        // middleware (302), not 500 before the pipeline runs.
        $raw = $_COOKIE['CGID'] ?? '';

        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($raw);
    }

    public function index()
    {
        return view('tribinapp_layouts', ['routeApp' => 'item']);
        return view('master.item', [
            'coas' => M_COA::on($this->dedicatedConnection)->select('*')->get(),
            'branches' => M_BRANCH::on($this->dedicatedConnection)->get(),
            'companies' => CompanyGroup::select('*')->where('connection', '!=', $this->dedicatedConnection)->get(),
            'CurrentCompanies' => CompanyGroup::select('*')->where('connection', $this->dedicatedConnection)->get(),
            'uoms' => M_UOM::on($this->dedicatedConnection)->whereNull('deleted_at')->where('MUOM_BRANCH', Auth::user()->branch)->get(),
        ]);
    }

    public function getItemForIndex()
    {
        return [
            'coas' => M_COA::on($this->dedicatedConnection)->select('*')->get(),
            'branches' => M_BRANCH::on($this->dedicatedConnection)->get(),
            'companies' => CompanyGroup::select('*')->where('connection', '!=', $this->dedicatedConnection)->get(),
            'CurrentCompanies' => CompanyGroup::select('*')->where('connection', $this->dedicatedConnection)->get(),
            'uoms' => M_UOM::on($this->dedicatedConnection)->whereNull('deleted_at')->where('MUOM_BRANCH', Auth::user()->branch)->get(),
        ];
    }

    public function getListCoas(Request $request)
    {
        $data = M_COA::on($this->dedicatedConnection)->select('*');

        if (!empty($request->search)) {
            $data->where('MCOA_COANM', 'like', '%' . $request->search . '%');
        }

        return $data->get();
    }

    public function formReport()
    {
        return view('report.item');
    }

    public function importFromAnotherCompany(Request $request)
    {
        $from = \App\Support\CompanyConnection::conn($request->fromConnection, $this->dedicatedConnection);
        $currentDBName = DB::connection($this->dedicatedConnection)->getDatabaseName();
        $RS = DB::connection($from)->table('M_ITM AS A')
            ->select('A.*')
            ->leftJoin($currentDBName . '.M_ITM AS B', 'A.MITM_ITMCD', '=', 'B.MITM_ITMCD')
            ->where('A.MITM_BRANCH', Auth::user()->branch)
            ->whereNull('B.MITM_ITMCD');
        $RSTosave = json_decode(json_encode($RS->get()), true);
        if (!empty($RSTosave)) {
            M_ITM::on($this->dedicatedConnection)->insert($RSTosave);
            return ['message' => 'Done, ' . count($RSTosave) . ' imported'];
        } else {
            return ['message' => 'no new data'];
        }
    }

    public function simpan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // 'MITM_ITMCD' => 'required',
            // 'MITM_ITMCD' => [
            //     Rule::unique($this->dedicatedConnection . '.M_ITM', 'MITM_ITMCD')->where('MITM_BRANCH', Auth::user()->branch)
            'MITM_ITMCD' => [
                function ($attribute, $value, $fail) use ($request) {
                    if ($value === $request->MITM_ITMNM) {
                        $fail('Item code cannot be the same as Item Name.');
                    }
                },
            ],
            'MITM_ITMNM' => 'required',
            'MITM_STKUOM' => 'required',
            'MITM_ITMTYPE' => 'required',
            // 'MITM_BRAND' => 'required',
            // 'MITM_SPEC' => 'required',
            'MITM_ITMCAT' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $getLatestItemCode = M_ITM::on($this->dedicatedConnection)->where('MITM_ITMTYPE', 3)->orderBy('created_at', 'desc')->first();
        $genItemCode = 'SRV-' . date('ym') . (empty($getLatestItemCode) ? '001' : sprintf('%03d', (int) substr($getLatestItemCode->MITM_ITMCD, -2) + 1));
        $itemCode = empty($request->MITM_ITMCD) ? $genItemCode : $request->MITM_ITMCD;

        // SoftDeletes hides trashed rows from updateOrCreate, so posting an
        // existing (or previously deleted) code hit the unique index and
        // answered 500. Name the code and the reason instead.
        $existing = M_ITM::on($this->dedicatedConnection)->withTrashed()
            ->where('MITM_ITMCD', $itemCode)
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->first();

        if ($existing) {
            $msg = $existing->trashed()
                ? "Item code $itemCode sudah pernah ada (dihapus " . substr((string) $existing->deleted_at, 0, 10) . ") di branch ini. Gunakan kode lain atau pulihkan item tersebut lewat menu Item terhapus."
                : "Item code $itemCode sudah terdaftar di branch ini.";
            return response()->json([[$msg]], 406);
        }

        $hasil = M_ITM::on($this->dedicatedConnection)->updateOrCreate([
            'MITM_ITMCD' => $itemCode,
        ], [
            'MITM_ITMCD' => $itemCode,
            'MITM_ITMNM' => $request->MITM_ITMNM,
            'MITM_STKUOM' => $request->MITM_STKUOM,
            'MITM_ITMTYPE' => $request->MITM_ITMTYPE,
            'MITM_BRAND' => $request->MITM_BRAND,
            'MITM_MODEL' => $request->MITM_MODEL ?: null,
            'MITM_SPEC' => $request->MITM_SPEC ?: null,
            'MITM_ITMCAT' => $request->MITM_ITMCAT,
            'MITM_COACD' => $request->MITM_COACD,
            'MITM_BRANCH' => Auth::user()->branch
        ]);
        return ['msg' => 'OK', 'data' => $hasil];
    }

    function search(Request $request)
    {
        $columnMap = [
            'MITM_ITMCD',
            'MITM_ITMNM',
            'MITM_SPEC',
        ];
        $DataSet = new M_ITM();
        $DataSet->setConnection($this->dedicatedConnection);
        $RS = $DataSet->select('*')
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->get();
        return ['data' => $RS];
    }

    function searchAPI(Request $request)
    {
        $isITMCD = $request->input('isITMCD', $request->input('IS_ITMCD'));

        $columnMap = [
            'M_ITM_GRP.MITM_ITMNM as MITM_ITMNM',
            (string) $isITMCD === '1'
            ? DB::raw("COALESCE(M_ITM_GRP.MITM_ITMNMREAL, ' - ', M_ITM_GRP.MITM_ITMNM) as MITM_ITMNMREAL")
            : 'M_ITM_GRP.MITM_ITMNMREAL as MITM_ITMNMREAL',
            'LATEST_PRC',
            'STOCK'
        ];

        $DataSet = DB::connection($this->dedicatedConnection);
        $RSHead = $DataSet->table('M_ITM_GRP')->select($columnMap)
            ->where('MITM_BRANCH', Auth::user()->branch);

        if ($isITMCD !== null && $isITMCD !== '') {
            $RSHead->where('IS_ITMCD', (int) $isITMCD);
        }

        if ($request->has('isForServ') && $request->isForServ == 1) {
            $RSHead->where('MITM_ITMTYPE', 3);

            if ($request->has('useCustomer') && !empty($request->useCustomer)) {
                $RSHead->join('T_SRV_DET', 'M_ITM_GRP.MITM_ITMNM', '=', 'T_SRV_DET.TSRVD_ITMCD')
                    ->leftJoin('T_SRV_HEAD', 'T_SRV_DET.TSRVH_ID', '=', 'T_SRV_HEAD.id')
                    ->where('T_SRV_HEAD.SRVH_CUSCD', $request->useCustomer);
            }
        }

        if (!empty($request->searchValue)) {
            $RS = (clone $RSHead)
                ->where(function ($wh) use ($request) {
                    $wh->where('M_ITM_GRP.MITM_ITMNMREAL', 'like', "%{$request->searchValue}%")
                        ->orWhere('M_ITM_GRP.MITM_ITMNM', 'like', "%{$request->searchValue}%");
                })
                ->get();
        } else {
            $RS = (clone $RSHead)->get(50);
        }

        return ['data' => $RS];
    }

    function searchAPINameOnly(Request $request)
    {
        $isITMCD = $request->input('isITMCD', $request->input('IS_ITMCD'));

        $columnMap = [
            DB::raw('MITM_ITMNM'),
            'LATEST_PRC',
            'STOCK'
        ];


        $DataSet = DB::connection($this->dedicatedConnection);
        $RSHead = $DataSet->table('M_ITM_GRP')->select($columnMap)
            ->where('MITM_BRANCH', Auth::user()->branch);

        if ($isITMCD !== null && $isITMCD !== '') {
            $RSHead->where('IS_ITMCD', (int) $isITMCD);
        }

        if ($request->has('isForServ') && $request->isForServ == 1) {
            $RSHead->where('MITM_ITMTYPE', 3);

            if ($request->has('useCustomer') && !empty($request->useCustomer)) {
                $RSHead->join('T_SRV_DET', 'MITM_ITMNM', 'TSRVD_ITMCD')
                    ->leftJoin('T_SRV_HEAD', 'TSRVH_ID', 'T_SRV_HEAD.id')
                    ->where('SRVH_CUSCD', $request->useCustomer);
            }
        }

        if (!empty($request->searchValue)) {
            $RS = (clone $RSHead)->where('MITM_ITMNM', 'like', '%' . $request->searchValue . '%')->get();
        } else {
            $RS = (clone $RSHead)->get();
        }

        return ['data' => $RS];
    }

    function searchAPIStockAndPriceOnly(Request $request)
    {
        $currentDBName = DB::connection()->getDatabaseName();
        $columnMap = [
            DB::raw('MITM_ITMCD AS MITM_ITMNM'),
            DB::raw('MITM_ITMNM AS MITM_ITMNMREAL'),
            // 'MITM_SPEC',
            // 'LATEST_PRC',
            'STOCK',
            DB::raw('COALESCE((MITMSPRC_PRC),0) AS LATEST_PRC'),
        ];

        $DataSet = DB::connection($this->dedicatedConnection);
        $RSHead = $DataSet->table('M_ITM')->select($columnMap)
            ->leftJoin(DB::raw('(
                SELECT
                    CITRN_ITMCD, CITRN_PRCPER AS LATEST_PRC, SUM(CITRN_ITMQT) as STOCK
                FROM C_ITRN
                GROUP BY CITRN_ITMCD, CITRN_PRCPER
            ) AS C_ITRN_SUM'), 'MITM_ITMCD', 'C_ITRN_SUM.CITRN_ITMCD')
            ->leftjoin(DB::raw("`{$currentDBName}`.M_ITMSPRICE"), function ($j) {
                $j->on('MITMSPRC_ITMCD', 'MITM_ITMCD')
                    ->on('MITMSPRC_BRANCH', DB::raw("'" . Auth::user()->branch . "'"))
                    ->on('MITMSPRC_CG', DB::raw("'" . $this->dedicatedConnection . "'"))
                    ->where('MITMSPRC_ACTIVE', 1);
            })
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->where(DB::raw('COALESCE((MITMSPRC_PRC),0)'), '>', 0)
            ->where('STOCK', '>', 0);

        // if ($request->has('isITMCD') && $request->isITMCD == 1) {
        //     $RSHead->where('IS_ITMCD', 1);
        // }

        $RS = (clone $RSHead);

        if (!empty($request->searchValue)) {
            $RS->where('MITM_ITMNM', 'like', '%' . $request->searchValue . '%');
        }

        if ($request->has('dataOnly') && $request->dataOnly == 1) {
            return ['data' => $RS->get()];
        }

        return ['data' => $RS->paginate(50, [], 'page', $request->page)];
    }

    function searchAPITBL(Request $request)
    {
        if ($request->has('withStock') && $request->withStock == 1) {
            $columnMap = [
                'MITM_ITMCD',
                // 'MITM_ITMNM',
                DB::raw("CONCAT(MITM_ITMCD, ' (', MITM_ITMNM, ')' ) as MITM_ITMNM"),
                DB::raw("MITM_ITMNM as MITM_ITMNMREAL"),
                'MITM_SPEC',
                'MITM_MODEL',
                'MITM_STKUOM',
                'MITM_ITMCAT',
                'MITM_ITMTYPE',
                'MITM_BRAND',
                DB::raw('0 as LATEST_PRC'),
                DB::raw("0 AS DLV_STAT"),
                DB::raw("(
                    SELECT COALESCE(SUM(CITRN_ITMQT), 0)
                    FROM C_ITRN
                    WHERE CITRN_ITMCD = MITM_ITMCD
                    AND CITRN_LOCCD = 'WH1'
                ) as STOCK"),
                DB::raw("'tester1' AS STOCK_test"),
            ];
        } else {
            $columnMap = [
                'MITM_ITMCD',
                // 'MITM_ITMNM',
                DB::raw("CONCAT(MITM_ITMCD, ' (', MITM_ITMNM, ')' ) as MITM_ITMNM"),
                DB::raw("MITM_ITMNM as MITM_ITMNMREAL"),
                'MITM_SPEC',
                'MITM_MODEL',
                'MITM_STKUOM',
                'MITM_ITMCAT',
                'MITM_ITMTYPE',
                'MITM_BRAND',
                DB::raw('0 as LATEST_PRC'),
                DB::raw("0 AS DLV_STAT"),
                DB::raw("0 AS STOCK"),
                DB::raw("'tester2' AS STOCK_test"),
            ];
        }

        $columnsWithTrash = array_merge($columnMap, ['deleted_at']);
        $RSHead = M_ITM::on($this->dedicatedConnection)
            ->select($columnsWithTrash)
            ->where('MITM_BRANCH', Auth::user()->branch)
            // ->join('C_ITRN', 'MITM_ITMNM', '=', 'CITRN_ITMCD')
            ->groupBy(
                'MITM_ITMCD',
                'MITM_ITMNM',
                'MITM_SPEC',
                'MITM_MODEL',
                'MITM_STKUOM',
                'MITM_ITMCAT',
                'MITM_ITMTYPE',
                'MITM_BRAND'
            );

        // Default (neither flag) keeps trashed rows hidden for every existing
        // caller of this endpoint.
        if ($request->has('onlyTrashed') && $request->onlyTrashed) {
            $RSHead->onlyTrashed();
        } elseif ($request->has('withTrashed') && $request->withTrashed) {
            $RSHead->withTrashed();
        }
        // if ($request->has('isForServ') && $request->isForServ == 1) {
        //     $RSHead->where('MITM_ITMTYPE', 3);
        // }

        if (!empty($request->searchValue)) {
            $RSHead->where(DB::raw("CONCAT(MITM_ITMCD, ' (', MITM_ITMNM, ')' )"), 'like', '%' . $request->searchValue . '%');
            // ->orWhere(DB::raw("MITM_ITMCD"), 'like', '%' . $request->searchValue . '%');
        }

        if ($request->has('paginate')) {
            $RS = $RSHead;

            if ($request->paginate['sortBy']) {
                $RS->orderBy($request->paginate['sortBy']);
            }

            if (!empty($request->searchValue)) {
                $page = 1;
                $rowsPerPage = 100;
            } else {
                $page = $request->paginate['page'];
                $rowsPerPage = $request->paginate['rowsPerPage'];
            }

            return $RS->paginate($rowsPerPage, [], 'page', $page);
        }

        $RS = (clone $RSHead)->get();

        return ['data' => $RS];
    }

    function searchItemDyn(Request $request)
    {
        $DataSet = DB::connection($this->dedicatedConnection);
        $data = $DataSet->table('M_ITM_GRP')->select('*')
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->whereIn('IS_ITMCD', [1, 0]);

        if (
            count($request->filter) > 0 && count(array_filter($request->filter, function ($f) {
                return !empty($f['value']);
            })) > 0
        ) {
            foreach ($request->filter as $key => $value) {
                if (isset($value['value']) && $value['value'] !== "") {
                    $data->where($value['cols'], $value['param'], $value['param'] === 'like' ? "%{$value['value']}%" : $value['value']);
                }
            }
        }

        return $data->get()->toArray();
    }

    function seatchItemByLoc(Request $request)
    {
        $DataSet = DB::connection($this->dedicatedConnection);
        $data = $DataSet->table('M_ITM_GRP')->select(
            'MITM_ITMNM',
            'MITM_ITMNMREAL',
            'MITM_ITMTYPE',
            'MITM_STKUOM',
            'MITM_ITMCAT',
            'MITM_BRANCH',
            'MITM_BRAND',
            'MITM_SPEC',
            'MITM_MODEL',
            DB::raw('MAX(LATEST_PRC) as LATEST_PRC'),
            'CITRN_LOCCD',
            DB::raw('SUM(CASE WHEN id_reff IS NOT NULL THEN CITRN_ITMQT ELSE 0 END) as STOCK_BC'),
            DB::raw('SUM(CASE WHEN id_reff IS NULL THEN CITRN_ITMQT ELSE 0 END) as STOCK_NOBC'),
            DB::raw('SUM(CITRN_ITMQT) as STOCK')
        )
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->join('C_ITRN', 'MITM_ITMNM', 'CITRN_ITMCD')
            ->where('IS_ITMCD', 1)
            ->havingRaw('SUM(CITRN_ITMQT) > 0')
            ->groupBy(
                'MITM_ITMNM',
                'MITM_ITMNMREAL',
                'MITM_ITMTYPE',
                'MITM_STKUOM',
                'MITM_ITMCAT',
                'MITM_BRANCH',
                'MITM_BRAND',
                'MITM_SPEC',
                'MITM_MODEL',
                'CITRN_LOCCD'
            );

        if (
            count($request->filter) > 0 && count(array_filter($request->filter, function ($f) {
                return !empty($f['value']);
            })) > 0
        ) {
            foreach ($request->filter as $key => $value) {
                if (isset($value['value']) && $value['value'] !== "") {
                    $data->where($value['cols'], $value['param'], $value['param'] === 'like' ? "%{$value['value']}%" : $value['value']);
                }
            }
        }

        return $data->get()->toArray();
    }

    function update(Request $request)
    {
        // Same required-field contract as simpan(): 406 with the validator bag,
        // the shape the axios interceptor renders as a toast.
        $validator = Validator::make($request->all(), [
            'MITM_ITMNM' => 'required',
            'MITM_STKUOM' => 'required',
            'MITM_ITMTYPE' => 'required',
            'MITM_ITMCAT' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $affectedRow = M_ITM::on($this->dedicatedConnection)
            ->where('MITM_ITMCD', base64_decode($request->id))
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->update([
                'MITM_ITMNM' => $request->MITM_ITMNM,
                'MITM_STKUOM' => $request->MITM_STKUOM,
                'MITM_ITMTYPE' => $request->MITM_ITMTYPE,
                'MITM_BRAND' => $request->MITM_BRAND,
                // Both columns are nullable: an empty Model/Spec is stored as
                // NULL, not '-', so the UI shows an empty cell.
                'MITM_MODEL' => $request->MITM_MODEL ?: null,
                'MITM_SPEC' => $request->MITM_SPEC ?: null,
                'MITM_ITMCAT' => $request->MITM_ITMCAT,
                'MITM_COACD' => $request->MITM_COACD,
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    function report(Request $request)
    {
        $RS = M_ITM::on($this->dedicatedConnection)->select('*')->get()->toArray();
        if ($request->fileType === 'json') {
            return ['data' => $RS];
        } else {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('ITEM_MASTER');
            $sheet->freezePane('A2');
            $sheet->fromArray(array_keys($RS[0]), null, 'A1');
            $sheet->fromArray($RS, null, 'A2');
            $stringjudul = "Item Master Report " . date('Y-m-d H:i:s');
            foreach (range('A', 'Z') as $r) {
                $sheet->getColumnDimension($r)->setAutoSize(true);
            }
            $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
            $filename = $stringjudul;
            header('Content-Type: application/vnd.ms-excel');
            header('Content-Disposition: attachment;filename="' . $filename . '.xlsx"');
            header('Cache-Control: max-age=0');
            $writer->save('php://output');
        }
    }

    function getCategory()
    {
        $data = M_ITM::on($this->dedicatedConnection)
            ->select('MITM_ITMCAT')
            ->groupBy('MITM_ITMCAT')
            ->get()
            ->pluck('MITM_ITMCAT');

        return $data;
    }

    function exportExcel()
    {
        return Excel::download(
            new itemMasterExport(
                $this->dedicatedConnection
            ),
            'itemMasterExport.xlsx'
        );
    }

    function getLatestItemServiceCode()
    {
    }

    function bulkDelete(Request $request)
    {
        $responses = [];
        $failed = [];
        foreach ($request->ids as $id) {
            $res = $this->deleteItem($id, $request->forceDelete ?? false);
            if ($res instanceof \Illuminate\Http\JsonResponse) {
                // deleteItem answers 406 with the app-wide [[msg]] shape.
                $body = $res->getData(true);
                $failed[] = ['code' => $id, 'msg' => is_array($body) ? ($body[0][0] ?? 'Cannot delete this item') : (string) $body];
            }
            $responses[] = $res;
        }

        $allDeleted = count($failed) === 0;

        return [
            'status' => $allDeleted,
            'deleted' => count($request->ids) - count($failed),
            'failed' => $failed,
            'data' => $responses,
            'msg' => $allDeleted ? 'All items deleted' : 'Some items could not be deleted',
        ];
    }

    /**
     * Restore soft-deleted item master rows. POST item/restoreItem with either
     * {id: CODE} or {ids: [CODE, ...]}.
     */
    function restoreItem(Request $request)
    {
        $ids = array_values(array_filter((array) ($request->ids ?: [$request->id])));
        if (empty($ids)) {
            return response()->json(['msg' => 'No item code supplied', 'restored' => 0], 422);
        }

        $restored = [];
        $failed = [];
        $conn = M_ITM::on($this->dedicatedConnection);
        foreach ($ids as $id) {
            $count = $conn->withTrashed()
                ->where('MITM_ITMCD', $id)
                ->onlyTrashed()
                ->restore();
            if ($count > 0) {
                $restored[] = $id;
            } else {
                $failed[] = ['code' => $id, 'msg' => "Item $id is not deleted, nothing to restore"];
            }
        }

        if (empty($restored)) {
            return response()->json([
                'msg' => $failed[0]['msg'],
                'restored' => 0,
                'failed' => $failed,
            ], 404);
        }

        return [
            'msg' => count($restored) . ' item(s) restored',
            'restored' => count($restored),
            'codes' => $restored,
            'failed' => $failed,
        ];
    }

    function deleteItem($id, $force = false)
    {
        if (!$force) {
            $conn = DB::connection($this->dedicatedConnection);
            // Live ledger only: a fully reversed document soft-deletes its C_ITRN
            // rows without zeroing the sum, which used to block deletion forever.
            $stockExists = $conn->table('C_ITRN')
                ->where('CITRN_ITMCD', $id)
                ->whereNull('deleted_at')
                ->sum('CITRN_ITMQT');

            if ($stockExists != 0) {
                $uom = M_ITM::on($this->dedicatedConnection)
                    ->where('MITM_ITMCD', $id)
                    ->value('MITM_STKUOM');

                // Same body shape as every other 406 in this app: an array of
                // arrays. Both axios interceptors walk Object.values(...).map(v
                // => v.map(...)), so an object here throws and the operator
                // never sees the message at all.
                return response()->json([[
                    "Item $id masih punya stok " . (0 + $stockExists) . ' ' . ($uom ?: 'unit') . ', tidak bisa dihapus',
                ]], 406);
            }
        }

        $affectedRow = M_ITM::on($this->dedicatedConnection)
            ->where('MITM_ITMCD', '=', $id)
            ->delete();

        return ['msg' => $affectedRow ? 'Item Deleted !!' : 'No changes'];
    }
}
