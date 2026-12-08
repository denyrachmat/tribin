<?php

namespace App\Http\Controllers;

use App\Exports\acc\journalReportExport;
use Illuminate\Http\Request;
use App\Models\T_SLOHEAD;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\Factory;
use App\Models\T_GLHIST;
use Maatwebsite\Excel\Facades\Excel;

use App\Exports\acc\glReportExport;

class AccountingIFController extends Controller
{
    // The trait method and this controller's action share the name featureList;
    // alias the trait one so both exist (the class method wins unaliased).
    use \App\Traits\accTraits {
        featureList as accFeatureList;
    }

    protected $dedicatedConnection;

    public function __construct()
    {
        // Tolerate a missing/unreadable CGID instead of throwing in the
        // constructor: an unauthorised request must get a controlled 403 from
        // featureList, not a 500 before the middleware can reject it.
        $raw = $_COOKIE['CGID'] ?? '';

        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($raw);
    }

    public function index() {
        return view('tribinapp_layouts', ['routeApp' => 'accIF']);
    }

    /**
     * Server-side proxy for the ACC feature list.
     *
     * The API key stays on the server: the browser asks this endpoint, this
     * endpoint signs the request. cg_code must match the company group the
     * session is signed into (CGID cookie), otherwise 403 and no outgoing call.
     */
    public function featureList(Request $request) {
        // CGID is written by the SPA as a browser cookie holding the encrypted
        // company-group payload, and every other method here reads the raw
        // $_COOKIE value. Keep that single source of truth.
        $raw = $_COOKIE['CGID'] ?? ($request->cookie('CGID') ?: '');

        try {
            $authorizedCG = Crypt::decryptString((string) $raw);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Invalid company group session'], 403);
        }

        $cgCode = (string) $request->query('cg_code', '');

        if ($authorizedCG === '' || $cgCode === '' || !hash_equals($authorizedCG, $cgCode)) {
            return response()->json(['error' => 'Company group not authorized'], 403);
        }

        // Never build the tenant connection from user input; use the value
        // that the CGID cookie vouches for.
        return $this->featureListProxy($authorizedCG, $cgCode);
    }

    /**
     * Thin wrapper so the trait method name (required by the card) does not
     * collide with this controller action.
     */
    private function featureListProxy($conn, $cgCode) {
        return $this->accFeatureList($conn, $cgCode);
    }

    public function searchAPI(Request $request) : Array {
        $data = DB::connection($this->dedicatedConnection)->table('V_UNREG_ACCT_DATA');

        if (!empty($request->searchValue)) {
            $data = (clone $data)->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        return ['data' => $data->get()];
    }

    public function submitClosing($date) {
        $data = DB::connection($this->dedicatedConnection)->table('V_UNREG_ACCT_DATA')
            ->where('EFFDATE', '<=', $date)
            ->get();

            $insertedData = [];
        foreach ($data as $key => $value) {
            $insertedData = T_GLHIST::on(($this->dedicatedConnection))->create([
                'GLHIST_ACC' => $value->TYPE_TRANS == 'INC-SLS' ? '40100' : '61000',
                'GLHIST_AMT' => $value->ITMQT * $value->ITMPRC,
                'GLHIST_CURR' => $value->CURR,
                'GLHIST_DESC' => '',
                'GLHIST_DOC' => $value->DOCCD,
                'GLHIST_EFFDT' => $date,
                'GLHIST_CRDT' => $value->CRDATE,
                'GLHIST_DOCTYPE' => $value->TYPE_TRANS,
                'GLHIST_ITMCD' => $value->ITMCD
            ]);
        }

        return [
            'status' => true,
            'msg' => 'Success',
            'data' => $insertedData
        ];
    }

    public function glreportform() {
        return view('tribinapp_layouts', ['routeApp' => 'glReport']);
    }

    public function journalreportform() {
        return view('tribinapp_layouts', ['routeApp' => 'journalReport']);
    }

    public function exportGLReport(Request $request) {
        return Excel::download(new glReportExport(
            $this->dedicatedConnection,
            $request->accFr,
            $request->accTo,
            empty($request->dateFr) ? '1970-01-01' : $request->dateFr,
            empty($request->dateTo) ? '2999-12-31' : $request->dateTo,
        )
        , 'glExport.xlsx');
    }

    public function exportJournalReport(Request $request) {
        return Excel::download(new journalReportExport(
            $this->dedicatedConnection,
            empty($request->dateFr) ? '1970-01-01' : $request->dateFr,
            empty($request->dateTo) ? '2999-12-31' : $request->dateTo,
        )
        , 'journalExport.xlsx');
    }
}
