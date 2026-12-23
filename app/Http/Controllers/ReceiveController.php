<?php
namespace App\Http\Controllers;

use App\Models\C_ITRN;
use App\Models\M_SUP;
use App\Models\M_CUS;
use App\Models\T_PCHORDDETA;
use App\Models\T_PCHORDHEAD;
use App\Models\T_DLVORDDETA;
use App\Models\T_RCV_BC_DETAIL;
use App\Models\T_RCV_DETAIL;
use App\Models\T_RCV_HEAD;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Milon\Barcode\Facades\DNS1DFacade as DNS1D;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\warehouse\incomingBarcodeExport;
use App\Traits\gencodeTraits;
use App\Traits\LocationTraits;

class ReceiveController extends Controller
{
    use gencodeTraits, LocationTraits;

    protected $dedicatedConnection;

    /**
     * Adjustment forms. They ARE a legal barcode source: pre-system stock enters
     * the ledger through ADJ, so it has to be labelable.
     *
     * The one thing that disqualifies an ADJ row is a barcoded twin at the same
     * docno+item+location - t_3437afbb nulled id_reff on 732 such duplicates, and
     * labelling them again would repeat the double-count of t_1b8292a2. See
     * adjShadowedDocItems().
     */
    private const ADJUSTMENT_FORMS = ['ADJ-INC', 'ADJ-OUT'];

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
        return view('tribinapp_layouts', ['routeApp' => 'incoming']);
        return view('transaction.receive');
    }

    function formBarcodeCreate()
    {
        return view('tribinapp_layouts', ['routeApp' => 'barcodeTest']);
    }

    function outstandingPO(Request $request)
    {
        $columnMap = [
            'TPCHORD_PCHCD',
            'MSUP_SUPNM',
        ];

        $groupedColumns = ['TPCHORDDETA_BRANCH', 'TPCHORDDETA_PCHCD', 'TPCHORDDETA_ITMCD', 'TPCHORDDETA_ITMPRC_PER', 'MSUP_SUPCD', 'MSUP_SUPNM', 'TPCHORD_ISSUDT'];
        $receivegroupedColumns = ['branch', 'po_number', 'item_code', 'unit_price'];

        $subData = T_PCHORDDETA::on($this->dedicatedConnection)
            ->leftJoin('T_PCHORDHEAD', function ($join) {
                $join->on('TPCHORDDETA_PCHCD', '=', 'TPCHORD_PCHCD')
                    ->on('TPCHORDDETA_BRANCH', '=', 'TPCHORD_BRANCH');
            })
            ->leftJoin('M_SUP', function ($join) {
                $join->on('TPCHORD_SUPCD', '=', 'MSUP_SUPCD')
                    ->on('TPCHORD_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->whereNull('deleted_at')
            ->where('TPCHORDDETA_BRANCH', Auth::user()->branch)
            ->where($columnMap[$request->searchBy], 'LIKE', '%' . $request->searchValue . '%')
            ->groupBy($groupedColumns)
            ->select(array_merge($groupedColumns, [DB::raw("SUM(TPCHORDDETA_ITMQT) AS POQT")]));

        $receivingData = T_RCV_DETAIL::on($this->dedicatedConnection)
            ->where('branch', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->groupBy($receivegroupedColumns)
            ->select(array_merge($receivegroupedColumns, [DB::raw("SUM(quantity) AS RCVQT")]));

        $dataFinal = DB::connection($this->dedicatedConnection)
            ->query()->fromSub($subData, 'V1')
            ->leftJoinSub($receivingData, 'V2', function ($join) {
                $join->on('TPCHORDDETA_BRANCH', '=', 'branch')
                    ->on('TPCHORDDETA_PCHCD', '=', 'po_number')
                    ->on('TPCHORDDETA_ITMCD', '=', 'item_code')
                    ->on('TPCHORDDETA_ITMPRC_PER', '=', 'unit_price');
            })
            ->select(array_merge($groupedColumns, ["POQT", DB::raw("IFNULL(RCVQT,0) AS RCVQT")]))
            ->whereRaw("POQT > IFNULL(RCVQT,0)");

        $data = DB::connection($this->dedicatedConnection)
            ->query()->fromSub($dataFinal, 'V3')
            ->groupBy('TPCHORDDETA_PCHCD', 'MSUP_SUPCD', 'MSUP_SUPNM', 'TPCHORD_ISSUDT')
            ->select('TPCHORDDETA_PCHCD', 'MSUP_SUPCD', 'MSUP_SUPNM', 'TPCHORD_ISSUDT')->get();

        return ['data' => $data];
    }

    function outstandingPOPerDocument(Request $request)
    {
        $groupedColumns = ['TPCHORDDETA_BRANCH', 'TPCHORDDETA_PCHCD', 'TPCHORDDETA_ITMCD', 'MITM_ITMNM', 'TPCHORDDETA_ITMPRC_PER', 'MSUP_SUPCD', 'MSUP_SUPNM', 'TPCHORD_ISSUDT'];
        $receivegroupedColumns = ['branch', 'po_number', 'item_code', 'unit_price'];

        $subData = T_PCHORDDETA::on($this->dedicatedConnection)
            ->leftJoin('T_PCHORDHEAD', function ($join) {
                $join->on('TPCHORDDETA_PCHCD', '=', 'TPCHORD_PCHCD')
                    ->on('TPCHORDDETA_BRANCH', '=', 'TPCHORD_BRANCH');
            })
            ->leftJoin('M_SUP', function ($join) {
                $join->on('TPCHORD_SUPCD', '=', 'MSUP_SUPCD')
                    ->on('TPCHORD_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TPCHORDDETA_ITMCD', '=', 'MITM_ITMCD')
                    ->on('TPCHORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->whereNull('deleted_at')
            ->where('TPCHORDDETA_BRANCH', Auth::user()->branch)
            ->where('TPCHORD_PCHCD', base64_decode($request->id))
            ->groupBy($groupedColumns)
            ->select(array_merge($groupedColumns, [DB::raw("SUM(TPCHORDDETA_ITMQT) AS POQT")]));

        $receivingData = T_RCV_DETAIL::on($this->dedicatedConnection)
            ->where('branch', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->groupBy($receivegroupedColumns)
            ->select(array_merge($receivegroupedColumns, [DB::raw("SUM(quantity) AS RCVQT")]));

        $data = DB::connection($this->dedicatedConnection)
            ->query()->fromSub($subData, 'V1')
            ->leftJoinSub($receivingData, 'V2', function ($join) {
                $join->on('TPCHORDDETA_BRANCH', '=', 'branch')
                    ->on('TPCHORDDETA_PCHCD', '=', 'po_number')
                    ->on('TPCHORDDETA_ITMCD', '=', 'item_code')
                    ->on('TPCHORDDETA_ITMPRC_PER', '=', 'unit_price');
            })
            ->select(array_merge($groupedColumns, ["POQT", DB::raw("IFNULL(RCVQT,0) AS RCVQT, POQT-IFNULL(RCVQT,0) AS BALQT")]))
            ->whereRaw("POQT > IFNULL(RCVQT,0)")->get();

        return ['data' => $data];
    }

    /**
     * Delete an incoming document and reverse exactly the stock it owns.
     *
     * Reversal is scoped to this document's own identity: the receipt code,
     * the incoming location/form, and id_reff values that belong to this
     * document's lines (pool rows posted by submit(), barcode rows posted by
     * confirmIncoming()). Anything else in C_ITRN - another document, another
     * location - is left alone.
     *
     * Idempotent: the header is soft-deleted, and a second delete finds no
     * live header and reverses nothing.
     */
    function delete($id)
    {
        $conn = $this->dedicatedConnection;

        try {
            return DB::connection($conn)->transaction(function () use ($id, $conn) {
                $head = T_RCV_HEAD::on($conn)
                    ->where('id', $id)
                    ->where('TRCV_BRANCH', Auth::user()->branch)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if (!$head) {
                    return [
                        'msg' => 'could not be deleted',
                        'affectedRow' => 0,
                        'headRowsCount' => 0,
                        'stockReversed' => 0,
                    ];
                }

                $detailIds = T_RCV_DETAIL::on($conn)
                    ->where('id_header', $head->id)
                    ->pluck('id')
                    ->all();

                $barcodes = T_RCV_BC_DETAIL::on($conn)
                    ->where('TRCVBC_DOCNO', $head->TRCV_RCVCD)
                    ->pluck('TRCVBC_BCCD')
                    ->all();

                $stockReversed = 0;
                if (!empty($detailIds) || !empty($barcodes)) {
                    $incLeg = $this->whFor('EVENT_LIST_INC_PO', self::FLAG_INC, $conn, $head->TRCV_BRANCH);
                    $incLoc = $incLeg['MGECD_VALUE'] ?? 'WH1';
                    $incForm = $incLeg['MGECD_DESC'] ?? 'INC-SHP';

                    $q = C_ITRN::on($conn)
                        ->where('CITRN_BRANCH', $head->TRCV_BRANCH)
                        ->where('CITRN_DOCNO', $head->TRCV_RCVCD)
                        ->where('CITRN_LOCCD', $incLoc)
                        ->where('CITRN_FORM', $incForm);

                    $q->where(function ($w) use ($detailIds, $barcodes) {
                        if (!empty($detailIds)) {
                            $w->whereIn('id_reff', $detailIds);
                        }
                        if (!empty($barcodes)) {
                            $w->orWhereIn('id_reff', $barcodes);
                        }
                    });

                    $stockReversed = $q->delete();
                }

                $affectedRow = T_RCV_DETAIL::on($conn)->where('id_header', $head->id)
                    ->update([
                        'deleted_at' => date('Y-m-d H:i:s'),
                        'deleted_by' => Auth::user()->nick_name
                    ]);

                if (!empty($head->TRCV_RCVCD)) {
                    T_RCV_BC_DETAIL::on($conn)->where('TRCVBC_DOCNO', $head->TRCV_RCVCD)->delete();
                }

                // The return never happened any more, so the delivery line goes
                // back to "unreturned" - unless another live return document
                // still covers the same line item.
                $this->clearReturnedLines($conn, $head);

                $liveDetails = T_RCV_DETAIL::on($conn)
                    ->where('id_header', $head->id)
                    ->whereNull('deleted_at')
                    ->count();

                $headerDeleted = 0;
                if ($liveDetails === 0) {
                    $headerDeleted = T_RCV_HEAD::on($conn)->where('id', $head->id)
                        ->whereNull('deleted_at')
                        ->update([
                            'deleted_at' => date('Y-m-d H:i:s'),
                            'deleted_by' => Auth::user()->nick_name,
                        ]);
                }

                return [
                    'msg' => $liveDetails === 0 ? 'OK' : 'could not be deleted',
                    'affectedRow' => $affectedRow,
                    'headRowsCount' => $liveDetails,
                    'headerDeleted' => $headerDeleted,
                    'stockReversed' => $stockReversed,
                ];
            });
        } catch (Exception $e) {
            return response()->json([[$e->getMessage()]], 406);
        }
    }

    /**
     * True when the document is a return from a customer (RCV_STATE = 2): its
     * TRCV_SUPCD has no M_SUP row. PO receipts always have a real supplier.
     */
    private function isReturnDocument($conn, $head): bool
    {
        if (empty($head) || empty($head->TRCV_REFFNO)) {
            return false;
        }

        return !DB::connection($conn)->table('M_SUP')
            ->where('MSUP_SUPCD', $head->TRCV_SUPCD)
            ->where('MSUP_BRANCH', $head->TRCV_BRANCH)
            ->exists();
    }

    /**
     * Mark the delivery lines this incoming return document covers as returned.
     *
     * Lifecycle point: only once the returned qty has actually been posted to
     * stock (submit() / confirmIncoming()), never at document creation, so
     * `unreturnedItem()` keeps listing a line until its stock is back.
     *
     * The reference is the parent delivery code; type 4/5 documents carry the
     * full code while the rest are keyed by the segment before the first '/',
     * same rule InvoiceController::search uses for `rcv=1`.
     *
     * Idempotent: returned_at is only ever written where it is still NULL.
     */
    private function markReturnedLines($conn, $head, array $itemCodes): int
    {
        $itemCodes = array_values(array_unique(array_filter($itemCodes)));
        if (empty($itemCodes) || !$this->isReturnDocument($conn, $head)) {
            return 0;
        }

        return DB::connection($conn)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_BRANCH', $head->TRCV_BRANCH)
            ->whereIn('TDLVORDDETA_ITMCD_ACT', $itemCodes)
            ->whereNull('returned_at')
            ->whereNull('deleted_at')
            ->where(function ($q) use ($head) {
                $q->where('TDLVORDDETA_DLVCD', $head->TRCV_REFFNO)
                    ->orWhereRaw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) = ?", [$head->TRCV_REFFNO]);
            })
            ->update([
                'returned_at' => date('Y-m-d H:i:s'),
                'updated_by' => Auth::user()->nick_name,
            ]);
    }

    /**
     * Undo markReturnedLines() for a document being deleted - but only for item
     * codes no other live return document still covers, so a partial return
     * that remains on file keeps its line marked.
     */
    private function clearReturnedLines($conn, $head): int
    {
        if (!$this->isReturnDocument($conn, $head)) {
            return 0;
        }

        $stillCovered = DB::connection($conn)->table('T_RCV_HEAD as h')
            ->join('T_RCV_DETAIL as d', 'd.id_header', '=', 'h.id')
            ->leftJoin('M_SUP as s', function ($join) {
                $join->on('s.MSUP_SUPCD', '=', 'h.TRCV_SUPCD')
                    ->on('s.MSUP_BRANCH', '=', 'h.TRCV_BRANCH');
            })
            ->where('h.TRCV_REFFNO', $head->TRCV_REFFNO)
            ->where('h.TRCV_BRANCH', $head->TRCV_BRANCH)
            ->where('h.id', '<>', $head->id)
            ->whereNull('h.deleted_at')
            ->whereNull('d.deleted_at')
            ->whereNull('s.MSUP_SUPCD');

        return DB::connection($conn)->table('T_DLVORDDETA')
            ->where('TDLVORDDETA_BRANCH', $head->TRCV_BRANCH)
            ->whereNotNull('returned_at')
            ->whereNull('deleted_at')
            ->where(function ($q) use ($head) {
                $q->where('TDLVORDDETA_DLVCD', $head->TRCV_REFFNO)
                    ->orWhereRaw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) = ?", [$head->TRCV_REFFNO]);
            })
            ->whereNotIn('TDLVORDDETA_ITMCD_ACT', $stillCovered->pluck('d.item_code')->all() ?: [''])
            ->update([
                'returned_at' => null,
                'updated_by' => Auth::user()->nick_name,
            ]);
    }

    function save(Request $request)
    {
        # data quotation header
        $validator = Validator::make($request->all(), [
            'TRCV_SUPCD' => 'required',
            'TRCV_ISSUDT' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $quotationHeader = [
            'TRCV_RCVCD' => $request->TRCV_RCVCD,
            'TRCV_SUPCD' => $request->TRCV_SUPCD,
            'TRCV_ISSUDT' => $request->TRCV_ISSUDT,
            'TRCV_REMARK' => $request->TRCV_REMARK,
            'created_by' => Auth::user()->nick_name,
            'TRCV_BRANCH' => Auth::user()->branch
        ];

        # data quotation detail item
        $validator = Validator::make($request->all(), [
            'item_code' => 'required|array',
            'quantity' => 'required|array',
            'quantity.*' => 'required|numeric',
            'unit_price' => 'required|array',
            'unit_price.*' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $countDetail = count($request->item_code);

        $createdObj = T_RCV_HEAD::on($this->dedicatedConnection)->create($quotationHeader);
        $quotationDetail = [];
        for ($i = 0; $i < $countDetail; $i++) {
            $quotationDetail[] = [
                'id_header' => $createdObj->id,
                'po_number' => $request->po_number[$i],
                'item_code' => $request->item_code[$i],
                'quantity' => $request->quantity[$i],
                'unit_price' => $request->unit_price[$i],
                'created_by' => Auth::user()->nick_name,
                'created_at' => date('Y-m-d H:i:s'),
                'branch' => Auth::user()->branch
            ];
        }

        if (!empty($quotationDetail)) {
            T_RCV_DETAIL::on($this->dedicatedConnection)->insert($quotationDetail);
        }

        return [
            'msg' => 'OK',
            'doc' => $createdObj->id
        ];
    }

    /**
     * True when a receipt number has already reached stock or the barcode
     * registry, so saveAPI() must not replace its details.
     */
    private function receiptIsPosted($conn, $head): bool
    {
        if (!empty($head->TRCV_SUBMITTED_AT)) {
            return true;
        }

        $detailIds = T_RCV_DETAIL::on($conn)->where('id_header', $head->id)->pluck('id');
        if ($detailIds->isEmpty()) {
            return false;
        }

        return C_ITRN::on($conn)->whereIn('id_reff', $detailIds)->exists()
            || T_RCV_BC_DETAIL::on($conn)->whereIn('TRCVBC_DETID', $detailIds)->exists();
    }

    function saveAPI(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'TRCV_SUPCD' => 'required',
            'TRCV_ISSUDT' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $validator = Validator::make($request->all(), [
            'det.*.item_code' => 'required|string',
            'det.*.quantity' => 'required|numeric',
            'det.*.unit_price' => 'required|numeric',
        ]);

        $monthOfRoma = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
        $conn = $this->dedicatedConnection;

        if ($request->has('TRCV_RCVCD') && !empty($request->TRCV_RCVCD)) {
            $newDocumentCode = $request->TRCV_RCVCD;

            // Reusing a number rewrites the head and replaces its details. Only
            // a draft that posted nothing may be rewritten; a receipt whose
            // stock or barcodes already exist is closed, so refuse instead of
            // stacking details on it (t_50933627: 0001/JAT/RCV/XII/2026 held 30
            // details, 28 soft-deleted, and 447 qty of C_ITRN).
            $existing = T_RCV_HEAD::on($conn)
                ->where('TRCV_RCVCD', $newDocumentCode)
                ->where('TRCV_BRANCH', Auth::user()->branch)
                ->first();

            if ($existing && $this->receiptIsPosted($conn, $existing)) {
                return response()->json([
                    'TRCV_RCVCD' => ['Nomor dokumen ' . $newDocumentCode . ' sudah dipakai dan sudah masuk stok. Buat dokumen baru.'],
                ], 406);
            }
        } else {
            // Counter over real receipt numbers only. ADJ-* and STK* heads live
            // in T_RCV_HEAD too (StockAdjustmentTraits) and their non-numeric
            // prefix cast to 0, restarting the series at 0001 after the first
            // adjustment of the month (t_50933627: ADJ-20261213-1510).
            $last = T_RCV_HEAD::on($conn)
                ->withTrashed()
                ->whereYear('created_at', '=', date('Y'))
                ->whereMonth('created_at', '=', date('m'))
                ->whereRaw("TRCV_RCVCD REGEXP '^[0-9]{4}/'")
                ->selectRaw("MAX(CAST(SUBSTRING_INDEX(TRCV_RCVCD, '/', 1) AS UNSIGNED)) AS last_seq")
                ->first();
            $lastSeq = (int) ($last->last_seq ?? 0);

            // Skip any code already on file (a soft-deleted head still owns its
            // number) so a save never revives an old head's history.
            $seq = $lastSeq;
            do {
                $seq++;
                $newDocumentCode = substr('000' . $seq, -4) . '/JAT/RCV/'
                    . $monthOfRoma[date('n') - 1] . '/' . date('Y');
            } while ($seq < $lastSeq + 1000 && T_RCV_HEAD::on($conn)->withTrashed()
                ->where('TRCV_RCVCD', $newDocumentCode)->exists());
        }

        // The renewal picker sends the split child it was picked from (SP-25-0610/2)
        // so dataDetail lists only that rented unit, but every reader of the return
        // key - dataDetail's returnedPerItem, the picker's r.rf join, and
        // markReturnedLines - matches the family (SP-25-0610). Store the family so
        // the return is counted; a PO receipt and a type 4/5 document keep their code.
        $reffno = $request->TRCV_REFFNO;
        if ($this->isReturnDocument($conn, (object) [
                'TRCV_SUPCD' => $request->TRCV_SUPCD,
                'TRCV_BRANCH' => Auth::user()->branch,
                'TRCV_REFFNO' => $reffno,
            ])
            && !DB::connection($conn)->table('T_DLVORDHEAD')
                ->where('TDLVORD_DLVCD', $reffno)
                ->whereIn('TDLVORD_TYPE', [4, 5])
                ->exists()) {
            $reffno = explode('/', $reffno)[0];
        }

        $head = T_RCV_HEAD::on($conn)->updateOrCreate([
            'TRCV_RCVCD' => $newDocumentCode,
            'TRCV_BRANCH' => Auth::user()->branch,
        ], [
            'TRCV_RCVCD' => $newDocumentCode,
            'TRCV_BRANCH' => Auth::user()->branch,
            'TRCV_SUPCD' => $request->TRCV_SUPCD,
            'TRCV_ISSUDT' => $request->TRCV_ISSUDT,
            'created_by' => Auth::user()->nick_name,
            'TRCV_DOCNO' => $request->TRCV_DOCNO,
            'TRCV_REFFNO' => $reffno,
            'TRCV_REMARK' => $request->TRCV_REMARK,
        ]);

        T_RCV_DETAIL::on($conn)->where('id_header', $head->id)->delete();
        foreach ($request->det as $key => $valueDet) {
            T_RCV_DETAIL::on($conn)->create([
                'id_header' => $head->id,
                'branch' => Auth::user()->branch,
                'created_by' => Auth::user()->nick_name,
                'po_number' => '',
                'item_code' => $valueDet['item_code'],
                'quantity' => $valueDet['quantity'],
                'unit_price' => $valueDet['unit_price'],
            ]);
        }

        return [
            'msg' => 'Receive Stored',
            'data' => $head
        ];
    }

    function loadById(Request $request)
    {
        $documentNumber = base64_decode($request->id);

        $RS = T_RCV_DETAIL::on($this->dedicatedConnection)->select(["id", "po_number", "item_code", "MITM_ITMNM", "quantity", "unit_price"])
            ->leftJoin("M_ITM", function ($join) {
                $join->on("item_code", "=", "MITM_ITMCD")
                    ->on('branch', '=', 'MITM_BRANCH');
            })
            ->where('id_header', $documentNumber)
            ->where('branch', Auth::user()->branch)
            ->whereNull('deleted_at')->get();


        $RSHeader = T_RCV_HEAD::on($this->dedicatedConnection)
            ->where('id', $documentNumber)
            ->get();


        return [
            'dataItem' => $RS,
            'dataHeader' => $RSHeader
        ];
    }

    function update(Request $request)
    {
        $affectedRow = T_RCV_HEAD::on($this->dedicatedConnection)
            ->where('id', base64_decode($request->id))
            ->where('TRCV_BRANCH', Auth::user()->branch)
            ->whereNull('TRCV_SUBMITTED_AT')
            ->update([
                'TRCV_ISSUDT' => $request->TRCV_ISSUDT,
                'TRCV_RCVCD' => $request->TRCV_RCVCD,
                'updated_by' => Auth::user()->nick_name
            ]);
        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    function search(Request $request)
    {
        $columnMap = [
            'T_RCV_HEAD.id',
            'MSUP_SUPNM',
            'TRCV_RCVCD',
        ];

        $RS = T_RCV_HEAD::on($this->dedicatedConnection)->select(["T_RCV_HEAD.id", "MSUP_SUPNM", "TRCV_RCVCD", "TRCV_ISSUDT", "MSUP_SUPCD", "TRCV_SUBMITTED_AT"])
            ->leftJoin("M_SUP", function ($join) {
                $join->on('TRCV_SUPCD', '=', 'MSUP_SUPCD')->on('TRCV_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->where($columnMap[$request->searchBy], 'like', '%' . $request->searchValue . '%')
            ->where('TRCV_BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->get();
        return ['data' => $RS];
    }

    function searchApi(Request $request)
    {
        $RS = T_RCV_HEAD::on($this->dedicatedConnection)->select([
            "T_RCV_HEAD.id",
            "TRCV_RCVCD",
            "TRCV_ISSUDT",
            "TRCV_REFFNO",
            "TRCV_DOCNO",
            "TRCV_REMARK",
            DB::raw("CASE WHEN MSUP_SUPCD IS NULL THEN MCUS_CUSCD ELSE MSUP_SUPCD END AS MSUP_SUPCD"),
            // Last fallback is the raw TRCV_SUPCD: a header whose party exists in
            // neither master still has an invoice code, and an empty Name column
            // tells the operator nothing. The code is the honest label.
            DB::raw("CASE WHEN MSUP_SUPCD IS NOT NULL THEN MSUP_SUPNM WHEN MCUS_CUSCD IS NOT NULL THEN MCUS_CUSNM ELSE TRCV_SUPCD END AS MSUP_SUPNM"),
            DB::raw("CASE WHEN MSUP_SUPCD IS NULL THEN MCUS_CURCD ELSE MSUP_CURCD END AS MSUP_CURCD"),
            "TRCV_SUBMITTED_AT",
            DB::raw('COALESCE(SUM(quantity), 0) AS TOT_RCV'),
            DB::raw('COALESCE(SUM(TRCVDET_TOTAMT), 0) AS TOT_AMT'),
            // 0, not NULL, when the party is in neither master: the formatter
            // renders NULL and 0 identically ("Unknown"), but a NULL here also
            // breaks any consumer that does arithmetic on the state.
            DB::raw('CASE WHEN MSUP_SUPCD IS NOT NULL THEN 1 WHEN MCUS_CUSCD IS NOT NULL THEN 2 ELSE 0 END AS RCV_STATE'),
            DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0) AS CONFIRMED_QTY')
        ])
            ->leftJoin("M_SUP", function ($join) {
                $join->on('TRCV_SUPCD', '=', 'MSUP_SUPCD')->on('TRCV_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->leftJoin("M_CUS", function ($join) {
                $join->on('TRCV_SUPCD', '=', 'MCUS_CUSCD')->on('TRCV_BRANCH', '=', 'MCUS_BRANCH');
            })
            // deleted_at IS NULL inside the derived table: the `det` relation below
            // filters soft-deleted rows (:616), so counting them here made TOT_RCV
            // disagree with the rows the Confirm dialog can list. Retail doc 548
            // rendered TOT_RCV=2 / CONFIRMED_QTY=1 (button ACTIVE) with det = 0.
            ->leftJoin(DB::raw('(SELECT T_RCV_DETAIL.*, (quantity * unit_price) AS TRCVDET_TOTAMT FROM T_RCV_DETAIL WHERE deleted_at IS NULL) T_RCV_DETAIL'), "T_RCV_HEAD.id", 'id_header')
            ->leftJoin('T_RCV_BC_DETAIL', "TRCVBC_DETID", 'T_RCV_DETAIL.id')
            ->with([
                'bc' => function ($f) {
                    $f->select(
                        'TRCVBC_BCCD',
                        'TRCV_RCVCD',
                        'TRCVBC_DOCNO',
                        'TRCVBC_BCQT',
                        'MSUP_SUPNM',
                        'item_code',
                        'MITM_ITMNM',
                        DB::raw("COALESCE((
                            SELECT SUM(CITRN_ITMQT)
                            FROM C_ITRN WHERE id_reff = TRCVBC_BCCD
                            AND CITRN_LOCCD = 'WH1'
                        ), 0) AS STOCK_QTY")
                    )
                        ->leftjoin('T_RCV_DETAIL', 'TRCVBC_DETID', 'T_RCV_DETAIL.id')
                        ->leftjoin('T_RCV_HEAD', 'T_RCV_HEAD.id', 'T_RCV_DETAIL.id_header')
                        ->leftjoin(DB::raw("(SELECT * FROM M_ITM) itm"), 'MITM_ITMCD', 'item_code')
                        ->leftjoin('M_SUP', 'MSUP_SUPCD', 'TRCV_SUPCD');
                },
                'det' => function ($f) {
                    $f->select(
                        'T_RCV_DETAIL.id',
                        'id_header',
                        'item_code',
                        DB::raw('quantity - COALESCE(SUM(TRCVBC_BCQT), 0) as quantity'),
                        'unit_price',
                        DB::raw('CASE WHEN id_reff IS NULL THEN 0 ELSE 1 END AS IS_CONFIRMED'),
                        DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0) AS CONFIRMED_QTY')
                    )
                        // ->join('T_RCV_HEAD', 'T_RCV_HEAD.id', 'id_header')
                        ->leftJoin('T_RCV_BC_DETAIL', 'TRCVBC_DETID', 'T_RCV_DETAIL.id')
                        ->leftJoin('C_ITRN', function ($join) {
                            $join->on('TRCVBC_BCCD', 'id_reff');
                            // $join->on('CITRN_DOCNO', 'TRCV_RCVCD');
                            // $join->where('CITRN_LOCCD', 'WH1');
                        })
                        ->groupBy(
                            'T_RCV_DETAIL.id',
                            'id_header',
                            'item_code',
                            'quantity',
                            'unit_price',
                            'id_reff'
                        )
                        ->having(DB::raw('quantity - COALESCE(SUM(TRCVBC_BCQT), 0)'), '>', 0)
                        ->whereNull('T_RCV_DETAIL.deleted_at')
                        ->get();
                }
            ])
            ->where('TRCV_BRANCH', Auth::user()->branch)
            ->whereNull('T_RCV_HEAD.deleted_at')
            // ADJ-/STK- headers belong to Stock Adjustment / Stock Taking, not
            // Incoming: they carry no T_RCV_DETAIL rows and no supplier, so they
            // render with every money/qty column NULL. COALESCE on DOCNO is
            // required, not cosmetic: TRCV_DOCNO is NULL on 212/247 jatpt rows
            // and `NULL NOT LIKE 'ADJ-%'` is NULL, so a bare predicate would
            // drop every one of them.
            ->whereRaw("COALESCE(TRCV_DOCNO, '') NOT LIKE 'ADJ-%'")
            ->whereRaw("COALESCE(TRCV_DOCNO, '') NOT LIKE 'STK-%'")
            ->where('TRCV_RCVCD', 'NOT LIKE', 'ADJ-%')
            ->where('TRCV_RCVCD', 'NOT LIKE', 'STK-%')
            ->groupBy(
                "T_RCV_HEAD.id",
                "MSUP_SUPNM",
                "MSUP_CURCD",
                "TRCV_RCVCD",
                "TRCV_ISSUDT",
                "TRCV_DOCNO",
                "TRCV_REFFNO",
                "MSUP_SUPCD",
                "MCUS_CUSCD",
                "MCUS_CUSNM",
                "MCUS_CURCD",
                "TRCV_SUBMITTED_AT"
            )
            ->orderBy('id', 'desc');

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RS->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        $perPage = $request->get('perPage', 20);
        $page = $request->get('page', 1);

        $paginated = $RS->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => $paginated->items(),
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
        ];
    }

    function getConfirmedIncomingList(Request $request)
    {
        $RS = T_RCV_HEAD::on($this->dedicatedConnection)->select([
            "T_RCV_HEAD.id",
            "TRCV_RCVCD",
            DB::raw("CONCAT(TRCV_RCVCD, ' - ', TRCV_ISSUDT, ' - ', TRCV_REFFNO) AS LABEL"),
            "TRCV_ISSUDT",
            "TRCV_REFFNO",
            "TRCV_DOCNO",
            DB::raw("CASE WHEN MSUP_SUPCD IS NULL THEN MCUS_CUSCD ELSE MSUP_SUPCD END AS MSUP_SUPCD"),
            DB::raw("CASE WHEN MSUP_SUPCD IS NULL THEN MCUS_CUSNM ELSE MSUP_SUPNM END AS MSUP_SUPNM"),
            DB::raw("CASE WHEN MSUP_SUPCD IS NULL THEN MCUS_CURCD ELSE MSUP_CURCD END AS MSUP_CURCD"),
            "TRCV_SUBMITTED_AT",
            DB::raw('SUM(quantity) AS TOT_RCV'),
            DB::raw('SUM(TRCVDET_TOTAMT) AS TOT_AMT'),
            DB::raw('CASE WHEN MSUP_SUPCD IS NULL THEN 2 ELSE 1 END AS RCV_STATE'),
            DB::raw('SUM(TRCVBC_BCQT) AS CONFIRMED_QTY')
        ])
            ->leftJoin("M_SUP", function ($join) {
                $join->on('TRCV_SUPCD', '=', 'MSUP_SUPCD')->on('TRCV_BRANCH', '=', 'MSUP_BRANCH');
            })
            ->leftJoin("M_CUS", function ($join) {
                $join->on('TRCV_SUPCD', '=', 'MCUS_CUSCD')->on('TRCV_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin(DB::raw('(SELECT T_RCV_DETAIL.*, (quantity * unit_price) AS TRCVDET_TOTAMT FROM T_RCV_DETAIL) T_RCV_DETAIL'), "T_RCV_HEAD.id", 'id_header')
            ->leftJoin('T_RCV_BC_DETAIL', "TRCVBC_DETID", 'T_RCV_DETAIL.id')
            ->with([
                'bc' => function ($f) {
                    $f->select(
                        'TRCVBC_BCCD',
                        'TRCV_RCVCD',
                        'TRCVBC_DOCNO',
                        'TRCVBC_BCQT',
                        'MSUP_SUPNM',
                        'item_code',
                        'MITM_ITMNM',
                        DB::raw("COALESCE((
                            SELECT SUM(CITRN_ITMQT)
                            FROM C_ITRN WHERE id_reff = TRCVBC_BCCD
                            AND CITRN_LOCCD = 'WH1'
                        ), 0) AS STOCK_QTY")
                    )
                        ->leftjoin('T_RCV_DETAIL', 'TRCVBC_DETID', 'T_RCV_DETAIL.id')
                        ->leftjoin('T_RCV_HEAD', 'T_RCV_HEAD.id', 'T_RCV_DETAIL.id_header')
                        ->leftjoin(DB::raw("(SELECT * FROM M_ITM) itm"), 'MITM_ITMCD', 'item_code')
                        ->leftjoin('M_SUP', 'MSUP_SUPCD', 'TRCV_SUPCD');
                },
                'det' => function ($f) {
                    $f->select(
                        'T_RCV_DETAIL.id',
                        'id_header',
                        'item_code',
                        'MITM_ITMNM',
                        DB::raw('quantity as quantity'),
                        'unit_price',
                        DB::raw('CASE WHEN id_reff IS NULL THEN 0 ELSE 1 END AS IS_CONFIRMED'),
                        DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0) - quantity AS CONFIRMED_QTY')
                    )
                        // ->join('T_RCV_HEAD', 'T_RCV_HEAD.id', 'id_header')
                        ->leftJoin('T_RCV_BC_DETAIL', 'TRCVBC_DETID', 'T_RCV_DETAIL.id')
                        ->join('M_ITM', 'MITM_ITMCD', 'item_code')
                        ->leftJoin('C_ITRN', function ($join) {
                            $join->on('TRCVBC_BCCD', 'id_reff');
                            // $join->on('CITRN_DOCNO', 'TRCV_RCVCD');
                        })
                        ->where('CITRN_LOCCD', 'WH1')
                        ->groupBy(
                            'T_RCV_DETAIL.id',
                            'id_header',
                            'item_code',
                            'MITM_ITMNM',
                            'quantity',
                            'unit_price',
                            'id_reff'
                        )
                        ->having(DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0)'), '>', 0)
                        ->whereNull('T_RCV_DETAIL.deleted_at')
                        ->get();
                }
            ])
            ->whereHas('det', function ($f) {
                $f->select(
                    'T_RCV_DETAIL.id',
                    'id_header',
                    'item_code',
                    DB::raw('quantity - COALESCE(SUM(TRCVBC_BCQT), 0) as quantity'),
                    'unit_price',
                    DB::raw('CASE WHEN id_reff IS NULL THEN 0 ELSE 1 END AS IS_CONFIRMED'),
                    DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0) AS CONFIRMED_QTY')
                )
                    // ->join('T_RCV_HEAD', 'T_RCV_HEAD.id', 'id_header')
                    ->leftJoin('T_RCV_BC_DETAIL', 'TRCVBC_DETID', 'T_RCV_DETAIL.id')
                    ->leftJoin('C_ITRN', function ($join) {
                        $join->on('TRCVBC_BCCD', 'id_reff');
                        // $join->on('CITRN_DOCNO', 'TRCV_RCVCD');
                        // $join->where('CITRN_LOCCD', 'WH1');
                    })
                    ->groupBy(
                        'T_RCV_DETAIL.id',
                        'id_header',
                        'item_code',
                        'quantity',
                        'unit_price',
                        'id_reff'
                    )
                    ->having(DB::raw('COALESCE(SUM(TRCVBC_BCQT), 0)'), '>', 0)
                    ->whereNull('T_RCV_DETAIL.deleted_at');
            })
            ->where('TRCV_BRANCH', Auth::user()->branch)
            ->where('TRCV_RCVCD', 'NOT LIKE', 'STK%')
            // Outgoing Return only returs PO receipts; customer receipts
            // (TRCV_SUPCD holding a CUST code, no M_SUP row) are excluded.
            ->whereNotNull('MSUP_SUPCD')
            ->groupBy(
                "T_RCV_HEAD.id",
                "MSUP_SUPNM",
                "MSUP_CURCD",
                "TRCV_RCVCD",
                "TRCV_ISSUDT",
                "TRCV_DOCNO",
                "TRCV_REFFNO",
                "MSUP_SUPCD",
                "MCUS_CUSCD",
                "MCUS_CUSNM",
                "MCUS_CURCD",
                "TRCV_SUBMITTED_AT"
            );

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RS->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        return ['data' => $RS->get()];
    }

    function submit(Request $request)
    {
        $conn = $this->dedicatedConnection;

        try {
            $doc = base64_decode($request->id);

            return DB::connection($conn)->transaction(function () use ($doc, $conn) {
                // Claim the document first. The guard is what makes repeat
                // submit free: only the caller that flips TRCV_SUBMITTED_AT
                // from NULL gets to post stock, everyone else sees 0 rows.
                $head = T_RCV_HEAD::on($conn)
                    ->where('id', $doc)
                    ->where('TRCV_BRANCH', Auth::user()->branch)
                    ->whereNull('TRCV_SUBMITTED_AT')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if (!$head) {
                    return ['message' => 'Already submitted or not found', 'posted' => 0];
                }

                T_RCV_HEAD::on($conn)->where('id', $head->id)->update([
                    'TRCV_SUBMITTED_AT' => date('Y-m-d H:i:s'),
                    'TRCV_SUBMITTED_BY' => Auth::user()->nick_name
                ]);

                $incLeg = $this->whFor('EVENT_LIST_INC_PO', self::FLAG_INC, $conn, $head->TRCV_BRANCH);
                $incLoc = $incLeg['MGECD_VALUE'] ?? 'WH1';
                $incForm = $incLeg['MGECD_DESC'] ?? 'INC-SHP';

                // THIS document's lines only - the old query joined the whole
                // T_RCV_DETAIL table with no filter and posted every document.
                $lines = T_RCV_DETAIL::on($conn)
                    ->where('id_header', $head->id)
                    ->where('branch', $head->TRCV_BRANCH)
                    ->whereNull('deleted_at')
                    ->get();

                $tobeSaved = [];
                foreach ($lines as $r) {
                    $exists = C_ITRN::on($conn)
                        ->where('CITRN_LOCCD', $incLoc)
                        ->where('CITRN_DOCNO', $head->TRCV_RCVCD)
                        ->where('CITRN_FORM', $incForm)
                        ->where('id_reff', $r->id)
                        ->exists();

                    // A line already carrying a barcode was posted by
                    // confirmIncoming(); it must not be posted twice.
                    $lineConfirmed = T_RCV_BC_DETAIL::on($conn)
                        ->where('TRCVBC_DETID', $r->id)
                        ->exists();

                    if ($exists || $lineConfirmed) {
                        continue;
                    }

                    $tobeSaved[] = [
                        'CITRN_BRANCH' => $head->TRCV_BRANCH,
                        'CITRN_LOCCD' => $incLoc,
                        'CITRN_DOCNO' => $head->TRCV_RCVCD,
                        'CITRN_ISSUDT' => $head->TRCV_ISSUDT,
                        'CITRN_FORM' => $incForm,
                        'CITRN_ITMCD' => $r->item_code,
                        'CITRN_ITMQT' => $r->quantity,
                        'CITRN_PRCPER' => $r->unit_price,
                        'CITRN_PRCAMT' => $r->unit_price * $r->quantity,
                        'created_by' => Auth::user()->nick_name,
                        'created_at' => date('Y-m-d H:i:s'),
                        'id_reff' => $r->id,
                    ];
                }

                if (!empty($tobeSaved)) {
                    C_ITRN::on($conn)->insert($tobeSaved);
                }

                // returned_at is written here: the return only counts once its
                // stock exists. A throw above rolls both back together.
                $this->markReturnedLines($conn, $head, $lines->pluck('item_code')->all());

                return ['message' => 'Submitted successfully', 'posted' => count($tobeSaved)];
            });
        } catch (Exception $e) {
            // transaction() already rolled back; this is only the report.
            return response()->json([[$e->getMessage()]], 406);
        }
    }

    function confirmIncoming(Request $request)
    {
        ini_set('max_execution_time', 700);
        $validator = Validator::make($request->all(), [
            'TRCV_RCVCD' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        foreach ($request->det as $key => $value) {
            $incLeg = $this->whFor('EVENT_LIST_INC_PO', self::FLAG_INC, $this->dedicatedConnection, Auth::user()->branch);
            $incLoc = $incLeg['MGECD_VALUE'] ?? 'WH1';
            $incForm = $incLeg['MGECD_DESC'] ?? 'INC-SHP';

            $cek = C_ITRN::on($this->dedicatedConnection)
                ->where('CITRN_LOCCD', $incLoc)
                ->where('CITRN_DOCNO', $request->TRCV_RCVCD)
                ->where('CITRN_FORM', $incForm)
                ->where('id_reff', $value['id'])
                ->first();

            $cekLineConfirmed = T_RCV_BC_DETAIL::on($this->dedicatedConnection)
                ->where('TRCVBC_DETID', $value['id'])
                ->exists();

            if (empty($cek) && !$cekLineConfirmed && isset($value['IS_CONFIRMED']) && $value['IS_CONFIRMED'] == 1) {
                $bc = !empty($value['BARCODE'])
                    ? $value['BARCODE']
                    : $this->checkLastBarcode(true)['lastBarcode'];

                C_ITRN::on($this->dedicatedConnection)->create([
                    'CITRN_BRANCH' => Auth::user()->branch,
                    'CITRN_LOCCD' => $incLoc,
                    'CITRN_DOCNO' => $request->TRCV_RCVCD,
                    'CITRN_ISSUDT' => $request->TRCV_ISSUDT,
                    'CITRN_FORM' => $incForm,
                    'CITRN_ITMCD' => $value['item_code'],
                    'CITRN_ITMQT' => $value['CONFIRMED_QTY'],
                    'CITRN_PRCPER' => $value['unit_price'],
                    'CITRN_PRCAMT' => $value['unit_price'] * $value['CONFIRMED_QTY'],
                    'created_by' => Auth::user()->nick_name,
                    'created_at' => date('Y-m-d H:i:s'),
                    'id_reff' => $bc,
                ]);

                T_RCV_DETAIL::on($this->dedicatedConnection)->where('id', $value['id'])->update([
                    'updated_by' => Auth::user()->nick_name,
                ]);

                // Save to be incoming barcode
                T_RCV_BC_DETAIL::on($this->dedicatedConnection)->create([
                    'TRCVBC_BCCD' => $bc,
                    'TRCVBC_DOCNO' => $request->TRCV_RCVCD,
                    'TRCVBC_BCQT' => $value['CONFIRMED_QTY'],
                    'TRCVBC_DETID' => $value['id'],
                ]);
            }
        }

        $cekConfirmed = array_filter($request->det, function ($f) {
            return isset($f['IS_CONFIRMED']) && $f['IS_CONFIRMED'] == 1;
        });

        if (count($cekConfirmed) === count($request->det)) {
            T_RCV_HEAD::on($this->dedicatedConnection)->where('TRCV_RCVCD', $request->TRCV_RCVCD)->update([
                'TRCV_SUBMITTED_AT' => date('Y-m-d H:i:s'),
                'TRCV_SUBMITTED_BY' => Auth::user()->nick_name,
            ]);

            // This path posts stock through the barcode confirm instead of
            // submit(), so it must also write returned_at - otherwise the
            // returned delivery line stays locked in Outgoing Confirmation
            // (carriedQty still sees it as shipped).
            $head = T_RCV_HEAD::on($this->dedicatedConnection)
                ->where('TRCV_RCVCD', $request->TRCV_RCVCD)
                ->where('TRCV_BRANCH', Auth::user()->branch)
                ->first();

            if ($head) {
                $codes = array_map(function ($f) {
                    return $f['item_code'] ?? null;
                }, $cekConfirmed);
                $this->markReturnedLines($this->dedicatedConnection, $head, $codes);
            }
        }

        return ['MSG' => 'Submitted successfully'];
    }

    function exportBarcode(Request $request)
    {
        return Excel::download(
            new incomingBarcodeExport(
                $this->dedicatedConnection,
                $request->bc
            ),
            'incomingBarcodeExport.xlsx'
        );
    }

    function checkLastBarcode($isIncrement = false)
    {
        // Build the next barcode the same way gencode does (root M_GENCODE, scoped by MGECD_CG).
        // Preview (false) computes without saving; allocation (true) advances and returns it.
        $gencode = $this->getGencodeData('BCGENCODE', $this->dedicatedConnection, (bool) $isIncrement)->getData(true);
        $bc = $gencode['success'] ? $gencode['data'] : null;

        if ($isIncrement) {
            // ensure uniqueness when allocating. The barcode is carried by both
            // the registry and C_ITRN.id_reff; checking only the registry let a
            // barcode that exists solely on stock rows (test/manual inserts) be
            // handed out a second time.
            while ($bc && (
                T_RCV_BC_DETAIL::on($this->dedicatedConnection)
                ->where('TRCVBC_BCCD', $bc)
                ->exists()
                || C_ITRN::on($this->dedicatedConnection)
                ->where('id_reff', $bc)
                ->exists()
            )) {
                $gencode = $this->getGencodeData('BCGENCODE', $this->dedicatedConnection, true)->getData(true);
                $bc = $gencode['success'] ? $gencode['data'] : null;
            }
        }

        return [
            'lastBarcode' => $bc ?? ''
        ];
    }

    /**
     * FIFO remainder per ledger row, in cents, keyed by C_ITRN.id.
     *
     * A document's stock is not its own qty. The un-barcoded ledger of one item
     * at one location is the whole set of id_reff-null movements in
     * (CITRN_ISSUDT, id) order; a negative row (OUT-SHP / OUT-TRF-LOC / ADJ-OUT)
     * consumes the OLDEST open document first, so what a document can still
     * supply is what survives after every older movement has had its say.
     * Summing the remainders reproduces SUM(CITRN_ITMQT) for the item, which is
     * the invariant the picker total restates.
     *
     * $rows must be ordered by item, then (CITRN_ISSUDT, id) - the deque is
     * cleared whenever the item changes, so one call may span many items.
     * Debt that outlives the open documents is carried to the next positive row
     * of the SAME item, and dropped only when the item changes: an item may go
     * negative and come back, and its later stock is already spent by that gap.
     *
     * @return array<int,int>  cents per row id; 0 for consumed and OUT rows
     */
    private static function fifoRemainingCents($rows): array
    {
        $toCents = fn($v): int => (int) round((float) $v * 100);

        $remaining = [];
        $open = [];   // row ids of open positive rows, oldest first
        $item = null;
        $carry = 0;   // leftover OUT debt of the current item (oversold: ledger went negative)

        foreach ($rows as $row) {
            if ($item !== $row->CITRN_ITMCD) {
                $item = $row->CITRN_ITMCD;
                $open = [];
                $carry = 0;
            }

            $qty = $toCents($row->CITRN_ITMQT);

            if ($qty > 0) {
                // An earlier OUT row of the same item oversold the ledger; the
                // debt eats this row too, otherwise the totals stop matching
                // SUM(CITRN_ITMQT) and drained stock would be offered again.
                if ($carry > 0) {
                    $take = min($carry, $qty);
                    $qty -= $take;
                    $carry -= $take;
                }
                $remaining[$row->id] = $qty;
                if ($qty > 0) {
                    $open[] = $row->id;
                }
                continue;
            }

            $remaining[$row->id] = 0;
            // Consecutive OUT rows compound their debt; -$qty alone would drop
            // what the previous negative row left owing.
            $debt = $carry - $qty;

            while ($debt > 0 && $open) {
                $head = $open[0];
                if ($remaining[$head] <= 0) {
                    array_shift($open);
                    continue;
                }
                $take = min($debt, $remaining[$head]);
                $remaining[$head] -= $take;
                $debt -= $take;
                if ($remaining[$head] <= 0) {
                    array_shift($open);
                }
            }

            $carry = $debt;   // anything left over is owed by the next positive row
        }

        return $remaining;
    }

    /**
     * "docno|item" keys whose ADJ stock is shadowed by a barcoded twin at the
     * same docno+item+location+branch.
     *
     * t_3437afbb nulled id_reff on 732 duplicate ADJ rows, so a null ADJ row
     * with a barcoded twin is a ghost: labelling it again would repeat the
     * double-count of t_1b8292a2. Only ADJ rows are tested - for any other form
     * a barcoded sibling is the normal outcome of partial labelling.
     *
     * Shared by the picker and the submit path - one rule, one place - so a
     * direct POST naming a shadowed ADJ docno is rejected, not merely hidden.
     * Shadowed rows stay in the FIFO ledger (they are real movements that OUT
     * rows ate against) but hold no takeable remainder.
     */
    private function adjShadowedDocItems(string $loc, string $branch): array
    {
        return DB::connection($this->dedicatedConnection)->table('C_ITRN')
            ->where('CITRN_BRANCH', $branch)
            ->where('CITRN_LOCCD', $loc)
            ->whereNotNull('id_reff')
            ->whereIn('CITRN_FORM', self::ADJUSTMENT_FORMS)
            ->select('CITRN_DOCNO', 'CITRN_ITMCD')
            ->distinct()
            ->get()
            ->mapWithKeys(fn($r) => [$r->CITRN_DOCNO . '|' . $r->CITRN_ITMCD => true])
            ->all();
    }

    /** Whether one document's row of an ADJ form is shadowed by a barcoded twin. */
    private static function rowIsShadowed($row, array $shadowed): bool
    {
        return in_array($row->CITRN_FORM, self::ADJUSTMENT_FORMS, true)
            && isset($shadowed[$row->CITRN_DOCNO . '|' . $row->CITRN_ITMCD]);
    }

    /**
     * Un-barcoded movements of one item at one location/branch, oldest first.
     *
     * C_ITRN.id_reff is overloaded: on receive lines it holds the integer
     * T_RCV_DETAIL id (set by submit/confirmIncoming), on barcoded stock it
     * holds the barcode string. So "already labelled" is simply "id_reff is
     * not null" - same rule transferRequestController::unbarcodedStock uses.
     *
     * The WHOLE ledger is returned, not just the chosen document: an OUT row on
     * another document is what decides how much of this document is still
     * there (see fifoRemainingCents). Negative rows are deliberately kept - they
     * are the consumers.
     *
     * $lockForUpdate matters: a barcode is a label on stock that already exists,
     * so two concurrent creates must not both see the same rows and stamp the
     * same physical quantity twice. Callers must already be in a transaction.
     */
    private function unbarcodedLedger(string $item, string $loc, string $branch, bool $lockForUpdate = false)
    {
        $query = DB::connection($this->dedicatedConnection)->table('C_ITRN')
            ->where('CITRN_ITMCD', $item)
            ->where('CITRN_LOCCD', $loc)
            ->where('CITRN_BRANCH', $branch)
            ->whereNull('id_reff')
            ->where('CITRN_ITMQT', '<>', 0)
            ->orderBy('CITRN_ISSUDT')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * The rows one document may still supply, each paired with its FIFO
     * remainder, locked for the caller's transaction.
     *
     * A barcode labels stock that already exists at that exact source key -
     * item, document, form, location, branch - so there is deliberately no
     * item-only, item+location, or guessed-form fallback.
     *
     * The cap is the row's REMAINDER, never the row's own qty: an older OUT row
     * already spent part of it. OUT rows are never touched - they stay in the
     * ledger, so a recompute after a take yields (total - take).
     *
     * @return array<int,array{row:object,remaining:int}>  cents, FIFO order
     */
    private function lockUnbarcodedStock(string $item, string $docNo, string $form, string $loc, string $branch): array
    {
        $ledger = $this->unbarcodedLedger($item, $loc, $branch, true);
        $remaining = self::fifoRemainingCents($ledger);
        $shadowed = $this->adjShadowedDocItems($loc, $branch);

        $pool = [];
        foreach ($ledger as $row) {
            if ($row->CITRN_DOCNO !== $docNo || $row->CITRN_FORM !== $form) {
                continue;
            }
            if (self::rowIsShadowed($row, $shadowed)) {
                continue;
            }
            $pool[] = ['row' => $row, 'remaining' => $remaining[$row->id] ?? 0];
        }

        return $pool;
    }

    /**
     * Split a pool row's money amount between the labelled portion and the
     * remainder that stays on the original row.
     *
     * Conservation, not recomputation: `PRCAMT == PRCPER * ITMQT` does not hold
     * for every pool row (jatcv C_ITRN.id=420 is a TRF-OUT row carrying qty +1
     * and amount -1222221), so deriving the amount from the price would silently
     * restate money - and flip that negative amount positive. The remainder is a
     * share of the original amount; the labelled part is
     * `original - remainder`, so the two halves sum back to the original by
     * construction.
     *
     * Arithmetic is exact: CITRN_PRCAMT has numeric scale 2, so every amount is
     * held as an integer number of cents and the share is computed with integer
     * arithmetic only. `original * unlabeled / avail` is decomposed as
     * `q*unlabeled + r*unlabeled/avail` (q, r from the intdiv/mod split against
     * avail) so no intermediate exceeds the original amount and `r*unlabeled`
     * stays under avail^2, which fits in an int64 for the double(8,2) qty
     * column. Rounding is half away from zero, at the cent boundary.
     * No bcmath/gmp dependency: neither is in composer.json.
     */
    private static function splitAmount($originalAmount, float $take, float $avail): array
    {
        $toCents = fn(float $v): int => (int) round($v * 100);

        $original  = $toCents((float) $originalAmount);
        $availC    = $toCents($avail);
        // Column scale is 2, so a positive qty is >= 1 cent; the guard keeps a
        // sub-cent value from dividing by zero instead of failing the request.
        if ($availC <= 0) {
            return [$original / 100, 0.0];
        }
        $unlabeled = $availC - $toCents($take);

        $q = intdiv($original, $availC);
        $r = $original % $availC;
        $p = $r * $unlabeled;
        // round(abs(p) / availC), half away from zero, keeping p's sign.
        $remainder = $q * $unlabeled
            + intdiv(abs($p) * 2 + $availC, 2 * $availC) * ($p < 0 ? -1 : 1);

        return [($original - $remainder) / 100, $remainder / 100];
    }

    /**
     * Source pools the direct-barcode picker may offer, one row per document
     * that can STILL supply stock, with available_qty = its FIFO remainder.
     *
     * READ-ONLY by contract: no lock, no write, no transaction. The submit path
     * (saveDirectBarcode) re-checks under lockForUpdate, so this is a hint list,
     * never a reservation.
     *
     * Remaining is computed over the whole un-barcoded ledger of the item
     * (fifoRemainingCents): a document that OUT rows already fully consumed
     * holds 0 and is not offered at all - the picker used to show
     * ADJ-INC 100/100/209 as 409 for SP-03114 WH1 when the balance was 209.
     * Summing available_qty across the rows of one item reproduces
     * SUM(CITRN_ITMQT) for that item at this location, and every offered row is
     * a valid submit candidate.
     *
     * branch and location come from the server (Auth::user()->branch and the
     * WH1 warehouse saveDirectBarcode uses); client input for them is ignored.
     *
     * Pagination is done in PHP over the aggregated rows: the remainder is a
     * running computation, so the zero-remainder filter cannot be pushed into
     * the SQL without a window function (not portable to every driver this app
     * ships against).
     */
    function unbarcodedSourcePools(Request $request)
    {
        $branch = Auth::user()->branch;
        $loc    = 'WH1';
        $term   = trim((string) $request->input('q', ''));
        $page   = max(1, (int) $request->input('page', 1));
        $size   = (int) $request->input('per_page', 100);
        $size   = $size > 0 && $size <= 500 ? $size : 100;

        $query = DB::connection($this->dedicatedConnection)->table('C_ITRN')
            ->leftJoin('M_ITM', function ($join) {
                $join->on('C_ITRN.CITRN_ITMCD', '=', 'M_ITM.MITM_ITMCD')
                    ->on('C_ITRN.CITRN_BRANCH', '=', 'M_ITM.MITM_BRANCH');
            })
            ->where('C_ITRN.CITRN_BRANCH', $branch)
            ->where('C_ITRN.CITRN_LOCCD', $loc)
            ->whereNull('C_ITRN.id_reff')
            ->where('C_ITRN.CITRN_ITMQT', '<>', 0)
            // The term is applied AFTER the FIFO fold below: filtering the rows
            // first would hide the OUT rows that drained a document and let a
            // search by an old docno resurrect stock it no longer has.
            ->orderBy('C_ITRN.CITRN_ITMCD')
            ->orderBy('C_ITRN.CITRN_ISSUDT')
            ->orderBy('C_ITRN.id')
            // Raw column names, not aliases: fifoRemainingCents() reads them.
            ->select(
                'C_ITRN.id',
                'C_ITRN.CITRN_DOCNO',
                'C_ITRN.CITRN_FORM',
                'C_ITRN.CITRN_ITMCD',
                'C_ITRN.CITRN_LOCCD',
                'C_ITRN.CITRN_BRANCH',
                'C_ITRN.CITRN_ISSUDT',
                'C_ITRN.CITRN_ITMQT',
                'M_ITM.MITM_ITMNM as MITM_ITMNM'
            );

        $ledger = $query->get();
        $remaining = self::fifoRemainingCents($ledger);
        $shadowed  = $this->adjShadowedDocItems($loc, $branch);

        // Fold the ledger into one row per document. The ledger is already
        // ordered (ISSUDT, id), so the first surviving row of a doc is its
        // oldest movement and its date.
        $pools = [];
        foreach ($ledger as $row) {
            $left = $remaining[$row->id] ?? 0;
            if ($left <= 0 || self::rowIsShadowed($row, $shadowed)) {
                continue;
            }

            $key = $row->CITRN_DOCNO . '|' . $row->CITRN_FORM . '|' . $row->CITRN_ITMCD
                . '|' . $row->CITRN_LOCCD . '|' . $row->CITRN_BRANCH;

            if (!isset($pools[$key])) {
                $pools[$key] = [
                    'source_docno'  => $row->CITRN_DOCNO,
                    'source_form'   => $row->CITRN_FORM,
                    'item_code'     => $row->CITRN_ITMCD,
                    'item_name'     => $row->MITM_ITMNM,
                    'location'      => $row->CITRN_LOCCD,
                    'branch'        => $row->CITRN_BRANCH,
                    'available_qty' => 0.0,
                    'entry_date'    => $row->CITRN_ISSUDT,
                ];
            }

            $pools[$key]['available_qty'] = round($pools[$key]['available_qty'] + $left / 100, 2);
        }

        if ($term !== '') {
            $pools = array_filter($pools, fn($p) => stripos((string) $p['source_docno'], $term) !== false
                || stripos((string) $p['item_code'], $term) !== false
                || stripos((string) $p['item_name'], $term) !== false);
        }

        $pools = array_values($pools);

        usort($pools, fn($a, $b) => [$a['entry_date'], $a['source_docno']] <=> [$b['entry_date'], $b['source_docno']]);

        $total = count($pools);
        $slice = array_slice($pools, ($page - 1) * $size, $size);

        return new LengthAwarePaginator($slice, $total, $size, $page, [
            'path'  => $request->url(),
            'query' => $request->query(),
        ]);
    }

    /**
     * Existing barcodes of ONE item that still carry stock at this
     * branch/location, so the operator may label a source pool with a barcode
     * already printed and on the shelf instead of generating a new one.
     *
     * A barcode string is not unique inside a CG - one string may label several
     * items and outlive its own stock - so both the item filter and the
     * positive SUM() are required. That pair is the same rule
     * saveDirectBarcode enforces under lock on submit.
     *
     * READ-ONLY hint list, like unbarcodedSourcePools: the submit re-checks.
     * Branch-scoped, ONE row per barcode, qty = that barcode's WH1 stock (the
     * only location this dialog labels; stock elsewhere counts as 0). Barcodes
     * whose WH1 stock is 0 are still listed - the operator may want to see the
     * label exists; saveDirectBarcode refuses them with 406.
     */
    function reusableBarcodes(Request $request)
    {
        $item = trim((string) $request->input('item_code', ''));
        if ($item === '') {
            return response()->json(['item_code' => ['item_code is required']], 406);
        }

        $branch = Auth::user()->branch;

        // Only REGISTERED barcodes: C_ITRN.id_reff is overloaded - receive lines
        // posted by submit() store the numeric T_RCV_DETAIL id there. Offering
        // those would label stock with a string no scanner can resolve.
        $rows = DB::connection($this->dedicatedConnection)->table('C_ITRN')
            ->where('CITRN_BRANCH', $branch)
            ->where('CITRN_ITMCD', $item)
            ->whereNotNull('id_reff')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('T_RCV_BC_DETAIL')
                    ->whereColumn('TRCVBC_BCCD', 'C_ITRN.id_reff');
            })
            // Destination is always WH1 (saveDirectBarcode pins $loc='WH1'):
            // qty is the WH1 share only; no HAVING, so zero-stock barcodes of
            // this item still show up (with qty 0) instead of vanishing.
            ->groupBy('id_reff')
            ->orderBy('id_reff')
            ->select('id_reff', DB::raw("SUM(CASE WHEN CITRN_LOCCD = 'WH1' THEN CITRN_ITMQT ELSE 0 END) as qty"))
            ->get();

        return [
            'data' => $rows->map(fn($r) => [
                'barcode' => $r->id_reff,
                'qty'     => (float) $r->qty,
                'loc'     => 'WH1',
            ])->all(),
        ];
    }

    function saveDirectBarcode(Request $request)
    {
        ini_set('max_execution_time', 700);

        // A barcode labels stock that already exists. The request must name the
        // exact source pool: source_docno + source_form are SOURCE identifiers,
        // never the generated barcode and never the destination form (BC-DIRECT).
        $validator = Validator::make($request->all(), [
            'source_docno' => 'required|string',
            'source_form' => 'required|string',
            'item_code' => 'required|string',
            'quantity' => 'required|numeric|gt:0',
            // Optional: reuse an EXISTING same-item barcode as the destination.
            'barcode' => 'nullable|string|max:19', // C_ITRN.id_reff is varchar(19)
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $sourceDocNo = trim((string) $request->source_docno);
        $sourceForm  = trim((string) $request->source_form);
        $itemCode    = (string) $request->item_code;

        // Blank-but-present values must fail like missing ones: `required`
        // rejects "" but lets a whitespace-only string through.
        if ($sourceDocNo === '' || $sourceForm === '') {
            return response()->json([
                'source' => ['source_docno and source_form must not be blank'],
            ], 406);
        }

        $branch = Auth::user()->branch;
        $loc    = 'WH1';

        // Quantities are held in minor units (column scale 2) so allocation is
        // exact instead of drifting through float subtraction.
        $requestedC = (int) round((float) $request->quantity * 100);
        if ($requestedC <= 0) {
            return response()->json([
                'quantity' => ['Quantity must be greater than zero'],
            ], 406);
        }

        $conn = DB::connection($this->dedicatedConnection);
        $conn->beginTransaction();

        try {
            // Availability is recomputed here, under the row locks - never
            // summed beforehand on unlocked rows. The cap is the FIFO remainder
            // of the CHOSEN document, the same rule the picker shows, so a doc
            // that OUT rows already drained can no longer be labelled.
            $pool = $this->lockUnbarcodedStock($itemCode, $sourceDocNo, $sourceForm, $loc, $branch);
            $availableC = 0;
            foreach ($pool as $entry) {
                $availableC += $entry['remaining'];
            }

            if ($availableC < $requestedC) {
                $conn->rollBack();
                return response()->json([
                    'item_code' => [
                        "Stock not enough for item {$itemCode} on {$sourceForm} {$sourceDocNo} at {$loc}. "
                        . 'Un-barcoded (source-owned) stock: ' . ($availableC / 100)
                        . ', requested: ' . ($requestedC / 100),
                    ],
                ], 406);
            }

            $reuseBc = trim((string) $request->input('barcode', ''));
            if ($reuseBc !== '') {
                // Reuse is a label on stock the SAME ITEM already carries: the
                // string must own rows of this item here whose total is still
                // positive. A barcode is not unique inside a CG - it can name
                // another item, or every row of it may have been consumed - and
                // either case would put the pool under a label that does not
                // describe it. Checked under the same lock as the pool.
                // Rows, not SUM(): a locking read cannot carry an aggregate.
                // Must be a REGISTERED barcode (registry row), not a numeric
                // T_RCV_DETAIL id that submit() left in id_reff.
                $bbRows = C_ITRN::on($this->dedicatedConnection)
                    ->where('id_reff', $reuseBc)
                    ->where('CITRN_ITMCD', $itemCode)
                    ->where('CITRN_BRANCH', $branch)
                    ->where('CITRN_LOCCD', $loc)
                    ->whereExists(function ($q) use ($reuseBc) {
                        $q->select(DB::raw(1))->from('T_RCV_BC_DETAIL')
                            ->where('TRCVBC_BCCD', $reuseBc);
                    })
                    ->lockForUpdate()
                    ->get(['CITRN_ITMQT']);

                $bbC = 0;
                foreach ($bbRows as $bbRow) {
                    $bbC += (int) round((float) $bbRow->CITRN_ITMQT * 100);
                }

                if ($bbC <= 0) {
                    $conn->rollBack();
                    return response()->json([
                        'barcode' => [
                            "Barcode {$reuseBc} holds no stock for item {$itemCode} and cannot be reused",
                        ],
                    ], 406);
                }
                $bc = $reuseBc;
            } else {
                $bc = $this->checkLastBarcode(true)['lastBarcode'];
                if (empty($bc)) {
                    throw new Exception('Barcode generator returned no value');
                }
            }

            // Consume the locked pool: each touched source row is split into a
            // labelled portion (new row carrying id_reff) plus a remainder that
            // stays un-barcoded on the original row. No net-new inventory.
            //
            // The take is capped at the row's FIFO remainder, never its own qty:
            // an older OUT row already spent the difference, and that OUT row is
            // left untouched. Positives shrink by exactly the take, so a
            // recompute after the take yields (old total - take).
            $remainingC = $requestedC;
            foreach ($pool as $entry) {
                if ($remainingC <= 0) {
                    break;
                }

                $row      = $entry['row'];
                $takeC    = min($remainingC, $entry['remaining']);
                if ($takeC <= 0) {
                    continue;
                }

                $rowC  = (int) round((float) $row->CITRN_ITMQT * 100);
                [$takeAmt, $restAmt] = self::splitAmount((float) $row->CITRN_PRCAMT, $takeC / 100, $rowC / 100);

                C_ITRN::on($this->dedicatedConnection)->create([
                    'CITRN_BRANCH' => $row->CITRN_BRANCH,
                    'CITRN_LOCCD'  => $row->CITRN_LOCCD,
                    'CITRN_DOCNO'  => $row->CITRN_DOCNO,
                    // The labelled row is CREATED now, so it belongs to the
                    // current ledger period - copying the source document date
                    // buried it in that period's opening balance. Matches
                    // LocationTraits::createStockRow().
                    'CITRN_ISSUDT' => date('Y-m-d'),
                    'CITRN_FORM'   => 'BC-DIRECT',
                    'CITRN_ITMCD'  => $row->CITRN_ITMCD,
                    'CITRN_ITMQT'  => $takeC / 100,
                    'CITRN_PRCPER' => $row->CITRN_PRCPER,
                    'CITRN_PRCAMT' => $takeAmt,
                    'created_by'   => Auth::user()->nick_name,
                    'created_at'   => date('Y-m-d H:i:s'),
                    'id_reff'      => $bc,
                ]);

                if ($takeC === $rowC) {
                    // Fully labelled: no remainder left on the source row.
                    C_ITRN::on($this->dedicatedConnection)->where('id', $row->id)->delete();
                } else {
                    C_ITRN::on($this->dedicatedConnection)->where('id', $row->id)->update([
                        'CITRN_ITMQT'  => ($rowC - $takeC) / 100,
                        'CITRN_PRCAMT' => $restAmt,
                        'updated_by'   => Auth::user()->nick_name,
                    ]);
                }

                $remainingC -= $takeC;
            }

            if ($remainingC !== 0) {
                throw new Exception('Allocation did not cover the requested quantity');
            }

            // Barcode registry record. TRCVBC_DOCNO keeps the source document
            // (provenance); destination form stays BC-DIRECT-only in C_ITRN.
            T_RCV_BC_DETAIL::on($this->dedicatedConnection)->create([
                'TRCVBC_BCCD'  => $bc,
                'TRCVBC_DOCNO' => $sourceDocNo,
                'TRCVBC_BCQT'  => $requestedC / 100,
                'TRCVBC_DETID' => null,
            ]);

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            return response()->json([[$e->getMessage()]], 406);
        }

        return ['MSG' => 'Barcode saved successfully', 'TRCVBC_BCCD' => $bc];
    }

    /**
     * Debit Order (purchase-side) PDF for one receive document.
     *
     * Sources: T_RCV_HEAD (document), T_RCV_DETAIL + M_ITM (items),
     * M_SUP (vendor name/address/phone), T_PCHORDHEAD keyed by
     * TRCV_REFFNO (purchase rep TPCHORD_ATTN, schedule date TPCHORD_DLVDT),
     * T_PCHORDDETA (ordered qty). TPCHORD_DLVDT is NULL on every staging row,
     * so Schedule Date renders empty there - it is read, not invented.
     */
    function debitOrder($id)
    {
        $documentId = base64_decode($id);

        $header = T_RCV_HEAD::on($this->dedicatedConnection)
            ->where('id', $documentId)
            ->where('TRCV_BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->first();

        if (!$header) {
            abort(404, 'Receive document not found');
        }

        $vendor = M_SUP::on($this->dedicatedConnection)
            ->where('MSUP_SUPCD', $header->TRCV_SUPCD)
            ->where('MSUP_BRANCH', $header->TRCV_BRANCH)
            ->first();

        // Retur: TRCV_SUPCD berisi kode customer, bukan supplier.
        $customer = null;
        if (!$vendor) {
            $customer = M_CUS::on($this->dedicatedConnection)
                ->where('MCUS_CUSCD', $header->TRCV_SUPCD)
                ->where('MCUS_BRANCH', $header->TRCV_BRANCH)
                ->whereNull('deleted_at')
                ->first();
        }
        $isReturn = (bool) $customer;

        $purchaseOrder = T_PCHORDHEAD::on($this->dedicatedConnection)
            ->where('TPCHORD_PCHCD', $header->TRCV_REFFNO)
            ->where('TPCHORD_BRANCH', $header->TRCV_BRANCH)
            ->first();

        $items = T_RCV_DETAIL::on($this->dedicatedConnection)
            ->select(
                'T_RCV_DETAIL.item_code',
                'MITM_ITMNM',
                'MITM_STKUOM',
                'T_RCV_DETAIL.quantity',
                'T_RCV_DETAIL.unit_price',
                DB::raw('TPCHORDDETA_ITMQT as ordered')
            )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('T_RCV_DETAIL.item_code', '=', 'MITM_ITMCD')
                    ->on('T_RCV_DETAIL.branch', '=', 'MITM_BRANCH');
            })
            ->leftJoin('T_PCHORDDETA', function ($join) use ($header) {
                $join->on('TPCHORDDETA_ITMCD', '=', 'T_RCV_DETAIL.item_code')
                    ->on('TPCHORDDETA_BRANCH', '=', 'T_RCV_DETAIL.branch')
                    ->where('TPCHORDDETA_PCHCD', '=', $header->TRCV_REFFNO)
                    ->whereNull('T_PCHORDDETA.deleted_at');
            })
            ->where('T_RCV_DETAIL.id_header', $documentId)
            ->where('T_RCV_DETAIL.branch', $header->TRCV_BRANCH)
            ->whereNull('T_RCV_DETAIL.deleted_at')
            ->get();

        $barcode = DNS1D::getBarcodePNG($header->TRCV_RCVCD, 'C39+', 1, 40);

        // Signature names come from the Receipt Approval block in
        // Company > Company Profile (M_GENCODE APPROVAL_SETUP_RECEIPT) - the same
        // mechanism quotation/PO/SJ use. isOwnApproval resolves to the user who
        // created the document (created_by nick_name), exactly like
        // QuotationController:612 and PurchaseController:709 - not whoever is
        // printing. A username entry or supplier/customer is the receiver.
        // No setup row = both lines blank, never a failed print.
        $receiptApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('receipt'),
            Crypt::encryptString($this->dedicatedConnection)
        );

        $signPembuat = '';
        $signPenerima = '';
        $signRemarks = '';
        foreach (json_decode($receiptApproval['MGECD_DESC'] ?? '[]', true) ?: [] as $entry) {
            if (!empty($entry['isEmptyApproval'])) {
                continue; // deliberately unsigned
            }

            if (!empty($entry['isOwnApproval'])) {
                if ($signPembuat === '') {
                    $creatorNick = $header->created_by ?: $header->TRCV_SUBMITTED_BY;
                    $signPembuat = optional(User::where('nick_name', $creatorNick)->first())->name
                        ?: ($creatorNick ?? '');
                }
                continue;
            }

            $approverName = null;
            if (!empty($entry['isSupplierOrCustApproval'])) {
                $approverName = $isReturn ? ($customer->MCUS_CUSNM ?? '') : ($vendor->MSUP_SUPNM ?? '');
            } elseif (!empty($entry['username'])) {
                $approverName = optional(User::where('id', $entry['username'])->first())->name;
            }

            if (!empty($approverName) && $signPenerima === '') {
                $signPenerima = $approverName;
                $signRemarks = $entry['remarks'] ?? '';
            }
        }

        $pdf = Pdf::loadView('pdf.debitOrder', [
            'header' => $header,
            'items' => $items,
            'barcode' => $barcode,
            'isReturn' => $isReturn,
            'partyLabel' => $isReturn ? 'Customer' : 'Vendor',
            'vendorName' => $isReturn ? ($customer->MCUS_CUSNM ?? '') : ($vendor->MSUP_SUPNM ?? ''),
            'vendorAddress' => array_values(array_filter(
                $isReturn ? [$customer->MCUS_ADDR1 ?? ''] : [$vendor->MSUP_ADDR1 ?? '']
            )),
            'vendorTel' => ($isReturn ? ($customer->MCUS_TELNO ?? '') : ($vendor->MSUP_TELNO ?? '')),
            'vendorFax' => $vendor->MSUP_FAXNO ?? '',
            'purchaseRep' => $header->TRCV_SUBMITTED_BY ?: ($header->created_by ?? ''),
            'signPembuat' => $signPembuat,
            'signPenerima' => $signPenerima,
            'signRemarks' => $signRemarks,
            'scheduleDate' => $purchaseOrder->TPCHORD_DLVDT ?? '',
            'page' => '1',
            'printedAt' => date('d-m-Y H:i'),
            'fillerRows' => 0,
        ])->setPaper('a4');

        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $pageCount = $dompdf->getCanvas()->get_page_count();

        return $pdf->download('debit-order-' . preg_replace('/[^A-Za-z0-9]+/', '-', $header->TRCV_RCVCD) . '.pdf')
            ->header('X-PDF-Pages', (string) $pageCount);
    }
}
