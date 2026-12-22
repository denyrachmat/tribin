<?php

namespace App\Http\Controllers;

use App\Models\ApprovalHistory;
use App\Models\C_SPK;
use App\Models\CompanyGroup;
use App\Models\M_BRANCH;
use App\Models\T_DLVORDHEAD;
use App\Models\T_PCHORDHEAD;
use App\Models\T_PCHREQHEAD;
use App\Models\T_QUOHEAD;
use App\Models\T_SLO_DRAFT_HEAD;
use App\Models\T_SLOHEAD;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\T_SRV_HEAD;
use App\Models\T_SRV_DET;
use App\Traits\StockAdjustmentTraits;
use App\Traits\StockTakeApprovalTraits;
use App\Models\T_LOC_REQ;

class HomeController extends Controller
{
    use StockAdjustmentTraits, StockTakeApprovalTraits;

    protected $dedicatedConnection;
    public function __construct()
    {
        // CompanyConnection::resolve() decrypts the cookie and only returns a
        // name that exists in config('database.connections'). A malformed,
        // unknown or absent cookie resolves to null and falls back to the '-'
        // sentinel, which is itself a real COMPANY_GROUP_ACCESSES.connection
        // value. Never let a DecryptException escape the constructor: it would
        // 500 before the auth middleware could redirect.
        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($_COOKIE['CGID'] ?? '') ?? '-';
    }
    /**
     * The active company connection, from the encrypted session cookie only.
     * Mirrors CompanyGroupController::activeConnection().
     */
    private function activeConnection(): ?string
    {
        return \App\Support\CompanyConnection::resolve($_COOKIE['CGID'] ?? '');
    }

    /**
     * The connection for this request's data queries, or a 400 before any query
     * runs. Never falls back to the default connection: '-' is a data sentinel,
     * not a connection name, and the default db belongs to another company
     * group - reading it would show the wrong tenant's rows.
     *
     * Returns a JSON 400 instead of abort(400) because every caller here is an
     * API endpoint consumed by axios or $.ajax with dataType 'json'; an HTML
     * error page is unreadable there. Callers follow the file's existing
     * `if (!is_...) return` idiom.
     *
     * The '-' sentinel stays usable as a COMPANY_GROUP_ACCESSES lookup key
     * (getRoleBasedOnCompanyGroup) - it is only ever rejected as a connection.
     */
    private function requireDedicatedConnection()
    {
        $connection = $this->activeConnection();

        if ($connection === null) {
            return response()->json(['message' => 'No company group selected. Pick a company group and try again.'], 400);
        }

        return $connection;
    }

    function index()
    {
        // The auth middleware normally catches this, but index() dereferences
        // Auth::user() below, so a logged-out request must redirect here too
        // instead of throwing on null.
        if (!Auth::check()) {
            return redirect()->route('login')->withErrors(['message' => 'Session expired. Please log in again.']);
        }
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        // The resolver logs the user out and returns a RedirectResponse when the
        // cookie names a CG with no access row. Pass it through untouched.
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        $Branches = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();
        return view('tribinapp_layouthome', ['routeApp' => 'dashboard', 'activeRoleDescription' => $activeRole['name'], 'BranchName' => $Branches ? $Branches->MBRANCH_NM : '-']);
        // return view('home', ['activeRoleDescription' => $activeRole['name'], 'BranchName' => $Branches ? $Branches->MBRANCH_NM : '-']);
    }

