<?php

namespace App\Http\Controllers;

use App\Models\BranchPaymentAccount;
use App\Models\COMPANY_BRANCH;
use App\Models\CompanyGroup;
use App\Models\CompanyGroupAccess;
use App\Models\Role;
use App\Models\M_COA;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Schema;

use App\Traits\gencodeTraits;
use App\Traits\ApprovalLogTraits;

class CompanyGroupController extends Controller
{
    use gencodeTraits, ApprovalLogTraits;
    protected $dedicatedConnection;

    public function __construct()
    {
        date_default_timezone_set('Asia/Jakarta');
    }

    function index()
    {
        $Configs = Config::get('database');
        $ConnectionList = [];
        foreach ($Configs['connections'] as $key => $value) {
            if (str_contains($key, 'jos')) {
                $ConnectionList[] = $key;
            }
        }
        return view('company_group', ['connections' => $ConnectionList, 'companies' => CompanyGroup::all(), 'roles' => Role::all()]);
    }

    static function getRoleBasedOnCompanyGroup($dedicatedConnection)
    {
        $rsCGRole = CompanyGroupAccess::select('role_name', 'description')
            ->leftJoin('roles', 'role_name', '=', 'name')
            ->where('nick_name', Auth::user()->nick_name)
            ->where('connection', $dedicatedConnection)
            ->whereNull('deleted_at')
            ->first();

        if (empty($rsCGRole)) {
            Auth::logout();
            return redirect()->route('login')->withErrors(['message' => 'Session expired. Please log in again.']);
        }

        return ['code' => $rsCGRole->role_name, 'name' => $rsCGRole->description];
    }

    function search()
    {
        return ['data' => CompanyGroup::all()];
    }

