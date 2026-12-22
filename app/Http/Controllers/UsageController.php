<?php

namespace App\Http\Controllers;

use App\Models\CompanyGroup;
use App\Models\M_USAGE;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UsageController extends Controller
{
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

    function index()
    {
        return view('master.usage', [
            'companies' => CompanyGroup::select('*')->where('connection', '!=', $this->dedicatedConnection)->get(),
            'CurrentCompanies' => CompanyGroup::select('*')->where('connection', $this->dedicatedConnection)->get()
        ]);
    }

    public function importFromAnotherCompany(Request $request)
    {
        $from = \App\Support\CompanyConnection::conn($request->fromConnection, $this->dedicatedConnection);
        $currentDBName = DB::connection($this->dedicatedConnection)->getDatabaseName();
        $RS = DB::connection($from)->table('M_USAGE AS A')
            ->select('A.*')
            // ->leftJoin($currentDBName . '.M_USAGE AS B', 'A.MUSAGE_CD', '=', 'B.MUSAGE_CD')
            ->leftJoin($currentDBName . '.M_USAGE as B', function ($join) {
                $join->on('A.MUSAGE_CD', '=', DB::raw('B.MUSAGE_CD COLLATE utf8mb4_unicode_ci'));
            })
            ->where('A.MUSAGE_BRANCH',  Auth::user()->branch)
            ->whereNull('B.MUSAGE_CD');

        $RSTosave = json_decode(json_encode($RS->get()), true);

        // return $RSTosave;
        if (!empty($RSTosave)) {
            foreach ($RSTosave as $key => $value) {
                M_USAGE::on($this->dedicatedConnection)->updateOrCreate([
                    'id' => $value['id']
                ],$value);
            }
            return ['message' => 'Done, ' . count($RSTosave) . ' imported'];
        } else {
            return ['message' => 'no new data'];
        }
    }

    public function simpan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'MUSAGE_CD' => 'required',
            'MUSAGE_CD' => [
                Rule::unique($this->dedicatedConnection . '.M_USAGE', 'MUSAGE_CD')->where('MUSAGE_BRANCH', Auth::user()->branch)
            ],
            'MUSAGE_ALIAS' => 'required',
            'MUSAGE_DESCRIPTION' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        M_USAGE::on($this->dedicatedConnection)->create([
            'created_by' => Auth::user()->nick_name,
            'MUSAGE_CD' => $request->MUSAGE_CD,
            'MUSAGE_ALIAS' => $request->MUSAGE_ALIAS,
            'MUSAGE_DESCRIPTION' => $request->MUSAGE_DESCRIPTION,
            'MUSAGE_BRANCH' => Auth::user()->branch
        ]);

        return ['msg' => 'OK'];
    }

    function search(Request $request)
    {
        $columnMap = [
            'MUSAGE_CD',
            'MUSAGE_ALIAS',
        ];
        $RS = M_USAGE::on($this->dedicatedConnection)->select('*')
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('MUSAGE_BRANCH', Auth::user()->branch)
            ->get();
        return ['data' => $RS];
    }

    function searchAPI(Request $request)
    {
        $columnMap = [
            'MUSAGE_CD',
            'MUSAGE_ALIAS',
        ];
        $RSHead = M_USAGE::on($this->dedicatedConnection)->select('*', DB::raw('CONCAT(MUSAGE_ALIAS, " (" ,MUSAGE_DESCRIPTION, ")") AS MUSAGE_DESCALL'))
            ->where('MUSAGE_BRANCH', Auth::user()->branch);
            // ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')

        if (!empty($request->searchValue)) {
            $RS = (clone $RSHead)->where(DB::raw('CONCAT(MUSAGE_ALIAS, " (" ,MUSAGE_DESCRIPTION, ")")'), 'like', '%' . $request->searchValue . '%')->get();
        } else {
            $RS = (clone $RSHead)->get();
        }
        return ['data' => $RS];
    }

    function update(Request $request)
    {
        $affectedRow = M_USAGE::on($this->dedicatedConnection)
            ->where('MUSAGE_CD', base64_decode($request->id))
            ->where('MUSAGE_BRANCH', Auth::user()->branch)
            ->update([
                'MUSAGE_ALIAS' => $request->MUSAGE_ALIAS,
                'MUSAGE_DESCRIPTION' => $request->MUSAGE_DESCRIPTION
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }
}