    function supportDashboard()
    {
        $connection = $this->requireDedicatedConnection();
        if (!is_string($connection)) {
            return $connection;
        }
        $this->dedicatedConnection = $connection;

        $data = [];

        # Quotation yang sudah dibuat
        $RSQuotationDeatail = DB::connection($this->dedicatedConnection)->table('T_QUODETA')
            ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD")
            ->groupBy("TQUODETA_QUOCD")
            ->whereNull('deleted_at');
        $RSQuoation = T_QUOHEAD::on($this->dedicatedConnection)->select(DB::raw("TQUO_QUOCD,max(TTLDETAIL) TTLDETAIL, max(T_QUOHEAD.created_at) CREATED_AT,max(TQUO_SBJCT) TQUO_SBJCT"))
            ->joinSub($RSQuotationDeatail, 'dt', function ($join) {
                $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD");
            })
            ->count();
        $data['createdQuotations'] = $RSQuoation;

        # Quotation yang sudah disetujui
        $RSQuotationDeatail = DB::connection($this->dedicatedConnection)->table('T_QUODETA')
            ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD")
            ->groupBy("TQUODETA_QUOCD")
            ->whereNull('deleted_at');
        $RSQuoation = T_QUOHEAD::on($this->dedicatedConnection)->select(DB::connection($this->dedicatedConnection)->raw("TQUO_QUOCD,max(TTLDETAIL) TTLDETAIL, max(T_QUOHEAD.created_at) CREATED_AT,max(TQUO_SBJCT) TQUO_SBJCT"))
            ->joinSub($RSQuotationDeatail, 'dt', function ($join) {
                $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD");
            })
            ->whereNotNull("TQUO_APPRVDT")
            ->count();
        $data['approvedQuotations'] = $RSQuoation;

        # Waktu terakhir operasi quotation
        $data['lastCreatedQuotationDateTime'] = DB::connection($this->dedicatedConnection)->table('T_QUOHEAD')->max('created_at');

        # Sales yang sudah dibuat
        $RSSalesDeatail = DB::connection($this->dedicatedConnection)->table('T_SLODETA')
            ->selectRaw("COUNT(*) TTLDETAIL, TSLODETA_SLOCD")
            ->groupBy("TSLODETA_SLOCD")
            ->whereNull('deleted_at');
        $RSSales = T_SLOHEAD::on($this->dedicatedConnection)->select(DB::connection($this->dedicatedConnection)->raw("TSLO_SLOCD,max(TTLDETAIL) TTLDETAIL, max(T_SLOHEAD.created_at) CREATED_AT"))
            ->joinSub($RSSalesDeatail, 'dt', function ($join) {
                $join->on("TSLO_SLOCD", "=", "TSLODETA_SLOCD");
            })
            ->count();
        $data['createdSales'] = $RSSales;

        # Waktu terakhir operasi sales order
        $data['lastCreatedSODateTime'] = DB::connection($this->dedicatedConnection)->table('T_SLOHEAD')->max('created_at');
        return ['data' => $data];
    }

    function notifications()
    {
        $connection = $this->requireDedicatedConnection();
        if (!is_string($connection)) {
            return $connection;
        }
        $this->dedicatedConnection = $connection;

        $dataTobeApproved = $dataPurchaseRequestTobeUpproved = [];
        $dataApproved = $dataPurchaseRequestApproved = [];
        $dataSalesOrderDraftTobeProcessed = [];
        $dataPurchaseOrderTobeUpproved = [];
        $dataDeliveryOrderNoDriver = [];
        $dataDeliveryOrderUndelivered = [];
        $UnApprovedSPK = [];
        $unapproveService = [];
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }
        if (in_array($activeRole['code'], ['root', 'accounting', 'director', 'manager', 'general_manager'])) {
            # Query untuk data Quotation
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_QUODETA')
                ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD, TQUODETA_BRANCH")
                ->groupBy("TQUODETA_QUOCD", "TQUODETA_BRANCH")
                ->whereNull('deleted_at');

            $dataTobeApproved = T_QUOHEAD::on($this->dedicatedConnection)->select(DB::raw("TQUO_QUOCD,max(TTLDETAIL) TTLDETAIL,max(MCUS_CUSNM) MCUS_CUSNM, max(T_QUOHEAD.created_at) CREATED_AT,max(TQUO_SBJCT) TQUO_SBJCT,max(TQUO_ATTN) TQUO_ATTN,TQUO_BRANCH"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD")
                        ->on("TQUO_BRANCH", "=", "TQUODETA_BRANCH");
                })
                ->join('M_CUS', function ($join) {
                    $join->on('TQUO_CUSCD', '=', 'MCUS_CUSCD')->on('TQUO_BRANCH', '=', 'MCUS_BRANCH');
                })
                ->whereNull("TQUO_APPRVDT")
                ->whereNull("TQUO_REJCTDT")
                ->groupBy('TQUO_QUOCD', 'TQUO_BRANCH')->get();

            # Query untuk data Purchase Request dengan tipe "Auto PO"
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_PCHREQDETA')
                ->selectRaw("COUNT(*) TTLDETAIL, TPCHREQDETA_PCHCD")
                ->groupBy("TPCHREQDETA_PCHCD")
                ->whereNull('deleted_at');
            $dataPurchaseRequestTobeUpproved = T_PCHREQHEAD::on($this->dedicatedConnection)->select(DB::raw("TPCHREQ_PCHCD,max(TTLDETAIL) TTLDETAIL, max(T_PCHREQHEAD.created_at) CREATED_AT,max(TPCHREQ_PURPOSE) TPCHREQ_PURPOSE"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TPCHREQ_PCHCD", "=", "TPCHREQDETA_PCHCD");
                })
                ->whereNull("TPCHREQ_APPRVDT")
                ->whereNull("TPCHREQ_REJCTDT")
                ->where("TPCHREQ_TYPE", '2')
                ->groupBy('TPCHREQ_PCHCD')->get();

            # Query untuk data Purchase order
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_PCHORDDETA')
                ->selectRaw("COUNT(*) TTLDETAIL, TPCHORDDETA_PCHCD")
                ->groupBy("TPCHORDDETA_PCHCD")
                ->whereNull('deleted_at');

            $dataPurchaseOrderTobeUpproved = T_PCHORDHEAD::on($this->dedicatedConnection)->select(DB::raw("TPCHORD_PCHCD,max(TTLDETAIL) TTLDETAIL, max(T_PCHORDHEAD.created_at) CREATED_AT"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TPCHORD_PCHCD", "=", "TPCHORDDETA_PCHCD");
                })
                ->whereNull("TPCHORD_APPRVDT")
                ->whereNull("TPCHORD_REJCTBY")
                ->groupBy('TPCHORD_PCHCD')->get();
        }