    function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|unique:App\Models\CompanyGroup',
            'address' => 'required|unique:App\Models\CompanyGroup',
            'phone' => 'required',
            'fax' => 'required',
            'alias_code' => 'required',
            'alias_group_code' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        CompanyGroup::create([
            'name' => $request->name,
            'address' => $request->address,
            'connection' => $request->connection,
            'phone' => $request->phone,
            'fax' => $request->fax,
            'alias_code' => $request->alias_code,
            'alias_group_code' => $request->alias_group_code,
        ]);
        return ['msg' => 'OK'];
    }

    function update(Request $request)
    {
        $affectedRow = CompanyGroup::where('id', base64_decode($request->id))
            ->update([
                'name' => $request->name,
                'address' => $request->address,
                'connection' => $request->connection,
                'phone' => $request->phone,
                'fax' => $request->fax,
                'alias_code' => $request->alias_code,
                'alias_group_code' => $request->alias_group_code,
            ]);

        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    /**
     * Root-only PPN switch. Deliberately separate from update(): the ordinary
     * company update path must not be able to carry a privileged tax flag.
     */
    function updateTax(Request $request)
    {
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->activeConnection());
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        if ($activeRole['code'] !== 'root') {
            abort(403);
        }

        $validator = Validator::make($request->all(), [
            'flg_ppn' => 'nullable|in:0,1',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $RSCompany = CompanyGroup::where('id', base64_decode($request->id))->first();
        if (empty($RSCompany)) {
            return response()->json(['message' => 'Company not found'], 404);
        }

        // Turning the switch off writes 0, never NULL, so the value is explicit.
        $new = (int) $request->flg_ppn;
        $old = $RSCompany->flg_ppn;

        CompanyGroup::where('id', $RSCompany->id)->update(['flg_ppn' => $new]);

        if ((int) $old !== $new) {
            $this->approvalLog(
                'CG_TAX',
                $RSCompany->connection,
                self::APRV_REVISED,
                note: 'flg_ppn ' . var_export($old, true) . ' -> ' . $new,
                meta: ['flg_ppn' => ['from' => $old, 'to' => $new], 'by' => Auth::user()->nick_name],
                cg: $RSCompany->connection
            );
        }

        return ['msg' => 'OK', 'flg_ppn' => $new];
    }

    /**
     * The active company connection, from the encrypted session cookie only.
     * Never from a request parameter: a caller who can name a company in the
     * request must not be able to change which company's policy applies.
     */
    private function activeConnection(): ?string
    {
        return \App\Support\CompanyConnection::resolve($_COOKIE['CGID'] ?? '');
    }

    /**
     * The connection for this request's data queries, or a 400 before any
     * query runs. Never falls back to the default connection: '-' is a data
     * sentinel, not a connection name, and the default db belongs to another
     * company group - reading it would show the wrong tenant's rows.
     */
    private function requireDedicatedConnection(): string
    {
        $connection = $this->activeConnection();

        if ($connection === null) {
            abort(400, 'No company group selected. Pick a company group and try again.');
        }

        return $connection;
    }

    function loadByNickName(Request $request)
    {
        $RS = CompanyGroupAccess::select(["COMPANY_GROUP_ACCESSES.id", "users.nick_name", "users.email", "COMPANY_GROUPS.name", "COMPANY_GROUP_ACCESSES.connection", "roles.description", "role_name"])
            ->leftJoin("users", "COMPANY_GROUP_ACCESSES.nick_name", "=", "users.nick_name")
            ->leftJoin("COMPANY_GROUPS", "COMPANY_GROUP_ACCESSES.connection", "=", "COMPANY_GROUPS.connection")
            ->leftJoin("roles", "roles.name", "=", "COMPANY_GROUP_ACCESSES.role_name")
            ->where('COMPANY_GROUP_ACCESSES.nick_name', base64_decode($request->id))
            ->whereNull('COMPANY_GROUP_ACCESSES.deleted_at')
            ->get();

        foreach ($RS as &$r) {
            $r->connection = Crypt::encryptString($r->connection);
        }
        unset($r);

        return ['data' => $RS];
    }

    function saveAccess(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nick_name' => 'required',
            'connection' => 'required',
            'role_name' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        if (
            DB::table('COMPANY_GROUP_ACCESSES')
                ->where('nick_name', $request->nick_name)
                ->where('connection', $request->connection)
                ->whereNull('deleted_at')
                ->count() > 0
        ) {
            return response()->json(['message' => 'Already registered'], 406);
        }

        CompanyGroupAccess::create([
            'nick_name' => $request->nick_name,
            'connection' => $request->connection,
            'role_name' => $request->role_name,
            'created_by' => Auth::user()->nick_name,
        ]);
        return ['msg' => 'OK'];
    }

    function deleteAccess(Request $request)
    {
        $affectedRow = CompanyGroupAccess::where('id', $request->id)->whereNull('deleted_at')
            ->update(['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => Auth::user()->nick_name]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    function formAPI()
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();

        $SelectedCompany = COMPANY_BRANCH::on($this->dedicatedConnection)->select('*')
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        if (empty($SelectedCompany)) {
            abort(404, 'This company group has no branch record for your branch.');
        }

        $SelectedCompany = $SelectedCompany->toArray();

        $getApprovalList = $this->getGencode(base64_encode('APPROVAL_LIST_MASTER'), '', Crypt::encryptString($this->dedicatedConnection));

        $approval = [];
        foreach ($getApprovalList as $keyList => $valueList) {
            $getApproval = $this->getGencode(base64_encode('APPROVAL_SETUP_' . strtoupper($valueList['MGECD_VALUE'])), '', Crypt::encryptString($this->dedicatedConnection));
            if (!empty($getApproval)) {
                foreach ($getApproval as $key => $value) {
                    $approval[$value['MGECD_VALUE']] = json_decode($value['MGECD_DESC'], true);
                }
            } else {
                $approval[$valueList['MGECD_VALUE']] = [];
            }
        }

        return array_merge($SelectedCompany, ['approval' => $approval]);
    }

    function form()
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();

        $SelectedCompany = COMPANY_BRANCH::on($this->dedicatedConnection)->select('*')
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        return view('tribinapp_layouts', ['routeApp' => 'company']);

        return view('master.company', ['SelectedCompany' => $SelectedCompany]);
    }

    function updateBranch(Request $request)
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();
        if ($request->id === '-') {
            $ResponseDB = COMPANY_BRANCH::on($this->dedicatedConnection)->create([
                'created_by' => Auth::user()->nick_name,
                'BRANCH' => Auth::user()->branch,
                'connection' => $this->dedicatedConnection,
                'name' => $request->name,
                'address' => $request->address,
                'phone' => $request->phone,
                'fax' => $request->fax,
                'invoice_letter_id' => $request->invoice_letter_id,
                'quotation_letter_id' => $request->quotation_letter_id,
                'letter_head' => $request->letter_head,
            ]);
            $message = 'Saved';
            $id = $ResponseDB->id;
        } else {
            COMPANY_BRANCH::on($this->dedicatedConnection)->where('id', $request->id)
                ->update([
                    'updated_by' => Auth::user()->nick_name,
                    'name' => $request->name,
                    'address' => $request->address,
                    'phone' => $request->phone,
                    'fax' => $request->fax,
                    'invoice_letter_id' => $request->invoice_letter_id,
                    'quotation_letter_id' => $request->quotation_letter_id,
                    'letter_head' => $request->letter_head,
                ]);
            $message = 'Updated';
            $id = $request->id;
        }


        if ($request->has('approval')) {
            foreach (array_keys($request->approval) as $key => $value) {
                $data = [
                    'MGECD_CODE' => 'APPROVAL_SETUP_' . strtoupper($value),
                    'MGECD_VALUE' => $value,
                    'MGECD_CG' => Crypt::encryptString($request->connection),
                    'MGECD_DESC' => json_encode($request->approval[$value]),
                    'MGECD_ACTIVE' => 1,
                ];

                $this->saveGencode(new Request([
                    'data' => [$data]
                ]));
            }
        }

        return ['msg' => $message, 'id' => $id];
    }

    function savePaymentAccount(Request $request)
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();

        $validator = Validator::make($request->all(), [
            'bank_name' => 'required',
            'bank_account_name' => 'required',
            'bank_account_number' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        BranchPaymentAccount::on($this->dedicatedConnection)->updateOrCreate([
            'id' => $request->id,
        ], [
            'connection' => $this->dedicatedConnection,
            'BRANCH' => Auth::user()->branch,
            'bank_name' => $request->bank_name,
            'bank_account_name' => $request->bank_account_name,
            'bank_account_number' => $request->bank_account_number,
            'created_by' => Auth::user()->nick_name,
        ]);

        return ['msg' => 'Saved successfully'];
    }

    function deletePaymentAccountCompanyBranch(Request $request)
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();

        BranchPaymentAccount::on($this->dedicatedConnection)->where('id', $request->id)
            ->update([
                'deleted_at' => date('Y-m-d H:i:s'),
                'deleted_by' => Auth::user()->nick_name,
            ]);
        return ['msg' => 'deleted'];
    }

    function getPaymentAccountCompanyBranch()
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();
        $Accounts = BranchPaymentAccount::on($this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->with('coa')
            ->whereNull('deleted_at')
            ->get();

        return ['data' => $Accounts];
    }

    function sendAccToCOA(Request $request)
    {
        $this->dedicatedConnection = $this->requireDedicatedConnection();

        $validator = Validator::make($request->all(), [
            'bank_account_number' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        M_COA::on($this->dedicatedConnection)
            ->updateOrCreate([
                'MCOA_COACD' => $request->bank_account_number,
            ], [
                'MCOA_COACD' => $request->bank_account_number,
                'MCOA_COANM' => $request->bank_name . '-' . $request->bank_account_name,
                'MCOA_BRANCH' => Auth::user()->branch,
                'MCOA_TYPE' => 'INC',
                'MCOA_CURR' => 'IDR'
            ]);

        return ['msg' => 'Saved successfully'];
    }

    function getNowCG()
    {
        return \App\Support\CompanyConnection::resolve($_COOKIE['CGID'] ?? '');
    }

    /**
     * Master tables this endpoint is allowed to copy. It is a destructive copy
     * between company databases, so the request must never name a table: only
     * assignConditions.vue calls this, with exactly these two.
     */
    private const TRANSFERABLE_TABLES = ['M_COND_GROUP', 'M_CONDITIONS'];

    function transferData(Request $request)
    {
        // Root-only, and before anything touches a connection. The role lives
        // in COMPANY_GROUP_ACCESSES for the active CG, not on the user row.
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->activeConnection());

        // The resolver logs the identity out and hands back a redirect when the
        // cookie names a CG it has no access row for. Return it; never read
        // ['code'] off it (updateTax() above has that latent bug).
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        if ($activeRole['code'] !== 'root') {
            abort(403);
        }

        $table = $request->table;

        if (!is_string($table) || !in_array($table, self::TRANSFERABLE_TABLES, true)) {
            return response()->json([["Table {$table} is not transferable !"]], 406);
        }

        $connections = config('database.connections');

        foreach ([$request->frCG, $request->toCG] as $connection) {
            if (!is_string($connection) || !array_key_exists($connection, $connections)) {
                return response()->json([["Unknown database connection !"]], 406);
            }
        }

        $tableFrom = DB::connection($request->frCG)->table($request->table);

        if (empty((clone $tableFrom)->first())) {
            return response()->json([["Table {$request->table} data is empty on origin db !"]], 406);
        }

        if (!Schema::connection($request->toCG)->hasTable($request->table)) {
            return response()->json([["Table {$request->table} not found on destination db !"]], 406);
        }

        $rows = json_decode(json_encode((clone $tableFrom)->get()), true);

        // delete(), not truncate(): truncate is DDL and cannot be rolled back.
        // Wrapped so a failing insert leaves the destination as it was.
        DB::connection($request->toCG)->transaction(function () use ($request, $rows) {
            $tableTo = DB::connection($request->toCG)->table($request->table);
            (clone $tableTo)->delete();

            foreach ($rows as $value) {
                (clone $tableTo)->insert($value);
            }
        });

        return [
            'message' => 'Transfer success'
        ];
    }
}
