<?php

namespace App\Http\Controllers;

use App\Models\C_ITRN;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Illuminate\Support\Facades\Validator;
use App\Models\T_LOC_REQ;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Traits\LocationTraits;
use App\Traits\ApprovalLogTraits;
use App\Traits\StockTakeApprovalTraits;
use App\Traits\StockAdjustmentTraits;
use App\Traits\BarcodeRegistryTraits;
use App\Traits\TransferBarcodeTraits;
use Illuminate\Http\File;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Style\Border;
use App\Imports\ImportStockTake;
use App\Models\M_ITM;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\T_RCV_HEAD;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

class InventoryController extends Controller
{
    use ApprovalLogTraits, StockTakeApprovalTraits, StockAdjustmentTraits;
    use LocationTraits;
    use BarcodeRegistryTraits, TransferBarcodeTraits;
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
        return view('report.inventory_stock_status');
    }

    function queryStockStatus($param)
    {
        $columnMap = [
            'MITM_ITMCD',
            'MITM_ITMNM',
        ];
        $loc = (array) $param['location'];

        $OpeningBalance = C_ITRN::on($this->dedicatedConnection)
            ->where('CITRN_ISSUDT', '<', $param['date'])
            ->whereIn('CITRN_LOCCD', $loc)
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->select('CITRN_ITMCD', DB::raw("SUM(CITRN_ITMQT) OPENINGQT"))
            ->groupBy('CITRN_ITMCD');

        $InOut = C_ITRN::on($this->dedicatedConnection)
            ->where('CITRN_ISSUDT', $param['date'])
            ->whereIn('CITRN_LOCCD', $loc)
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->select(
                'CITRN_ITMCD',
                DB::raw("SUM(CASE WHEN CITRN_ITMQT > 0 THEN CITRN_ITMQT END) INQT"),
                DB::raw("SUM(CASE WHEN CITRN_ITMQT < 0 THEN CITRN_ITMQT END) OUTQT"),
            )
            ->groupBy('CITRN_ITMCD');

        $data = C_ITRN::on($this->dedicatedConnection)
            ->leftJoin('M_ITM', function ($join) {
                $join->on('CITRN_ITMCD', '=', 'MITM_ITMCD')
                    ->on('CITRN_BRANCH', '=', 'MITM_BRANCH');
            })
            ->leftJoinSub($OpeningBalance, 'V1', function ($join) {
                $join->on('C_ITRN.CITRN_ITMCD', '=', 'V1.CITRN_ITMCD');
            })
            ->leftJoinSub($InOut, 'V2', function ($join) {
                $join->on('C_ITRN.CITRN_ITMCD', '=', 'V2.CITRN_ITMCD');
            })
            ->whereIn('CITRN_LOCCD', $loc)
            ->where($columnMap[$param['searchBy']], 'like', '%' . $param['searchValue'] . '%')
            ->where('CITRN_ISSUDT', '<=', $param['date'])
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->select(
                'MITM_ITMCD',
                'MITM_ITMNM',
                DB::raw("IFNULL(OPENINGQT,0) AS OPENINGQT"),
                DB::raw("IFNULL(INQT,0) AS INQT"),
                DB::raw("IFNULL(OUTQT,0) AS OUTQT"),
                DB::raw("SUM(CITRN_ITMQT) AS STOCKQT"),
                'MITM_STKUOM'
            )
            ->groupBy('MITM_ITMCD', 'MITM_ITMNM', 'OPENINGQT', 'INQT', 'OUTQT', 'MITM_STKUOM')
            ->get();
        return $data;
    }

    function stockStatus(Request $request)
    {
        return [
            'data' => $this->queryStockStatus([
                'date' => $request->has('date') ? $request->date : date('Y-m-d'),
                'location' => $request->location,
                'searchBy' => $request->searchBy,
                'searchValue' => $request->searchValue,
            ])
        ];
    }

    function report(Request $request)
    {
        $data = $this->queryStockStatus([
            'date' => $request->date,
            'location' => $request->location,
            'searchBy' => $request->searchBy,
            'searchValue' => $request->searchValue,
        ]);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('STOCK_STATUS');
        $sheet->setCellValue([1, 2], 'Item Code');
        $sheet->setCellValue([2, 2], 'Item Name');
        $sheet->setCellValue([3, 2], 'Opening');
        $sheet->setCellValue([4, 2], 'IN');
        $sheet->setCellValue([5, 2], 'OUT');
        $sheet->setCellValue([6, 2], 'Balance');
        $sheet->setCellValue([7, 2], 'UM');

        $y = 3;
        foreach ($data as $r) {
            $sheet->setCellValue([1, $y], $r->MITM_ITMCD);
            $sheet->setCellValue([2, $y], $r->MITM_ITMNM);
            $sheet->setCellValue([3, $y], $r->OPENINGQT);
            $sheet->setCellValue([4, $y], $r->INQT);
            $sheet->setCellValue([5, $y], $r->OUTQT);
            $sheet->setCellValue([6, $y], $r->STOCKQT);
            $sheet->setCellValue([7, $y], $r->MITM_STKUOM);
            $y++;
        }

        $stringjudul = "Stock Status Report " . date('Y-m-d H:i:s');
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $filename = $stringjudul;
        header('Content-Type: application/vnd.ms-excel');
        header('Content-Disposition: attachment;filename="' . $filename . '.xlsx"');
        header('Cache-Control: max-age=0');
        $writer->save('php://output');
    }

    function formLedger()
    {
        return view('report.inventory_stock_ledger');
    }

    function queryStockLedger($param)
    {
        $columnMap = [
            'CITRN_ITMCD',
            'MITM_ITMNM',
        ];

        $loc = (array) $param['location'];

        $AllItemPerLocation = C_ITRN::on($this->dedicatedConnection)
            ->leftJoin('M_ITM', function ($join) {
                $join->on('CITRN_BRANCH', '=', 'MITM_BRANCH')->on('CITRN_ITMCD', '=', 'MITM_ITMCD');
            })
            ->whereIn('CITRN_LOCCD', $loc)
            ->where($columnMap[$param['searchBy']], 'like', '%' . $param['searchValue'] . '%')
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->select('id', 'CITRN_ITMCD', 'CITRN_BRANCH', 'MITM_STKUOM', 'MITM_ITMNM', 'CITRN_LOCCD')
            ->groupBy('CITRN_ITMCD', 'CITRN_BRANCH', 'MITM_STKUOM', 'MITM_ITMNM', 'CITRN_LOCCD');

        $OpeningBalance = C_ITRN::on($this->dedicatedConnection)
            ->where('CITRN_ISSUDT', '<', $param['date'])
            ->whereIn('CITRN_LOCCD', $loc)
            ->where('CITRN_BRANCH', Auth::user()->branch)
            ->select('CITRN_ITMCD', 'CITRN_LOCCD', DB::raw("SUM(CITRN_ITMQT) OPENINGQT"))
            ->groupBy('CITRN_ITMCD', 'CITRN_LOCCD');

        $OpeningAllBalance = DB::connection($this->dedicatedConnection)
            ->query()
            ->fromSub($AllItemPerLocation, 'V1')
            ->leftJoinSub($OpeningBalance, 'V2', function ($join) {
                $join->on('V1.CITRN_ITMCD', '=', 'V2.CITRN_ITMCD')
                    ->on('V1.CITRN_LOCCD', '=', 'V2.CITRN_LOCCD');
            })
            ->select('V1.CITRN_ITMCD', 'V1.CITRN_LOCCD', 'MITM_STKUOM', 'MITM_ITMNM', DB::raw('IFNULL(OPENINGQT,0) OPENINGQT'))
            ->orderBy('V1.id')
            ->get();
        if ($OpeningAllBalance) {
            $DetailTransaction = C_ITRN::on($this->dedicatedConnection)
                ->where('CITRN_ISSUDT', '>=', $param['date'])
                ->where('CITRN_ISSUDT', '<=', $param['date2'])
                ->whereIn('CITRN_LOCCD', $loc)
                ->where('CITRN_BRANCH', Auth::user()->branch)
                ->select(
                    'CITRN_ITMCD',
                    'CITRN_ISSUDT',
                    'CITRN_FORM',
                    'CITRN_DOCNO',
                    'CITRN_LOCCD',
                    DB::raw("SUM(CASE WHEN CITRN_ITMQT > 0 THEN CITRN_ITMQT END) INQT"),
                    DB::raw("SUM(CASE WHEN CITRN_ITMQT < 0 THEN CITRN_ITMQT * -1 END) OUTQT"),

                )
                ->groupBy('CITRN_ITMCD', 'CITRN_ISSUDT', 'CITRN_FORM', 'CITRN_DOCNO', 'CITRN_LOCCD')
                ->orderBy('id')
                ->orderBy('CITRN_ITMCD')
                ->get();
            $dataArray = json_decode(json_encode($DetailTransaction), true);
            $data = [];
            foreach ($OpeningAllBalance as $t) {
                $data[] = [
                    'CITRN_ITMCD' => $t->CITRN_ITMCD,
                    'MITM_ITMNM' => $t->MITM_ITMNM,
                    'EVENT' => '',
                    'CITRN_DOCNO' => '',
                    'WH' => $t->CITRN_LOCCD,
                    'DATEKU' => '',
                    'INQT' => '',
                    'OUTQT' => '',
                    'BALQT' => $t->OPENINGQT,
                    'UM' => $t->MITM_STKUOM,
                ];
                $balance = $t->OPENINGQT;
                foreach ($dataArray as $r) {
                    if ($r['CITRN_ITMCD'] == $t->CITRN_ITMCD && $r['CITRN_LOCCD'] == $t->CITRN_LOCCD) {
                        $balance += $r['INQT'] - $r['OUTQT'];
                        $data[] = [
                            'CITRN_ITMCD' => $t->CITRN_ITMCD,
                            'MITM_ITMNM' => $t->MITM_ITMNM,
                            'EVENT' => $r['CITRN_FORM'],
                            'CITRN_DOCNO' => $r['CITRN_DOCNO'],
                            'WH' => $r['CITRN_LOCCD'],
                            'DATEKU' => $r['CITRN_ISSUDT'],
                            'INQT' => $r['INQT'],
                            'OUTQT' => $r['OUTQT'],
                            'BALQT' => $balance,
                            'UM' => $t->MITM_STKUOM,
                        ];
                    }
                }
            }

            return $data;
        } else {
            return [];
        }
    }

    function stockLedger(Request $request)
    {
        return [
            'data' => $this->queryStockLedger([
                'date' => $request->date,
                'date2' => $request->date2,
                'location' => $request->location,
                'searchBy' => $request->searchBy,
                'searchValue' => $request->searchValue,
            ])
        ];
    }

    function reportLedger(Request $request)
    {
        $data = $this->queryStockLedger([
            'date' => $request->date,
            'date2' => $request->date2,
            'location' => $request->location,
            'searchBy' => $request->searchBy,
            'searchValue' => $request->searchValue,
        ]);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('STOCK_LEDGER');

        $sheet->setCellValue([1, 2], 'Date');
        $sheet->setCellValue([2, 2], 'Item Code');
        $sheet->setCellValue([3, 2], 'Item Name');
        $sheet->setCellValue([4, 2], 'Warehouse');
        $sheet->setCellValue([5, 2], 'Event');
        $sheet->setCellValue([6, 2], 'Document');
        $sheet->setCellValue([7, 2], 'IN');
        $sheet->setCellValue([8, 2], 'OUT');
        $sheet->setCellValue([9, 2], 'Balance');
        $sheet->setCellValue([10, 2], 'UM');

        $y = 3;
        foreach ($data as $r) {
            $sheet->setCellValue([1, $y], $r['DATEKU']);
            $sheet->setCellValue([2, $y], $r['CITRN_ITMCD']);
            $sheet->setCellValue([3, $y], $r['MITM_ITMNM']);
            $sheet->setCellValue([4, $y], is_array($request->location) ? implode(', ', $request->location) : $request->location);
            $sheet->setCellValue([5, $y], $r['EVENT']);
            $sheet->setCellValue([6, $y], $r['CITRN_DOCNO']);
            $sheet->setCellValue([7, $y], $r['INQT']);
            $sheet->setCellValue([8, $y], $r['OUTQT']);
            $sheet->setCellValue([9, $y], $r['BALQT']);
            $sheet->setCellValue([10, $y], $r['UM']);
            $y++;
        }

        $stringjudul = "Stock Ledger Report " . date('Y-m-d H:i:s');
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $filename = $stringjudul;
        header('Content-Type: application/vnd.ms-excel');
        header('Content-Disposition: attachment;filename="' . $filename . '.xlsx"');
        header('Cache-Control: max-age=0');
        $writer->save('php://output');
    }

    function transferLocForm()
    {
        return view('tribinapp_layouts', ['routeApp' => 'transferLoc']);
    }

    function transferLoc(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'DOC' => 'required',
            'ITMCD.*' => 'required',
            'TRFTYPE' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        // The item list comes from the item-search grid, whose rows carry the item
        // CODE in a column named MITM_ITMNM (M_ITM_GRP projects the code there, while
        // M_ITM's MITM_ITMNM is the description). Rows may or may not carry an
        // explicit MITM_ITMCD, so normalise once here and let the rest of this method
        // treat MITM_ITMCD as authoritative - matching it against M_ITM by NAME is
        // how items silently failed to resolve before.
        // Client-supplied company groups: only configured connections may
        // reach ::on()/DB::connection(). An unknown name (branch code, raw
        // database name, legacy payload) aborts 406 here instead of throwing
        // "Database connection [X] not configured" mid-write.
        $cgFrom = \App\Support\CompanyConnection::conn($request->CGFROM, $this->dedicatedConnection);
        $cgTo = \App\Support\CompanyConnection::conn($request->CGTO, $cgFrom);

        $items = collect($request->ITMCD)->map(function ($v) {
            $v['MITM_ITMCD'] = $v['MITM_ITMCD'] ?? $v['MITM_ITMNM'] ?? null;
            return $v;
        })->all();
        $request->merge(['ITMCD' => $items]);

        // A CG transfer moves stock to another company. Behaviour differs by type:
        //  - same-CG (loc) transfers are unchanged.
        //  - cross-CG transfers move ONLY barcoded stock, and each moved barcode is
        //    registered in the destination CG. When the barcode already exists
        //    there the operator is warned first and, on confirm, the stock is
        //    registered under a freshly minted barcode.
        $isCgTransfer = ($request->TRFTYPE === 'cg') && !empty($cgTo)
            && $cgTo !== $cgFrom;
        $transferFreesBc = false;
        $freshBarcodes = [];

        if ($isCgTransfer) {
            $preview = $this->previewCgBarcodeTransfer($cgFrom, $cgTo, collect($request->ITMCD)->map(fn($v) => [
                'ITMCD'  => $v['MITM_ITMCD'] ?? $v['MITM_ITMNM'] ?? null,
                'QTY'    => $v['QTY'] ?? 0,
                'BRANCH' => $v['MITM_BRANCH'] ?? null,
            ])->all());

            if (!empty($preview['blocked'])) {
                return response()->json([
                    'status'  => false,
                    'error'   => 'Barcoded stock is required for a company transfer.',
                    'blocked' => $preview['blocked'],
                ], 406);
            }

            $conflicts = $preview['conflicts'];
            if (!empty($conflicts) && !$request->boolean('CONFIRM_NEW_BC')) {
                // Stop here: the operator must acknowledge that these barcodes
                // already exist in the destination company.
                return response()->json([
                    'status'    => 'BARCODE_CONFLICT',
                    'need_confirm' => true,
                    'conflicts' => $conflicts,
                    'messages'  => $this->barcodeConflictMessages($conflicts),
                ], 409);
            }

            // Barcodes are never reused across companies: mint one per item for
            // the receiving side, so the destination never shares a code that is
            // already in use there. Numbered from the DESTINATION CG's own
            // registry, matching checkLastBarcode()'s BC<date><seq> shape.
            foreach ($request->ITMCD as $value) {
                $freshBarcodes[$value['MITM_ITMCD'] ?? $value['MITM_ITMNM']] = $this->nextBarcode($cgTo);
            }
            $transferFreesBc = true;
        }

        $cek = [];
        foreach ($request->ITMCD as $key => $value) {
            // Cek Item Master
            $itemCode = $value['MITM_ITMCD'] ?? $value['MITM_ITMNM'];
            $itemFrom = M_ITM::on($cgFrom)->where('MITM_ITMCD', $itemCode)->first();

            // Look the destination master up INCLUDING trashed rows: M_ITM uses
            // SoftDeletes, but m_itm_mitm_itmcd_mitm_branch_unique is a plain
            // unique index over (MITM_ITMCD, MITM_BRANCH) that knows nothing
            // about deleted_at. A soft-deleted destination row was therefore
            // invisible here and the create() below hit a 1062 duplicate-key
            // 500 for every item the destination had ever deleted.
            $itemDest = M_ITM::on($cgTo)->withTrashed()
                ->where('MITM_ITMCD', $itemCode)
                ->when(!empty($value['MITM_BRANCH']), fn($q) => $q->where('MITM_BRANCH', $value['MITM_BRANCH']))
                ->first();

            // The ledger can still hold stock for an item whose master row was
            // soft-deleted (M_ITM uses SoftDeletes, so the lookup above skips it)
            // while the item grid keeps listing it. Without this guard the create
            // below dies on a null master row and the operator just sees a 500.
            if (empty($itemFrom)) {
                return response()->json([
                    'status' => false,
                    'error'  => "Item '{$itemCode}' has no active item master record in the source company "
                        . '(it may have been deleted) although the ledger still shows stock for it. '
                        . 'Restore the item master entry first, then transfer.',
                    'items'  => [$itemCode],
                ], 406);
            }

            // The destination master fields, taken from the payload and the
            // source master. Used both to create a missing row and to refresh a
            // restored one, so a revived master never keeps stale attributes.
            $destAttrs = [
                'MITM_ITMCAT' => $value['MITM_ITMCAT'],
                'MITM_ITMNM' => $itemFrom->MITM_ITMNM,
                'MITM_ITMTYPE' => $value['MITM_ITMTYPE'],
                'MITM_STKUOM' => $value['MITM_STKUOM'],
                'MITM_MODEL' => $itemFrom->MITM_MODEL ?? '-'
            ];

            if (empty($itemDest)) {
                $itemDest = M_ITM::on($cgTo)->create(array_merge($destAttrs, [
                    'MITM_ITMCD' => $value['MITM_ITMCD'] ?? $value['MITM_ITMNM'],
                    'MITM_BRANCH' => $value['MITM_BRANCH'],
                ]));
            } elseif ($itemDest->trashed()) {
                // Revive the existing row instead of inserting a duplicate that
                // the unique index would reject.
                $itemDest->restore();
                $itemDest->update($destAttrs);
            }
            // Read the ledger TABLE, not V_STOCK_CHECK: the view does not project
            // CITRN_BRANCH (its column list is DOCNO/LOCCD/ITMCD/PRCPER/id_reff/ITMQT
            // only), so filtering the view by branch fails with
            // "Unknown column 'CITRN_BRANCH' in 'WHERE'" on every box. The table
            // carries the column, and grouping by document + price keeps the same
            // grain the view produced.
            $getStock = DB::connection($cgFrom)->table('C_ITRN')
                ->where('CITRN_ITMCD', $value['MITM_ITMCD'] ?? $value['MITM_ITMNM'])
                ->where('CITRN_LOCCD', $request->LOCFROM)
                ->whereNull('deleted_at')
                // The batch this transfer consumes belongs to the branch the item
                // is being moved for, which is also what the C_ITRN rows below are
                // written with.
                ->where('CITRN_BRANCH', $value['MITM_BRANCH'])
                ->groupBy('CITRN_DOCNO', 'CITRN_ITMCD', 'CITRN_PRCPER', 'id_reff', 'CITRN_BRANCH')
                ->select(
                    'CITRN_DOCNO',
                    'CITRN_ITMCD',
                    'CITRN_PRCPER',
                    'CITRN_BRANCH',
                    'id_reff',
                    DB::raw('COALESCE(SUM(CITRN_ITMQT),0) as CITRN_ITMQT'),
                    DB::raw('MAX(CITRN_PRCPER) as LATEST_PRC')
                )
                ->orderBy('id_reff')
                ->get();

            $getStock = $getStock->map(function ($user) {
                return (array) $user;
            })->toArray();

            $StockNow = (int) $value['QTY'];

            // A barcode's rows can net to a negative figure (reversals booked against
            // it), so the drawable amount is the NET of all barcoded batches and
            // nothing may be taken from a batch that nets to zero or less - taking
            // from one would push it further negative and silently destroy stock.
            $barcodedNet = 0.0;
            foreach ($getStock as $batch) {
                if (!empty($batch['id_reff'])) {
                    $barcodedNet += (float) $batch['CITRN_ITMQT'];
                }
            }
            $target = min((float) $StockNow, max($barcodedNet, 0));

            // Option (a): the operator may name specific barcodes on the dialog.
            // Anything named is transferred exactly as asked, clamped to what that
            // barcode actually holds at this location; any remaining quantity is
            // then taken from the OTHER NAMED barcodes in id_reff order. A barcode
            // the operator left unpicked is excluded from the move entirely, which
            // is what makes "clear a row to leave that barcode behind" true.
            $pins = collect($value['BARCODES'] ?? [])
                ->map(fn($b) => [
                    'barcode' => $b['barcode'] ?? null,
                    'qty'     => (float) ($b['qty'] ?? 0),
                ])
                ->filter(fn($b) => !empty($b['barcode']))
                ->all();

            // Only barcodes with a positive quantity are eligible. An empty
            // selection (or no BARCODES key at all) falls back to the historic
            // behaviour of drawing from every barcoded batch.
            $allowed = collect($pins)->filter(fn($b) => $b['qty'] > 0)
                ->pluck('qty', 'barcode')->all();

            // Allocate the requested quantity across the available batches. Each
            // entry: ['stock' => batch, 'qty' => amount to take from it].
            $plan = [];
            $remaining = $target;

            foreach ($getStock as $batch) {
                if ($remaining <= 0) {
                    break;
                }
                $bc = $batch['id_reff'];
                if ($transferFreesBc && empty($bc)) {
                    continue;
                }
                // Nothing may come out of a batch that nets to zero or less.
                if ((float) $batch['CITRN_ITMQT'] <= 0) {
                    continue;
                }
                if (!empty($allowed) && !isset($allowed[$bc])) {
                    continue;
                }

                $already = 0;
                foreach ($plan as $p) {
                    if ($p['stock']['id_reff'] === $bc && $p['stock']['CITRN_DOCNO'] === $batch['CITRN_DOCNO']) {
                        $already += $p['qty'];
                    }
                }
                // With a named amount, take exactly that, clamped to what this
                // barcode holds; without one, take as much as is needed and available.
                $available = $batch['CITRN_ITMQT'] - $already;
                $wanted = isset($allowed[$bc]) ? $allowed[$bc] : $remaining;
                $take = min($wanted - $already, $available, $remaining);
                if ($take > 0) {
                    $plan[] = ['stock' => $batch, 'qty' => $take];
                    $remaining -= $take;
                }
            }

            // Never move less than asked: an operator who excluded the barcodes that
            // held the quantity would otherwise get a silent partial transfer.
            if ($remaining > 0) {
                return response()->json([
                    'status' => false,
                    'error'  => "Only " . ($target - $remaining) . " of {$StockNow} can be transferred from the selected "
                        . "barcode(s) for item {$itemCode}. Select more barcodes, or reduce the amount.",
                    'items'  => [$itemCode],
                ], 406);
            }

            foreach ($plan as $step) {
                $valueStock = $step['stock'];
                $StockPart = $step['qty'];
                $bcToDest = $transferFreesBc ? ($freshBarcodes[$value['MITM_ITMCD'] ?? $value['MITM_ITMNM']] ?? null) : null;

                // Issue
                $cek[] = C_ITRN::on($cgFrom)->create([
                    'CITRN_BRANCH' => $value['MITM_BRANCH'],
                    'CITRN_LOCCD' => $request->LOCFROM,
                    'CITRN_DOCNO' => $request->DOC,
                    'CITRN_ISSUDT' => date('Y-m-d H:i:s'),
                    'CITRN_FORM' => 'OUT-TRF-LOC',
                    'CITRN_ITMCD' => $value['MITM_ITMCD'] ?? $value['MITM_ITMNM'],
                    'CITRN_ITMQT' => $StockPart * -1,
                    'CITRN_PRCPER' => $value['LATEST_PRC'],
                    'CITRN_PRCAMT' => $StockPart * $value['LATEST_PRC'],
                    'id_reff' => $valueStock['id_reff'],
                    'created_by' => Auth::user()->nick_name,
                ]);

                // Receive
                $rcvRow = C_ITRN::on($cgTo)->create([
                    'CITRN_BRANCH' => $value['MITM_BRANCH'],
                    'CITRN_LOCCD' => $request->LOCTO,
                    'CITRN_DOCNO' => $request->DOC,
                    'CITRN_ISSUDT' => date('Y-m-d H:i:s'),
                    'CITRN_FORM' => 'INC-TRF-LOC',
                    'CITRN_ITMCD' => $value['MITM_ITMCD'] ?? $value['MITM_ITMNM'],
                    'CITRN_ITMQT' => $StockPart,
                    'CITRN_PRCPER' => $value['LATEST_PRC'],
                    'CITRN_PRCAMT' => $StockPart * $value['LATEST_PRC'],
                    'id_reff' => $transferFreesBc ? $bcToDest : $valueStock['id_reff'],
                    'created_by' => Auth::user()->nick_name,
                ]);
                $cek[] = $rcvRow;
                $this->registerTransferredBarcode($request, $value, $bcToDest, $StockPart, $rcvRow, $cgTo);
            }
        }

        return ['msg' => 'OK', 'DATA' => $cek];
    }

    /**
     * Mint the next barcode for a company DB, shaped like the existing
     * receive flow's BC<YYYYmmdd><seq> and guaranteed free in that CG.
     */
    private function nextBarcode($cg)
    {
        $today = DB::connection($cg)->table('T_RCV_BC_DETAIL')
            ->whereDate('created_at', date('Y-m-d'))
            ->orderByDesc('id')
            ->value('TRCVBC_BCCD');

        $seq = empty($today) ? 1 : ((int) substr($today, -4)) + 1;

        do {
            $bc = 'BC' . date('Ymd') . sprintf('%04d', $seq);
            $seq++;
        } while (DB::connection($cg)->table('T_RCV_BC_DETAIL')->where('TRCVBC_BCCD', $bc)->exists());

        return $bc;
    }

    /**
     * Write the destination-CG registry row for one transferred stock line.
     * Only the receiving side gets a registry row: it is the company that now
     * holds the barcode, and a barcode string is only unique within a CG.
     */
    private function registerTransferredBarcode(Request $request, array $item, $bc, $qty, $rcvRow, $cgTo)
    {
        if (empty($bc)) {
            return;
        }

        DB::connection($cgTo)->table('T_RCV_BC_DETAIL')->insert([
            'TRCVBC_BCCD'   => $bc,
            'TRCVBC_DOCNO'  => $request->DOC,
            'TRCVBC_BCQT'   => (float) $qty,
            'TRCVBC_DETID'  => null,
            'TRCVBC_ORIGIN' => self::BC_ORIGIN_TRANSFER,
            'TRCVBC_REF'    => $rcvRow->id ?? null,
            'created_at'    => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Dry run for the Transfer Location screen: what would move, and which
     * barcodes already exist in the destination company. Read-only.
     */
    function previewTransferBarcodes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'CGFROM' => 'required',
            'CGTO'   => 'required',
            'ITMCD'  => 'required|array',
        ]);

        $cgFrom = \App\Support\CompanyConnection::conn($request->CGFROM, $this->dedicatedConnection);
        $cgTo = \App\Support\CompanyConnection::conn($request->CGTO, $cgFrom);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $preview = $this->previewCgBarcodeTransfer($cgFrom, $cgTo, collect($request->ITMCD)->map(fn($v) => [
            'ITMCD'  => $v['MITM_ITMCD'] ?? $v['MITM_ITMNM'] ?? null,
            'QTY'    => $v['QTY'] ?? 0,
            'BRANCH' => $v['MITM_BRANCH'] ?? null,
        ])->all());

        return [
            'items'     => $preview['items'],
            'conflicts' => $preview['conflicts'],
            'blocked'   => $preview['blocked'],
            'messages'  => $this->barcodeConflictMessages($preview['conflicts']),
        ];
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

        // Same 5-column identity as ServiceOprController::saveTransferLocDraft: a
        // repeated save updates qty instead of appending a duplicate row. The
        // reversal row shares docno+item with its normal row, so FRLOC/TOLOC/ISREP
        // must stay in the key.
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

    public function printHandoverPDF(Request $request)
    {
        $data = T_LOC_REQ::on($this->dedicatedConnection)
            ->select(
                'TLOCREQ_DOCNO',
                'TLOCREQ_ITMCD',
                'MITM_ITMNM',
                'TLOCREQ_QTY',
                'TLOCREQ_FRLOC',
                'TLOCREQ_TOLOC',
                'TLOCREQ_ISREP',
                DB::raw("(
                    SELECT SUM(CITRN_ITMQT)
                    FROM C_ITRN
                    WHERE CITRN_ITMCD = TLOCREQ_ITMCD
                    AND CITRN_LOCCD = TLOCREQ_TOLOC
                ) AS STOCK")
            )
            ->where('TLOCREQ_DOCNO', base64_decode($request->data))
            ->join('M_ITM', 'MITM_ITMCD', 'TLOCREQ_ITMCD')
            ->get()
            ->toArray();

        // return $data;

        // return view('pdf.handoverStock', [
        //     'data' => $data,
        //     'header' => 'JAYA ABADI TEKNIK',
        //     'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
        //     'addr' => 'Jl. Tembus Terminal No. 17 KM. 12 Alang-alang Lebar, Palembang-Indonesia'
        // ]);

        $pdf = Pdf::loadView('pdf.handoverStock', [
            'data' => $data,
            'header' => 'JAYA ABADI TEKNIK',
            'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
            'addr' => 'Jl. Tembus Terminal No. 17 KM. 12 Alang-alang Lebar, Palembang-Indonesia'
        ]);

        return base64_encode($pdf->stream('part-handover.pdf'));
    }

    function viewStockByItemLoc($item, $loc = 'V0gx', $doc = '')
    {
        $data = C_ITRN::on($this->dedicatedConnection)
            ->select(
                DB::raw('COALESCE(SUM(CITRN_ITMQT),0) AS STOCK')
            )
            ->where('CITRN_ITMCD', base64_decode($item));
        if (!empty($loc)) {
            $data->where('CITRN_LOCCD', base64_decode($loc));
        }

        if (!empty($doc)) {
            $data->where('CITRN_DOCNO', base64_decode($doc));
        }

        return $data
            ->first()
            ->STOCK;
    }

    function uploadStockTakeView()
    {
        return view('tribinapp_layouts', ['routeApp' => 'stocktake']);
    }

    function uploadStockTake(Request $req)
    {
        ini_set('memory_limit', '3G'); // atau 2048M
        ini_set('max_execution_time', '30000');
        set_time_limit(0);


        // (A) Cek apakah masih ada queue stockTake yang pending di Redis
        $pendingCount = Queue::size('stockTake');

        // Opsional: Cek juga job yang sedang "dalam proses" (reserved) oleh worker.
        // Laravel's redis queue stores "reserved" as a sorted set, so count it
        // with ZCARD via the raw connection. (The Redis facade adds the
        // laravel_database_ prefix itself - keys must NOT contain it.)
        $reservedCount = (int) Redis::connection()->zcard('queues:stockTake:reserved');

        $totalPending = $pendingCount + $reservedCount;

        if ($totalPending > 0) {
            return response()->json([
                [
                    "There is still exists upload batch not done yet, please wait until it's done, {$totalPending} Jobs remaining"
                ]
            ], 406);
        }

        // (B) Simpan file
        $extNya = $req->file('file')->getClientOriginalExtension();

        $file = $req->file('file');
        $fileHash = str_replace('.' . $file->getClientOriginalExtension(), '', $file->hashName());
        $nama_file = $fileHash . '.' . $extNya;

        $req->file('file')->storeAs('public/upload_stock_take/', $nama_file);

        // (C) Prepare header. Status DRAFT while rows stream in; flipped to
        // PENDING_APPROVAL once the whole sheet is staged. Approval is required
        // before anything touches the stock ledger.
        // One docno per batch. Reusing "STK-<today>" for every upload of the day
        // made each re-upload collide on uq_stk_stage_doc_item_loc, so nothing
        // was staged and the approval list showed an empty batch.
        $stkDocno = $this->openStockTakeDocno($this->dedicatedConnection);

        $createdHeader = T_RCV_HEAD::on($this->dedicatedConnection)
            ->updateOrCreate([
                'TRCV_DOCNO' => $stkDocno,
            ], [
                'TRCV_BRANCH' => Auth::user()->branch,
                'TRCV_RCVCD' => $stkDocno,
                'TRCV_ISSUDT' => $req->date,
                'TRCV_SUBMITTED_AT' => date('Y-m-d'),
                'TRCV_SUBMITTED_BY' => Auth::user()->nick_name,
                'TRCV_DOCNO' => $stkDocno,
                'TRCV_SUPCD' => '',
                'TRCV_STK_STATUS' => 'DRAFT',
                'created_by' => Auth::user()->nick_name,
            ]);

        // (D) Kalau xls → convert jadi xlsx (FIX path save-nya)
        if ($extNya === 'xls') {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load(
                storage_path('app/public/upload_stock_take/' . $nama_file)
            );
            $writer = new Xlsx($spreadsheet);
            $nama_file = $fileHash . '.xlsx';
            $writer->save(storage_path('app/public/upload_stock_take/' . $nama_file));
        }

        // (E) Meta user sekali saja (jangan Auth di import)
        $meta = [
            'branch' => Auth::user()->branch,
            'nick_name' => Auth::user()->nick_name,
        ];

        // (F) Dedicated connection sekali saja (jangan cookie di import)
        // kalau kamu sudah punya $this->dedicatedConnection yang valid, pakai itu:
        $dedicatedConnection = $this->dedicatedConnection;

        // (G) Import per chunk
        $headerId = (string) $createdHeader->id;
        $totalRowsKey = 'stocktake_total_' . $headerId;
        $currentRowKey = 'stocktake_current_' . $headerId;

        $spreadsheetPath = storage_path('app/public/upload_stock_take/' . $nama_file);
        $reader = IOFactory::createReaderForFile($spreadsheetPath);
        $reader->setReadDataOnly(true);
        $loadedSpreadsheet = $reader->load($spreadsheetPath);
        $loadedSheet = $loadedSpreadsheet->getActiveSheet();
        $totalRows = max(0, $loadedSheet->getHighestRow() - 1);
        $loadedSpreadsheet->disconnectWorksheets();

        Cache::put($totalRowsKey, $totalRows, now()->addHours(1));
        Cache::put($currentRowKey, 0, now()->addHours(1));

        $importer = new ImportStockTake(
            $req->date,
            $headerId,
            (bool) $req->isRegItem,
            $dedicatedConnection,
            $meta
        );

        Excel::import(
            $importer,
            storage_path('app/public/upload_stock_take/' . $nama_file)
        );

        $pendingNow = Queue::size('stockTake');
        Cache::put('stocktake_total_dispatched', $pendingNow, now()->addHours(1));

        // NOTE: facade adds the laravel_database_ prefix itself - keys passed
        // here must NOT already contain it.
        $hasQueue = $pendingNow > 0
            || Redis::llen('queues:stockTake:reserved') > 0
            || DB::table('jobs')->where('queue', 'stockTake')->count() > 0;

        // With a queue the rows are still streaming, so the flip to
        // PENDING_APPROVAL happens when the queue drains (queue worker/driver).
        // Without one (e.g. a box with no worker) the import is synchronous and
        // the batch is ready right now.
        if (!$hasQueue) {
            $this->markStockTakePending((string) $createdHeader->id);
        }

        return [
            'msg' => 'Upload Success',
            'headerId' => (int) $createdHeader->id,
            'total_rows' => $pendingNow,
            'awaiting_approval' => !$hasQueue,
        ];
    }

    /**
     * Flip a batch from DRAFT to PENDING_APPROVAL once its rows are staged.
     *
     * Callable from the queue worker too, which has no session: pass $conn and
     * $by explicitly, otherwise the worker's Auth::check() is false and
     * approval_histories.created_by hits "Column 'created_by' cannot be null".
     * Idempotent - a header already past DRAFT is left untouched, so the last
     * chunk, the poll safety net and a manual re-upload all converge on exactly
     * one SUBMITTED log row.
     */
    public function markStockTakePending($headerId, $conn = null, $by = null)
    {
        $conn = $conn ?: $this->dedicatedConnection;
        $by = $by ?: (Auth::check() ? Auth::user()->nick_name : null);

        $head = T_RCV_HEAD::on($conn)->where('id', $headerId)->first();
        if (empty($head) || (string) $head->TRCV_STK_STATUS !== 'DRAFT') {
            return;
        }

        T_RCV_HEAD::on($conn)->where('id', $head->id)->update([
            'TRCV_STK_STATUS' => 'PENDING_APPROVAL',
            'updated_by' => $by,
        ]);

        // Count what the upload actually staged. approveStockTake() reads the
        // same rows, so the number the approver sees matches the work pending.
        $rows = DB::connection($conn)->table('T_STK_STAGE')
            ->where('STK_DOCNO', $head->TRCV_DOCNO)
            ->where('STK_STATE', 0)
            ->count();

        $this->approvalLog('STK', $head->TRCV_DOCNO, self::APRV_SUBMITTED,
            "Uploaded {$rows} counted item rows - awaiting approval",
            ['rows' => $rows], $conn, $head->TRCV_BRANCH, null, $by);
    }

    /** Approve/reject screen for stock take batches. */
    function stockTakeApprovalPage(Request $request)
    {
        return view('approval.stock_take', ['postLimit' => self::SYNC_POST_ROW_LIMIT]);
    }

    /** Batches waiting for approval (frame dropdown / review screen). */
    function stockTakePending()
    {
        $rows = $this->stockTakeBatches($this->dedicatedConnection, Auth::user()->branch, 'PENDING_APPROVAL');
        return ['data' => $rows];
    }

    /** Row-by-row preview: staged target vs live stock vs the diff to be posted. */
    function stockTakeApprovalDetail(Request $req)
    {
        $rows = $this->stockTakeReview($req->docno, $this->dedicatedConnection, Auth::user()->branch);
        return ['data' => $rows];
    }

    function stockTakeApprove(Request $req)
    {
        $req->validate(['docno' => 'required|string']);
        [$ok, $msg] = $this->approveStockTake($req->docno, $this->dedicatedConnection, Auth::user()->branch);

        if (!$ok) {
            return response()->json([[$msg]], 406);
        }
        return ['msg' => $msg];
    }

    function stockTakeReject(Request $req)
    {
        $req->validate(['docno' => 'required|string', 'note' => 'required|string|max:255']);
        [$ok, $msg] = $this->rejectStockTake($req->docno, $req->note, $this->dedicatedConnection, Auth::user()->branch);

        if (!$ok) {
            return response()->json([[$msg]], 406);
        }
        return ['msg' => $msg];
    }

    /* ------------------------------------------------------------------
     | Stock Adjustment (single-item, target = signed delta, gated)
     | ------------------------------------------------------------------ */

    /** Manual adjustment entry screen. */
    function stockAdjustmentForm(Request $request)
    {
        return view('inventory.stock_adjustment');
    }

    /** Lookup items for the picker (code / name). */
    function stockAdjustmentItems(Request $req)
    {
        $term = trim((string) $req->input('q', ''));
        $q = M_ITM::on($this->dedicatedConnection)
            ->where('MITM_BRANCH', Auth::user()->branch);

        if ($term !== '') {
            $q->where(function ($w) use ($term) {
                $w->where('MITM_ITMCD', 'like', "%{$term}%")
                    ->orWhere('MITM_ITMNM', 'like', "%{$term}%");
            });
        }

        $rows = $q->select('MITM_ITMCD', 'MITM_ITMNM', 'MITM_STKUOM')
            ->orderBy('MITM_ITMCD')
            ->limit(50)
            ->get();

        return ['data' => $rows];
    }

    /** Current stock of one item at one location (picker preview). */
    function stockAdjustmentStock(Request $req)
    {
        $req->validate(['item' => 'required|string', 'loc' => 'required|string']);

        $stock = $this->liveStock($this->dedicatedConnection, $req->item, $req->loc, Auth::user()->branch);

        return ['item' => $req->item, 'loc' => $req->loc, 'stock' => $stock];
    }

    /** Locations for the picker. */
    function stockAdjustmentLocations()
    {
        $rows = DB::connection($this->dedicatedConnection)->table('M_LOC')
            ->select('MLOC_LOCCD', 'MLOC_LOCNM')
            ->orderBy('MLOC_LOCCD')
            ->get();

        return ['data' => $rows];
    }

    /** Save (stage) one or more adjustments - nothing posts until approved. */
    function stockAdjustmentSave(Request $req)
    {
        $req->validate([
            'rows' => 'required|array|min:1',
            'rows.*.item' => 'required|string',
            'rows.*.loc' => 'required|string',
            // COUNT accepts 0 (full write-off); INC/OUT still need a real qty,
            // enforced per row below so the two modes keep their own rules.
            'rows.*.qty' => 'required|numeric|min:0',
            'rows.*.type' => 'required|in:INC,OUT,COUNT',
            'note' => 'required|string|max:255',
        ]);

        // INC/OUT must move stock; COUNT=0 is the legitimate "counted nothing".
        foreach ($req->rows as $i => $r) {
            if ($r['type'] !== 'COUNT' && abs((float) $r['qty']) <= 0) {
                return response()->json([[
                    'Row ' . ($i + 1) . " ({$r['type']}): quantity must be greater than 0."
                ]], 422);
            }
        }

        // item+loc may appear once per batch - the unique index
        // uq_stk_stage_doc_item_loc is the real guard, but a duplicate would
        // otherwise surface as a SQL 500 mid-transaction. Reject it up front,
        // across types too (INC + COUNT of the same item+loc is a duplicate).
        $seen = [];
        foreach ($req->rows as $r) {
            $key = $r['item'] . '|' . $r['loc'];
            if (isset($seen[$key])) {
                return response()->json([[
                    "Item {$r['item']} at {$r['loc']} appears more than once in this batch - combine it into a single row."
                ]], 422);
            }
            $seen[$key] = true;
        }

        // Validate items exist for this branch before staging.
        $items = collect($req->rows)->pluck('item')->unique()->values();
        $known = M_ITM::on($this->dedicatedConnection)
            ->where('MITM_BRANCH', Auth::user()->branch)
            ->whereIn('MITM_ITMCD', $items)
            ->pluck('MITM_ITMCD')
            ->all();
        $unknown = $items->diff($known)->values();
        if ($unknown->isNotEmpty()) {
            return response()->json([['Unknown item(s) for this branch: ' . $unknown->implode(', ')]], 406);
        }

        // A decrease must not exceed the live balance. A count only has to be
        // non-negative - its delta against live stock is computed at approval.
        foreach ($req->rows as $r) {
            if ($r['type'] === 'OUT') {
                $stock = $this->liveStock($this->dedicatedConnection, $r['item'], $r['loc'], Auth::user()->branch);
                if (abs((float) $r['qty']) > $stock + 0.0001) {
                    return response()->json([[
                        "Cannot decrease {$r['item']} at {$r['loc']} by {$r['qty']} - current stock is {$stock}."
                    ]], 406);
                }
            }
        }

        $res = $this->stageStockAdjustment($req->rows, $this->dedicatedConnection, $req->note);

        return [
            'msg' => "Adjustment {$res['docno']} submitted - awaiting approval.",
            'docno' => $res['docno'],
            'rows' => $res['rows'],
        ];
    }

    /** Batches awaiting approval (dropdown badge). */
    function stockAdjustmentPending()
    {
        $rows = $this->adjustmentBatches($this->dedicatedConnection, Auth::user()->branch, 'PENDING_APPROVAL');
        return ['data' => $rows];
    }

    /** Approve/reject screen. */
    function stockAdjustmentApprovalPage(Request $request)
    {
        return view('approval.stock_adjustment', ['postLimit' => self::SYNC_POST_ROW_LIMIT]);
    }

    /** Row preview: current vs signed delta vs resulting balance. */
    function stockAdjustmentApprovalDetail(Request $req)
    {
        $rows = $this->adjustmentReview($req->docno, $this->dedicatedConnection, Auth::user()->branch);
        return ['data' => $rows];
    }

    function stockAdjustmentApprove(Request $req)
    {
        $req->validate(['docno' => 'required|string']);
        [$ok, $msg] = $this->approveAdjustment($req->docno, $this->dedicatedConnection, Auth::user()->branch);

        if (!$ok) {
            return response()->json([[$msg]], 406);
        }
        return ['msg' => $msg];
    }

    function stockAdjustmentReject(Request $req)
    {
        $req->validate(['docno' => 'required|string', 'note' => 'required|string|max:255']);
        [$ok, $msg] = $this->rejectAdjustment($req->docno, $req->note, $this->dedicatedConnection, Auth::user()->branch);

        if (!$ok) {
            return response()->json([[$msg]], 406);
        }
        return ['msg' => $msg];
    }

    function findStockByBarcode($bc, $loc = null)
    {

        ini_set('max_execution_time', '300');
        $currentDBName = DB::connection()->getDatabaseName();
        $data = C_ITRN::on($this->dedicatedConnection)
            ->select(
                'CITRN_ITMCD',
                'CITRN_LOCCD',
                DB::raw('COALESCE(SUM(CITRN_ITMQT),0) AS STOCK'),
                'MITM_ITMCD',
                'MITM_ITMNM',
                DB::raw('COALESCE((MITMBPRC_PRC),0) AS MITMBPRC_PRC'),
                DB::raw('COALESCE((MITMSPRC_PRC),0) AS MITMSPRC_PRC'),
                DB::raw('id_reff AS BC')
            )
            ->join('M_ITM', 'MITM_ITMCD', 'CITRN_ITMCD')
            ->leftjoin(DB::raw("`{$currentDBName}`.M_ITMBPRICE"), function ($j) {
                $j->on('MITMBPRC_ITMCD', 'CITRN_ITMCD')
                    ->on('MITMBPRC_BRANCH', DB::raw("'" . Auth::user()->branch . "'"))
                    ->on('MITMBPRC_CG', DB::raw("'" . $this->dedicatedConnection . "'"))
                    ->where('MITMBPRC_ACTIVE', 1);
            })
            ->leftjoin(DB::raw("`{$currentDBName}`.M_ITMSPRICE"), function ($j) {
                $j->on('MITMSPRC_ITMCD', 'CITRN_ITMCD')
                    ->on('MITMSPRC_BRANCH', DB::raw("'" . Auth::user()->branch . "'"))
                    ->on('MITMSPRC_CG', DB::raw("'" . $this->dedicatedConnection . "'"))
                    ->where('MITMSPRC_ACTIVE', 1);
            })
            ->where('id_reff', $bc)
            ->groupBy(
                'CITRN_ITMCD',
                'CITRN_LOCCD',
                'MITM_ITMCD',
                'MITM_ITMNM',
                'MITMBPRC_PRC',
                'MITMSPRC_PRC',
                'id_reff'
            );

        if (!empty($loc)) {
            $data->where('CITRN_LOCCD', $loc);
        }

        $data = $data->get();
        if ($data->isEmpty()) {
            return response()->json(['msg' => 'Barcode not found'], 404);
        }

        // t_eeac95ee - the rows above are per location, so a barcode can show a
        // positive qty in one warehouse while the barcode as a whole is minus
        // (WH1 -1, WH-SRV 0, WH-SRV-DONE +1). Owner's rule: the TOTAL across all
        // locations for this id_reff decides. TOTAL <= 0 -> no scanner may use it.
        $totalStock = (float) C_ITRN::on($this->dedicatedConnection)
            ->where('id_reff', $bc)
            ->sum('CITRN_ITMQT');

        if ($totalStock <= 0) {
            $n = rtrim(rtrim(number_format($totalStock, 4, '.', ''), '0'), '.');
            return response()->json([["Barcode {$bc} has negative/zero stock ({$n})"]], 406);
        }

        return response()->json($data, 200);
    }

    function downloadStockTakeTemplate()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $headers = ['Item Code', 'Item Name', 'Qty', 'Price Buy', 'Price Sell', 'Location Code', 'UOM'];
        foreach ($headers as $col => $header) {
            $cell = $sheet->getCellByColumnAndRow($col + 1, 1);
            $cell->setValue($header);
            $cell->getStyle()->getFont()->setBold(true);
            $cell->getStyle()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $cell->getStyle()->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
        }

        $sample = ['ITEM001', 'Sample Item', 10, 15000, 14000, 'WH01', 'PCS'];
        foreach ($sample as $col => $value) {
            $sheet->getCellByColumnAndRow($col + 1, 2)->setValue($value);
        }

        $sheet->getColumnDimension('A')->setWidth(15);
        $sheet->getColumnDimension('B')->setWidth(25);
        $sheet->getColumnDimension('C')->setWidth(10);
        $sheet->getColumnDimension('D')->setWidth(12);
        $sheet->getColumnDimension('E')->setWidth(12);
        $sheet->getColumnDimension('F')->setWidth(15);
        $sheet->getColumnDimension('G')->setWidth(10);

        $writer = new Xlsx($spreadsheet);
        $fileName = 'stock_take_template.xlsx';

        $tempPath = storage_path('app/' . $fileName);
        $writer->save($tempPath);

        return response()->download($tempPath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Docno for the batch being uploaded now. An open header for today is reused
     * (the FE pre-subscribes through stockTakeHeaderId before posting the file,
     * so that row may still have a NULL status), otherwise the next free suffix
     * of the day is used. One docno per whole day was the bug: T_STK_STAGE's
     * unique key (docno, item, loc) ignores STK_STATE, so rows of an already
     * POSTED/REJECTED batch blocked every later insert of that day and the
     * approval screen came up with an empty batch.
     */
    function openStockTakeDocno($cg)
    {
        $base = 'STK-' . date('Ymd');

        $open = T_RCV_HEAD::on($cg)
            ->where('TRCV_DOCNO', 'like', $base . '%')
            ->where(function ($q) {
                // A header created by stockTakeHeaderId has no status yet
                // (NULL); "NULL NOT IN (...)" is NULL in SQL, so it must be
                // matched explicitly or the pre-subscribed row is orphaned.
                $q->whereNull('TRCV_STK_STATUS')
                    ->orWhereNotIn('TRCV_STK_STATUS', ['PENDING_APPROVAL', 'POSTED', 'REJECTED']);
            })
            ->orderByDesc('id')
            ->first();

        if (!empty($open)) {
            return $open->TRCV_DOCNO;
        }

        $n = 1;
        while (T_RCV_HEAD::on($cg)->where('TRCV_DOCNO', $n > 1 ? "{$base}-{$n}" : $base)->exists()) {
            $n++;
        }

        return $n > 1 ? "{$base}-{$n}" : $base;
    }

    function stockTakeHeaderId()
    {
        // One docno per batch. Reusing "STK-<today>" for every upload of the day
        // made each re-upload collide on uq_stk_stage_doc_item_loc, so nothing
        // was staged and the approval list showed an empty batch.
        $stkDocno = $this->openStockTakeDocno($this->dedicatedConnection);

        $row = T_RCV_HEAD::on($this->dedicatedConnection)
            ->updateOrCreate([
                'TRCV_DOCNO' => $stkDocno,
            ], [
                'TRCV_BRANCH' => Auth::user()->branch,
                'TRCV_RCVCD' => $stkDocno,
                'TRCV_ISSUDT' => date('Y-m-d'),
                'TRCV_SUBMITTED_AT' => date('Y-m-d'),
                'TRCV_SUBMITTED_BY' => Auth::user()->nick_name,
                'TRCV_SUPCD' => '',
                'created_by' => Auth::user()->nick_name,
            ]);

        return response()->json([
            'headerId' => (int) $row->id,
        ]);
    }

    function stockTakeProgress()
    {
        // 1. Ambil sisa pending job di Redis
        $pendingCount = Queue::size('stockTake');

        // 2. Ambil total yang di-dispatch dari Cache
        $totalDispatched = Cache::get('stocktake_total_dispatched', 0);
        $completed = max(0, $totalDispatched - $pendingCount);

        // 3. Hitung failed jobs dari tabel DB (1 jam terakhir)
        $failedCount = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subHours(1))
            ->count();

        if ($totalDispatched > 0) {
            $percent = round(($completed / $totalDispatched) * 100);
        } else {
            $percent = $pendingCount > 0 ? 0 : 100;
        }

        $isDone = $pendingCount === 0 && $totalDispatched > 0;

        // Safety net for the batch handover. If the queue has drained but the
        // header is still DRAFT (e.g. the worker died between the last chunk and
        // its handover check), flip it to PENDING_APPROVAL here - the FE polls
        // this endpoint right after an upload.
        if ($isDone && $headerId = request()->input('headerId')) {
            $head = T_RCV_HEAD::on($this->dedicatedConnection)->where('id', $headerId)->first();
            if ($head && $head->TRCV_STK_STATUS === 'DRAFT') {
                $this->markStockTakePending((string) $head->id);
            }
        }

        return response()->json([
            'pending' => $pendingCount,
            'total' => $totalDispatched,
            'completed' => $completed,
            'percent' => min(100, max(0, $percent)),
            'failed' => $failedCount, // <--- FAILED COUNT DIKEMBALIKAN
            'is_done' => $isDone,
        ]);
    }
}