        if (in_array($activeRole['code'], ['root', 'marketing', 'marketing_adm'])) {
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_QUODETA')
                ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD")
                ->where('TQUODETA_BRANCH', Auth::user()->branch)
                ->whereNull('deleted_at')
                ->groupBy("TQUODETA_QUOCD");


            $LatestApprovalStatus = ApprovalHistory::on($this->dedicatedConnection)
                ->select('code', DB::raw("MAX(id) id"), 'branch')
                ->where('form', 'QUOTATION')
                ->where('branch', Auth::user()->branch)
                ->groupBy('code', 'branch');

            $ApprovalQuotation = ApprovalHistory::on($this->dedicatedConnection)
                ->select('v1.*', 'type')
                ->joinSub($LatestApprovalStatus, 'v1', function ($join) {
                    $join->on('approval_histories.id', '=', 'v1.id');
                });

            $dataApproved = T_QUOHEAD::on($this->dedicatedConnection)->select(DB::raw("TQUO_QUOCD,max(TTLDETAIL) TTLDETAIL,max(MCUS_CUSNM) MCUS_CUSNM, max(T_QUOHEAD.created_at) CREATED_AT,max(TQUO_SBJCT) TQUO_SBJCT, max(TQUO_REJCTDT) TQUO_REJCTDT, max(TQUO_APPRVDT) TQUO_APPRVDT,TQUO_BRANCH, type"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD");
                })
                ->join('M_CUS', function ($join) {
                    $join->on('TQUO_CUSCD', '=', 'MCUS_CUSCD')->on('TQUO_BRANCH', '=', 'MCUS_BRANCH');
                })
                ->leftJoin('T_SLOHEAD', function ($join) {
                    $join->on('TQUO_QUOCD', '=', 'TSLO_QUOCD')->on('TQUO_BRANCH', '=', 'TSLO_BRANCH');
                })
                ->leftJoinSub($ApprovalQuotation, 'v11', function ($join) {
                    $join->on('TQUO_QUOCD', '=', 'v11.code')->on('TQUO_BRANCH', '=', 'v11.branch');
                })
                ->whereNull("TSLO_QUOCD")
                ->where('TQUO_BRANCH', Auth::user()->branch)
                ->where('T_QUOHEAD.created_by', Auth::user()->nick_name)
                ->groupBy('TQUO_QUOCD', 'TQUO_BRANCH')->get();

            # Query untuk data Purchase Order Draft
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_SLO_DRAFT_DETAIL')
                ->selectRaw("COUNT(*) TTLDETAIL, TSLODRAFTDETA_SLOCD")
                ->groupBy("TSLODRAFTDETA_SLOCD")
                ->whereNull('deleted_at')
                ->where('TSLODRAFTDETA_BRANCH', Auth::user()->branch);

            $dataSalesOrderDraftTobeProcessed = T_SLO_DRAFT_HEAD::on($this->dedicatedConnection)->select(DB::raw("TSLODRAFT_SLOCD,max(TTLDETAIL) TTLDETAIL, max(T_SLO_DRAFT_HEAD.created_at) CREATED_AT,max(TSLODRAFT_POCD) TSLODRAFT_POCD"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TSLODRAFT_SLOCD", "=", "TSLODRAFTDETA_SLOCD");
                })
                ->leftJoin("T_SLOHEAD", "TSLODRAFT_SLOCD", "=", "TSLO_QUOCD")
                ->whereNull("TSLODRAFT_APPRVDT")
                ->whereNull("TSLO_QUOCD")
                ->where('TSLODRAFT_BRANCH', Auth::user()->branch)
                ->groupBy('TSLODRAFT_SLOCD')->get();
        }

