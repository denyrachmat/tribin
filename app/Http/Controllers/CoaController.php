<?php

namespace App\Http\Controllers;

use App\Models\CompanyGroup;
use App\Models\M_COA;
use App\Models\M_COA_MAP;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CoaController extends Controller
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
        return view('tribinapp_layouts', ['routeApp' => 'coa']);
        return view('master.coa', [
            'companies' => CompanyGroup::select('*')->where('connection', '!=', $this->dedicatedConnection)->get(),
            'CurrentCompanies' => CompanyGroup::select('*')->where('connection', $this->dedicatedConnection)->get()
        ]);
    }

    public function importFromAnotherCompany(Request $request)
    {
        $from = \App\Support\CompanyConnection::conn($request->fromConnection, $this->dedicatedConnection);
        $currentDBName = DB::connection($this->dedicatedConnection)->getDatabaseName();
        $RS = DB::connection($from)->table('M_COA AS A')
            ->select('A.*')
            ->leftJoin($currentDBName . '.M_COA AS B', 'A.MCOA_COACD', '=', 'B.MCOA_COACD')
            ->where('A.MCOA_BRANCH',  Auth::user()->branch)
            ->whereNull('B.MCOA_COACD');
        $RSTosave = json_decode(json_encode($RS->get()), true);
        if (!empty($RSTosave)) {
            M_COA::on($this->dedicatedConnection)->insert($RSTosave);
            return ['message' => 'Done, ' . count($RSTosave) . ' imported'];
        } else {
            return ['message' => 'no new data'];
        }
    }

    public function simpan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'MCOA_COACD' => 'required',
            // 'MCOA_COACD' => [
            //     Rule::unique($this->dedicatedConnection . '.M_COA', 'MCOA_COACD')->where('MCOA_BRANCH', Auth::user()->branch)
            // ],
            'MCOA_COANM' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        M_COA::on($this->dedicatedConnection)->updateOrCreate([
            'MCOA_COACD' => $request->MCOA_COACD,
        ],[
            'MCOA_COACD' => $request->MCOA_COACD,
            'MCOA_COANM' => $request->MCOA_COANM,
            'MCOA_CURR' => $request->MCOA_CURR,
            'MCOA_TYPE' => $request->MCOA_TYPE,
            'MCOA_BRANCH' => Auth::user()->branch
        ]);

        if($request->has('det') && count($request->det) > 0) {
            M_COA_MAP::on($this->dedicatedConnection)->where('MCOAM_H_COACD', $request->MCOA_COACD)->delete();
            foreach ($request->det as $key => $value) {
                M_COA_MAP::on($this->dedicatedConnection)->create([
                    'MCOAM_H_COACD' => $request->MCOA_COACD,
                    'MCOAM_CR_COACD' => $value['MCOAM_CR_COACD'],
                    'MCOAM_DB_COACD' => $value['MCOAM_DB_COACD'],
                    'MCOAM_DESC' => $value['MCOAM_DESC'],
                ]);
            }
        }

        return ['msg' => 'OK'];
    }

    function search(Request $request)
    {
        $columnMap = [
            'MCOA_COACD',
            'MCOA_COANM',
        ];
        $RS = M_COA::on($this->dedicatedConnection)->select('*')
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('MCOA_BRANCH', Auth::user()->branch)
            ->get();
        return ['data' => $RS];
    }

    function searchAPI(Request $request)
    {
        // $columnMap = [
        //     'MCOA_COACD',
        //     'MCOA_COANM',
        // ];
        $RS = M_COA::on($this->dedicatedConnection)
            ->select(
                'MCOA_COACD',
                'MCOA_COANM',
                DB::raw("CONCAT(MCOA_COANM, ' - ', MCOA_COACD) AS MCOA_COANM_COMB"),
                'MCOA_TYPE',
                'MCOA_CURR',
                DB::raw("CASE WHEN (SELECT COUNT(*) FROM M_COA_MAP WHERE MCOAM_H_COACD = MCOA_COACD) > 0
                    THEN 'COMPLETE'
                    ELSE 'PARTIAL'
                END AS MAP_PARAM
                ")
            )
            ->with('map');

        if (!empty($request->searchCol) && !empty($request->searchValue)) {
            $RS = (clone $RS)->where($request->searchCol, 'like', (string)$request->searchValue . '%');

            if ($request->searchCol == 'MCOA_COACD') {
                $RS->orWhere('MCOA_COANM', 'like', (string)$request->searchValue . '%');
            }
        }

        return ['data' => $RS->get()->toArray()];

        $hasil = [];
        foreach ($RS->get()->toArray() as $key => $value) {
            $dataMap = M_COA_MAP::on($this->dedicatedConnection)->where('MCOAM_H_COACD', $value['MCOA_COACD'])->get();

            if (count($dataMap) === 0) {
                $hasil[] = array_merge($value, [
                    'det' => $dataMap
                ]);
            }
        }

        return ['data' => $hasil];
    }

    function searchAPISingle(Request $request)
    {
        // $columnMap = [
        //     'MCOA_COACD',
        //     'MCOA_COANM',
        // ];
        $RS = M_COA::on($this->dedicatedConnection)
            ->select(
                'MCOA_COACD',
                'MCOA_COANM',
                DB::raw("CONCAT(MCOA_COANM, ' - ', MCOA_COACD) AS MCOA_COANM_COMB"),
                'MCOA_TYPE',
                'MCOA_CURR',
                DB::raw("CASE WHEN (SELECT COUNT(*) FROM M_COA_MAP WHERE MCOAM_H_COACD = MCOA_COACD) > 0
                    THEN 'COMPLETE'
                    ELSE 'PARTIAL'
                END AS MAP_PARAM
                ")
            )->doesnthave('map');

        if (!empty($request->searchCol) && !empty($request->searchValue)) {
            $RS = (clone $RS)->where($request->searchCol, 'like', (string)$request->searchValue . '%');

            if ($request->searchCol == 'MCOA_COACD') {
                $RS->orWhere('MCOA_COANM', 'like', (string)$request->searchValue . '%');
            }
        }


        return ['data' => $RS->get()->toArray()];

        $hasil = [];
        foreach ($RS->get()->toArray() as $key => $value) {
            $dataMap = M_COA_MAP::on($this->dedicatedConnection)->where('MCOAM_H_COACD', $value['MCOA_COACD'])->get();

            if (count($dataMap) === 0) {
                $hasil[] = array_merge($value, [
                    'det' => $dataMap
                ]);
            }
        }

        return ['data' => $hasil];
    }

    function searchAPIGroup(Request $request)
    {
        $RS = M_COA::on($this->dedicatedConnection)
            ->select(
                'MCOA_COACD',
                'MCOA_COANM',
                DB::raw("CONCAT(MCOA_COANM, ' - ', MCOA_COACD) AS MCOA_COANM_COMB"),
                'MCOA_TYPE',
                'MCOA_CURR',
                DB::raw("CASE WHEN (SELECT COUNT(*) FROM M_COA_MAP WHERE MCOAM_H_COACD = MCOA_COACD) > 0
                    THEN 'COMPLETE'
                    ELSE 'PARTIAL'
                END AS MAP_PARAM
                ")
            )->whereHas('map');

        if (!empty($request->searchCol) && !empty($request->searchValue)) {
            $RS = (clone $RS)->where($request->searchCol, 'like', (string)$request->searchValue . '%');

            if ($request->searchCol == 'MCOA_COACD') {
                $RS->orWhere('MCOA_COANM', 'like', (string)$request->searchValue . '%');
            }
        }

        $hasil = [];
        foreach ($RS->get()->toArray() as $key => $value) {
            $dataMap = M_COA_MAP::on($this->dedicatedConnection)
                ->where('MCOAM_H_COACD', $value['MCOA_COACD'])
                ->with('getcoacredit')
                ->with('getcoadebit')
                ->get();

            if (count($dataMap) > 0) {
                $hasil[] = array_merge($value, [
                    'det' => $dataMap
                ]);
            }
        }

        return ['data' => $hasil];
    }

    function update(Request $request)
    {
        $affectedRow = M_COA::on($this->dedicatedConnection)
            ->where('MCOA_COACD', base64_decode($request->id))
            ->where('MCOA_BRANCH', Auth::user()->branch)
            ->update([
                'MCOA_COANM' => $request->MCOA_COANM
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    function delete($id)
    {
        M_COA_MAP::on($this->dedicatedConnection)
            ->where('MCOAM_H_COACD', base64_decode($id))
            ->delete();

        $affectedRow = M_COA::on($this->dedicatedConnection)
            ->where('MCOA_COACD', base64_decode($id))
            ->delete();

        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }
}