        if (in_array($activeRole['code'], ['root', 'purchasing'])) {
            $RSDetail = DB::connection($this->dedicatedConnection)->table('T_PCHREQDETA')
                ->selectRaw("COUNT(*) TTLDETAIL, TPCHREQDETA_PCHCD, TPCHREQDETA_BRANCH")
                ->groupBy("TPCHREQDETA_PCHCD", "TPCHREQDETA_BRANCH")
                ->whereNull('deleted_at')
                ->where('TPCHREQDETA_BRANCH', Auth::user()->branch);
            $dataPurchaseRequestApproved = T_PCHREQHEAD::on($this->dedicatedConnection)->select(DB::raw("TPCHREQ_PCHCD,max(TTLDETAIL) TTLDETAIL, max(T_PCHREQHEAD.created_at) CREATED_AT,max(TPCHREQ_PURPOSE) TPCHREQ_PURPOSE, max(TPCHREQ_REJCTDT) TPCHREQ_REJCTDT, max(TPCHREQ_APPRVDT) TPCHREQ_APPRVDT"))
                ->joinSub($RSDetail, 'dt', function ($join) {
                    $join->on("TPCHREQ_PCHCD", "=", "TPCHREQDETA_PCHCD")->on('TPCHREQ_BRANCH', '=', 'TPCHREQDETA_BRANCH');
                })
                ->leftJoin('T_PCHORDHEAD', 'TPCHREQ_PCHCD', '=', 'TPCHORD_REQCD')
                ->whereNull('TPCHORD_REQCD')
                ->where('TPCHREQ_BRANCH', Auth::user()->branch)
                ->groupBy('TPCHREQ_PCHCD')->get();
        }

        if (in_array($activeRole['code'], ['root', 'ga', 'ga_spv', 'ga_manager'])) {
            $dataDeliveryOrderNoDriver = T_DLVORDHEAD::on($this->dedicatedConnection)->select('MCUS_CUSNM')
                ->leftJoin('M_CUS', function ($join) {
                    $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
                })
                ->whereNull('TDLVORD_DELIVERED_BY')
                ->where('TDLVORD_BRANCH', Auth::user()->branch)
                ->get();
        }

        if (in_array($activeRole['code'], ['root', 'ga', 'ga_spv', 'ga_manager'])) {
            $dataDeliveryOrderUndelivered = T_DLVORDHEAD::on($this->dedicatedConnection)->select('MCUS_CUSNM')
                ->leftJoin('M_CUS', function ($join) {
                    $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
                })
                ->where('TDLVORD_DELIVERED_BY', Auth::user()->nick_name)
                ->whereNull('TDLVORD_DELIVERED_AT')
                ->where('TDLVORD_BRANCH', Auth::user()->branch)
                ->get();
        }

        if (in_array($activeRole['code'], ['root', 'ga_manager', 'ga_spv', 'manager'])) {
            $SPK = C_SPK::on($this->dedicatedConnection)->select('CSPK_PIC_AS', 'CSPK_REFF_DOC', 'CSPK_JOBDESK')
                ->whereNotNull('submitted_at');
            if ($activeRole['code'] === 'ga_manager') {
                $SPK->whereNull('CSPK_GA_MGR_APPROVED_AT');
            }
            if ($activeRole['code'] === 'ga_spv') {
                $SPK->whereNull('CSPK_GA_SPV_APPROVED_AT');
            }
            $UnApprovedSPK = $SPK->get();
            $UnApprovedSPK = json_decode(json_encode($UnApprovedSPK), true);
        }

        if (in_array($activeRole['code'], ['root', 'ga_manager', 'ga_spv', 'srv_mgr', 'manager'])) {
            $unapproveService = T_SRV_HEAD::on($this->dedicatedConnection)
                ->select('T_SRV_HEAD.*')
                ->join('T_SRV_DET', 'TSRVH_ID', 'T_SRV_HEAD.id')
                ->where('TSRVD_FLGSTS', 5)
                ->get();

            $unapproveServiceTrf = T_LOC_REQ::on($this->dedicatedConnection)
                ->select(
                    DB::raw('TLOCREQ_DOCNO'),
                    DB::raw('max(T_LOC_REQ.created_at) CREATED_AT'),
                    DB::raw('GROUP_CONCAT(DISTINCT TLOCREQ_ITMCD) ITEMS'),
                    DB::raw('SUM(TLOCREQ_QTY) QTY'),
                    'TLOCREQ_FRLOC',
                    'TLOCREQ_TOLOC'
                )
                ->whereNull('TLOCREQ_APPRVDT')
                ->whereNotNull('TLOCREQ_SUBMITTED')
                ->where('TLOCREQ_ISREP', 0)
                ->groupBy('TLOCREQ_DOCNO', 'TLOCREQ_FRLOC', 'TLOCREQ_TOLOC')
                ->get();

            $unapproveServiceDone = T_SRV_DET::on($this->dedicatedConnection)
                ->select('T_SRV_HEAD.*', 'T_SRV_DET.id', 'T_SRV_DET.TSRVD_LINE', 'T_SRV_DET.TSRVD_DONE_SUBMITTED')
                ->join('T_SRV_HEAD', 'TSRVH_ID', '=', 'T_SRV_HEAD.id')
                ->whereNotNull('T_SRV_DET.TSRVD_DONE_SUBMITTED')
                ->whereNull('T_SRV_DET.TSRVD_DONE_APPRVDT')
                ->where('T_SRV_DET.TSRVD_FLGSTS', 2)
                ->get();
        } else {
            $unapproveServiceTrf = [];
            $unapproveServiceDone = [];
        }

        # Stock Take / Stock Adjustment batches awaiting approval. Guarded to the
        # roles that hold both BC and CH menus (measured on staging: the same 7
        # roles granted BCCF), because a badge you cannot click through to the
        # approval page is noise.
        $stockAdjustPending = [];
        $stockTakePending = [];
        if (in_array($activeRole['code'], ['root', 'warehouse_adm', 'purchasing', 'pos_adm', 'srv_bo_staff', 'srv_staff', 'marketing'])) {
            $stockAdjustPending = $this->adjustmentBatches($this->dedicatedConnection, Auth::user()->branch, 'PENDING_APPROVAL');
            $stockTakePending = $this->stockTakeBatches($this->dedicatedConnection, Auth::user()->branch, 'PENDING_APPROVAL');
        }

        return [
            'data' => $dataTobeApproved,
            'dataApproved' => $dataApproved,
            'dataPurchaseRequest' => $dataPurchaseRequestTobeUpproved,
            'dataPurchaseRequestApproved' => $dataPurchaseRequestApproved,
            'dataSalesOrderDraft' => $dataSalesOrderDraftTobeProcessed,
            'dataPurchaseOrder' => $dataPurchaseOrderTobeUpproved,
            'dataDeliveryOrderNoDriver' => $dataDeliveryOrderNoDriver,
            'dataDeliveryOrderUndelivered' => $dataDeliveryOrderUndelivered,
            'dataUnApprovedSPK' => $UnApprovedSPK,
            'dataUnApprovedService' => $unapproveService,
            'dataUnApprovedServiceTrf' => $unapproveServiceTrf,
            'dataUnApprovedServiceDone' => $unapproveServiceDone,
            'dataStockAdjustPending' => $stockAdjustPending,
            'dataStockTakePending' => $stockTakePending,
            'role' => $activeRole
        ];
    }

    function TopUserNotifications()
    {
        $data = $PurchaseRequest = $PurchaseOrder = $SPKData = [];
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        // return $activeRole;
        if (in_array($activeRole['code'], ['accounting', 'director', 'manager', 'general_manager'])) {

            $Business = CompanyGroup::select('name', 'connection')->get();

            foreach ($Business as $r) {
                $RSDetail = DB::connection($r->connection)->table('T_QUODETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD,TQUODETA_BRANCH")
                    ->groupBy("TQUODETA_QUOCD", "TQUODETA_BRANCH")
                    ->whereNull('deleted_at');
                $dataTobeApproved = T_QUOHEAD::on($r->connection)->select(DB::raw("TQUO_QUOCD,max(TTLDETAIL) TTLDETAIL,max(MCUS_CUSNM) MCUS_CUSNM, max(T_QUOHEAD.created_at) CREATED_AT,max(TQUO_SBJCT) TQUO_SBJCT,max(TQUO_ATTN) TQUO_ATTN,TQUO_BRANCH, TQUO_TYPE"))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD")
                            ->on("TQUO_BRANCH", "=", "TQUODETA_BRANCH");
                    })
                    ->join('M_CUS', 'TQUO_CUSCD', '=', 'MCUS_CUSCD')
                    ->whereNull("TQUO_APPRVDT")
                    ->whereNull("TQUO_REJCTDT")
                    ->groupBy('TQUO_QUOCD', 'TQUO_BRANCH', 'TQUO_TYPE')->get()->toArray();
                $preparedData = ['name' => $r->name, 'connection' => $r->connection, 'data' => $dataTobeApproved];
                $data[] = $preparedData;

                # Query untuk data Purchase Request dengan tipe "Auto PO"
                $RSDetail = DB::connection($r->connection)->table('T_PCHREQDETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TPCHREQDETA_PCHCD")
                    ->groupBy("TPCHREQDETA_PCHCD")
                    ->whereNull('deleted_at');
                $dataPurchaseRequestTobeUpproved = T_PCHREQHEAD::on($r->connection)->select(DB::raw("TPCHREQ_PCHCD,max(TTLDETAIL) TTLDETAIL, max(T_PCHREQHEAD.created_at) CREATED_AT,max(TPCHREQ_PURPOSE) TPCHREQ_PURPOSE"))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TPCHREQ_PCHCD", "=", "TPCHREQDETA_PCHCD");
                    })
                    ->whereNull("TPCHREQ_APPRVDT")
                    ->whereNull("TPCHREQ_REJCTDT")
                    ->where("TPCHREQ_TYPE", '2')
                    ->groupBy('TPCHREQ_PCHCD')->get();
                $preparedData = ['name' => $r->name, 'connection' => $r->connection, 'data' => $dataPurchaseRequestTobeUpproved];
                $PurchaseRequest[] = $preparedData;

                # Query untuk data Purchase order
                $RSDetail = DB::connection($r->connection)->table('T_PCHORDDETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TPCHORDDETA_PCHCD")
                    ->groupBy("TPCHORDDETA_PCHCD")
                    ->whereNull('deleted_at');
                $dataPurchaseOrderTobeUpproved = T_PCHORDHEAD::on($r->connection)->select(DB::raw("TPCHORD_PCHCD,max(TTLDETAIL) TTLDETAIL, max(T_PCHORDHEAD.created_at) CREATED_AT"))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TPCHORD_PCHCD", "=", "TPCHORDDETA_PCHCD");
                    })
                    ->whereNull("TPCHORD_APPRVDT")
                    ->whereNull("TPCHORD_REJCTBY")
                    ->groupBy('TPCHORD_PCHCD')->get();
                $preparedData = ['name' => $r->name, 'connection' => $r->connection, 'data' => $dataPurchaseOrderTobeUpproved];
                $PurchaseOrder[] = $preparedData;

                $SPK = C_SPK::on($r->connection)->select('CSPK_PIC_AS', 'CSPK_REFF_DOC', 'CSPK_JOBDESK')
                    ->whereNotNull('submitted_at')
                    ->whereNull('CSPK_GA_MGR_APPROVED_AT')->get();
                $preparedData = ['name' => $r->name, 'connection' => $r->connection, 'data' => $SPK];
                $SPKData[] = $preparedData;
            }
        }

        return ['data' => $data, 'PurchaseRequest' => $PurchaseRequest, 'PurchaseOrder' => $PurchaseOrder, 'SPKData' => $SPKData];
    }

    function newDirNotif()
    {
        $activeRole = CompanyGroupController::getRoleBasedOnCompanyGroup($this->dedicatedConnection);
        if (!is_array($activeRole)) {
            return $activeRole;
        }

        $hasil = [];
        if (in_array($activeRole['code'], ['root', 'accounting', 'director', 'manager', 'general_manager'])) {

            $Business = CompanyGroup::select('name', 'connection')
                // ->where('connection', 'connect_jos_jatcv')
                ->get();
            // return $Business;
            foreach ($Business as $key => $value) {
                // Quotation Data
                $RSDetail = DB::connection($value->connection)->table('T_QUODETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TQUODETA_QUOCD,TQUODETA_BRANCH")
                    ->groupBy("TQUODETA_QUOCD", "TQUODETA_BRANCH")
                    ->whereNull('deleted_at');

                $dataTobeApproved = T_QUOHEAD::on($value->connection)
                    ->select(DB::raw("
                        TQUO_QUOCD as APP_CD,
                        max(TTLDETAIL) TTLDETAIL,
                        max(MCUS_CUSNM) APP_CUSNM,
                        max(T_QUOHEAD.created_at) CREATED_AT,
                        max(TQUO_SBJCT) APP_SBJCT,
                        max(TQUO_ATTN) APP_ATTN,
                        TQUO_BRANCH,
                        TQUO_TYPE
                    "))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TQUO_QUOCD", "=", "TQUODETA_QUOCD")
                            ->on("TQUO_BRANCH", "=", "TQUODETA_BRANCH");
                    })
                    ->join('M_CUS', 'TQUO_CUSCD', '=', 'MCUS_CUSCD')
                    ->whereNull("TQUO_APPRVDT")
                    ->whereNull("TQUO_REJCTDT")
                    ->orderBy(DB::raw('max(T_QUOHEAD.created_at)'), 'desc')
                    ->groupBy('TQUO_QUOCD', 'TQUO_BRANCH', 'TQUO_TYPE')
                    ->get()
                    ->toArray();

                // return $dataTobeApproved;

                // PR Detail
                $RSDetail = DB::connection($value->connection)->table('T_PCHREQDETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TPCHREQDETA_PCHCD")
                    ->groupBy("TPCHREQDETA_PCHCD")
                    ->whereNull('deleted_at');

                $dataPurchaseRequestTobeUpproved = T_PCHREQHEAD::on($value->connection)
                    ->select(DB::raw('
                        "Purchase Request" APP_CUSNM,
                        TPCHREQ_PCHCD APP_CD,
                        max(TTLDETAIL),
                        max(T_PCHREQHEAD.created_at) CREATED_AT,
                        max(TPCHREQ_PURPOSE) APP_SBJCT,
                        TPCHREQ_BRANCH,
                        TPCHREQ_SUPCD,
                        MSUP_SUPNM
                    '))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TPCHREQ_PCHCD", "=", "TPCHREQDETA_PCHCD");
                    })
                    ->join('M_SUP', 'TPCHREQ_SUPCD', 'MSUP_SUPCD')
                    ->whereNull("TPCHREQ_APPRVDT")
                    ->whereNull("TPCHREQ_REJCTDT")
                    ->where("TPCHREQ_TYPE", '2')
                    ->groupBy(
                        'TPCHREQ_PCHCD',
                        'TPCHREQ_BRANCH',
                        'TPCHREQ_SUPCD',
                        'MSUP_SUPNM'
                    )->get();

                // return $dataPurchaseRequestTobeUpproved;

                // PO Detail
                $RSDetail = DB::connection($value->connection)->table('T_PCHORDDETA')
                    ->selectRaw("COUNT(*) TTLDETAIL, TPCHORDDETA_PCHCD")
                    ->groupBy("TPCHORDDETA_PCHCD")
                    ->whereNull('deleted_at');

                $dataPurchaseOrderTobeUpproved = T_PCHORDHEAD::on($value->connection)
                    ->select(DB::raw("
                        TPCHORD_PCHCD APP_CD,
                        max(TTLDETAIL) APP_SBJCT,
                        MSUP_SUPNM APP_CUSNM,
                        TPCHORD_REQCD REQ_CD,
                        max(T_PCHORDHEAD.created_at) CREATED_AT,
                        TPCHORD_BRANCH,
                        max(TPCHREQ_PURPOSE) APP_SBJCT
                    "))
                    ->joinSub($RSDetail, 'dt', function ($join) {
                        $join->on("TPCHORD_PCHCD", "=", "TPCHORDDETA_PCHCD");
                    })
                    ->join('M_SUP', 'TPCHORD_SUPCD', 'MSUP_SUPCD')
                    ->join('T_PCHREQHEAD', 'TPCHORD_REQCD', 'TPCHREQ_PCHCD')
                    ->whereNull("TPCHORD_APPRVDT")
                    ->whereNull("TPCHORD_REJCTBY")
                    ->groupBy('TPCHORD_PCHCD', 'MSUP_SUPNM', 'TPCHORD_BRANCH', 'TPCHORD_REQCD')->get();

                // return $dataPurchaseOrderTobeUpproved;
                // SPK Detail
                $SPK = C_SPK::on($value->connection)->select(DB::raw('CSPK_PIC_AS APP_SBJCT, CSPK_REFF_DOC APP_CD, CSPK_JOBDESK APP_SBJCT'))
                    ->whereNotNull('submitted_at')
                    ->whereNull('CSPK_GA_MGR_APPROVED_AT')->get();

                // return $SPK;
                // Service Transfer pending approval (internal service, awaiting manager/GM/root)
                $serviceTransfer = T_LOC_REQ::on($value->connection)
                    ->select(
                        DB::raw("'Service Transfer' APP_CUSNM"),
                        DB::raw('TLOCREQ_DOCNO APP_CD'),
                        DB::raw('max(T_LOC_REQ.created_at) CREATED_AT'),
                        DB::raw('GROUP_CONCAT(DISTINCT TLOCREQ_ITMCD) APP_SBJCT'),
                        DB::raw('TLOCREQ_APPRVDT as APP_APPRVDT'),
                        DB::raw('TLOCREQ_FRLOC'),
                        DB::raw('TLOCREQ_TOLOC')
                    )
                    ->whereNull('TLOCREQ_APPRVDT')
                    ->whereNotNull('TLOCREQ_SUBMITTED')
                    ->where('TLOCREQ_ISREP', 0)
                    ->groupBy('TLOCREQ_DOCNO', 'TLOCREQ_FRLOC', 'TLOCREQ_TOLOC')
                    ->get()
                    ->toArray();

                $hasil[] = [
                    'connection' => $value->connection,
                    'name' => $value->name,
                    'quot_count' => count($dataTobeApproved),
                    'quot' => $dataTobeApproved,
                    'pr_count' => count($dataPurchaseRequestTobeUpproved),
                    'pr' => $dataPurchaseRequestTobeUpproved,
                    'po_count' => count($dataPurchaseOrderTobeUpproved),
                    'po' => $dataPurchaseOrderTobeUpproved,
                    'spk_count' => count($SPK),
                    'spk' => $SPK,
                    'service_trf_count' => count($serviceTransfer),
                    'service_trf' => $serviceTransfer
                ];
            }
        }

        return $hasil;
    }

    function dashboardInformation(Request $request)
    {
        $getCG = CompanyGroup::select('connection')->get()->pluck('connection')->toArray();
        $data = [];
        $totalPO = 0;
        $totalAmountPO = 0;
        $totalSales = 0;
        $totalAmountSales = 0;
        $totalQuotation = 0;
        $totalAmountQuotation = 0;
        $totalAmountQuotation = 0;
        $totalCustomer = 0;
        foreach ($getCG as $key => $valueCG) {
            $dataSales = DB::connection($valueCG)->table('T_SLOHEAD')
                ->selectRaw("COUNT(*) as TOTAL");

            if ($request->has('start_date') && $request->has('end_date')) {
                $dataSales->whereBetween('created_at', [$request->start_date, $request->end_date]);
            }

            $dataSales = $dataSales->first();

            $totalSales += $dataSales->TOTAL;

            $dataPO = DB::connection($valueCG)->table('T_PCHORDHEAD')
                ->selectRaw("COUNT(*) as TOTAL");

            if ($request->has('start_date') && $request->has('end_date')) {
                $dataPO->whereBetween('created_at', [$request->start_date, $request->end_date]);
            }

            $dataPO = $dataPO->first();

            $totalPO += $dataPO->TOTAL;

            $totalCustomer = DB::connection($valueCG)->table('M_CUS')
                ->selectRaw("COUNT(*) as TOTAL")
                ->first();

            $totalCustomer = $totalCustomer->TOTAL;

            $totalAmountPO += DB::connection($valueCG)->table('T_PCHORDHEAD')
                ->selectRaw("SUM(TPCHORDDETA_ITMQT * TPCHORDDETA_ITMPRC_PER) as TOTAL")
                ->join('T_PCHORDDETA', 'TPCHORD_PCHCD', '=', 'TPCHORDDETA_PCHCD')
                ->where('TPCHORDDETA_ITMPRC_PER', '!=', 0)
                ->when($request->has('start_date') && $request->has('end_date'), function ($query) use ($request) {
                    $query->whereBetween('T_PCHORDHEAD.created_at', [$request->start_date, $request->end_date]);
                })
                ->first()->TOTAL;

            $totalAmountSales += DB::connection($valueCG)->table('T_SLOHEAD')
                ->selectRaw("SUM(TSLODETA_ITMQT * TSLODETA_PRC) as TOTAL")
                ->join('T_SLODETA', 'TSLO_SLOCD', '=', 'TSLODETA_SLOCD')
                ->where('TSLODETA_PRC', '!=', 0)
                ->when($request->has('start_date') && $request->has('end_date'), function ($query) use ($request) {
                    $query->whereBetween('T_SLOHEAD.created_at', [$request->start_date, $request->end_date]);
                })
                ->first()->TOTAL;

            $totalQuotation += DB::connection($valueCG)->table('T_QUOHEAD')
                ->selectRaw("COUNT(*) as TOTAL")
                ->when($request->has('start_date') && $request->has('end_date'), function ($query) use ($request) {
                    $query->whereBetween('created_at', [$request->start_date, $request->end_date]);
                })
                ->first()->TOTAL;

            $totalAmountQuotation += DB::connection($valueCG)->table('T_QUOHEAD')
                ->selectRaw("SUM(TQUODETA_ITMQT * TQUODETA_PRC) as TOTAL")
                ->join('T_QUODETA', 'TQUO_QUOCD', '=', 'TQUODETA_QUOCD')
                ->where('TQUODETA_PRC', '!=', 0)
                ->when($request->has('start_date') && $request->has('end_date'), function ($query) use ($request) {
                    $query->whereBetween('T_QUOHEAD.created_at', [$request->start_date, $request->end_date]);
                })
                ->first()->TOTAL;
        }

        $data = [
            [
                'title' => 'Sales Order',
                'total' => number_format($totalSales),
                'icon' => 'point_of_sale',
                'color' => 'primary',
                'length' => 3
            ],
            [
                'title' => 'Purchase Order',
                'total' => number_format($totalPO),
                'icon' => 'shopping_bag',
                'color' => 'green',
                'length' => 3
            ],
            [
                'title' => 'Quotation',
                'total' => number_format($totalQuotation),
                'icon' => 'assignment',
                'color' => 'purple',
                'length' => 3
            ],
            [
                'title' => 'Customer',
                'total' => number_format($totalCustomer),
                'icon' => 'group',
                'color' => 'warning',
                'length' => 3
            ],
            [
                'title' => 'Quotation Amount',
                'total' => 'Rp ' . number_format($totalAmountQuotation, 2),
                'icon' => 'payments',
                'color' => 'pink',
                'length' => 6
            ],
            [
                'title' => 'Sales Amount',
                'total' => 'Rp ' . number_format($totalAmountSales, 2),
                'icon' => 'payments',
                'color' => 'cyan',
                'length' => 6
            ],
            [
                'title' => 'Quot. Unrealization Balance',
                'total' => 'Rp ' . number_format($totalAmountQuotation - $totalAmountSales, 2),
                'icon' => 'payments',
                'color' => 'red',
                'length' => 12
            ],
            // [
            //     'title' => 'PO Amount',
            //     'total' => 'Rp ' . number_format($totalAmountPO, 2),
            //     'icon' => 'payments',
            //     'color' => 'orange',
            //     'length' => 6
            // ]
        ];

        return $data;
    }
}
