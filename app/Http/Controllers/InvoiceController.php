<?php

namespace App\Http\Controllers;

use App\Models\C_ITRN;
use App\Models\M_GENCODE;
use App\Models\T_SLODETA;
use App\Models\T_SRV_FIXDET;
use Illuminate\Http\Request;
use App\Models\T_DLVORDHEAD;
use App\Models\T_DLVORDDETA;
use App\Models\T_QUOPAYDETA;
use App\Models\T_QUOHEAD;
use App\Models\T_SLOHEAD;
use App\Models\User;
use App\Models\M_BRANCH;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Crypt;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\COMPANY_BRANCH;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Codedge\Fpdf\Fpdf\Fpdf;
use App\Models\T_DLVSJDETA;
use App\Models\CompanyGroup;
use App\Models\M_TAX;
use App\Models\M_SUP;
use App\Models\T_DLVPAYDETA;
use App\Models\T_DLVACCESSORY;
use App\Models\M_COND_GROUP;
use App\Models\C_SPK;
use App\Models\T_SRV_HEAD;
use App\Models\T_SRV_DET;
use App\Models\T_LOC_REQ;
use App\Traits\taxesTraits;
use App\Traits\accTraits;
use App\Traits\LocationTraits;
use App\Models\hrm\HRMEmployee;

use Illuminate\Pagination\LengthAwarePaginator;
class InvoiceController extends Controller
{
    use taxesTraits, accTraits, LocationTraits;

    /**
     * Service items have no physical form to return, so the return picker must
     * skip them. MITM_ITMTYPE cannot be trusted for this: retail keeps
     * MOBILISASI & DEMOBILISASI and OPERATOR at type 1, jatcv keeps UANG MAKAN
     * at type 1, so type filtering alone let 152 service lines through.
     */
    private const SERVICE_ITEM_RX = 'MOBILISASI|DEMOBILISASI|DEPOSIT|OPERATOR|UANG MAKAN|JASA|SINKRONISASI';

    protected $dedicatedConnection;

    protected $fpdf;
    public function __construct()
    {
        date_default_timezone_set('Asia/Jakarta');
        ini_set('max_execution_time', 300);
        ini_set('memory_limit', '512M');
        $raw = $_COOKIE['CGID'] ?? '';

        $this->dedicatedConnection = \App\Support\CompanyConnection::resolve($raw) ?? '';
        $this->fpdf = new Fpdf;
    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('tribinapp_layouts', ['routeApp' => 'invoice']);
    }

    public function indexWithParam($title, $datas = '')
    {

        return view('tribinapp_layouts', ['routeApp' => 'invoice/' . $title . ($datas ? '/' . $datas : '')]);
    }

    public function getInvoiceColumns(Request $request)
    {
        $cg = Crypt::decryptString($request->cg);
        $list = M_GENCODE::where('MGECD_CG', $cg)
            ->where('MGECD_CODE', 'SET_INV_COL')
            ->where('MGECD_VALUE', $request->title)
            ->orderBy('MGECD_ORDER')
            ->get()
            ->map(fn($g) => [
                'name' => $g->MGECD_DESC,
                'label' => $g->MGECD_DESC2 ?: $g->MGECD_DESC,
                'field' => $g->MGECD_DESC,
                'align' => 'left'
            ]);

        return response()->json(['success' => true, 'data' => $list]);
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
            'TDLVSJDETA_DLVCD' => 'required',
            'TDLVSJDETA_TYPE' => 'required',
            'TDLVSJDETA_CONDGRP' => 'required',
            // 'TDLVSJDETA_STARTDT' => 'required|date',
            // 'TDLVSJDETA_ENDDT' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        // T_DLVORDHEAD::on($this->dedicatedConnection)->where('TDLVORD_DLVCD', 'LIKE', $request->TDLVSJDETA_DLVCD . '%')->update([
        //     'TDLVORD_CONDGRP' => count($request->condition) > 0 ? $request->condition[0]['MCOND_GRPNM'] : ''
        // ]);

        $updatedRecordsHeader = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', 'LIKE', $request->TDLVSJDETA_DLVCD . '%')
            ->tap(function ($query) use ($request) {
                $query->update([
                    'TDLVORD_CONDGRP' => count($request->condition) > 0 ? $request->condition[0]['MCOND_GRPNM'] : ''
                ]);
            })
            ->get();

        foreach ($updatedRecordsHeader as $key => $valueHead) {

            T_DLVSJDETA::on($this->dedicatedConnection)->updateOrCreate([
                'TDLVSJDETA_DLVCD' => $valueHead->TDLVORD_DLVCD,
            ], [
                'TDLVSJDETA_DLVCD' => $valueHead->TDLVORD_DLVCD,
                'TDLVSJDETA_TYPE' => $request->TDLVSJDETA_TYPE,
                'TDLVSJDETA_CONDGRP' => $request->TDLVSJDETA_CONDGRP,
                'TDLVSJDETA_STARTDT' => $request->TDLVSJDETA_STARTDT,
                'TDLVSJDETA_ENDDT' => $request->TDLVSJDETA_ENDDT,
                'TDLVSJDETA_COND_GRP' => $request->has('condition') && !empty($request->condition) ? $request->condition[0]['MCOND_GRPNM'] : '',
                'TDLVSJDETA_ISSPLITSJ' => $request->TDLVSJDETA_ISSPLITSJ
            ]);

            // Kunci hapus HARUS sama dengan kunci simpan. Dulu hapus memakai DO
            // penuh (SP-25-0083/1) sedangkan simpan memakai DO dasar
            // (SP-25-0083), jadi simpan ulang menumpuk baris, bukan menggantikan.
            $dataOrd = explode('/', $valueHead->TDLVORD_DLVCD);
            $dlvCD = $valueHead->TDLVORD_REMARK == 'SERVICE-INTERNAL'
                ? $valueHead->TDLVORD_DLVCD
                : (count($dataOrd) > 0 ? $dataOrd[0] : $valueHead->TDLVORD_DLVCD);

            T_DLVPAYDETA::on($this->dedicatedConnection)->where('TDLVPAYDETA_DLVCD', $dlvCD)->delete();

            foreach ($request->payment as $key => $valuePays) {
                T_DLVPAYDETA::on($this->dedicatedConnection)->updateOrCreate([
                    'TDLVPAYDETA_DLVCD' => $dlvCD,
                    'TDLVPAYDETA_IDPAY' => $valuePays['TDLVPAYDETA_IDPAY'],
                ]);
            }
        }

        return ['msg' => 'SJ Detail Saved !'];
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

    private function sanitizeText($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn($item) => $this->sanitizeText($item), $value));
        }

        $text = strip_tags((string) $value);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }

    private function writeWrappedText($x, $y, $width, $height, $text, $align = 'L')
    {
        $this->fpdf->SetXY($x, $y);
        $this->fpdf->MultiCell($width, $height, $this->sanitizeText($text), 0, $align);

        return $this->fpdf->GetY();
    }

    public function search(Request $request)
    {

        $data = DB::connection($this->dedicatedConnection)->table('V_INVOICE_DATA')
            ->select('V_INVOICE_DATA.*')->orderBy('TDLVORD_DLVCD', 'desc');

        if ($request->has('rcv') && (int) $request->rcv === 1 && empty($request->pagination)) {
            return $this->searchReturnable($request);
        }

        if (!empty($request->searchBy)) {
            if ($request->searchBy === 'DLVCD_OR_INVCD') {
                // Satu kotak cari untuk nomor SP maupun nomor invoice.
                $data->where(function ($q) use ($request) {
                    $q->where('TDLVORD_INVCD', 'like', '%' . $request->searchValue . '%')
                      ->orWhere('TDLVORD_DLVCD', 'like', '%' . $request->searchValue . '%');
                });
            } else {
                $data->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
            }
        }

        if ($request->has('pagination') && !empty($request->pagination)) {
            $listData = $data->paginate($request->pagination['rowsPerPage'], ['*'], 'page', $request->pagination['page']);

            $listData->getCollection()->transform(function ($dlv) {
                $data = $this->dataDetail(
                    base64_encode($dlv->TDLVORD_DLVCD),
                    base64_encode($dlv->TDLVORDDETA_SLOCD),
                    base64_encode($dlv->TDLVORD_CONDGRP),
                    [
                        'isDlvDet' => false,
                        'isDlvAcc' => true,
                        'isPayment' => true,
                        'isCond' => true,
                        'isSPK' => true,
                        'isDlvSJ' => true,
                        'isSlo' => true
                    ]
                );

                $dlv->dlvacc = $data['dlvacc'];
                $dlv->payment = $data['payment'];
                $dlv->condition = $data['condition'];
                $dlv->spk = $data['spk'];
                $dlv->dlvsj = $data['dlvsj'];

                $dlv->dlvdet = [];

                $dlv->sloDet = $data['sloDet'];

                return $dlv;
            });
        } else {
            $rows = $data->get();

            return $rows->map(function ($dlv) {
                $data = $this->dataDetail(
                    base64_encode($dlv->TDLVORD_DLVCD),
                    base64_encode($dlv->TDLVORDDETA_SLOCD),
                    base64_encode($dlv->TDLVORD_CONDGRP),
                    [
                        'isDlvDet' => false,
                        'isDlvAcc' => false,
                        'isPayment' => false,
                        'isCond' => false,
                        'isSPK' => false,
                        'isDlvSJ' => false,
                        'isSlo' => false
                    ]
                );
                $dlv->dlvacc = $data['dlvacc'];
                $dlv->payment = $data['payment'];
                $dlv->condition = $data['condition'];
                $dlv->spk = $data['spk'];
                $dlv->dlvsj = $data['dlvsj'];

                $dlv->dlvdet = [];

                $dlv->sloDet = $data['sloDet'];

                return $dlv;
            });
        }

        return $listData;
    }

    /**
     * Return picker source: DO families that still have an unreturned qty.
     *
     * V_INVOICE_DATA answers the same question in 22 s (retail) / 8 s (jatpt) on
     * this data set — it aggregates per row and also fans out one row per
     * (SO, invoice), which duplicated DO numbers in the dropdown. This reads the
     * three tables directly: identical 2334 / 1539 result sets, 50 ms.
     * V_INVOICE_DATA itself is untouched.
     */
    private function searchReturnable($request)
    {
        $conn = DB::connection($this->dedicatedConnection);

        if ($request->filled('group')) {
            return $this->searchReturnableByItem($request, $conn);
        }

        // One row per DO family. Type 4/5 documents are their own family, everything
        // else collapses onto the number before the first "/" — same rule as the view.
        $fam = "CASE WHEN h.TDLVORD_TYPE = 4 OR h.TDLVORD_TYPE = 5
                      THEN h.TDLVORD_DLVCD
                      ELSE SUBSTRING_INDEX(h.TDLVORD_DLVCD, '/', 1) END";

        $sql = "
            SELECT
                g.fam                       AS TDLVORD_DLVCD,
                g.tot                       AS TOT_DLV,
                g.issudt                    AS TDLVORD_ISSUDT,
                g.invcd                     AS TDLVORD_INVCD,
                g.recno                     AS TDLVORD_REC_NO,
                g.cuscd                     AS TDLVORD_CUSCD,
                g.condgrp                   AS TDLVORD_CONDGRP,
                g.type                      AS TDLVORD_TYPE,
                g.splitj                    AS TDLVOR_ISSPLITSJ,
                g.slocd                     AS TDLVORDDETA_SLOCD,
                g.slo_slocd                 AS TSLO_SLOCD,
                g.cusnm                     AS MCUS_CUSNM,
                g.attn                      AS TQUO_ATTN,
                CONCAT(g.fam, ' (', COALESCE(g.cusnm, ''),
                       IF(COALESCE(g.attn, '') = '', '', CONCAT(' - ', g.attn)), ')') AS LABEL
            FROM (
                SELECT
                    {$fam}                    AS fam,
                    MAX(f.TOT_DLV)            AS tot,
                    MAX(h.TDLVORD_ISSUDT)     AS issudt,
                    MAX(h.TDLVORD_INVCD)      AS invcd,
                    MAX(h.TDLVORD_REC_NO)     AS recno,
                    MAX(h.TDLVORD_CUSCD)      AS cuscd,
                    MAX(h.TDLVORD_CONDGRP)    AS condgrp,
                    MAX(h.TDLVORD_TYPE)       AS type,
                    MAX(h.TDLVOR_ISSPLITSJ)   AS splitj,
                    MAX(f.SLOCD)              AS slocd,
                    MAX(s.TSLO_SLOCD)         AS slo_slocd,
                    MAX(c.MCUS_CUSNM)         AS cusnm,
                    MAX(q.TQUO_ATTN)          AS attn,
                    COALESCE(MAX(r.RCV_QT), 0) AS rcv
                FROM T_DLVORDHEAD h
                LEFT JOIN (
                    -- Qty actually out. A renewal line re-bills the parent SO
                    -- (SLOCD ending /2026-001) without shipping anything, so it is
                    -- only added when no line of the family carries its base SLOCD.
                    SELECT t.fam, SUM(t.q) AS TOT_DLV, MAX(t.s) AS SLOCD
                    FROM (
                        SELECT SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) AS fam,
                               TDLVORDDETA_ITMQT AS q,
                               TDLVORDDETA_SLOCD AS s
                        FROM T_DLVORDDETA
                        WHERE RTRIM(TDLVORDDETA_ITMCD_ACT) <> ''
                          -- Return hanya untuk barang. Item bertipe jasa
                          -- (MITM_ITMTYPE='3': OPERATOR, MOBILISASI & DEMOBILISASI,
                          -- UANG MAKAN OPERATOR, JASA SERVICE) tidak punya wujud
                          -- yang bisa dikembalikan ke gudang.
                          AND TDLVORDDETA_ITMCD_ACT NOT IN (
                              SELECT MITM_ITMCD FROM M_ITM WHERE MITM_ITMTYPE = '3'
                          )
                          -- The type flag is not reliable: retail keeps
                          -- MOBILISASI & DEMOBILISASI as type 1, jatcv keeps
                          -- OPERATOR as type 1, so service items came back into
                          -- the picker. Exclude by what the item IS.
                          AND TDLVORDDETA_ITMCD_ACT NOT IN (
                              SELECT MITM_ITMCD FROM M_ITM
                              WHERE UPPER(MITM_ITMNM) REGEXP ?
                          )
                    ) t
                    LEFT JOIN (
                        SELECT SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1) AS fam,
                               LEFT(TDLVORDDETA_SLOCD, CHAR_LENGTH(TDLVORDDETA_SLOCD) - 4) AS b
                        FROM T_DLVORDDETA
                        WHERE TDLVORDDETA_SLOCD REGEXP '-[0-9]{3}$'
                          -- Only a renewal child that actually shipped may disqualify
                          -- its family; an unshipped one left ITMCD_ACT empty and used
                          -- to hide valid families (SP-25-0042).
                          AND RTRIM(COALESCE(TDLVORDDETA_ITMCD_ACT, '')) <> ''
                        GROUP BY 1, 2
                    ) rn ON rn.fam = t.fam AND rn.b = t.s
                    WHERE rn.fam IS NULL
                    GROUP BY t.fam
                ) f ON f.fam = {$fam}
                LEFT JOIN M_CUS c
                       ON c.MCUS_CUSCD = h.TDLVORD_CUSCD
                      AND c.MCUS_BRANCH = h.TDLVORD_BRANCH
                LEFT JOIN T_SLOHEAD s ON s.TSLO_SLOCD = f.SLOCD
                LEFT JOIN T_QUOHEAD q ON q.TQUO_QUOCD = s.TSLO_QUOCD
                LEFT JOIN (
                    -- Live rows only, customer returns only -- the same filters
                    -- dataDetail uses, so a soft-deleted return no longer
                    -- shows a delivered DO as fully returned.
                    SELECT rh.TRCV_REFFNO AS rf, SUM(rd.quantity) AS RCV_QT
                    FROM T_RCV_HEAD rh
                    INNER JOIN T_RCV_DETAIL rd ON rd.id_header = rh.id
                    LEFT JOIN M_SUP msp
                           ON msp.MSUP_SUPCD = rh.TRCV_SUPCD
                          AND msp.MSUP_BRANCH = rh.TRCV_BRANCH
                    WHERE rh.deleted_at IS NULL
                      AND rd.deleted_at IS NULL
                      AND msp.MSUP_SUPCD IS NULL
                    GROUP BY 1
                ) r ON r.rf = {$fam}
                GROUP BY fam
                HAVING MAX(f.TOT_DLV) IS NOT NULL
            ) g
            WHERE COALESCE(g.rcv, 0) < COALESCE(g.tot, 0)
        ";

        // Only columns the picker can search on; nothing user-supplied reaches the SQL.
        $searchable = [
            'TDLVORD_DLVCD'     => 'g.fam',
            'LABEL'             => "CONCAT(g.fam, g.cusnm, g.attn)",
            'MCUS_CUSNM'        => 'g.cusnm',
            'TDLVORD_INVCD'     => 'g.invcd',
            'TDLVORD_CUSCD'     => 'g.cuscd',
            'DLVCD_OR_INVCD'    => "CONCAT_WS(' ', g.invcd, g.fam)",
        ];
        $bindings = [self::SERVICE_ITEM_RX];
        if (!empty($request->searchValue)) {
            // Unknown columns fall back to the label, so a caller that searches a column
            // this path does not expose still gets sensible results instead of everything.
            $col = $searchable[$request->searchBy] ?? "CONCAT(g.fam, g.cusnm, g.attn)";
            $sql .= " AND {$col} LIKE ?";
            $bindings[] = '%' . $request->searchValue . '%';
        }
        $sql .= " ORDER BY g.fam DESC";

        // The picker reads only the DO number, LABEL and the three fields it forwards to
        // getDataDetail; the per-row detail call (2334 rows) was the rest of the 22 s.
        return collect($conn->select($sql, $bindings))->map(function ($dlv) {
            $dlv->dlvacc = [];
            $dlv->payment = [];
            $dlv->condition = [];
            $dlv->spk = [];
            $dlv->dlvsj = [];
            $dlv->dlvdet = [];
            $dlv->sloDet = [];

            return $dlv;
        });
    }

    /**
     * Return picker, grouped per customer + item.
     *
     * A rental unit renewed a dozen times leaves one DO per period, so the flat
     * list is mostly the same genset over and over (1.495 rows on staging, 41
     * DOs for one unit). Rows keep their real DO number — the form only
     * understands document numbers — but a header row is interleaved per
     * customer+item, so the picker reads as a list of units with that unit's
     * renewal periods underneath. The user picks which period to close.
     */
    private function searchReturnableByItem($request, $conn)
    {
        $sql = "
            SELECT
                -- A renewal row (SLOCD ending -NNN) is one rented unit, so the form must
                -- send that unit's own document (SP-25-0610/2); sending the family
                -- made dataDetail pull every sibling split into the item list.
                CASE WHEN x.slocd REGEXP '-[0-9]{3}$' THEN x.docs ELSE x.fam END
                                AS TDLVORD_DLVCD,
                x.act           AS ITMCD,
                x.q             AS TOT_DLV,
                dh.issudt       AS TDLVORD_ISSUDT,
                dh.cus          AS TDLVORD_CUSCD,
                dh.branch       AS TDLVORD_BRANCH,
                dh.invcd        AS TDLVORD_INVCD,
                dh.recno        AS TDLVORD_REC_NO,
                dh.condgrp      AS TDLVORD_CONDGRP,
                dh.type         AS TDLVORD_TYPE,
                dh.splitj       AS TDLVOR_ISSPLITSJ,
                x.slocd         AS TDLVORDDETA_SLOCD,
                COALESCE(r.RCV_QT, 0) AS RCV_QT,
                s.TSLO_SLOCD    AS TSLO_SLOCD,
                c.MCUS_CUSNM    AS MCUS_CUSNM,
                i.MITM_ITMNM    AS ITMNM,
                q.TQUO_ATTN     AS TQUO_ATTN,
                -- Non-renewals group by customer + document family, so a DO that
                -- was split into /1../5 still reads as one document. Renewal
                -- periods are per rented unit, so they keep the item in the key.
                CONCAT(COALESCE(c.MCUS_CUSNM, dh.cus), '  ·  ',
                       CASE WHEN x.slocd REGEXP '-[0-9]{3}$'
                            THEN CONCAT(COALESCE(i.MITM_ITMNM, ''),
                                        '  (', x.act, ')  ·  ')
                            ELSE '' END,
                       x.fam) AS GRP,
                -- A renewal SO is the original number plus a -NNN suffix, the
                -- same shape DeliveryController::isRenewalSlocd() relies on.
                CASE WHEN x.slocd REGEXP '-[0-9]{3}$' THEN 'Perpanjangan'
                     ELSE 'Baru' END AS JENIS,
                CONCAT(x.fam, '  —  ', x.slocd, '  ·  ',
                       DATE_FORMAT(dh.issudt, '%d %b %Y'), '  ·  ',
                       -- Show what is left to bring back, not what went out:
                       -- a partly returned DO would otherwise still show the
                       -- full dispatched quantity.
                       CASE WHEN COALESCE(r.RCV_QT, 0) > 0
                            THEN CONCAT('sisa ', x.q - r.RCV_QT, ' dari ', x.q)
                            ELSE CONCAT('qty ', x.q) END,
                       -- A split DO hides its pieces behind the family number;
                       -- name them so four identical-looking rows are readable.
                       CASE WHEN x.docs <> x.fam
                            THEN CONCAT('  ·  dok ', x.docs) ELSE '' END) AS LABEL
            FROM (
                -- A sales DO is split into /1../5, so its family is the part
                -- before the slash. Type 4/5 documents are their own family and
                -- carry slashes of their own (JAT/SRV/26/01/19/0010): cutting
                -- those at the first slash collapsed all 197 service DOs into a
                -- single JAT group. Same rule as the flat picker above.
                SELECT CASE WHEN h.TDLVORD_TYPE IN (4, 5)
                            THEN d.TDLVORDDETA_DLVCD
                            ELSE SUBSTRING_INDEX(d.TDLVORDDETA_DLVCD, '/', 1) END AS fam,
                       MAX(d.TDLVORDDETA_DLVCD) AS docs,
                       d.TDLVORDDETA_ITMCD_ACT AS act,
                       SUM(d.TDLVORDDETA_ITMQT) AS q,
                       MAX(d.TDLVORDDETA_SLOCD) AS slocd
                FROM T_DLVORDDETA d
                INNER JOIN T_DLVORDHEAD h ON h.TDLVORD_DLVCD = d.TDLVORDDETA_DLVCD
                WHERE RTRIM(COALESCE(d.TDLVORDDETA_ITMCD_ACT, '')) <> ''
                  -- Service items never come back to the warehouse.
                  AND d.TDLVORDDETA_ITMCD_ACT NOT IN (
                      SELECT MITM_ITMCD FROM M_ITM WHERE MITM_ITMTYPE = '3'
                  )
                  -- MITM_ITMTYPE is unreliable across company groups: retail keeps
                  -- MOBILISASI & DEMOBILISASI and OPERATOR at type 1, jatcv keeps
                  -- UANG MAKAN at type 1, so 152 picker rows were service lines.
                  AND d.TDLVORDDETA_ITMCD_ACT NOT IN (
                      SELECT MITM_ITMCD FROM M_ITM
                      WHERE UPPER(MITM_ITMNM) REGEXP ?
                  )
                  AND d.deleted_at IS NULL
                  -- A renewal period re-bills the parent SO without moving
                  -- stock (SLOCD ending -001 whose base SO is in the family), so it
                  -- must not add to the returnable qty. Same rule the flat
                  -- picker applies.
                  AND (h.TDLVORD_TYPE IN (4, 5) OR NOT EXISTS (
                      SELECT 1 FROM T_DLVORDDETA d2
                      WHERE d.TDLVORDDETA_SLOCD REGEXP '-[0-9]{3}$'
                        AND SUBSTRING_INDEX(d2.TDLVORDDETA_DLVCD, '/', 1)
                            = SUBSTRING_INDEX(d.TDLVORDDETA_DLVCD, '/', 1)
                        AND d2.TDLVORDDETA_SLOCD = LEFT(d.TDLVORDDETA_SLOCD,
                                CHAR_LENGTH(d.TDLVORDDETA_SLOCD) - 4)
                        AND d2.deleted_at IS NULL
                  ))
                GROUP BY 1, 3
            ) x
            JOIN (
                SELECT CASE WHEN TDLVORD_TYPE IN (4, 5)
                            THEN TDLVORD_DLVCD
                            ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) END AS fam,
                       MAX(TDLVORD_CUSCD)    AS cus,
                       MAX(TDLVORD_BRANCH)   AS branch,
                       MAX(TDLVORD_ISSUDT)   AS issudt,
                       MAX(TDLVORD_INVCD)    AS invcd,
                       MAX(TDLVORD_REC_NO)   AS recno,
                       MAX(TDLVORD_CONDGRP)  AS condgrp,
                       MAX(TDLVORD_TYPE)     AS type,
                       MAX(TDLVOR_ISSPLITSJ) AS splitj
                FROM T_DLVORDHEAD GROUP BY 1
            ) dh ON dh.fam = x.fam
            LEFT JOIN (
                -- Same filters as dataDetail / the flat picker.
                SELECT rh.TRCV_REFFNO AS rf, rd.item_code AS act, SUM(rd.quantity) AS RCV_QT
                FROM T_RCV_HEAD rh
                INNER JOIN T_RCV_DETAIL rd ON rd.id_header = rh.id
                LEFT JOIN M_SUP msp
                       ON msp.MSUP_SUPCD = rh.TRCV_SUPCD
                      AND msp.MSUP_BRANCH = rh.TRCV_BRANCH
                WHERE rh.deleted_at IS NULL
                  AND rd.deleted_at IS NULL
                  AND msp.MSUP_SUPCD IS NULL
                GROUP BY 1, 2
            ) r ON r.rf = x.fam AND r.act = x.act
            LEFT JOIN M_CUS c ON c.MCUS_CUSCD = dh.cus AND c.MCUS_BRANCH = dh.branch
            LEFT JOIN M_ITM i ON i.MITM_ITMCD = x.act AND i.MITM_BRANCH = dh.branch
            LEFT JOIN T_SLOHEAD s ON s.TSLO_SLOCD = x.slocd
            LEFT JOIN T_QUOHEAD q ON q.TQUO_QUOCD = s.TSLO_QUOCD
            WHERE COALESCE(r.RCV_QT, 0) < x.q
        ";

        $searchable = [
            'TDLVORD_DLVCD' => 'x.fam',
            'LABEL'         => 'x.fam',
            'MCUS_CUSNM'    => 'dh.cus',
            'TDLVORD_INVCD' => 'dh.invcd',
            'TDLVORD_CUSCD' => 'dh.cus',
            // Satu kotak cari: nomor SP maupun nomor invoice (JAT Invoice No).
            'DLVCD_OR_INVCD' => "CONCAT_WS(' ', dh.invcd, x.fam)",
        ];
        $bindings = [self::SERVICE_ITEM_RX];
        if (!empty($request->searchValue)) {
            $col = $searchable[$request->searchBy] ?? 'x.fam';
            // Users type the SJ number they hold (SP-26-1028/1), so a split
            // child must match too, not only the family row.
            $sql .= " AND ({$col} LIKE ? OR EXISTS (
                SELECT 1 FROM T_DLVORDDETA dd
                WHERE dd.TDLVORDDETA_DLVCD LIKE ?
                  AND dd.deleted_at IS NULL
                  AND (SUBSTRING_INDEX(dd.TDLVORDDETA_DLVCD, '/', 1) = x.fam
                       OR dd.TDLVORDDETA_DLVCD = x.fam)
            ))";
            $bindings[] = '%' . trim($request->searchValue) . '%';
            $bindings[] = '%' . trim($request->searchValue) . '%';
        }
        $sql .= " ORDER BY GRP, dh.issudt DESC";

        $out = [];
        $last = null;
        // A non-renewal DO comes back to the warehouse as a whole, so its items
        // collapse into one selectable row. Renewal rows stay per unit: each
        // period is a separate thing to bring back.
        $bucket = null;
        $flush = function () use (&$out, &$bucket) {
            if ($bucket === null) {
                return;
            }
            $row = $bucket['row'];
            $items = $bucket['items'];
            $docs = $bucket['docs'];
            sort($items);
            $row->ITMCD = count($items) === 1 ? $items[0] : '';
            $row->TOT_DLV = $bucket['q'];
            $row->LABEL = $row->TDLVORD_DLVCD . '  —  ' . $row->TDLVORDDETA_SLOCD
                . '  ·  ' . date('d M Y', strtotime($row->TDLVORD_ISSUDT))
                . '  ·  ' . ($bucket['back'] > 0
                    ? 'sisa ' . ($bucket['q'] - $bucket['back']) . ' dari ' . $bucket['q']
                    : (count($items) === 1
                        ? 'qty ' . $bucket['q']
                        : count($items) . ' item'))
                . '  ·  ' . implode(', ', $items)
                . (count($docs) > 1 ? '  ·  dok ' . implode(', ', $docs) : '');
            $out[] = $row;
            $bucket = null;
        };

        foreach ($conn->select($sql, $bindings) as $row) {
            // Interleaved header. Quasar renders options flat, so the group
            // heading has to be a row of its own; `disable` keeps it from being
            // picked and out of the model.
            if ($row->GRP !== $last) {
                $flush();
                $last = $row->GRP;
                $out[] = (object) [
                    'GRP'           => $row->GRP,
                    'LABEL'         => $row->GRP,
                    'TDLVORD_DLVCD' => null,
                    'ITMCD'         => $row->ITMCD,
                    'disable'       => true,
                ];
            }
            $row->dlvacc = [];
            $row->payment = [];
            $row->condition = [];
            $row->spk = [];
            $row->dlvsj = [];
            $row->dlvdet = [];
            $row->sloDet = [];

            if ($row->JENIS !== 'Perpanjangan') {
                if ($bucket === null) {
                    $bucket = ['row' => $row, 'items' => [], 'docs' => [], 'q' => 0, 'back' => 0];
                }
                $bucket['items'][] = trim((string) $row->ITMCD);
                $bucket['q'] += (float) $row->TOT_DLV;
                $bucket['back'] += (float) ($row->RCV_QT ?? 0);
                $doc = null;
                if (preg_match('/\bdok\s+(\S+)/', $row->LABEL, $m)) {
                    $doc = $m[1];
                }
                $bucket['docs'][] = $doc ?: $row->TDLVORD_DLVCD;
                continue;
            }
            $out[] = $row;
        }
        $flush();

        return collect($out);
    }
    public function searchUpdate(Request $request)
    {
        $conn = $this->dedicatedConnection;

        $page = max(1, (int) data_get($request, 'pagination.page', 1));
        $perPage = max(1, (int) data_get($request, 'pagination.rowsPerPage', 20));

        $searchBy = strtoupper((string) $request->input('searchBy', ''));
        $searchValue = trim((string) $request->input('searchValue', ''));

        // t_rental_family -- list ini dikunci ke KELUARGA NOMOR SO, bukan nomor DO.
        // Perpanjangan menambah -001/-002 pada nomor SO dan selalu dapat DO baru,
        // jadi kunci berbasis DO tidak akan pernah menyatukan induk dengan
        // perpanjangannya. Split SJ (/1../3) tetap benar: anak-anaknya memang
        // satu SO.
        // DO yang barisnya menunjuk lebih dari satu keluarga SO tetap memakai
        // nomor DO sebagai kunci -- dikelompokkan per SO ia akan tampil dua kali
        // dengan qty dobel.
        $famExprOf = function (string $a) {
            return "
            CASE
                WHEN $a.TDLVORDDETA_SLOCD REGEXP '-[0-9]{3}$'
                    THEN LEFT($a.TDLVORDDETA_SLOCD, CHAR_LENGTH($a.TDLVORDDETA_SLOCD) - 4)
                ELSE $a.TDLVORDDETA_SLOCD
            END
        ";
        };
        $famExpr = $famExprOf('d');
        $famTableSqlOf = function (string $a = 'd') use ($famExprOf) {
            return "(
            SELECT TDLVORDDETA_DLVCD AS fam_dlvcd,
                   CASE WHEN COUNT(DISTINCT {$famExprOf($a)}) = 1 THEN MAX({$famExprOf($a)}) END AS fam_slocd
            FROM T_DLVORDDETA AS {$a}
            WHERE TDLVORDDETA_SLOCD IS NOT NULL AND TDLVORDDETA_SLOCD <> ''
            GROUP BY TDLVORDDETA_DLVCD
        )";
        };
        $famTableSql = $famTableSqlOf('d');
        $famTable = DB::raw($famTableSql . " AS famt");

        // kunci baris: keluarga SO bila seluruh baris DO menunjuk satu keluarga
        $famKeyOf = function (string $h, string $fam = 'famt') {
            return "
            CASE
                WHEN $h.TDLVORD_TYPE = 4 OR $h.TDLVORD_TYPE = 5 THEN $h.TDLVORD_DLVCD
                WHEN $fam.fam_slocd IS NOT NULL THEN $fam.fam_slocd
                ELSE CASE
                    WHEN $h.TDLVORD_TYPE = 4 OR $h.TDLVORD_TYPE = 5 THEN $h.TDLVORD_DLVCD
                    ELSE SUBSTRING_INDEX($h.TDLVORD_DLVCD,'/',1)
                END
            END
        ";
        };
        $famKey = $famKeyOf('h');

        // tentukan sort lebih dulu supaya join bisa digate
        $hasSort = $request->has('pagination') && !empty($request->pagination['sortBy']);
        $sortBy = $hasSort ? strtoupper((string) $request->pagination['sortBy']) : '';
        $dir = ($hasSort && !empty($request->pagination['descending'])) ? 'desc' : 'asc';

        // join DETA + SLO cuma perlu kalau sort-nya pakai kolom SLO
        $needQuo = ($sortBy === 'TSLO_QUOCD');

        // =========================
        // STEP-1: query parent list
        // =========================
        $parentQuery = DB::connection($conn)
            ->table('T_DLVORDHEAD as h')
            ->leftJoin($famTable, 'famt.fam_dlvcd', '=', 'h.TDLVORD_DLVCD')
            ->selectRaw("$famKey AS parent_dlvcd")
            ->selectRaw("MAX(h.TDLVORD_DLVCD) AS sort_dlvcd")
            ->selectRaw("MAX(h.TDLVORD_ISSUDT) AS sort_issudt")
            ->selectRaw("MAX(h.TDLVORD_CONDGRP) AS sort_condgrp")
            ->selectRaw("MAX(h.TDLVORD_INVCD) AS sort_invcd")
            ->selectRaw("MAX(h.TDLVORD_TYPE) AS sort_type") // buat DLV_TYPE_DESC
            ->selectRaw("MAX(h.TDLVORD_REMARK) as sort_loc")
            // join customer untuk sort MCUS_CUSNM
            ->leftJoin('M_CUS as c', function ($join) {
                $join->on('c.MCUS_CUSCD', '=', 'h.TDLVORD_CUSCD')
                    ->on('c.MCUS_BRANCH', '=', 'h.TDLVORD_BRANCH');
            })
            ->selectRaw("MAX(c.MCUS_CUSNM) AS sort_cusnm")
            ->selectRaw("MAX(c.MCUS_CUSCD) AS sort_cuscd")
            // sort Sales Order pakai kunci keluarga SO langsung (tanpa join DETA)
            ->selectRaw("MAX(COALESCE(famt.fam_slocd, SUBSTRING_INDEX(h.TDLVORD_DLVCD,'/',1))) AS sort_slocd")
            ->groupBy('parent_dlvcd');

        // Quotation cuma perlu kalau dipakai untuk sort. Ambil dari kepala SO
        // keluarga (bukan lewat DETA: join DETA memindai seluruh tabel).
        if ($needQuo) {
            $parentQuery
                ->leftJoin('T_SLOHEAD as sq', function ($j) {
                    $j->on('sq.TSLO_SLOCD', '=', 'famt.fam_slocd')
                        ->on('sq.TSLO_BRANCH', '=', 'h.TDLVORD_BRANCH');
                })
                ->selectRaw("MAX(sq.TSLO_QUOCD) AS sort_quocd");
        }

        if ($hasSort) {
            $sortMap = [
                'TDLVORD_DLVCD' => 'sort_dlvcd',
                'TDLVORD_ISSUDT' => 'sort_issudt',
                'TSLO_QUOCD' => 'sort_quocd',
                'TSLO_SLOCD' => 'sort_slocd',
                'TDLVORD_CONDGRP' => 'sort_condgrp',
                'TDLVORD_INVCD' => 'sort_invcd',
                'MCUS_CUSNM' => 'sort_cusnm',
                'MCUS_CUSCD' => 'sort_cuscd',
                // DLV_TYPE_DESC itu label; sort pakai type numeriknya
                'DLV_TYPE_DESC' => 'sort_type',
                'TDLVORD_REMARK' => 'sort_loc'
            ];

            if (isset($sortMap[$sortBy])) {
                $parentQuery->orderBy($sortMap[$sortBy], $dir);
            } else {
                $parentQuery->orderByDesc('sort_dlvcd'); // fallback
            }
        } else {
            $parentQuery->orderByDesc('sort_dlvcd');
        }

        // OPTIONAL: kalau kamu selalu filter branch/user
        // $parentQuery->where('h.TDLVORD_BRANCH', $request->user()->branch);

        // =========================
        // APPLY SEARCH (whitelist)
        // =========================
        $allowed = [
            'TDLVORD_DLVCD',
            'TSLO_QUOCD',
            'TSLO_SLOCD',
            'TDLVORD_CONDGRP',
            'TDLVORD_INVCD',
            'MCUS_CUSCD',
            'MCUS_CUSNM',
            'DLV_TYPE_DESC',
            'TDLVORDDETA_ITMCD',
            'TDLVORD_REMARK'
        ];

        if ($searchValue !== '' && in_array($searchBy, $allowed, true)) {
            switch ($searchBy) {

                case 'TDLVORD_DLVCD':
                    // prefix search pakai kolom asli agar index terpakai (SP-26-0107%),
                    // dan cocokkan juga nomor SO keluarga (009/PT/SLO/XII/2026)
                    $parentQuery->where(function ($q) use ($searchValue, $famTable) {
                        $q->where('h.TDLVORD_DLVCD', 'like', $searchValue . '%')
                            ->orWhereExists(function ($x) use ($searchValue, $famTable) {
                                $x->selectRaw('1')
                                    ->from($famTable)
                                    ->join('T_DLVORDHEAD as h2', 'h2.TDLVORD_DLVCD', '=', 'famt.fam_dlvcd')
                                    ->whereRaw('h2.TDLVORD_DLVCD = h.TDLVORD_DLVCD')
                                    ->where('famt.fam_slocd', 'like', $searchValue . '%');
                            });
                    });
                    break;

                case 'TDLVORD_CONDGRP':
                    $parentQuery->where('h.TDLVORD_CONDGRP', 'like', '%' . $searchValue . '%');
                    break;

                case 'TDLVORD_INVCD':
                    $parentQuery->where('h.TDLVORD_INVCD', 'like', '%' . $searchValue . '%');
                    break;

                case 'DLV_TYPE_DESC':
                    // map text -> type
                    $map = [
                        'sales' => 1,
                        'return po' => 3,
                        'internal service' => 4,
                        'susulan' => 2,
                    ];
                    $sv = strtolower($searchValue);

                    if (isset($map[$sv])) {
                        $parentQuery->where('h.TDLVORD_TYPE', '=', $map[$sv]);
                    } elseif (ctype_digit($searchValue)) {
                        $parentQuery->where('h.TDLVORD_TYPE', '=', (int) $searchValue);
                    } else {
                        // optional fallback: cari via CASE (kalau inputnya bukan angka/text map)
                        $parentQuery->whereRaw("(
                      CASE
                        WHEN h.TDLVORD_TYPE = 1 THEN 'Sales'
                        WHEN h.TDLVORD_TYPE = 2 THEN 'Combined'
                        WHEN h.TDLVORD_TYPE = 3 THEN 'Return PO'
                        WHEN h.TDLVORD_TYPE = 4 THEN 'Internal Service'
                        WHEN h.TDLVORD_TYPE = 5 THEN 'POS'
                        ELSE 'Other'
                      END
                    ) LIKE ?", ['%' . $searchValue . '%']);
                    }
                    break;

                case 'MCUS_CUSNM':
                    // tetap di step-1 pakai EXISTS (lebih aman daripada join)
                    $parentQuery->whereExists(function ($q) use ($searchValue) {
                        $q->selectRaw('1')
                            ->from('M_CUS as c')
                            ->whereRaw('c.MCUS_CUSCD = h.TDLVORD_CUSCD')
                            ->whereRaw('c.MCUS_BRANCH = h.TDLVORD_BRANCH')
                            ->where('c.MCUS_CUSNM', 'like', '%' . $searchValue . '%');
                    });
                    break;

                case 'MCUS_CUSCD':
                    // tetap di step-1 pakai EXISTS (lebih aman daripada join)
                    $parentQuery->whereExists(function ($q) use ($searchValue) {
                        $q->selectRaw('1')
                            ->from('M_CUS as c')
                            ->whereRaw('c.MCUS_CUSCD = h.TDLVORD_CUSCD')
                            ->whereRaw('c.MCUS_BRANCH = h.TDLVORD_BRANCH')
                            ->where('c.MCUS_CUSCD', 'like', '%' . $searchValue . '%');
                    });
                    break;

                case 'TSLO_QUOCD':
                    // filter via DETA->QUO, tetap di step-1 (EXISTS)
                    $parentQuery->whereExists(function ($q) use ($searchBy, $searchValue) {
                        $q->selectRaw('1')
                            ->from('T_DLVORDDETA as d')
                            ->join('T_SLOHEAD as s', 's.TSLO_SLOCD', '=', 'd.TDLVORDDETA_SLOCD')
                            ->whereRaw('d.TDLVORDDETA_DLVCD = h.TDLVORD_DLVCD')
                            ->where("s.$searchBy", 'like', '%' . $searchValue . '%');
                    });
                    break;
                case 'TSLO_SLOCD':
                    // filter via DETA->SLO, tetap di step-1 (EXISTS)
                    $parentQuery->whereExists(function ($q) use ($searchBy, $searchValue) {
                        $q->selectRaw('1')
                            ->from('T_DLVORDDETA as d')
                            ->join('T_SLOHEAD as s', 's.TSLO_SLOCD', '=', 'd.TDLVORDDETA_SLOCD')
                            ->whereRaw('d.TDLVORDDETA_DLVCD = h.TDLVORD_DLVCD')
                            ->where("s.$searchBy", 'like', '%' . $searchValue . '%');
                    });
                    break;
                case 'TDLVORDDETA_ITMCD':
                    // filter via DETA->ITM, tetap di step-1 (EXISTS)
                    $parentQuery->whereExists(function ($q) use ($searchBy, $searchValue) {
                        $q->selectRaw('1')
                            ->from('T_DLVORDDETA as d')
                            ->whereRaw('d.TDLVORDDETA_DLVCD = h.TDLVORD_DLVCD')
                            ->where("d.$searchBy", 'like', '%' . $searchValue . '%');
                    });
                    break;

                case 'TDLVORD_REMARK':
                    $parentQuery->where('h.TDLVORD_REMARK', 'like', '%' . $searchValue . '%');
                    break;
            }
        }

        // rcv=1: hanya tampilkan dokumen yang belum habis di-return
        // (full return disembunyikan; partial return tetap tampil untuk sisa qty-nya)
        // NB: hanya dokumen return (customer, M_SUP tidak match) yang dihitung,
        //     receive dari supplier/PO diabaikan.
        // Aggregate dihitung sekali via derived table (bukan correlated subquery per-row).
        if ((int) $request->input('rcv', 0) === 1) {
            $hParentExpr = "CASE WHEN h.TDLVORD_TYPE = 4 OR h.TDLVORD_TYPE = 5
                                THEN h.TDLVORD_DLVCD
                                ELSE SUBSTRING_INDEX(h.TDLVORD_DLVCD, '/', 1) END";

            // total qty terkirim per parent
            $delPerParent = DB::raw("(
                SELECT h2.pcode AS pcode, SUM(COALESCE(da.del_qty, 0)) AS del_qty
                FROM (
                    SELECT CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                                THEN TDLVORD_DLVCD
                                ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) END AS pcode,
                           TDLVORD_DLVCD AS dlvcd
                    FROM T_DLVORDHEAD
                ) h2
                LEFT JOIN (
                    SELECT TDLVORDDETA_DLVCD AS dlvcd, SUM(TDLVORDDETA_ITMQT) AS del_qty
                    FROM T_DLVORDDETA
                    WHERE deleted_at IS NULL
                    GROUP BY TDLVORDDETA_DLVCD
                ) da ON da.dlvcd = h2.dlvcd
                GROUP BY h2.pcode
            ) delP");

            // total qty sudah di-return per parent (hanya dokumen return/customer)
            $retPerParent = DB::raw("(
                SELECT rh.TRCV_REFFNO AS pcode, SUM(rd.quantity) AS ret_qty
                FROM T_RCV_HEAD rh
                INNER JOIN T_RCV_DETAIL rd ON rd.id_header = rh.id
                LEFT JOIN M_SUP msp ON msp.MSUP_SUPCD = rh.TRCV_SUPCD
                                   AND msp.MSUP_BRANCH = rh.TRCV_BRANCH
                WHERE msp.MSUP_SUPCD IS NULL
                  AND rh.deleted_at IS NULL
                  AND rd.deleted_at IS NULL
                GROUP BY rh.TRCV_REFFNO
            ) retP");

            $parentQuery
                ->leftJoin($delPerParent, 'delP.pcode', '=', DB::raw($hParentExpr))
                ->leftJoin($retPerParent, 'retP.pcode', '=', DB::raw($hParentExpr))
                ->havingRaw("COALESCE(MAX(retP.ret_qty), 0) < COALESCE(MAX(delP.del_qty), 0)");
        }

        // total parent (ORDER BY dibuang supaya count lebih ringan)
        $countQuery = (clone $parentQuery)->cloneWithout(['orders'])->cloneWithoutBindings(['order']);

        $total = DB::connection($conn)
            ->table(DB::raw("({$countQuery->toSql()}) AS t"))
            ->mergeBindings($countQuery)
            ->count();

        // ambil parent codes page ini
        $parents = $parentQuery
            // ->orderByDesc('sort_key')
            ->forPage($page, $perPage)
            ->pluck('parent_dlvcd')
            ->toArray();

        if (!$parents) {
            return new LengthAwarePaginator([], $total, $perPage, $page, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);
        }

        // =========================
        // STEP-2: ambil data list
        // =========================
        $rowsQ = DB::connection($conn)
            ->table('T_DLVORDHEAD as h')
            ->leftJoin($famTable, 'famt.fam_dlvcd', '=', 'h.TDLVORD_DLVCD')
            ->selectRaw("CONCAT(COALESCE(MAX(famt.fam_slocd), MAX(h.TDLVORD_DLVCD)), ' - ', MAX(c.MCUS_CUSNM)) AS LABEL")
            // baris menampilkan nomor SO (keluarga), bukan nomor DO: satu baris =
            // satu SO, perpanjangan -001/-002 masuk ke baris yang sama.
            // Satu baris = satu keluarga SO, jadi tidak ada satu nomor DO yang
            // mewakilinya. Yang ditampilkan nomor DO paling awal, dipotong ke
            // induknya (anak Split SJ /1../3 bukan nomor dokumen tersendiri).
            ->selectRaw("MIN(h.TDLVORD_DLVCD) AS TDLVORD_DLVCD")
            // kunci keluarga SO untuk baris ini (group key-nya)
            ->selectRaw("$famKey AS FAM_KEY")
            ->selectRaw("MAX(s.TSLO_QUOCD) AS TSLO_QUOCD")
            ->selectRaw("COALESCE(MAX(famt.fam_slocd), MAX(s.TSLO_SLOCD)) AS TSLO_SLOCD")
            ->selectRaw("MAX(h.TDLVORD_CONDGRP) AS TDLVORD_CONDGRP")
            // t_513357eb -- invoice terbaru keluarga, bukan MAX() teks: MAX() pada
            // kolom teks mengurut abjad ('4' > '0'), jadi invoice lama menang.
            // Urutkan (ISSUDT, DLVCD) dulu lewat CONCAT, lalu ambil bagian invoice-nya.
            // Sengaja bukan subquery korelasi: derived family table ikut ter-rebuild
            // per keluarga (17s di 491 keluarga), ini satu agregat baris tunggal.
            ->selectRaw("SUBSTRING_INDEX(MAX(CONCAT(h.TDLVORD_ISSUDT,'|',h.TDLVORD_DLVCD,'|',h.TDLVORD_INVCD)),'|',-1) AS TDLVORD_INVCD")
            ->selectRaw("MAX(c.MCUS_CUSNM) AS MCUS_CUSNM")
            ->selectRaw("MAX(c.MCUS_CUSCD) AS MCUS_CUSCD")
            ->selectRaw("MAX(c.MCUS_CUSCD) AS TDLVORD_CUSCD")
            ->selectRaw("
        CASE 
            WHEN MAX(h.TDLVORD_TYPE) = 1 THEN 'Sales'
            WHEN MAX(h.TDLVORD_TYPE) = 2 THEN 'Combined'
            WHEN MAX(h.TDLVORD_TYPE) = 3 THEN 'Return PO'
            WHEN MAX(h.TDLVORD_TYPE) = 4 THEN 'Internal Service'
            WHEN MAX(h.TDLVORD_TYPE) = 5 THEN 'POS'
            ELSE 'Other'
        END AS DLV_TYPE_DESC
    ")
            ->selectRaw("MAX(h.TDLVORD_ISSUDT) AS TDLVORD_ISSUDT")
            ->selectRaw("MAX(h.TDLVORD_TYPE) AS TDLVORD_TYPE")
            ->selectRaw("MAX(qh.TQUO_ATTN) AS TQUO_ATTN")
            ->selectRaw("MAX(qh.TQUO_SBJCT) AS TQUO_SBJCT")
            ->selectRaw("MAX(c.MCUS_TELNO) AS MCUS_TELNO")
            ->selectRaw("MAX(s.TSLO_POCD) AS TSLO_POCD")
            ->selectRaw("MAX(h.TDLVORD_REMARK) AS TDLVORD_LOC")
            ->selectRaw("MAX(h.PRINTCNT_GSH) AS PRINTCNT_GSH")
            ->selectRaw("MAX(h.PRINTCNT_INV) AS PRINTCNT_INV")
            ->selectRaw("MAX(h.PRINTCNT_RCT) AS PRINTCNT_RCT")
            ->selectRaw("MAX(h.PRINTCNT_SJ) AS PRINTCNT_SJ")
            // DETA di-join ke head-nya sendiri (bukan ke parent terpotong), supaya
            // qty & item tidak berlipat pada dokumen split.
            ->leftJoin('T_DLVORDDETA as d', 'd.TDLVORDDETA_DLVCD', '=', 'h.TDLVORD_DLVCD')
            ->leftJoin('T_SLOHEAD as s', 's.TSLO_SLOCD', '=', 'd.TDLVORDDETA_SLOCD')
            ->leftJoin('M_CUS as c', function ($join) {
                $join->on('c.MCUS_CUSCD', '=', 'h.TDLVORD_CUSCD')
                    ->on('c.MCUS_BRANCH', '=', 'h.TDLVORD_BRANCH');
            })
            ->leftJoin('T_QUOHEAD as qh', 'qh.TQUO_QUOCD', '=', 's.TSLO_QUOCD')
            ->whereNotNull(DB::raw("NULLIF(d.TDLVORDDETA_ITMCD_ACT, '')")) // pastikan ada detail aktif
            ->whereIn(DB::raw($famKey), $parents)
            ->groupByRaw($famKey);

        $orderParents = implode(',', array_map(fn($p) => "'" . addslashes($p) . "'", $parents));

        $rows = $rowsQ
            ->orderByRaw("FIELD($famKey, $orderParents)")
            ->get();

        // t_e50f23bf -- one aggregate for the whole page (never per row): every DO
        // number hanging under the base numbers just fetched, with the SO and the
        // rental period it carries. Feeds the row badge (how many periods) and the
        // print dialog (which period to print).
        $periodsByParent = [];
        $periodsQ = DB::connection($conn)
            ->table('T_DLVORDHEAD as h')
            ->leftJoin($famTable, 'famt.fam_dlvcd', '=', 'h.TDLVORD_DLVCD')
            ->join('T_DLVORDDETA as d', 'd.TDLVORDDETA_DLVCD', '=', 'h.TDLVORD_DLVCD')
            ->leftJoin('T_SLODETA as s', function ($j) {
                $j->on('s.TSLODETA_SLOCD', '=', 'd.TDLVORDDETA_SLOCD')
                    ->on('s.TSLODETA_BRANCH', '=', 'd.TDLVORDDETA_BRANCH');
            })
            ->whereIn(DB::raw($famKey), $parents)
            ->groupByRaw($famKey . ", h.TDLVORD_DLVCD")
            // periode terbaru di atas: -003, -002, -001, lalu induk
            ->orderByDesc(DB::raw('MAX(d.TDLVORDDETA_SLOCD)'))
            ->get([
                DB::raw("$famKey AS parent_dlvcd"),
                DB::raw('h.TDLVORD_DLVCD AS dlvcd'),
                DB::raw('MAX(d.TDLVORDDETA_SLOCD) AS slocd'),
                DB::raw('MAX(h.TDLVORD_INVCD) AS invcd'),
                DB::raw('MAX(h.TDLVORD_ISSUDT) AS issue_dt'),
                DB::raw('MAX(h.TDLVOR_ISSPLITSJ) AS is_split'),
                DB::raw('MIN(s.TSLODETA_PERIOD_FR) AS period_fr'),
                DB::raw('MAX(s.TSLODETA_PERIOD_TO) AS period_to'),
            ]);

        // Satu periode = satu nomor SO, bukan satu DO.
        //
        //  * Split SJ (TDLVOR_ISSPLITSJ=1): satu periode dipecah jadi beberapa DO
        //    (SP-26-1057/1, /2) yang berbagi SO + invoice yang sama. Itu SATU baris
        //    di dialog print dengan nomor dasarnya (SP-26-1057). SJ-nya tetap
        //    tercetak terpisah: printSJ dengan nomor dasar sudah meloop tiap anak.
        //    Nomor dasar memang tidak ada di T_DLVORDHEAD -- printSJ sudah
        //    menormalkannya sendiri, jadi aman dikirim.
        //  * Perpanjangan (-001/-002) punya DO sungguhan, jadi nomornya dipakai apa
        //    adanya; hanya akhiran /N yang dibuang, dan hanya bila ISSPLITSJ=1.
        //
        //  * TAPI ISSPLITSJ=1 dipakai untuk DUA hal yang berbeda: satu SJ dipecah
        //    jadi beberapa DO, DAN "ini DO perpanjangan hasil bagi". Keduanya
        //    bernilai 1, jadi flag saja tidak cukup. Yang membedakan: pada split
        //    SJ sejati nomor dasarnya TIDAK ada di T_DLVORDHEAD; pada perpanjangan
        //    nomor dasar itu DO sungguhan dengan invoice & periode sendiri
        //    (SP-26-1089 = Oktober, SP-26-1089/1 = Desember). Memangkas nomor di
        //    kasus kedua membuat yang tercetak induk, bukan baris yang dipilih.
        //    Jadi pangkas HANYA bila nomor dasarnya memang tidak ada.
        $realBases = [];
        foreach ($periodsQ as $p) {
            $b = preg_replace('#/\d+$#', '', (string) $p->dlvcd);
            if ($b !== (string) $p->dlvcd && ! isset($realBases[$b])) {
                $realBases[$b] = DB::connection($conn)
                    ->table('T_DLVORDHEAD')
                    ->where('TDLVORD_DLVCD', $b)
                    ->exists();
            }
        }

        foreach ($periodsQ as $p) {
            $key = $p->parent_dlvcd;
            $slo = (string) $p->slocd;
            if (isset($periodsByParent[$key][$slo])) {
                $periodsByParent[$key][$slo]['n_dlvcd']++;
                continue;
            }
            $split = (int) $p->is_split === 1;
            $bare  = preg_replace('#/\d+$#', '', (string) $p->dlvcd);
            $periodsByParent[$key][$slo] = [
                'dlvcd' => $p->dlvcd,
                'sj_doc' => ($split && ! ($realBases[$bare] ?? false)) ? $bare : $p->dlvcd,
                'n_dlvcd' => 1,
                'slocd' => $slo,
                'invcd' => $p->invcd,
                'issue_dt' => $p->issue_dt,
                'period_fr' => $p->period_fr,
                'period_to' => $p->period_to,
            ];
        }
        foreach ($periodsByParent as $k => $list) {
            $periodsByParent[$k] = array_values($list);
        }

        // Satu baris sekarang mewakili satu keluarga SO yang bisa berisi beberapa
        // DO. Detail (SJ, payment, SPK, aksesoris) diambil per DO lalu digabung.
        $familyDos = [];
        $dosQ = DB::connection($conn)
            ->table('T_DLVORDHEAD as h')
            ->leftJoin($famTable, 'famt.fam_dlvcd', '=', 'h.TDLVORD_DLVCD')
            ->whereIn(DB::raw($famKey), $parents)
            ->groupByRaw($famKey . ', h.TDLVORD_DLVCD')
            ->get([
                DB::raw("$famKey AS parent_dlvcd"),
                DB::raw('h.TDLVORD_DLVCD AS dlvcd'),
            ]);
        foreach ($dosQ as $x) {
            $familyDos[$x->parent_dlvcd][] = $x->dlvcd;
        }

        $keys = [];
        foreach ($rows as $r) {
            $fk = $r->FAM_KEY ?? $r->TDLVORD_DLVCD;
            foreach ($familyDos[$fk] ?? [$r->TDLVORD_DLVCD] as $dv) {
                $keys[] = [
                    'dlvcd' => $dv,
                    'slocd' => $r->TSLO_SLOCD ?? null,
                    'cond' => $r->TDLVORD_CONDGRP ?? null,
                ];
            }
        }

        $details = $this->dataDetailBulk($keys, [
            'isDlvAcc' => true,
            'isPayment' => true,
            'isCond' => true,
            'isSPK' => true,
            'isDlvSJ' => true,
            'isSlo' => true,
        ]);

        // return $details;

        $rows->transform(function ($r) use ($details, $periodsByParent, $familyDos) {
            $key = $r->FAM_KEY ?? $r->TDLVORD_DLVCD;
            $dos = $familyDos[$key] ?? [$r->TDLVORD_DLVCD];

            // t_e50f23bf -- the periods hanging under this SO family. Length 1
            // means a single period: badge hidden, print straight through.
            $r->periods = $periodsByParent[$key] ?? [];
            $r->dlvcds = $dos;

            // ambil yang pertama tidak kosong; urutan DO sudah deterministik
            $first = function (array $map) use ($dos) {
                foreach ($dos as $dv) {
                    if (!empty($map[$dv])) {
                        return $map[$dv];
                    }
                }
                return [];
            };
            $r->dlvsj = $first($details['dlvsj']);
            $r->payment = $first($details['payment']);
            $r->dlvacc = $first($details['dlvacc']);
            $r->spk = $first($details['spk']);
            $r->condition = $details['condition'][$r->TDLVORD_CONDGRP] ?? [];
            $r->sloDet = $details['sloDet'][$r->TSLO_SLOCD] ?? [];

            return $r;
        });

        if ($request->has('pagination') && !empty($request->pagination)) {
            return new LengthAwarePaginator($rows->values(), $total, $perPage, $page, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);
        } else {
            return $rows;
        }
    }

    public function getDetailDatabyDlvcd(Request $request)
    {
        $data = $this->dataDetailBulk(
            [
                [
                    'dlvcd' => $request->input('dlvcd'),
                    'slocd' => $request->input('slocd'),
                    'cond' => $request->input('cond')
                ]
            ],
            [
                'isDlvDet' => $request->input('opt.isDlvDet', false),
                'isDlvAcc' => $request->input('opt.isDlvAcc', false),
                'isPayment' => $request->input('opt.isPayment', false),
                'isCond' => $request->input('opt.isCond', false),
                'isSPK' => $request->input('opt.isSPK', false),
                'isDlvSJ' => $request->input('opt.isDlvSJ', false),
                'isSlo' => $request->input('opt.isSlo', false)
            ]
        );

        return $data;
    }

    public function dataDetailBulk(array $rows, array $opt): array
    {
        $conn = $this->dedicatedConnection;

        // Normalize keys (decode sekali)
        $dlvcds = collect($rows)->pluck('dlvcd')->filter()->unique()->values()->all();
        // Pembayaran disimpan dengan kunci DO dasar; $dlvcds berisi DO penuh.
        $baseDlvcds = array_values(array_unique(array_map(
            function ($d) {
                return explode('/', (string) $d)[0];
            },
            $dlvcds
        )));

        $slocds = collect($rows)->pluck('slocd')->filter()->unique()->values()->all();
        $condgrps = collect($rows)->pluck('cond')->filter()->unique()->values()->all();

        $out = [
            'dlvdet' => [],
            'dlvacc' => [],
            'payment' => [],
            'condition' => [],
            'spk' => [],
            'dlvsj' => [],
            'sloDet' => [],
        ];

        if (!empty($opt['isDlvDet'])) {
            $out['dlvdet'] = T_DLVORDDETA::on($this->dedicatedConnection)->select(
                'T_DLVORDDETA.id',
                'T_DLVORDDETA.TDLVORDDETA_DLVCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
                'T_DLVORDDETA.TDLVORDDETA_ITMQT',
                'T_DLVORDDETA.TDLVORDDETA_PRC',
                'M_ITM_GRP.MITM_ITMNM',
                'M_ITM_GRP.MITM_ITMNMREAL',
                'M_ITM.MITM_BRAND',
                'M_ITM.MITM_MODEL',
                'TDLVORD_REMARK'
            )->groupBy(
                    'T_DLVORDDETA.id',
                    'T_DLVORDDETA.TDLVORDDETA_DLVCD',
                    'T_DLVORDDETA.TDLVORDDETA_ITMCD',
                    'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
                    'T_DLVORDDETA.TDLVORDDETA_ITMQT',
                    'T_DLVORDDETA.TDLVORDDETA_PRC',
                    'M_ITM_GRP.MITM_ITMNM',
                    'M_ITM_GRP.MITM_ITMNMREAL',
                    'M_ITM.MITM_BRAND',
                    'M_ITM.MITM_MODEL',
                    'TDLVORD_REMARK'
                )
                ->join(
                    'T_DLVORDHEAD',
                    DB::raw(
                        "case
                    when (TDLVOR_ISSPLITSJ <> 1) OR (TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5)
                                then TDLVORD_DLVCD
                                else substr(TDLVORD_DLVCD, 1, (length(TDLVORD_DLVCD) - locate('/', reverse(TDLVORD_DLVCD))))
                        end"
                    ),
                    '=',
                    DB::raw(
                        "case
                        when (TDLVOR_ISSPLITSJ <> 1) OR (TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5)
                                then TDLVORDDETA_DLVCD
                            else substr(TDLVORDDETA_DLVCD, 1, (length(TDLVORDDETA_DLVCD) - locate('/', reverse(TDLVORDDETA_DLVCD))))
                    end"
                    )
                )
                ->leftJoin("M_ITM_GRP", function ($join) {
                    $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM')
                        ->on('TDLVORDDETA_BRANCH', '=', 'M_ITM_GRP.MITM_BRANCH');
                })
                ->leftJoin("M_ITM", function ($join) {
                    $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'MITM_ITMCD')
                        ->on('TDLVORDDETA_BRANCH', '=', 'M_ITM.MITM_BRANCH');
                })
                // ->leftJoin(DB::raw("(SELECT SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) as TDLVORD_DLVCD, TDLVORD_BRANCH FROM T_DLVORDHEAD) as TDLVORDHEAD_ALIAS"), function ($join) {
                //     $join->on('T_DLVORDDETA.TDLVORDDETA_DLVCD', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_DLVCD')
                //         ->on('T_DLVORDDETA.TDLVORDDETA_BRANCH', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_BRANCH');
                // })
                // ->whereIn(DB::raw("case
                //         when (TDLVOR_ISSPLITSJ <> 1) OR (TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5)
                //         then TDLVORDDETA_DLVCD
                //         else substr(TDLVORDDETA_DLVCD, 1, (length(TDLVORDDETA_DLVCD) - locate('/', reverse(TDLVORDDETA_DLVCD))))
                // end"), $dlvcds)
                ->whereIn('T_DLVORDDETA.TDLVORDDETA_DLVCD', $dlvcds)
                ->get();
        }

        if (!empty($opt['isDlvAcc'])) {
            $out['dlvacc'] = T_DLVACCESSORY::on($conn)
                ->whereIn('TDLVACCESSORY_DLVCD', $dlvcds)
                ->get()
                ->groupBy('TDLVACCESSORY_DLVCD')
                ->toArray();
        }

        if (!empty($opt['isPayment'])) {
            $paymentsRows = T_DLVPAYDETA::on($this->dedicatedConnection)
                ->select(
                    'branch_payment_accounts.*',
                    DB::raw('branch_payment_accounts.id as TDLVPAYDETA_IDPAY'),
                    DB::raw('SUBSTRING_INDEX(TDLVPAYDETA_DLVCD, "/", 1) as TDLVPAYDETA_DLVCD')
                )
                ->join('branch_payment_accounts', 'branch_payment_accounts.id', 'TDLVPAYDETA_IDPAY')
                ->whereIn(DB::raw('SUBSTRING_INDEX(TDLVPAYDETA_DLVCD, "/", 1)'), $baseDlvcds)
                ->get()
                ->toArray();

            $paymentsMap = [];
            foreach ($paymentsRows as $row) {
                $k = $row['TDLVPAYDETA_DLVCD'];
                $paymentsMap[$k][] = $row;
            }

            // Baris tersimpan dengan kunci DO dasar, pemanggil meminta kunci DO
            // penuh (SP-25-0083/1). Alias-kan tiap DO yang diminta ke baris dasar
            // miliknya supaya DO split tetap menemukan rekeningnya.
            foreach ($dlvcds as $dv) {
                $base = explode('/', $dv)[0];
                if (!empty($paymentsMap[$base]) && empty($paymentsMap[$dv])) {
                    $paymentsMap[$dv] = $paymentsMap[$base];
                }

                if (empty($paymentsMap[$dv])) {
                    $fallback = $this->paymentAccountsFromQuotation($dv);
                    if (!empty($fallback)) {
                        $paymentsMap[$dv] = $fallback;
                    }
                }
            }

            $out['payment'] = $paymentsMap;
        }

        if (!empty($opt['isCond']) && !empty($condgrps)) {
            $conds = M_COND_GROUP::on($conn)
                ->select('M_COND_GROUP.*', 'M_CONDITIONS.MCONDITION_DESCRIPTION')
                ->join('M_CONDITIONS', 'M_COND_GROUP.MCOND_ID', '=', 'M_CONDITIONS.id')
                ->whereIn('MCOND_GRPNM', $condgrps)
                ->get()
                ->groupBy('MCOND_GRPNM')
                ->toArray();

            $out['condition'] = $conds;
        }

        if (!empty($opt['isSPK'])) {
            $out['spk'] = C_SPK::on($conn)
                ->whereIn('CSPK_REFF_DOC', $dlvcds)
                ->where('CSPK_BRANCH', Auth::user()->branch)
                ->whereIn('CSPK_PIC_AS', C_SPK::DRIVER_VALUES)
                ->get()
                ->groupBy('CSPK_REFF_DOC')
                ->toArray();
        }

        if (!empty($opt['isSlo']) && !empty($slocds)) {
            $out['sloDet'] = T_SLODETA::on($conn)
                ->join('M_USAGE', 'M_USAGE.id', '=', 'TSLODETA_USAGE_DESCRIPTION')
                ->whereIn('TSLODETA_SLOCD', $slocds)
                ->get()
                ->groupBy('TSLODETA_SLOCD')
                ->toArray();
        }

        // dlvsj bulk bisa, tapi tergantung struktur tabelmu (kunci join). Bisa kita susun belakangan.

        if (!empty($opt['isDlvSJ']) && !empty($dlvcds)) {

            // Ambil semua SJ rows yang match parent codes (prefix match)
            $sjRows = T_DLVSJDETA::on($conn)
                ->select(
                    'T_DLVSJDETA.*',
                    // key untuk mapping balik ke parent dlvcd
                    DB::raw("SUBSTRING_INDEX(T_DLVSJDETA.TDLVSJDETA_DLVCD,'/',1) AS parent_dlvcd"),
                    // optional: kalau mau lihat “full” dlvcd aslinya
                    DB::raw("T_DLVSJDETA.TDLVSJDETA_DLVCD AS sj_dlvcd")
                )
                ->where(function ($q) use ($dlvcds) {
                    foreach ($dlvcds as $p) {
                        // cocok untuk SP-26-0107 (match SP-26-0107, SP-26-0107/1, /2 dst)
                        $q->orWhere('T_DLVSJDETA.TDLVSJDETA_DLVCD', 'like', $p . '%');
                    }
                })
                // kalau kamu punya kolom tanggal/ID untuk menentukan "yang paling baru", tambahkan orderBy di sini
                ->orderByDesc('T_DLVSJDETA.id')
                ->get();

            /**
             * Karena single kamu pakai ->first(),
             * kita ambil 1 SJ row per parent_dlvcd.
             */
            // Index by parent AND by the full SJ code: callers look the map up
            // with the DO number of the row they are rendering, and on a split
            // SJ that is SP-26-1828/1 while the parent is SP-26-1828. Keying
            // only the parent made the lookup miss, dlvsj came back empty, and
            // the list disabled the print buttons of every split DO.
            $dlvsjMap = [];
            foreach ($sjRows as $row) {
                $k = $row->parent_dlvcd;
                if (!isset($dlvsjMap[$k])) {
                    $dlvsjMap[$k] = $row; // ambil yang pertama (karena sudah orderByDesc id)
                }
                if (!isset($dlvsjMap[$row->sj_dlvcd])) {
                    $dlvsjMap[$row->sj_dlvcd] = $row;
                }
            }

            $out['dlvsj'] = $dlvsjMap;
        }


        return $out;
    }



    /**
     * Diskon quotation untuk tiap baris SO yang akan dicetak.
     *
     * Diskon hanya disimpan di T_QUODETA_DISCAMT; T_SLODETA dan T_DLVORDDETA
     * tidak punya kolom diskon, jadi angka itu harus dibaca ulang lewat
     * SO -> quotation saat mencetak. Hasilnya per unit, supaya satu SO yang
     * dipecah ke beberapa DO tetap membagi diskonnya secara adil:
     * kolam diskon dibagi qty SO, lalu dikali qty yang benar-benar dicetak.
     *
     * @return array<string,float>  "slocd|itmcd" => diskon per unit
     */
    private function discPerUnitBySoLine(array $slocds): array
    {
        $slocds = array_values(array_unique(array_filter($slocds)));
        if (empty($slocds)) {
            return [];
        }

        // Dua subquery, bukan join langsung: satu SO bisa punya beberapa baris
        // untuk item yang sama (beda periode), dan join ke T_QUODETA akan
        // menggandakan diskonnya. Agregat dulu, baru bagi.
        $in = implode(',', array_fill(0, count($slocds), '?'));
        $rows = DB::connection($this->dedicatedConnection)->select(
            "SELECT s.slocd, s.itmcd, s.so_qty, q.disc
               FROM (
                    SELECT h.TSLO_SLOCD AS slocd, d.TSLODETA_ITMCD AS itmcd,
                           SUM(d.TSLODETA_ITMQT) AS so_qty, MAX(h.TSLO_QUOCD) AS quocd
                      FROM T_SLODETA d
                      JOIN T_SLOHEAD h ON h.TSLO_SLOCD = d.TSLODETA_SLOCD
                                     AND h.TSLO_BRANCH = d.TSLODETA_BRANCH
                     WHERE h.TSLO_SLOCD IN ($in)
                     GROUP BY h.TSLO_SLOCD, d.TSLODETA_ITMCD
               ) s
               JOIN (
                    SELECT TQUODETA_QUOCD AS quocd, TQUODETA_ITMCD AS itmcd,
                           SUM(TQUODETA_DISCAMT) AS disc
                      FROM T_QUODETA
                     WHERE TQUODETA_DISCAMT > 0
                       AND deleted_at IS NULL
                     GROUP BY TQUODETA_QUOCD, TQUODETA_ITMCD
               ) q ON q.quocd = s.quocd AND q.itmcd = s.itmcd",
            $slocds
        );

        $out = [];
        foreach ($rows as $r) {
            $base = (float) $r->so_qty;
            if ($base <= 0) {
                continue;
            }
            $key = $r->slocd . '|' . $r->itmcd;
            // Beberapa baris quotation bisa menunjuk item yang sama pada satu SO:
            // jumlahkan, jangan saling menimpa.
            $out[$key] = ($out[$key] ?? 0) + ((float) $r->disc / $base);
        }

        return $out;
    }

    public function printInvoice(Request $request)
    {
        $getCompGroups = CompanyGroup::where('connection', empty($conn) ? $this->dedicatedConnection : base64_decode($conn))->first();
        $RSCG = COMPANY_BRANCH::on(empty($conn) ? $this->dedicatedConnection : base64_decode($conn))->select('name', 'address', 'phone', 'fax', 'letter_head')
            ->where('connection', empty($conn) ? $this->dedicatedConnection : base64_decode($conn))
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        if ($request->TDLVORD_TYPE == 4) {
            $Subject = T_SRV_HEAD::on($this->dedicatedConnection)
                ->select(DB::raw('CONCAT(T_SRV_DET.TSRVD_ITMCD, " - ", T_SRV_DET.TSRVD_LOC) AS TQUO_PROJECT_LOCATION'))
                ->join('T_SRV_DET', 'T_SRV_DET.TSRVH_ID', '=', 'T_SRV_HEAD.SRVH_DOCNO')
                ->where('SRVH_DOCNO', $request->TSLO_SLOCD)
                ->where('SRVH_BRANCH', Auth::user()->branch)
                ->first();
        } else {
            $Subject = T_QUOHEAD::on($this->dedicatedConnection)
                ->where('TQUO_QUOCD', $request->TSLO_QUOCD)
                ->where('TQUO_BRANCH', Auth::user()->branch)
                ->first();
        }

        $total = 0;
        $dlvDetParse = [];
        $cek = [];
        $getSLOByItem = [];


        $total = 0;

        if ($request->has('dlvdet') && count($request->dlvdet) > 0) {
            $dataDet = $request->dlvdet;
        } else {
            // Caller boleh mengirim TDLVORD_DLVCD sudah base64 atau masih polos
            // (invoiceView.vue mengirim polos). Meng-encode ulang nilai yang
            // sudah base64 membuat decode di dalam gagal, $dataDet kosong, dan
            // PDF keluar blank tanpa error.
            $rawDlv = (string) $request->TDLVORD_DLVCD;
            $decDlv = base64_decode($rawDlv, true);
            if ($decDlv !== false && $decDlv !== '' && preg_match('/^[\x20-\x7E]+$/', $decDlv)) {
                $rawDlv = $decDlv;
            }
            $rawSlo = (string) $request->TSLO_SLOCD;
            $decSlo = base64_decode($rawSlo, true);
            if ($decSlo !== false && $decSlo !== '' && preg_match('/^[\x20-\x7E]+$/', $decSlo)) {
                $rawSlo = $decSlo;
            }

            $dataDet = $this->dataDetail(
                base64_encode($rawDlv),
                base64_encode($rawSlo),
                base64_encode((string) $request->TDLVORD_CONDGRP),
                [
                    'isDlvDet' => true,
                    'isDlvAcc' => false,
                    'isPayment' => false,
                    'isCond' => false,
                    'isSPK' => false,
                    'isDlvSJ' => false,
                    'isSlo' => false
                ]
            )['dlvdet'];

            // Split SJ memecah satu SJ menjadi N head yang SEMUA berbagi satu
            // TDLVORD_INVCD, dan tiap head hanya menyimpan barisnya sendiri.
            // Satu nomor invoice = satu dokumen, jadi cetakan invoice harus
            // memuat baris semua head pemilik nomor itu — bukan satu baris per
            // anak (yang dulu jadi N lembar bernomor invoice sama).
            // Dokumen tanpa saudara: loop di bawah tidak berjalan = no-op.
            $invOf = DB::connection($this->dedicatedConnection)->table('T_DLVORDHEAD')
                ->where('TDLVORD_DLVCD', $rawDlv)
                ->where('TDLVORD_BRANCH', Auth::user()->branch)
                ->value('TDLVORD_INVCD');

            if (!empty($invOf)) {
                $siblings = DB::connection($this->dedicatedConnection)->table('T_DLVORDHEAD')
                    ->where('TDLVORD_INVCD', $invOf)
                    ->where('TDLVORD_BRANCH', Auth::user()->branch)
                    ->whereIn('TDLVORD_TYPE', [1, 2, 3])
                    ->where('TDLVORD_DLVCD', '<>', $rawDlv)
                    ->pluck('TDLVORD_DLVCD');

                foreach ($siblings as $siblingDoc) {
                    $extra = $this->dataDetail(
                        base64_encode($siblingDoc),
                        base64_encode($rawSlo),
                        base64_encode((string) $request->TDLVORD_CONDGRP),
                        ['isDlvDet' => true]
                    )['dlvdet'];

                    foreach ($extra as $extraRow) {
                        $dataDet[] = $extraRow;
                    }
                }
            }
        }

        $taxes = $this->taxesForPrintedDlv($dataDet, $request->TSLO_SLOCD);

        // return $dataDet;

        // DO perpanjangan menunjuk SO-nya sendiri (013/PT/SLO/X/2026-001),
        // sedangkan UI mengirim sloDet milik SO induk (…/2026) — harga sewa
        // periode baru beda, jadi pencocokan ITMCD+PRC di bawah tidak ketemu
        // dan seluruh baris invoice gugur (invoice kosong, Total Rp 0).
        // Pencocokan harga JANGAN dilonggarkan (itu nilai yang ditagih); yang
        // dibetulkan adalah datanya: ambil T_SLODETA untuk SO yang benar-benar
        // ditunjuk tiap baris DO, lalu gabungkan.
        $sloRows = collect((array) $request->sloDet);
        $haveSlo = $sloRows->pluck('TSLODETA_SLOCD')->filter()->unique()->values()->all();
        $needSlo = collect($dataDet)->pluck('TDLVORDDETA_SLOCD')
            ->filter()->unique()->values()
            ->diff($haveSlo)->values()->all();

        if (! empty($needSlo)) {
            $sloRows = $sloRows->merge(
                T_SLODETA::on($this->dedicatedConnection)
                    // leftJoin, bukan inner: baris dengan USAGE_DESCRIPTION NULL
                    // tetap harus ikut, kalau tidak invoice-nya bolong lagi.
                    // Alias kolom MUSAGE_* wajib ada karena blade memakainya.
                    ->leftJoin('M_USAGE', 'M_USAGE.id', '=', 'TSLODETA_USAGE_DESCRIPTION')
                    ->whereIn('TSLODETA_SLOCD', $needSlo)
                    ->where('TSLODETA_BRANCH', Auth::user()->branch)
                    ->get()
                    ->toArray()
            );
        }
        $sloDetAll = $sloRows->values()->all();

        foreach ($dataDet as $key => $value) {
            if ($value['TDLVORD_REMARK'] == 'SERVICE-INTERNAL' || $value['TDLVORD_REMARK'] == 'POS') {
                $getTotalPrice = ($value['TDLVORDDETA_ITMQT'] * $value['TDLVORDDETA_PRC']);
                $total += $getTotalPrice;
                $dlvDetParse[] = array_merge($value, ['totPRCSLO' => $getTotalPrice]);
            } else {
                if ($request->TDLVORD_TYPE == 1) {
                    // Baris DO anak/perpanjangan menyimpan PRC=0 — harga sewa ada
                    // di SO, bukan di DO. Mencocokkan ITMCD+PRC karena itu tidak
                    // pernah ketemu dan seluruh baris gugur → invoice kosong
                    // (Total Sewa Rp 0 padahal PPN jalan). Kunci yang benar:
                    // item + baris SO-nya. Kalau satu SO punya beberapa baris
                    // dengan item sama, dahulukan yang harganya sama dengan DO.
                    $getSLOByItem = array_values(array_filter($sloDetAll, function ($f) use ($value) {
                        if ($f['TSLODETA_ITMCD'] != $value['TDLVORDDETA_ITMCD']) {
                            return false;
                        }
                        $slo = $value['TDLVORDDETA_SLOCD'] ?? null;

                        return $slo === null || $slo === '' || $f['TSLODETA_SLOCD'] == $slo;
                    }));
                    if (count($getSLOByItem) > 1) {
                        $exact = array_values(array_filter($getSLOByItem, function ($f) use ($value) {
                            return $f['TSLODETA_PRC'] == $value['TDLVORDDETA_PRC'];
                        }));
                        if (count($exact)) {
                            $getSLOByItem = $exact;
                        }
                    }
                } elseif ($request->TDLVORD_TYPE == 2 || $request->TDLVORD_TYPE == 3) {
                    $getSLOByItemX = json_decode(json_encode($this->search(new Request([
                        'searchBy' => 'TDLVORD_INVCD',
                        'searchValue' => $request->TDLVORD_INVCD
                    ]))['data']), true);

                    $getSLOByItemxx = $getSLOByItemX[count($getSLOByItemX) - 1];
                    $getSLOByItem = array_values(array_filter($getSLOByItemxx['sloDet'], function ($f) use ($value) {
                        return $f['TSLODETA_ITMCD'] == $value['TDLVORDDETA_ITMCD'];
                    }));
                }

                $cek[] = $getSLOByItem;
                if (count($getSLOByItem) > 0) {
                    if ($request->TDLVORD_TYPE == 1) {
                        $getTotalPrice = ($getSLOByItem[0]['TSLODETA_PRC'] * $value['TDLVORDDETA_ITMQT']) + $getSLOByItem[0]['TSLODETA_OPRPRC'] + $getSLOByItem[0]['TSLODETA_MOBDEMOB'];
                    } else {
                        $getTotalPrice = ($value['TDLVORDDETA_ITMQT'] * $value['TDLVORDDETA_PRC']) + $getSLOByItem[0]['TSLODETA_OPRPRC'] + $getSLOByItem[0]['TSLODETA_MOBDEMOB'];
                    }

                    $total += $getTotalPrice;
                    $dlvDetParse[] = array_merge($value, ['dataSLO' => $getSLOByItem[0], 'totPRCSLO' => $getTotalPrice]);
                }
            }
        }

        // return $taxes;

        // Diskon quotation: dibaca ulang dari T_QUODETA lewat SO baris ini,
        // karena T_SLODETA / T_DLVORDDETA tidak menyimpannya.
        $discMap = $this->discPerUnitBySoLine(array_map(
            fn ($r) => $r['TDLVORDDETA_SLOCD'] ?? null,
            $dlvDetParse
        ));
        $totalDisc = 0;
        foreach ($dlvDetParse as $row) {
            $unit = $discMap[($row['TDLVORDDETA_SLOCD'] ?? '') . '|' . $row['TDLVORDDETA_ITMCD']] ?? 0;
            $totalDisc += $unit * (float) $row['TDLVORDDETA_ITMQT'];
        }
        $totalDisc = round($totalDisc, 2);
        $totalNet = round($total - $totalDisc, 2);

        $ppn = $totalNet * M_TAX::ppnRate();

        // Baris pajak menempel pada SO, sedangkan yang ditagih adalah periode DO.
        // DO perpanjangan / DO parsial menyewa sebagian dari kontrak, jadi PPN
        // tersimpan (basis SO penuh) harus diskalakan ke nilai yang benar-benar
        // ditagih — perlakuan yang sama dengan diskon di bawah. Tanpa ini invoice
        // perpanjangan mencetak PPN seluruh kontrak, bukan PPN periode itu.
        $taxBase = 0;
        foreach ($taxes as $valueTaxes) {
            $taxBase += (float) $valueTaxes['TTAXM_AMTB4TAX'];
        }
        $taxRatio = $taxBase > 0 ? $totalNet / $taxBase : 1;

        $totalTax = 0;
        foreach ($taxes as $key => $valueTaxes) {
            $taxes[$key]['TTAXM_TAXAMT'] = round((float) $valueTaxes['TTAXM_TAXAMT'] * $taxRatio, 2);
            $totalTax += $taxes[$key]['TTAXM_TAXAMT'];
        }

        $getApproval = $this->getGencode(
            base64_encode('APPROVAL_SETUP'),
            base64_encode('proforma_invoice'),
            empty($conn) ? $_COOKIE['CGID'] : base64_decode($conn)
        );

        $hasilApproval = [];
        foreach (json_decode($getApproval['MGECD_DESC'], true) as $key => $value) {
            $hasilApproval[] = [
                'name' => User::where('id', $value['username'])->first()->name,
                'remarks' => $value['remarks'],
            ];
        }

        // return $dlvDetParse;

        $pdf = Pdf::loadView(
            'pdf.invoiceDlv',
            array_merge(
                [
                    'header' => $RSCG->letter_head,
                    'subHeader' => 'SALES & RENTAL DIESEL GENSET - FORKLIF - TRAVOLAS - TRUK',
                    'addr' => $RSCG->address,
                    'telp' => $RSCG->phone,
                    'isPPN' => $getCompGroups->flg_ppn,
                    'total' => $total,
                    'totalDisc' => $totalDisc,
                    'totalNet' => $totalNet,
                    'totalAll' => $totalNet + $totalTax,
                    'taxes' => $taxes,
                    'terbilang' => $this->numberToSentence($totalNet + $totalTax),
                    'ppn' => $ppn,
                    'dlvDetNew' => $dlvDetParse,
                    'payment' => (array) $request->payment,
                    'subject' => $Subject,
                    'approvalList' => $hasilApproval,
                ],
                $request->all()
            )
        );

        $this->incrementPrintCount($request->TDLVORD_DLVCD, 'PRINTCNT_INV');

        return base64_encode($pdf->output());
    }

    /**
     * Who belongs on the Surat Jalan "Dibuat oleh" line.
     *
     * One SJ can be produced three ways, and each has a different natural creator:
     *  - Sales (type 1) and POS (type 5): the operator who generated the delivery
     *    order, which is already on the detail rows.
     *  - Internal Service (type 4): the person who submitted the transfer request.
     *    That was never stored (T_LOC_REQ had only a submitted datetime and the
     *    approver), so older documents would name the approver instead. Read it from
     *    the transfer request now that it is recorded, and fall back to the service
     *    order's creator - the PIC who owns the transaction - for documents created
     *    before the column existed.
     */
    private function resolveSjCreator($RSDetail, $RSHeader)
    {
        $detailCreator = optional($RSDetail->first())->created_by;

        if ((int) $RSHeader->TDLVORD_TYPE !== 4) {
            return $detailCreator;
        }

        $dlvcd = optional($RSDetail->first())->TDLVORDDETA_DLVCD
            ?: $RSHeader->TDLVORD_DLVCD;

        // A service SJ is keyed to its service order by the document prefix
        // (JAT/SRV/26/09/16/0233-1 -> JAT/SRV/26/09/16/0233).
        if (!empty($dlvcd)) {
            $submitter = T_LOC_REQ::on($this->dedicatedConnection)
                ->where('TLOCREQ_DOCNO', $dlvcd)
                ->whereNotNull('TLOCREQ_CREATEDBY')
                ->orderByDesc('id')
                ->value('TLOCREQ_CREATEDBY');

            if (!empty($submitter)) {
                return $submitter;
            }

            $svcHead = T_SRV_HEAD::on($this->dedicatedConnection)
                ->where('SRVH_DOCNO', explode('-', $dlvcd)[0])
                ->value('created_by');

            if (!empty($svcHead)) {
                return $svcHead;
            }
        }

        return $detailCreator;
    }

    private function incrementPrintCount($doc, $column)
    {
        if (empty($doc)) {
            return;
        }

        T_DLVORDHEAD::on($this->dedicatedConnection)
            ->whereRaw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5 THEN TDLVORD_DLVCD ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) END = ?", [$doc])
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->increment($column);
    }

    public function postDataDetail(Request $request)
    {
        $data = $this->dataDetail(
            base64_encode($request->TDLVORD_DLVCD),
            base64_encode($request->TSLO_SLOCD),
            base64_encode($request->TDLVORD_CONDGRP),
            $request->opt
        );

        return $data;
    }

    /**
     * Rekening cadangan dari quotation saat DO belum punya rekening terpilih.
     *
     * Baris pembayaran hanya lahir kalau operator memilih rekening di form
     * invoice. DO lama tidak punya baris itu, padahal quotation yang jadi
     * asalnya sudah menyimpan pilihan rekening. Dibaca lewat
     * T_DLVORDDETA_SLOCD -> T_SLOHEAD.TSLO_QUOCD -> T_QUOPAYDETA.
     */
    private function paymentAccountsFromQuotation(string $doc): array
    {
        $base = explode('/', $doc)[0];

        $slocds = T_DLVORDDETA::on($this->dedicatedConnection)
            ->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), $base)
            ->pluck('TDLVORDDETA_SLOCD')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($slocds)) {
            return [];
        }

        $quocds = T_SLOHEAD::on($this->dedicatedConnection)
            ->whereIn('TSLO_SLOCD', $slocds)
            ->pluck('TSLO_QUOCD')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($quocds)) {
            return [];
        }

        return T_QUOPAYDETA::on($this->dedicatedConnection)
            ->select(
                'branch_payment_accounts.*',
                DB::raw('branch_payment_accounts.id as TDLVPAYDETA_IDPAY')
            )
            ->join('branch_payment_accounts', 'branch_payment_accounts.id', 'TQUOPAYDETA_IDPAY')
            ->whereIn('TQUOPAYDETA_QUOCD', $quocds)
            ->whereNull('branch_payment_accounts.deleted_at')
            ->get()
            ->unique('TDLVPAYDETA_IDPAY')
            ->values()
            ->toArray();
    }

    public function dataDetail(
        $id,
        $slo = '',
        $condGroup = '',
        $opt = [
            'isDlvDet' => false,
            'isDlvAcc' => false,
            'isPayment' => false,
            'isCond' => false,
            'isSPK' => false,
            'isDlvSJ' => false,
            'isSlo' => false,
            'osRcvOnly' => false
        ]
    ) {
        $dlvdetInit = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'T_DLVORDDETA.id',
            'T_DLVORDDETA.TDLVORDDETA_DLVCD',
            'T_DLVORDDETA.TDLVORDDETA_ITMCD',
            'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
            'T_DLVORDDETA.TDLVORDDETA_ITMQT',
            'T_DLVORDDETA.TDLVORDDETA_SLOCD',
            'T_DLVORDDETA.TDLVORDDETA_PRC',
            'M_ITM_GRP.MITM_ITMNM',
            'M_ITM_GRP.MITM_ITMNMREAL',
            'M_ITM.MITM_BRAND',
            'M_ITM.MITM_MODEL',
            'TDLVORD_REMARK'
        )->groupBy(
                'T_DLVORDDETA.id',
                'T_DLVORDDETA.TDLVORDDETA_DLVCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD',
                'T_DLVORDDETA.TDLVORDDETA_ITMCD_ACT',
                'T_DLVORDDETA.TDLVORDDETA_ITMQT',
                'T_DLVORDDETA.TDLVORDDETA_SLOCD',
                'T_DLVORDDETA.TDLVORDDETA_PRC',
                'M_ITM_GRP.MITM_ITMNM',
                'M_ITM_GRP.MITM_ITMNMREAL',
                'M_ITM.MITM_BRAND',
                'M_ITM.MITM_MODEL',
                'TDLVORD_REMARK'
            )
            // Exact number match. The old CASE-based ON compared the family
            // base on BOTH sides while still reading TDLVOR_ISSPLITSJ from the
            // joined head, so a base detail row also matched the sibling split
            // head and came back twice — a 1-unit DO showed qty 3.
            ->join('T_DLVORDHEAD', 'T_DLVORDDETA.TDLVORDDETA_DLVCD', '=', 'T_DLVORDHEAD.TDLVORD_DLVCD')

            ->leftJoin("M_ITM_GRP", function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMNM')
                    ->on('TDLVORDDETA_BRANCH', '=', 'M_ITM_GRP.MITM_BRANCH');
            })
            ->leftJoin("M_ITM", function ($join) {
                $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'MITM_ITMCD')
                    ->on('TDLVORDDETA_BRANCH', '=', 'M_ITM.MITM_BRANCH');
            })
            // ->leftJoin(DB::raw("(SELECT SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1) as TDLVORD_DLVCD, TDLVORD_BRANCH FROM T_DLVORDHEAD) as TDLVORDHEAD_ALIAS"), function ($join) {
            //     $join->on('T_DLVORDDETA.TDLVORDDETA_DLVCD', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_DLVCD')
            //         ->on('T_DLVORDDETA.TDLVORDDETA_BRANCH', '=', 'TDLVORDHEAD_ALIAS.TDLVORD_BRANCH');
            // })
            // Exact document number for the print path. The old CASE normalised it to
            // the family base, so asking for SP-25-0042 also pulled /1 and /2 (one unit
            // printed as 7.00) and asking for /2 pulled nothing at all (blank print).
            // The incoming return picker is the one caller that wants the whole family,
            // so it keeps the normalisation.
            ->when(
                // A caller that names a split child (…/2) knows which piece it wants —
                // the renewal picker does, so it must stay exact. Only a bare family
                // number still asks for the whole family.
                isset($opt['osRcvOnly']) && $opt['osRcvOnly'] === true
                    && !preg_match('/\/\d+$/', (string) base64_decode($id)),
                fn ($q) => $q->where(DB::raw("case
                    when (TDLVOR_ISSPLITSJ <> 1) OR (TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5)
                    then TDLVORDDETA_DLVCD
                    else substr(TDLVORDDETA_DLVCD, 1, (length(TDLVORDDETA_DLVCD) - locate('/', reverse(TDLVORDDETA_DLVCD))))
            end"), '=', base64_decode($id)),
                fn ($q) => $q->where('TDLVORDDETA_DLVCD', base64_decode($id))
            );

        if (isset($opt['osRcvOnly']) && $opt['osRcvOnly'] === true) {
            // semua detail parent
            $allDet = $dlvdetInit->get();

            // A renewal child re-bills the parent's SO ("…/2026-001") without
            // moving stock, so its qty must not count as returnable — SP-26-1069
            // has one real unit out but showed 2. A plain split family reuses a
            // single SO number across all its children (…/1..6 all carry
            // "010/PT/SLO/I/2025-001"), so only a SO whose "-NNN" parent also
            // appears in the family is a renewal.
            // ponytail: renewal units shipped IN ADDITION to the carried ones are
            // dropped too; switch to C_ITRN per-item sums if that ever happens.
            $sloSet = $allDet->pluck('TDLVORDDETA_SLOCD')->filter()->unique()->all();
            $allDet = $allDet->reject(function ($row) use ($sloSet) {
                $slo = (string) $row->TDLVORDDETA_SLOCD;
                if (!preg_match('/-\d{3}$/', $slo)) {
                    return false;
                }
                return in_array(preg_replace('/-\d{3}$/', '', $slo), $sloSet, true);
            })->values();

            // total sudah di-return per item (hanya dokumen return/customer, abaikan soft-delete)
            // Return rows carry the DO family number, the same key the picker
            // subqueries use; a type 4/5 service DO keeps its full number.
            $rcvDoc = (string) base64_decode($id);
            $rcvKey = T_DLVORDHEAD::on($this->dedicatedConnection)
                ->where('TDLVORD_DLVCD', $rcvDoc)
                ->whereIn('TDLVORD_TYPE', [4, 5])
                ->exists() ? $rcvDoc : explode('/', $rcvDoc)[0];
            $returnedPerItem = DB::connection($this->dedicatedConnection)
                ->table('T_RCV_HEAD as rh')
                ->join('T_RCV_DETAIL as rd', 'rd.id_header', '=', 'rh.id')
                ->leftJoin('M_SUP as msp', function ($join) {
                    $join->on('msp.MSUP_SUPCD', '=', 'rh.TRCV_SUPCD')
                        ->on('msp.MSUP_BRANCH', '=', 'rh.TRCV_BRANCH');
                })
                ->where('rh.TRCV_REFFNO', $rcvKey)
                ->whereNull('msp.MSUP_SUPCD')
                ->whereNull('rh.deleted_at')
                ->whereNull('rd.deleted_at')
                ->selectRaw('rd.item_code, SUM(rd.quantity) AS ret_qty')
                ->groupBy('rd.item_code')
                ->pluck('ret_qty', 'item_code')
                ->toArray();

            // qty terkirim per item (item yang sama bisa terpecah di beberapa dokumen split)
            $groupedDet = [];
            foreach ($allDet as $row) {
                $itemCode = $row->TDLVORDDETA_ITMCD_ACT;
                if (!isset($groupedDet[$itemCode])) {
                    $groupedDet[$itemCode] = $row->toArray();
                    $groupedDet[$itemCode]['TDLVORDDETA_ITMQT'] = 0;
                }
                $groupedDet[$itemCode]['TDLVORDDETA_ITMQT'] += (float) $row->TDLVORDDETA_ITMQT;
            }

            // sisakan yang masih outstanding (terkirim - return)
            $dlvdet = [];
            foreach ($groupedDet as $itemCode => $row) {
                $remaining = (float) $row['TDLVORDDETA_ITMQT'] - (float) ($returnedPerItem[$itemCode] ?? 0);
                if ($remaining > 0) {
                    $row['TDLVORDDETA_ITMQT'] = $remaining;
                    $dlvdet[] = $row;
                }
            }
        } else {
            $dlvdet = isset($opt['isDlvDet']) && $opt['isDlvDet'] == true ? $dlvdetInit->get()->toArray() : [];
        }

        $dlvacc = isset($opt['isDlvAcc']) && $opt['isDlvAcc'] === true
            ? T_DLVACCESSORY::on($this->dedicatedConnection)->where('TDLVACCESSORY_DLVCD', base64_decode($id))->get()
            : [];
        $payment = isset($opt['isPayment']) && $opt['isPayment'] === true
            ? T_DLVPAYDETA::on($this->dedicatedConnection)
                ->select(
                    'branch_payment_accounts.*',
                    DB::raw('branch_payment_accounts.id as TDLVPAYDETA_IDPAY'),
                    DB::raw('SUBSTRING_INDEX(TDLVPAYDETA_DLVCD, "/", 1) as TDLVPAYDETA_DLVCD')
                )
                ->join('branch_payment_accounts', 'branch_payment_accounts.id', 'TDLVPAYDETA_IDPAY')
                // Baris pembayaran tersimpan dengan kunci DO dasar; dokumen
                // split dicetak dengan nomor penuh (SP-25-0083/1).
                ->where(DB::raw('SUBSTRING_INDEX(TDLVPAYDETA_DLVCD, "/", 1)'), explode('/', (string) base64_decode($id))[0])
                ->get()
            : [];

        if (isset($opt['isPayment']) && $opt['isPayment'] === true && count($payment) === 0) {
            // Tidak ada rekening terpilih di invoice: pakai rekening quotation.
            // Kalau quotation juga tidak punya, biarkan kosong.
            $payment = collect($this->paymentAccountsFromQuotation((string) base64_decode($id)));
        }

        $condition = !empty($condGroup) && isset($opt['isCond']) && $opt['isCond'] === true
            ? M_COND_GROUP::on($this->dedicatedConnection)->select(
                'M_COND_GROUP.*',
                'M_CONDITIONS.MCONDITION_DESCRIPTION'
            )->where('MCOND_GRPNM', base64_decode($condGroup))
                ->join('M_CONDITIONS', 'M_COND_GROUP.MCOND_ID', 'M_CONDITIONS.id')
                ->get()
            : [];

        $spk = isset($opt['isSPK']) && $opt['isSPK'] === true
            ? C_SPK::on($this->dedicatedConnection)
                ->where('CSPK_REFF_DOC', base64_decode($id))
                ->where('CSPK_BRANCH', Auth::user()->branch)
                ->whereIn('CSPK_PIC_AS', C_SPK::DRIVER_VALUES)
                ->get()
            : [];

        $dlvsj = isset($opt['isDlvSJ']) && $opt['isDlvSJ'] === true
            ? T_DLVSJDETA::on($this->dedicatedConnection)
                ->join(
                    'T_DLVORDHEAD',
                    DB::raw(
                        "CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                                    THEN TDLVORD_DLVCD
                                    ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                                END"
                    ),
                    DB::raw(
                        "CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                                    THEN TDLVSJDETA_DLVCD
                                    ELSE SUBSTRING_INDEX(TDLVSJDETA_DLVCD, '/', 1)
                                END"
                    )
                )
                ->where('TDLVSJDETA_DLVCD', 'like', base64_decode($id) . '%')
                ->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVSJDETA_DLVCD
                    ELSE SUBSTRING_INDEX(TDLVSJDETA_DLVCD, '/', 1)
                END"), '=', base64_decode($id))
                ->first()
            : [];

        $sloDet = !empty($slo) && isset($opt['isSlo']) && $opt['isSlo'] === true
            ? T_SLODETA::on($this->dedicatedConnection)
                ->where('TSLODETA_SLOCD', base64_decode($slo))
                ->join('M_USAGE', 'M_USAGE.id', 'TSLODETA_USAGE_DESCRIPTION')
                ->get()
            : [];

        return [
            'dlvdet' => $dlvdet,
            'dlvacc' => $dlvacc,
            'payment' => $payment,
            'condition' => $condition,
            'spk' => $spk,
            'dlvsj' => $dlvsj,
            'sloDet' => $sloDet
        ];
    }

    public function numberToSentence($nilai)
    {
        $nilai = round(abs($nilai));
        $huruf = ["", "Satu", "Dua", "Tiga", "Empat", "Lima", "Enam", "Tujuh", "Delapan", "Sembilan", "Sepuluh", "Sebelas"];
        $temp = "";

        if ($nilai < 12) {
            $temp = " " . $huruf[$nilai];
        } else if ($nilai < 20) {
            $temp = $this->numberToSentence($nilai - 10) . " Belas";
        } else if ($nilai < 100) {
            $temp = $this->numberToSentence(floor($nilai / 10)) . " Puluh" . $this->numberToSentence($nilai % 10);
        } else if ($nilai < 200) {
            $temp = " Seratus" . $this->numberToSentence($nilai - 100);
        } else if ($nilai < 1000) {
            $temp = $this->numberToSentence(floor($nilai / 100)) . " Ratus" . $this->numberToSentence($nilai % 100);
        } else if ($nilai < 2000) {
            $temp = " Seribu" . $this->numberToSentence($nilai - 1000);
        } else if ($nilai < 1000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000)) . " Ribu" . $this->numberToSentence($nilai % 1000);
        } else if ($nilai < 1000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000)) . " Juta" . $this->numberToSentence($nilai % 1000000);
        } else if ($nilai < 1000000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000000)) . " Milyar" . $this->numberToSentence($nilai % 1000000000);
        } else if ($nilai < 1000000000000000) {
            $temp = $this->numberToSentence(floor($nilai / 1000000000000)) . " Trilyun" . $this->numberToSentence($nilai % 1000000000000);
        }

        return $temp;
    }

    public function printKwitansi($doc)
    {
        $doc = base64_decode($doc);
        // No CompanyGroup row is fetched elsewhere in this method; the tax
        // policy must come from the active connection, never from the request.
        $ppnEnabled = CompanyGroup::ppnEnabled($this->dedicatedConnection);
        // Same resolution as printSJ (t_47a3fbc6): the SPA sends the detail row's
        // TDLVORD_DLVCD verbatim (…/3), but the CASE below normalises the *column* to
        // the base number, so a suffixed number can never match it. Try the number
        // exactly as given first (type 4/5 and JAT/SRV/…-1 style real numbers), then
        // fall back to the base number for a split document.
        $headerQuery = fn (string $docNo, bool $exact = false) => T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select('TDLVORD_ISSUDT', 'MCUS_CUSNM', 'MCUS_ADDR1', 'TDLVORD_REMARK', 'MCUS_TELNO', 'TDLVORD_INVCD', 'TDLVORD_LINE', 'TDLVORD_REC_NO')
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->with('condition')
            ->when(
                $exact,
                fn ($q) => $q->where('TDLVORD_DLVCD', $docNo),
                fn ($q) => $q->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVORD_DLVCD
                    ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                END"), $docNo)
            )
            ->where('TDLVORD_BRANCH', Auth::user()->branch);

        // Nomor PERSIS dulu: SP-26-0796/4 harus memakai INVCD barisnya sendiri
        // (041/XII/2026), bukan INVCD head pertama keluarga (040/IX/2026). CASE di
        // bawah menormalkan KOLOM ke nomor dasar, jadi nomor berekor tidak pernah
        // cocok di sana (t_ac1dab16).
        $RSHeader = $headerQuery($doc, true)->first();
        $docNo = $doc;

        if (!$RSHeader) {
            // Nomor dasar (atau ekor yang sudah tidak ada): selesaikan per keluarga.
            $base = preg_match('#^(.*)/\d+$#', $doc, $m) ? $m[1] : $doc;
            $family = T_DLVORDHEAD::on($this->dedicatedConnection)
                ->select('TDLVORD_DLVCD', 'TDLVORD_INVCD')
                ->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                        THEN TDLVORD_DLVCD
                        ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                    END"), $base)
                ->where('TDLVORD_BRANCH', Auth::user()->branch)
                ->orderBy('TDLVORD_DLVCD')
                ->get();

            // >1 nomor invoice dalam satu keluarga (perpanjangan / DO susulan):
            // nomor dasar ambigu, jadi tolak alih-alih diam-diam memilih head
            // pertama lalu mencetak nomor invoice yang salah.
            if ($family->pluck('TDLVORD_INVCD')->filter()->unique()->count() > 1) {
                abort(409, 'Nomor ' . $base . ' punya lebih dari satu nomor invoice — cetak dengan nomor berekor (mis. ' . $base . '/1).');
            }

            if ($family->isEmpty()) {
                abort(404, 'Kwitansi not found');
            }

            $docNo = $family->first()->TDLVORD_DLVCD;
            $RSHeader = $headerQuery($docNo, true)->first();
        }

        if (!$RSHeader) {
            abort(404, 'Kwitansi not found');
        }

        // return $RSHeader;

        $RSDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_ITMQT',
            'MITM_ITMNM',
            'MITM_STKUOM',
            'created_by',
            'TDLVORDDETA_SLOCD',
            'MITM_ITMNM',
            'MITM_MODEL',
            'MITM_BRAND',
            'TDLVORDDETA_PRC',
            'TDLVORD_REMARK'
        )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD', '=', 'MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->join(
                'T_DLVORDHEAD',
                'TDLVORD_DLVCD',
                'TDLVORDDETA_DLVCD'
            )
            ->when(
                !empty($RSHeader->TDLVORD_INVCD),
                // Satu nomor invoice = satu dokumen. Split SJ (TDLVOR_ISSPLITSJ=1)
                // memecah satu SJ menjadi N head yang SEMUA berbagi satu
                // TDLVORD_INVCD, jadi kwitansi harus menotal semua head pemilik nomor
                // itu (aturan sama dengan printInvoice). Baris /4 yang nomor
                // invoice-nya sendiri tidak lagi ikut menarik item September.
                fn ($q) => $q->whereIn('TDLVORDDETA_DLVCD', function ($sub) use ($RSHeader) {
                    $sub->from('T_DLVORDHEAD')
                        ->select('TDLVORD_DLVCD')
                        ->where('TDLVORD_INVCD', $RSHeader->TDLVORD_INVCD)
                        ->where('TDLVORD_BRANCH', Auth::user()->branch)
                        ->whereIn('TDLVORD_TYPE', [1, 2, 3]);
                }),
                // Header tanpa nomor invoice: tetap pada dokumen yang diminta.
                fn ($q) => $q->where('TDLVORDDETA_DLVCD', $docNo)
            )
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->get();

        $Company = COMPANY_BRANCH::on($this->dedicatedConnection)->select(
            'name',
            'COMPANY_BRANCHES.address',
            'COMPANY_BRANCHES.phone',
            'invoice_letter_id'
        )
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        $Branch = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();

        $Dibuat = NULL;
        $Attn = NULL;
        $Subject = NULL;

        $Usage = NULL;
        $HargaSewa = NULL;

        // return $RSDetail;
        foreach ($RSDetail as $r) {
            $Dibuat = User::where('nick_name', $r->created_by)->select('name')->first();
            $Attn = T_SLOHEAD::on($this->dedicatedConnection)->select('TSLO_ATTN', 'TSLO_QUOCD', 'TSLO_POCD', 'TSLO_ADDRESS_DESCRIPTION')
                ->where('TSLO_SLOCD', $r->TDLVORDDETA_SLOCD)
                ->where('TSLO_BRANCH', Auth::user()->branch)
                ->first();

            if (!empty($Attn)) {
                $Subject = T_QUOHEAD::on($this->dedicatedConnection)
                    ->where('TQUO_QUOCD', $Attn->TSLO_QUOCD)
                    ->where('TQUO_BRANCH', Auth::user()->branch)
                    ->first();
            }

            break;
        }

        $totalHargaSewa = 0;
        $totalDisc = 0;

        // Diskon quotation: T_SLODETA / T_DLVORDDETA tidak menyimpannya, jadi
        // dibaca ulang lewat SO -> quotation saat mencetak (sama seperti invoice).
        $discMap = $this->discPerUnitBySoLine(
            $RSDetail->pluck('TDLVORDDETA_SLOCD')->all()
        );

        $PeriodFrom = '';
        $PeriodTo = '';
        foreach ($RSDetail as $r) {
            $Usage = T_SLODETA::on($this->dedicatedConnection)->select(
                'TSLODETA_USAGE_DESCRIPTION',
                'TSLODETA_PRC',
                'TSLODETA_OPRPRC',
                'TSLODETA_MOBDEMOB',
                'TSLODETA_PERIOD_FR',
                'TSLODETA_PERIOD_TO',
                'MITM_ITMTYPE',
                'TSLODETA_ITMCD'
            )
                ->leftjoin('M_ITM_GRP', 'MITM_ITMNM', 'like', DB::raw("CONCAT('%', T_SLODETA.TSLODETA_ITMCD, '%')"))
                ->where('TSLODETA_SLOCD', $r->TDLVORDDETA_SLOCD)
                ->where('TSLODETA_ITMCD', $r->TDLVORDDETA_ITMCD)
                ->where('TSLODETA_BRANCH', Auth::user()->branch)
                // ->where('MITM_ITMTYPE', 1)
                ->first();

            // return $Usage;

            if (!empty($Usage)) {
                $HargaSewa = ($r->TDLVORDDETA_PRC * $r->TDLVORDDETA_ITMQT) + $Usage->TSLODETA_OPRPRC + $Usage->TSLODETA_MOBDEMOB;
            } else {
                $HargaSewa = 0;
                if ($r->TDLVORD_REMARK == 'SERVICE-INTERNAL' || $r->TDLVORD_REMARK == 'POS') {
                    $HargaSewa = ($r->TDLVORDDETA_PRC * $r->TDLVORDDETA_ITMQT);
                }
            }

            if ($r->TDLVORD_REMARK !== 'SERVICE-INTERNAL' && $r->TDLVORD_REMARK !== 'POS') {
                if ($Usage->MITM_ITMTYPE == 1 || $Usage->MITM_ITMTYPE == 2) {
                    $PeriodFrom = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_FR ?? null, 'd-M-Y');
                    $PeriodTo = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_TO ?? null, 'd-M-Y');
                }
            } else {
                $PeriodFrom = '-';
                $PeriodTo = '-';
            }

            $totalHargaSewa += $HargaSewa;
            $totalDisc += round(
                ($discMap[$r->TDLVORDDETA_SLOCD . '|' . $r->TDLVORDDETA_ITMCD] ?? 0)
                * (float) $r->TDLVORDDETA_ITMQT,
                2
            );
            $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');
        }

        // PPN dihitung dari nilai SETELAH diskon: itulah yang ditagihkan.
        $totalNetSewa = round($totalHargaSewa - $totalDisc, 2);

        if ($ppnEnabled) {
            $PPNAmount = $totalNetSewa * M_TAX::ppnRate();
        } else {
            $PPNAmount = 0;
        }

        if ($RSHeader->TDLVORD_REMARK == 'SERVICE-INTERNAL') {
            $subjek = 'Service Internal';
        } else {
            $subjek = !empty($Subject) ? ucwords(trim(str_replace('penawaran', '', strtolower($Subject->TQUO_SBJCT)))) . ' Periode ' . $PeriodFrom . ' s/d ' . $PeriodTo : '';
        }

        $terbilang = ucwords(rtrim($this->numberToSentence($PPNAmount + $totalNetSewa)));

        $heightBox = 115;

        $this->fpdf->AddPage("P", 'A4');
        $this->fpdf->SetFont('Arial', 'B', 10);
        $this->fpdf->SetXY(7, 5);
        $this->fpdf->Cell(0, 8, $Company->name, 0, 0, 'L');
        $this->fpdf->SetXY(150, 5);
        $this->fpdf->Cell(7, 5, $RSHeader->TDLVORD_REC_NO, 0, 0, 'L');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(7, 12);
        $this->fpdf->MultiCell(95, 4, $Company->address, 0, 'L');
        $this->fpdf->SetFont('Arial', 'B', 14);
        $this->fpdf->SetXY(7, 20);
        $this->fpdf->Cell(0, 8, 'K W I T A N S I', 0, 0, 'C');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->SetXY(7, 30);
        $this->fpdf->Cell(25, 5, 'Nomor Invoice', 0, 0, 'L');
        $this->fpdf->Cell(15, 5, ': ' . $RSHeader->TDLVORD_INVCD, 0, 0, 'L');
        // $this->fpdf->SetXY(150, 30);
        // $this->fpdf->Cell(25, 5, 'Proj. Location:', 0, 0, 'L');
        // $this->fpdf->Cell(15, 5, ': ' . $Subject->TQUO_PROJECT_LOCATION, 0, 0, 'L');
        $this->fpdf->SetXY(7, 35);
        $this->fpdf->Cell(195, $heightBox, '', 1, 0, 'L');
        $this->fpdf->SetXY(10, 40);
        $this->fpdf->Cell(50, 5, 'Sudah terima dari', 0, 0, 'L');
        $this->fpdf->Cell(50, 5, ': ' . $RSHeader->MCUS_CUSNM, 0, 0, 'L');
        $this->fpdf->Line(63, 46, 180, 46);
        $this->fpdf->SetXY(10, 50);
        $this->fpdf->Cell(50, 5, 'Alamat', 0, 0, 'L');
        $this->fpdf->Cell(2, 5, ':');
        $this->fpdf->MultiCell(138, 5, $RSHeader->MCUS_ADDR1);
        $this->fpdf->Line(63, $this->fpdf->GetY() + 2, 180, $this->fpdf->GetY() + 2);
        $Yfocus = $this->fpdf->GetY() + 5;
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, 'Terbilang', 0, 0, 'L');
        $this->fpdf->Cell(1, 5, ': ', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', 'BI', 10);
        $this->fpdf->Cell(50, 5, $terbilang . ' Rupiah', 0, 0, 'L');
        $this->fpdf->SetFont('Arial', '', 10);
        $this->fpdf->Line(63, $Yfocus + 7, 180, $Yfocus + 7);

        $Yfocus += 10;
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, 'Untuk Pembayaran', 0, 0, 'L');
        $this->fpdf->Cell(2, 5, ':');
        $this->fpdf->MultiCell(138, 5, $subjek);
        $Yfocus = $this->fpdf->GetY() + 5;
        $this->fpdf->Line(63, $Yfocus - 3, 180, $Yfocus - 3);

        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
        $this->fpdf->Cell(40, 5, $totalDisc > 0 ? ' Total Bruto' : ' Total', 0, 0, 'L');
        $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
        $this->fpdf->Cell(40, 5, number_format($totalHargaSewa), 0, 0, 'R');
        $Yfocus += 5;
        if ($totalDisc > 0) {
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, ' Diskon', 0, 0, 'L');
            $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, '- ' . number_format($totalDisc), 0, 0, 'R');
            $Yfocus += 5;
            $this->fpdf->SetXY(10, $Yfocus);
            $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, ' Total', 0, 0, 'L');
            $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
            $this->fpdf->Cell(40, 5, number_format($totalNetSewa), 0, 0, 'R');
            $Yfocus += 5;
        }
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
        if ($ppnEnabled) {
            $this->fpdf->Cell(40, 5, ' ' . M_TAX::ppnLabel(), 0, 0, 'L');
        } else {
            $this->fpdf->Cell(40, 5, ' PPN 0%', 0, 0, 'L');
        }
        $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
        $this->fpdf->Cell(40, 5, number_format($PPNAmount), 0, 0, 'R');
        $this->fpdf->Line(62, $Yfocus + 5, 100, $Yfocus + 5);
        $this->fpdf->Line(110, $Yfocus + 5, 150, $Yfocus + 5);
        $Yfocus += 6;
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, '', 0, 0, 'L');
        $this->fpdf->Cell(40, 5, ' Total Yang Dibayar', 0, 0, 'L');
        $this->fpdf->Cell(10, 5, ' : Rp. ', 0, 0, 'L');
        $this->fpdf->Cell(40, 5, number_format($PPNAmount + $totalNetSewa), 0, 0, 'R');
        $Yfocus += 6;
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, 'Lokasi', 0, 0, 'L');
        $this->fpdf->Cell(2, 5, ':');
        $this->fpdf->MultiCell(138, 5, (!empty($Subject) ? $Subject->TQUO_PROJECT_LOCATION : '-'));
        $this->fpdf->Line(63, $this->fpdf->GetY() + 2, 180, $this->fpdf->GetY() + 2);
        $Yfocus = $this->fpdf->GetY() + 5;
        // $Yfocus += 5;
        $this->fpdf->SetXY(110, $Yfocus);
        $this->fpdf->Cell(50, 5, $Branch->MBRANCH_NM . ', ' . $DOIssuDate, 0, 0, 'L');
        $Yfocus = $this->fpdf->GetY() + 10;
        $this->fpdf->SetXY(10, $Yfocus);
        $this->fpdf->Cell(50, 5, 'Jumlah', 0, 0, 'L');
        $this->fpdf->Cell(50, 5, ': Rp. ' . number_format($PPNAmount + $totalNetSewa), 0, 0, 'L');
        $Yfocus = 142;

        // logger($Yfocus);
        $this->fpdf->SetXY(120, $Yfocus);
        $this->fpdf->Cell(50, 5, 'Syapril, S.T', 0, 0, 'L');
        // $Yfocus += 9;
        $this->fpdf->SetXY(6, 150);
        $this->fpdf->SetFont('Arial', '', 8);
        $this->fpdf->Cell(50, 5, 'Note: Pembayaran dengan Giro/Cheque/Transfer dianggap sah apabila dan sudah masuk ke rekening kami', 0, 0, 'L');

        $pdfFile = $this->fpdf->Output("", "S");

        $this->incrementPrintCount($doc, 'PRINTCNT_RCT');

        return base64_encode($pdfFile);
        // $this->fpdf->Output('delivery documents ' . $doc . '.pdf', 'I');
        // exit;
    }

    public function printSJ($doc, $type = 'out')
    {
        $doc = base64_decode($doc);

        $docs = $this->resolveSjDocs($doc);
        if (empty($docs)) {
            abort(404, 'Surat Jalan not found');
        }

        // One PDF, one block of pages per document. A base number that has no head row
        // of its own (a genuine split SJ family) prints each child as its OWN Surat
        // Jalan: a printed SJ for one DO must show one DO, never the whole family.
        foreach ($docs as $curDoc) {
            $this->renderSjDocument($curDoc, $type);
        }

        $pdfFile = $this->fpdf->Output("", "S");

        $this->incrementPrintCount($doc, 'PRINTCNT_SJ');

        return base64_encode($pdfFile);
    }

    /**
     * Which document numbers a print request covers.
     *
     * The number is matched EXACTLY. It used to be normalised to the family base on
     * both sides of the detail join, which made a family of N heads join to all of
     * its details (N x N rows, one header block per head, qty multiplied) and made a
     * child number print nothing at all (blank SJ). Only when the requested number
     * has no head row of its own do we expand to the children that do — each printed
     * as a separate document.
     */
    private function resolveSjDocs(string $doc): array
    {
        $base = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', $doc)
            ->where('TDLVORD_BRANCH', Auth::user()->branch);

        if ($base->exists()) {
            return [$doc];
        }

        return T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where('TDLVORD_DLVCD', 'like', $doc . '/%')
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->orderBy('TDLVORD_DLVCD')
            ->pluck('TDLVORD_DLVCD')
            ->all();
    }

    /** Render one document (header + its own details) onto the current PDF. */
    private function renderSjDocument(string $doc, string $type = 'out')
    {
        $getCompGroups = CompanyGroup::where('connection', $this->dedicatedConnection)->first();
        $headerQuery = fn (string $docNo) => T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                'TDLVORD_ISSUDT',
                'MCUS_CUSNM',
                'MCUS_ADDR1',
                'TDLVORD_REMARK',
                'MCUS_TELNO',
                'TDLVORD_INVCD',
                'TDLVORD_TYPE',
                'TDLVORD_CUSCD',
                'TDLVORD_LINE',
                'TQUO_PROJECT_LOCATION',
                DB::raw('MIN(TSLODETA_PERIOD_FR) AS TSLODETA_PERIOD_FR'),
                DB::raw('MAX(TSLODETA_PERIOD_TO) AS TSLODETA_PERIOD_TO'),
                'TSLODETA_PRC',
                'TSLODETA_ITMQT',
                'TDLVSJDETA_TYPE',
                'TDLVSJDETA_STARTDT',
                'TDLVSJDETA_ENDDT',
                'TDLVORD_CONDGRP',
                'TDLVORD_DLVCD',
                'TDLVOR_ISSPLITSJ',
                'TQUO_QUOCD',
                'TRCV_ISSUDT'
            )
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            // A receipt may be recorded against the family base number rather than the
            // child it belongs to (112 such rows in jatpt), so accept both. Anything
            // else would silently drop the receipt date from a child's SJ.
            ->leftJoin(DB::raw('(SELECT * FROM T_RCV_HEAD WHERE deleted_at is NULL) T_RCV_HEAD'), function ($join) use ($docNo) {
                $join->where('TRCV_REFFNO', '=', DB::raw('TDLVORD_DLVCD'));
                if (str_contains($docNo, '/')) {
                    $join->orWhere('TRCV_REFFNO', '=', substr($docNo, 0, strrpos($docNo, '/')));
                }
            })
            // Exactly this document's own rows. Normalising either side to the family
            // base turned a family of N heads into N x N rows (every head printed every
            // sibling's items, qty multiplied) and made a child number match nothing.
            ->leftJoin(
                'T_DLVORDDETA',
                function ($join) {
                    $join->on('TDLVORDDETA_DLVCD', '=', 'TDLVORD_DLVCD')
                        ->on('TDLVORDDETA_BRANCH', '=', 'TDLVORD_BRANCH');
                }
            )
            ->leftJoin('T_SLOHEAD', 'TDLVORDDETA_SLOCD', 'TSLO_SLOCD')
            ->leftJoin('T_SLODETA', 'TSLO_SLOCD', 'TSLODETA_SLOCD')
            ->leftJoin('T_QUOHEAD', 'TSLO_QUOCD', 'TQUO_QUOCD')
            ->leftJoin('T_DLVSJDETA', 'TDLVSJDETA_DLVCD', 'TDLVORD_DLVCD')
            ->where('TDLVORD_DLVCD', $docNo)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->with([
                'condition' => function ($f) {
                    $f->leftjoin('M_CONDITIONS', 'MCOND_ID', 'M_CONDITIONS.id');
                },
                'spk' => function ($f) {
                    $f->whereIn('CSPK_PIC_AS', array_merge(C_SPK::DRIVER_VALUES, C_SPK::OPERATOR_VALUES));
                },
                'dlvsj'
            ])
            ->groupBy(
                'TDLVORD_DLVCD',
                'TDLVORD_ISSUDT',
                'MCUS_CUSNM',
                'MCUS_ADDR1',
                'TDLVORD_REMARK',
                'MCUS_TELNO',
                'TDLVORD_INVCD',
                'TDLVORD_TYPE',
                'TDLVORD_CUSCD',
                'TDLVORD_LINE',
                'TQUO_PROJECT_LOCATION',
                'TSLODETA_PRC',
                'TSLODETA_ITMQT',
                'TDLVSJDETA_TYPE',
                'TDLVSJDETA_STARTDT',
                'TDLVSJDETA_ENDDT',
                'TDLVORD_CONDGRP',
                'TDLVOR_ISSPLITSJ',
                'TQUO_QUOCD',
                'TRCV_ISSUDT'
            );

        $RSHeader = $headerQuery($doc)->first();
        $docNo = $doc;

        if (!$RSHeader) {
            abort(404, 'Surat Jalan not found');
        }

        // Return PO (type 3): TDLVORD_CUSCD holds a supplier code, so the M_CUS
        // join misses and "Kepada" prints blank. Show the supplier instead.
        if ((int) $RSHeader->TDLVORD_TYPE === 3) {
            $sup = M_SUP::on($this->dedicatedConnection)
                ->where('MSUP_SUPCD', $RSHeader->TDLVORD_CUSCD)
                ->where('MSUP_BRANCH', Auth::user()->branch)
                ->first();
            if ($sup) {
                $RSHeader->MCUS_CUSNM = $sup->MSUP_SUPNM;
                $RSHeader->MCUS_ADDR1 = $sup->MSUP_ADDR1;
                $RSHeader->MCUS_TELNO = $sup->MSUP_TELNO;
            }
        }

        // Surat Jalan Ambil is dated by the goods-receipt row. A missing TRCV_ISSUDT
        // used to print "Palembang, -", silently shipping an undated document, so
        // refuse to print instead of degrading. 409 (not 422): the shared axios
        // interceptor assumes a 422 body carries an `errors` object and would throw
        // on this plain {message}, which would hide the reason from the operator.
        if ($type === 'inc' && empty($RSHeader->TRCV_ISSUDT)) {
            abort(409, 'Tanggal penerimaan belum ada — dokumen penerimaan (receipt) harus dibuat dan diisi tanggalnya dulu sebelum Surat Jalan Ambil bisa dicetak.');
        }

        // return $RSHeader;

        $RSDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_DLVCD',
            'TDLVORDDETA_ITMCD_ACT',
            'TDLVORDDETA_ITMQT',
            'MITM_ITMNM',
            'MITM_STKUOM',
            'T_DLVORDDETA.created_by',
            'TDLVORDDETA_SLOCD',
            'MITM_ITMNM',
            'MITM_MODEL',
            'MITM_BRAND',
            'MITM_ITMCAT',
            'TDLVORD_REMARK',
            'TDLVORD_TYPE',
            DB::raw('MIN(TSLODETA_PERIOD_FR) AS TSLODETA_PERIOD_FR'),
            DB::raw('MAX(TSLODETA_PERIOD_TO) AS TSLODETA_PERIOD_TO')
        )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'MITM_ITMCD')->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->join(
                'T_DLVORDHEAD',
                'TDLVORD_DLVCD',
                'TDLVORDDETA_DLVCD'
            )
            ->where('TDLVORDDETA_DLVCD', $docNo)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->leftjoin('T_SLODETA', function ($j) {
                $j->on('TDLVORDDETA_SLOCD', 'TSLODETA_SLOCD');
                $j->on('TDLVORDDETA_ITMCD', 'TSLODETA_ITMCD');
            })
            ->groupBy(
                'TDLVORDDETA_ITMCD',
                'TDLVORDDETA_DLVCD',
                'TDLVORDDETA_ITMCD_ACT',
                'TDLVORDDETA_ITMQT',
                'MITM_ITMNM',
                'MITM_STKUOM',
                'T_DLVORDDETA.created_by',
                'TDLVORDDETA_SLOCD',
                'MITM_ITMNM',
                'MITM_MODEL',
                'MITM_BRAND',
                'MITM_ITMCAT',
                'TDLVORD_REMARK',
                'TDLVORD_TYPE',
            )
            ->get();

        $Company = COMPANY_BRANCH::on($this->dedicatedConnection)->select(
            'name',
            'COMPANY_BRANCHES.address',
            'COMPANY_BRANCHES.phone',
            'invoice_letter_id'
        )
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        $Branch = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();

        $Dibuat = NULL;
        $Attn = NULL;
        $Subject = NULL;

        $Usage = NULL;
        $HargaSewa = NULL;

        foreach ($RSDetail as $r) {
            // "Dibuat oleh" is per DOCUMENT, not per detail row: every row of one SJ
            // shares the same creator, so resolving it inside this loop just repeated
            // the same lookup (and would let the last row win if they ever differed).
            $creatorNick = $this->resolveSjCreator($RSDetail, $RSHeader);
            $Dibuat = $creatorNick
                ? User::where('nick_name', $creatorNick)->select('name')->first()
                : null;
            if ($RSHeader->TDLVORD_TYPE == 4) {
                $splitDoc = explode('-', $r->TDLVORDDETA_DLVCD);
                $Subject = T_SRV_HEAD::on($this->dedicatedConnection)
                    ->select(DB::raw('CONCAT(TSRVD_ITMCD, " - ", TSRVD_LOC) AS TQUO_PROJECT_LOCATION'))
                    ->join('T_SRV_DET', 'TSRVH_ID', '=', 'T_SRV_HEAD.id')
                    ->where('SRVH_DOCNO', $splitDoc[0])
                    ->where('SRVH_BRANCH', Auth::user()->branch)
                    ->first();
            } else {
                $Attn = T_SLOHEAD::on($this->dedicatedConnection)->select('TSLO_ATTN', 'TSLO_QUOCD', 'TSLO_POCD', 'TSLO_ADDRESS_DESCRIPTION')
                    ->where('TSLO_SLOCD', $r->TDLVORDDETA_SLOCD)
                    ->where('TSLO_BRANCH', Auth::user()->branch)
                    ->first();

                if (!empty($Attn)) {
                    $Subject = T_QUOHEAD::on($this->dedicatedConnection)
                        ->where('TQUO_QUOCD', $Attn->TSLO_QUOCD)
                        ->where('TQUO_BRANCH', Auth::user()->branch)
                        ->first();
                }
            }

            break;
        }

        $totalHargaSewa = 0;
        $totalQty = 0;
        $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');
        foreach ($RSDetail as $r) {
            $Usage = T_SLODETA::on($this->dedicatedConnection)->select(
                'TSLODETA_USAGE_DESCRIPTION',
                'TSLODETA_PRC',
                'TSLODETA_OPRPRC',
                'TSLODETA_MOBDEMOB',
            )
                ->where('TSLODETA_SLOCD', $r->TDLVORDDETA_SLOCD)
                ->where('TSLODETA_ITMCD', $r->TDLVORDDETA_ITMCD)
                ->where('TSLODETA_BRANCH', Auth::user()->branch)
                ->groupBy(
                    'TSLODETA_USAGE_DESCRIPTION',
                    'TSLODETA_PRC',
                    'TSLODETA_OPRPRC',
                    'TSLODETA_MOBDEMOB'
                )
                ->first();

            // return $r;
            if ($r->TDLVORD_TYPE < 3) {
                $HargaSewa = ($Usage->TSLODETA_PRC * $r->TDLVORDDETA_ITMQT) + $Usage->TSLODETA_OPRPRC + $Usage->TSLODETA_MOBDEMOB;
                $PeriodFrom = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_FR ?? null, 'd-M-Y');
                $PeriodTo = \App\Support\Formatter::date($Usage->TSLODETA_PERIOD_TO ?? null, 'd-M-Y');
            } else {
                $HargaSewa = ($r->TDLVORDDETA_PRC * $r->TDLVORDDETA_ITMQT);
            }
            $totalHargaSewa += $HargaSewa;

            $totalQty += $r->TDLVORDDETA_ITMQT;
        }
        if (CompanyGroup::ppnEnabled($this->dedicatedConnection)) {
            $PPNAmount = $totalHargaSewa * M_TAX::ppnRate();
        } else {
            $PPNAmount = 0;
        }

        Log::info('subject', [
            'subject' => T_SRV_HEAD::on($this->dedicatedConnection)
                ->select(DB::raw('CONCAT(TSRVD_ITMCD, " - ", TSRVD_LOC) AS TQUO_PROJECT_LOCATION'))
                ->leftjoin('T_SRV_DET', 'TSRVH_ID', '=', 'T_SRV_HEAD.id')
                ->where('SRVH_DOCNO', $doc)
                ->where('SRVH_BRANCH', Auth::user()->branch)
                ->first(),
            'remark' => $RSHeader->TDLVORD_REMARK,
            'doc' => $doc,
            'branch' => Auth::user()->branch,
            'connection' => $this->dedicatedConnection
        ]);

        $subjek = ucwords(trim(str_replace('penawaran', '', strtolower(empty($Subject) || $RSHeader->TDLVORD_REMARK == 'SERVICE-INTERNAL' ? 'Internal Service' : $Subject->TQUO_SBJCT))));
        $terbilang = ucwords(rtrim($this->numberToSentence($PPNAmount + $totalHargaSewa)));

        $perulangan = 1;
        $getDO = $doc;
        if (!empty($RSHeader->TDLVORD_TYPE) && $RSHeader->TDLVOR_ISSPLITSJ == 1) {
            $perulangan = count($RSDetail);
        }

        for ($i = 0; $i < $perulangan; $i++) {
            if (!empty($RSHeader->TDLVORD_TYPE) && $RSHeader->TDLVOR_ISSPLITSJ == 1) {
                $getDO = $RSDetail[$i]->TDLVORDDETA_DLVCD;
            }

            $listDetail = $RSDetail;

            // Jika split SJ
            if ($RSHeader->TDLVOR_ISSPLITSJ == 1) {
                $listDetail = [$RSDetail[$i]];
            }

            // distribusi baris & halaman: footer/sign hanya di halaman terakhir,
            // jadi halaman non-terakhir muat lebih banyak baris.
            $itemsFlat = collect($listDetail)->values();
            $itemCount = $itemsFlat->count();

            // tinggi tiap baris: service (type 4) & forklift cuma 1 baris keterangan (10mm),
            // selain itu ada 3 baris (kategori/HM/Solar) sehingga naik 20mm per item.
            $rowStep = ($RSHeader->TDLVORD_TYPE != 4 && !str_contains($RSHeader->TDLVSJDETA_TYPE, 'forklift')) ? 20 : 10;

            // kapasitas halaman: non-last pakai penuh (tanpa footer), last cuma sisa di atas footer (y 45-85)
            $rowsPerPage = max(1, (int) floor((140 - 45) / $rowStep));
            $lastRows = max(1, (int) floor((85 - 45) / $rowStep));

            // hitung total halaman. Halaman non-terakhir diisi penuh ($rowsPerPage) dan
            // sisakan minimal 1 baris untuk halaman terakhir (yang dibatasi $lastRows utk footer).
            $totalPages = 0;
            $cursor = 0;
            while ($cursor < $itemCount) {
                $totalPages++;
                $remain = $itemCount - $cursor;
                $cursor += ($remain <= $lastRows) ? $remain : min($rowsPerPage, $remain - 1);
            }

            $pageCursor = 0;
            $pageNo = 0;

            while ($pageCursor < $itemCount) {
                $pageNo++;
                $remainNow = $itemCount - $pageCursor;
                $isLastPage = $remainNow <= $lastRows;
                $take = $isLastPage ? $remainNow : min($rowsPerPage, $remainNow - 1);

                $this->fpdf->AddPage("L", 'A5');
                $this->fpdf->SetAutoPageBreak(true, 0);
                $this->fpdf->SetFont('Arial', 'B', 12);
                $this->fpdf->SetXY(3, 5);
                $this->fpdf->Cell(45, 5, $this->sanitizeText($Company->name), 0, 0, 'L');
                $this->fpdf->SetFont('Arial', '', 10);
                $this->fpdf->SetXY(3, 10);
                $this->writeWrappedText(3, 10, 70, 4, $Company->address . ' Telp.' . $Company->phone);

                $this->fpdf->SetFont('Arial', '', 8);
                $rightY = $this->writeWrappedText(150, 5, 55, 4, $Branch->MBRANCH_NM . ', ' . ($type === 'inc' ? \App\Support\Formatter::date($RSHeader->TRCV_ISSUDT ?? null, 'd-M-Y') : $DOIssuDate));
                $rightY = $this->writeWrappedText(150, $rightY + 1, 55, 4, 'Kepada ' . $RSHeader->MCUS_CUSNM);
                $this->fpdf->SetFont('Arial', '', 5);
                $rightY = $this->writeWrappedText(150, $rightY + 1, 55, 4, $RSHeader->MCUS_ADDR1);
                $this->fpdf->SetFont('Arial', '', 8);
                $rightY = $this->writeWrappedText(150, $rightY + 1, 55, 4, $RSHeader->MCUS_REFF_MKT);
                $this->writeWrappedText(150, $rightY + 1, 55, 4, $RSHeader->MCUS_TELNO);

                $this->fpdf->SetFont('Arial', 'U', 10);
                $this->fpdf->SetXY(90, 15);
                $this->fpdf->Cell(29, 5, 'SURAT JALAN', 0, 0, 'C');
                $this->fpdf->SetFont('Arial', '', 10);
                $this->fpdf->SetXY(90, 20);
                $this->fpdf->Cell(29, 5, 'NO : ' . $this->sanitizeText($getDO), 0, 0, 'C');

                $this->fpdf->SetFont('Arial', '', 9);
                $this->fpdf->SetXY(3, 30);
                // Plate comes from the driver row when present (the spk closure now also
                // loads operator rows, so [0] is no longer guaranteed to be the driver).
                $plateRow = $RSHeader->spk->first(fn($s) => C_SPK::isDriver($s->CSPK_PIC_AS)) ?? $RSHeader->spk->first();
                $plate = trim((string) optional($plateRow)->CSPK_VEHICLE_REGNUM);
                $this->fpdf->Cell(29, 5, 'Dengan kendaraan No. Pol: ' . ($plate !== '' ? $plate . ', kami ' . ($type == 'out' ? 'kirimkan' : 'ambil') . ' barang-barang di bawah ini :' : ''), 0, 0, 'L');
                if ($plate === '') {
                    $this->fpdf->SetXY(70, 30);
                    $this->fpdf->Cell(29, 5, ', kami ' . ($type == 'out' ? 'kirimkan' : 'ambil') . ' barang-barang di bawah ini :', 0, 0, 'L');
                }
                $this->fpdf->SetXY(150, 30);
                // $this->fpdf->Cell(25, 5, date('d M Y H:i:s'), 0, 0, 'L');
                $this->fpdf->Line(3, 35, 205, 35);
                $this->fpdf->Line(3, 36, 205, 36);
                $this->fpdf->Line(3, 42, 205, 42);
                $this->fpdf->Line(3, 43, 205, 43);

                // Grid vertikal kolom (x sama dengan SetXY header/body).
                // Halaman terakhir berhenti di garis bawah tabel (90); halaman lanjutan
                // berhenti di baris terakhir yang mungkin terisi, lalu ditutup garis horizontal.
                $gridBottom = $isLastPage ? 90 : 45 + $rowsPerPage * $rowStep;
                foreach ([3, 15, 45, 100, 120, 145, 170, 205] as $gridX) {
                    $this->fpdf->Line($gridX, 43, $gridX, $gridBottom);
                }
                if (!$isLastPage) {
                    $this->fpdf->Line(3, $gridBottom, 205, $gridBottom);
                }

                // Isi Header
                $this->fpdf->SetXY(3, 36.5);
                $this->fpdf->Cell(29, 5, 'No', 0, 0, 'L');
                $this->fpdf->SetXY(15, 36.5);
                $this->fpdf->Cell(29, 5, 'Part Number', 0, 0, 'L');
                $this->fpdf->SetXY(45, 36.5);
                $this->fpdf->Cell(29, 5, 'Nama Barang', 0, 0, 'L');
                $this->fpdf->SetXY(100, 36.5);
                $this->fpdf->Cell(29, 5, 'Qty', 0, 0, 'L');
                if ($RSHeader->TDLVORD_TYPE != 4) {
                    $this->fpdf->SetXY(120, 36.5);
                    $this->fpdf->Cell(29, 5, 'Tanggal Awal', 0, 0, 'L');
                    $this->fpdf->SetXY(145, 36.5);
                    $this->fpdf->Cell(29, 5, 'Tanggal Akhir', 0, 0, 'L');
                }
                $this->fpdf->SetXY(170, 36.5);
                $this->fpdf->Cell(29, 5, 'Keterangan', 0, 0, 'L');

                # body
                $nomor = $pageCursor + 1;
                $Y = 45;

                foreach ($itemsFlat->slice($pageCursor, $take) as $r) {
                    $qtyNya = $r->TDLVORDDETA_ITMQT;

                    $rowHeight = 6;
                    $this->fpdf->SetXY(3, $Y);
                    $this->fpdf->MultiCell(10, $rowHeight, $nomor++, 0, 'L');
                    $this->fpdf->SetXY(15, $Y);
                    $this->fpdf->MultiCell(25, $rowHeight, $this->sanitizeText($r->TDLVORDDETA_ITMCD_ACT), 0, 'L');
                    $this->fpdf->SetXY(45, $Y);
                    $this->fpdf->MultiCell(50, $rowHeight, $this->sanitizeText($r->MITM_ITMNM), 0, 'L');
                    $this->fpdf->SetXY(100, $Y);
                    $this->fpdf->MultiCell(18, $rowHeight, $this->sanitizeText("{$qtyNya} {$r->MITM_STKUOM}"), 0, 'L');
                    $this->fpdf->SetXY(120, $Y);
                    $this->fpdf->MultiCell(22, $rowHeight, \App\Support\Formatter::date($RSDetail[$i]->TSLODETA_PERIOD_FR ?? null), 0, 'L');
                    $this->fpdf->SetXY(145, $Y);
                    $this->fpdf->MultiCell(22, $rowHeight, \App\Support\Formatter::date($RSDetail[$i]->TSLODETA_PERIOD_TO ?? null), 0, 'L');
                    if ($RSHeader->TDLVORD_TYPE != 4) {
                        if (str_contains($RSHeader->TDLVSJDETA_TYPE, 'forklift')) {
                            $this->fpdf->SetXY(170, $Y);
                            $this->fpdf->MultiCell(35, $rowHeight, 'Jam Keluar :' . \App\Support\Formatter::date($RSHeader->TDLVSJDETA_STARTDT ?? null, 'H:i'), 0, 'L');
                            $this->fpdf->SetXY(170, $Y + 5);
                            $this->fpdf->MultiCell(35, $rowHeight, 'Jam Masuk :' . \App\Support\Formatter::date($RSHeader->TDLVSJDETA_ENDDT ?? null, 'H:i'), 0, 'L');
                        } else {
                            $this->fpdf->SetXY(170, $Y);
                            $this->fpdf->MultiCell(35, $rowHeight, $this->sanitizeText($r->MITM_ITMCAT), 0, 'L');
                            $Y += 5;
                            $this->fpdf->SetXY(170, $Y);
                            $this->fpdf->MultiCell(35, $rowHeight, 'HM :', 0, 'L');
                            $Y += 5;
                            $this->fpdf->SetXY(170, $Y);
                            $this->fpdf->MultiCell(35, $rowHeight, 'Solar :', 0, 'L');
                        }
                    }

                    if ($RSHeader->TDLVSJDETA_TYPE == 'forklift') {
                        $Y += 10;
                    } else {
                        $Y += 10;
                    }
                }

                $pageCursor += $take;

                if ($isLastPage) {
                    # baris bawah
                    $this->fpdf->Line(3, 90, 205, 90);
                    $this->fpdf->Line(3, 91, 205, 91);
                    $this->fpdf->Line(3, 97, 205, 97);
                    $this->fpdf->Line(3, 98, 205, 98);

                    $this->fpdf->SetXY(3, 91.5);
                    // $this->fpdf->Cell(29, 5, 'Ket:' . $RSHeader->TDLVORD_REMARK, 0, 0, 'L');
                    $locationValue = $RSHeader->TDLVORD_TYPE == 4 && !empty($Subject->TQUO_PROJECT_LOCATION)
                        ? $Subject->TQUO_PROJECT_LOCATION
                        : $RSHeader->TQUO_PROJECT_LOCATION;
                    $this->writeWrappedText(3, 91.5, 160, 3, 'Lokasi : ' . $locationValue);
                    $this->fpdf->SetXY(170, 91.5);
                    $this->fpdf->Cell(29, 5, date('d M Y H:i:s'), 0, 0, 'L');
                    $this->fpdf->SetFont('Arial', 'B', 10);
                    // $this->fpdf->SetXY(3, 100);
                    // $this->fpdf->Cell(29, 5, "Terbilang : {$this->numberToSentence($RSHeader->TSLODETA_ITMQT * $RSHeader->TSLODETA_PRC)}", 0, 0, 'L');

                    $this->fpdf->SetFont('Arial', '', 7);

                    if (count($RSHeader->condition) > 0) {
                        $startCond = 98.5;
                        foreach ($RSHeader->condition as $keyCond => $valueCond) {
                            if (!isset($startCond) || !is_numeric($startCond)) {
                                $startCond = 98;
                            }
                            $this->fpdf->SetXY(1, $startCond);
                            $cond = $this->sanitizeText($valueCond->MCONDITION_DESCRIPTION);

                            $desc = wordwrap('- ' . $cond, 210, "\n", false);
                            $this->fpdf->MultiCell(210, 3, $desc, 0, 'L');
                            $startCond = $this->fpdf->GetY();
                        }
                    } else {
                        $startCond = 100;
                        $this->fpdf->SetXY(3, $startCond);
                        $this->fpdf->Cell(29, 5, '- Jam Kerja (08:00-16:00), di luar jam kerja ditambah biaya lembur 50%', 0, 0, 'L');
                        $startCond += 3;
                        $this->fpdf->SetXY(3, $startCond);
                        $this->fpdf->Cell(29, 5, '- Bila terjadi sesuatu kecelakaan/kerusakan barang di waktu kerja, semuanya ditanggung oleh penyewa', 0, 0, 'L');
                        $startCond += 3;
                    }

                    $getApproval = $this->getGencode(
                        base64_encode('APPROVAL_SETUP'),
                        base64_encode('sj'),
                        empty($conn) ? $_COOKIE['CGID'] : base64_decode($conn)
                    );

                    $getApprovalForklift = $this->getGencode(
                        base64_encode('APPROVAL_SETUP'),
                        base64_encode('sj_forklift'),
                        empty($conn) ? $_COOKIE['CGID'] : base64_decode($conn)
                    );

                    // return $getApproval;

                    $hasilApproval = [];
                    foreach (json_decode($getApproval['MGECD_DESC'], true) as $key => $value) {
                        $hasilApproval[] = [
                            'name' => $value['isOwnApproval']
                                ? $Dibuat->name : (
                                    $value['isSupplierOrCustApproval']
                                    ? $RSHeader->MCUS_CUSNM
                                    : (isset($value['isOtherApproval']) && $value['isOtherApproval'] ? $value['username'] : '')
                                ),
                            'remarks' => $value['remarks'],
                        ];
                    }

                    $hasilApprovalForklift = [];
                    foreach (json_decode($getApprovalForklift['MGECD_DESC'], true) as $key => $value) {
                        $hasilApprovalForklift[] = [
                            'name' => $value['isOwnApproval']
                                ? $Dibuat->name : (
                                    $value['isSupplierOrCustApproval']
                                    ? $RSHeader->MCUS_CUSNM
                                    : (isset($value['isOtherApproval']) && $value['isOtherApproval'] ? $value['username'] : '')
                                ),
                            'remarks' => $value['remarks'],
                        ];
                    }

                    $this->fpdf->SetFont('Arial', '', 9);
                    $this->fpdf->SetXY(15, $startCond + 3);

                    $getDriverSPK = $RSHeader->spk->whereIn('CSPK_PIC_AS', C_SPK::DRIVER_VALUES)->first();
                    $getDriverProfile = !empty($getDriverSPK->CSPK_PIC_NAME) ? HRMEmployee::where('employee_id', $getDriverSPK->CSPK_PIC_NAME)->first() : '';
                    $getDriverProfile = !empty($getDriverProfile) ? $getDriverProfile->toArray() : ['full_name' => ''];

                    $spkCollection = collect($RSHeader->spk);
                    $getOperator = optional($spkCollection->first(fn($s) => C_SPK::isOperator($s->CSPK_PIC_AS)))->CSPK_PIC_NAME ?? '-';
                    $getDriver = optional($spkCollection->first(fn($s) => C_SPK::isDriver($s->CSPK_PIC_AS)))->CSPK_PIC_NAME ?? '-';

                    $getEmployeeName = function ($employeeId, $keys_ob) {
                        if (empty($employeeId)) {
                            return [$keys_ob => ''];
                        }
                        $employee = HRMEmployee::where('employee_id', $employeeId)->first();
                        return $employee ? [$keys_ob => $employee->full_name] : [$keys_ob => ''];
                    };

                    $getOperator = $getEmployeeName($getOperator, 'full_name');
                    $getDriver = $getEmployeeName($getDriver, 'full_name');

                    if (str_contains($RSHeader->TDLVSJDETA_TYPE, 'forklift')) {
                        $startCountF = 52;
                        foreach ($hasilApprovalForklift as $key => $valueRemarksForklift) {
                            $this->fpdf->Cell($startCountF, 5, 'Penerima', 0, 0, 'L');
                        }
                        $this->fpdf->SetXY(13, 135);
                        foreach ($hasilApprovalForklift as $key => $valueRemarksForklift) {
                            if (!empty($valueRemarksForklift['name'])) {
                                $this->fpdf->Cell($startCount, 5, '(' . $valueRemarksForklift['name'] . ')', 0, 0, 'L');
                            } else {
                                $this->fpdf->Cell($startCountF, 5, '(                   )', 0, 0, 'L');
                            }
                        }
                    } else {
                        $startCount = 40;
                        foreach ($hasilApproval as $key => $valueRemarks) {
                            $this->fpdf->Cell($startCount, 5, $valueRemarks['remarks'], 0, 0, 'L');
                        }
                        $this->fpdf->SetXY(13, 135);
                        foreach ($hasilApproval as $key => $valueRemarks) {
                            if (!empty($valueRemarks['name'])) {
                                $this->fpdf->Cell($startCount, 5, '(' . $valueRemarks['name'] . ')', 0, 0, 'L');
                            } else {
                                $this->fpdf->Cell($startCount, 5, '(                   )', 0, 0, 'L');
                            }
                        }
                    }

                    $this->fpdf->SetXY(5, 140);
                    $this->fpdf->Cell(45, 5, 'Putih : Penyewa', 0, 0, 'L');
                    $this->fpdf->Cell(45, 5, 'Merah : Supir / Operator', 0, 0, 'L');
                    $this->fpdf->Cell(45, 5, 'Kuning : Penyewa', 0, 0, 'L');
                    $this->fpdf->Cell(40, 5, 'Hijau : Lap. Harian', 0, 0, 'L');
                    $this->fpdf->Cell(45, 5, 'Biru : Arsip', 0, 0, 'L');
                }

                // penomoran halaman "Halaman x/n"
                $this->fpdf->SetFont('Arial', '', 6);
                $this->fpdf->SetXY(180, 143);
                $this->fpdf->Cell(25, 4, 'Halaman ' . $pageNo . ' / ' . $totalPages, 0, 0, 'R');
            } // while page

        } // for perulangan
    }

    public function printGensetHarian($doc)
    {
        $doc = base64_decode($doc);
        // Split SJ: the SPA sends the row's DLVCD verbatim (…/1) while both queries
        // below normalise the COLUMN to the base number, so a suffixed number matched
        // zero rows, the AddPage loop never ran, and FPDF closed with one empty page.
        // A split owns its own detail rows: match the number verbatim when it does,
        // otherwise fall back to the base document it was split from.
        $docBase = preg_match('#^(.*)/\d+$#', $doc, $m) ? $m[1] : $doc;
        $isSplit = $docBase !== $doc && T_DLVORDDETA::on($this->dedicatedConnection)
            ->where('TDLVORDDETA_DLVCD', $doc)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            ->exists();
        if (!$isSplit) {
            $doc = $docBase;
        }
        $headMatch = $isSplit ? 'TDLVORD_DLVCD' : "SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)";
        $detMatch = $isSplit ? 'TDLVORDDETA_DLVCD' : "SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)";
        $currentDBName = DB::connection()->getDatabaseName();
        $RSHeader = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                'TDLVORD_ISSUDT',
                'MCUS_CUSNM',
                'MCUS_ADDR1',
                'TDLVORD_REMARK',
                'MCUS_TELNO',
                'TDLVORD_INVCD',
                'TDLVORD_LINE',
                'TQUO_PROJECT_LOCATION',
                'TSLODETA_PERIOD_FR',
                'TSLODETA_PERIOD_TO',
                'TSLODETA_PRC',
                'TSLODETA_ITMQT',
                'TDLVSJDETA_TYPE',
                'TDLVSJDETA_STARTDT',
                'TDLVSJDETA_ENDDT',
                'TDLVORD_CONDGRP',
                DB::raw("TDLVORD_DLVCD"),
                'TDLVOR_ISSPLITSJ'
            )
            ->leftJoin('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin('T_DLVORDDETA', DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"))
            ->leftJoin('T_SLOHEAD', 'TDLVORDDETA_SLOCD', 'TSLO_SLOCD')
            ->leftJoin('T_SLODETA', 'TSLO_SLOCD', 'TSLODETA_SLOCD')
            ->leftJoin('T_QUOHEAD', 'TSLO_QUOCD', 'TQUO_QUOCD')
            ->leftJoin('T_DLVSJDETA', DB::raw("SUBSTRING_INDEX(TDLVSJDETA_DLVCD, '/', 1)"), DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"))
            ->where(DB::raw($headMatch), $doc)
            ->where('TDLVORD_BRANCH', Auth::user()->branch)
            ->with([
                'condition' => function ($f) {
                    $f->leftjoin('M_CONDITIONS', 'MCOND_ID', 'M_CONDITIONS.id');
                },
                'spk' => function ($f) {
                    $f->whereIn('CSPK_PIC_AS', array_merge(C_SPK::DRIVER_VALUES, C_SPK::OPERATOR_VALUES));
                },
                'dlvsj'
            ])
            ->groupBy(
                'TDLVORD_DLVCD',
                DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"),
                'TDLVORD_ISSUDT',
                'MCUS_CUSNM',
                'MCUS_ADDR1',
                'TDLVORD_REMARK',
                'MCUS_TELNO',
                'TDLVORD_INVCD',
                'TDLVORD_LINE',
                'TQUO_PROJECT_LOCATION',
                'TSLODETA_PERIOD_FR',
                'TSLODETA_PERIOD_TO',
                'TSLODETA_PRC',
                'TSLODETA_ITMQT',
                'TDLVSJDETA_TYPE',
                'TDLVSJDETA_STARTDT',
                'TDLVSJDETA_ENDDT',
                'TDLVORD_CONDGRP',
                'TDLVOR_ISSPLITSJ'
            )
            ->first();

        $RSDetail = T_DLVORDDETA::on($this->dedicatedConnection)->select(
            'TDLVORDDETA_ITMCD',
            'TDLVORDDETA_DLVCD',
            'TDLVORDDETA_ITMCD_ACT',
            'TDLVORDDETA_ITMQT',
            'MITM_ITMNM',
            'MITM_STKUOM',
            'T_DLVORDDETA.created_by',
            'TDLVORDDETA_SLOCD',
            'MITM_ITMNM',
            'MITM_MODEL',
            'MITM_BRAND',
            'MITM_ITMCAT',
            'name',
            DB::raw('MIN(TSLODETA_PERIOD_FR) AS TSLODETA_PERIOD_FR'),
            DB::raw('MAX(TSLODETA_PERIOD_TO) AS TSLODETA_PERIOD_TO'),
        )
            ->leftJoin('M_ITM', function ($join) {
                $join->on('TDLVORDDETA_ITMCD_ACT', '=', 'MITM_ITMCD')
                    ->on('TDLVORDDETA_BRANCH', '=', 'MITM_BRANCH');
            })
            ->leftJoin('T_SLODETA', function ($join) {
                $join->on('TSLODETA_SLOCD', '=', 'TDLVORDDETA_SLOCD')
                    ->on('TDLVORDDETA_ITMCD', '=', 'TSLODETA_ITMCD');
            })
            ->join(DB::raw("`{$currentDBName}`.users"), 'nick_name', 'T_SLODETA.created_by')
            ->where(DB::raw($detMatch), $doc)
            ->where('TDLVORDDETA_BRANCH', Auth::user()->branch)
            // ->where('MITM_ITMCAT', 'GENSET')
            ->groupBy(
                'TDLVORDDETA_ITMCD',
                'TDLVORDDETA_DLVCD',
                'TDLVORDDETA_ITMCD_ACT',
                'TDLVORDDETA_ITMQT',
                'MITM_ITMNM',
                'MITM_STKUOM',
                'T_DLVORDDETA.created_by',
                'TDLVORDDETA_SLOCD',
                'MITM_ITMNM',
                'MITM_MODEL',
                'MITM_BRAND',
                'MITM_ITMCAT',
                'name',
            )
            ->get();

        $Company = COMPANY_BRANCH::on($this->dedicatedConnection)->select(
            'name',
            'COMPANY_BRANCHES.address',
            'COMPANY_BRANCHES.phone',
            'invoice_letter_id'
        )
            ->where('connection', $this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->first();

        $Branch = M_BRANCH::select('MBRANCH_NM')->where('MBRANCH_CD', Auth::user()->branch)->first();
        $DOIssuDate = \App\Support\Formatter::date($RSHeader->TDLVORD_ISSUDT ?? null, 'd-M-Y');

        // return $RSHeader;
        foreach ($RSDetail as $key => $valueDet) {
            $this->fpdf->AddPage("L", 'A5');
            $pageWidth = $this->fpdf->GetPageWidth() - 10;

            $this->fpdf->SetAutoPageBreak(true, 0);
            $this->fpdf->SetFont('Arial', 'B', 12);
            $this->fpdf->Cell($pageWidth, 5, 'FORM OPERASI GENSET HARIAN', 0, 1, 'C');
            $this->fpdf->SetFont('Arial', 'B', 10);
            $this->fpdf->Cell($pageWidth, 5, "No. SJ : {$doc}", 0, 1, 'C');

            $spkCollection = collect($RSHeader->spk);

            $getOperator = optional($spkCollection->first(fn($s) => C_SPK::isOperator($s->CSPK_PIC_AS)))->CSPK_PIC_NAME ?? '-';
            $getDriver = optional($spkCollection->first(fn($s) => C_SPK::isDriver($s->CSPK_PIC_AS)))->CSPK_PIC_NAME ?? '-';
            $getKordinator = optional($spkCollection->firstWhere('CSPK_PIC_AS', 'KOORDINATOR'))->CSPK_PIC_NAME ?? '-';

            $getEmployeeName = function ($employeeId) {
                if (empty($employeeId)) {
                    return '';
                }
                $employee = HRMEmployee::where('employee_id', $employeeId)->first();
                return $employee ? $employee->full_name : '';
            };

            $getOperator = $getEmployeeName($getOperator);
            $getDriver = $getEmployeeName($getDriver);
            $getKordinator = $getEmployeeName($getKordinator);

            $listHeader = [
                [
                    'left_label' => 'Nama Penyewa',
                    'left_value' => $RSHeader->MCUS_CUSNM,
                    'right_label' => 'Period Sewa',
                    'right_value' => \App\Support\Formatter::date($valueDet->TSLODETA_PERIOD_FR ?? null) . " - " . \App\Support\Formatter::date($valueDet->TSLODETA_PERIOD_TO ?? null)
                ],
                [
                    'left_label' => 'No Telp.',
                    'left_value' => $RSHeader->MCUS_TELNO,
                    'right_label' => 'Nama Operator',
                    'right_value' => $getOperator
                ],
                [
                    'left_label' => 'Genset',
                    'left_value' => $valueDet->MITM_ITMNM . ' (' . $valueDet->TDLVORDDETA_ITMCD_ACT . ')',
                    'right_label' => 'Sales',
                    'right_value' => $valueDet->name
                ],
                [
                    'left_label' => 'Lokasi',
                    // 'left_value' => $RSHeader->MCUS_ADDR1,
                    'left_value' => $RSHeader->TDLVORD_REMARK,
                    'right_label' => 'Supir',
                    'right_value' => $getDriver
                ],
                [
                    'left_label' => '',
                    'left_value' => '',
                    'right_label' => 'Koor. Lap',
                    'right_value' => $getKordinator
                ],
            ];

            $Y = 25;
            foreach ($listHeader as $keyListHead => $valueListHead) {
                $this->fpdf->SetXY(3, $Y);
                $this->fpdf->SetFont('Arial', '', 9);
                $this->fpdf->Cell(10, 5, $valueListHead['left_label'], 0, 1, 'L');
                $this->fpdf->SetXY(30, $Y);
                $this->fpdf->Cell(10, 5, !empty($valueListHead['left_label']) ? ":" : "", 0, 1, 'L');
                $this->fpdf->SetXY(35, $Y);
                $this->fpdf->MultiCell(70, 5, $valueListHead['left_value'], 0, 'L');

                $this->fpdf->SetXY(120, $Y);
                $this->fpdf->Cell(10, 5, $valueListHead['right_label'], 0, 1, 'L');
                $this->fpdf->SetXY(145, $Y);
                $this->fpdf->Cell(10, 5, ":", 0, 1, 'L');
                $this->fpdf->SetXY(150, $Y);
                $this->fpdf->MultiCell(70, 5, $valueListHead['right_value'], 0, 'L');

                $Y += 5;
            }

            $Y += 5;
            $this->fpdf->SetXY(3, $Y);
            $this->fpdf->SetFont('Arial', '', 9);

            $listHeader = [
                'Tanggal',
                'Hour Awal',
                'Hour Akhir',
                'HM Pemakaian',
                'AMP',
                'Solar Awal',
                'Solar Akhir',
                'Keterangan',
            ];

            $W_Awal = 3;
            $tinggiTable = 110;
            foreach ($listHeader as $keylistHeader => $valuelistHeader) {
                $this->fpdf->SetXY($W_Awal, $Y);
                $this->fpdf->Cell(25, 5, $valuelistHeader, 1, 1, 'C');

                // Tinggi Table 120
                $this->fpdf->Line($W_Awal, $Y, $W_Awal, $tinggiTable);
                $this->fpdf->Line($W_Awal, $tinggiTable, $W_Awal + 25, $tinggiTable);

                $W_Awal += 25;
            }

            // Line kolom terakhir
            $this->fpdf->Line($W_Awal, $Y, $W_Awal, $tinggiTable);

            $Y = $tinggiTable + 5;

            $listTTD = [
                [
                    'mark' => 'Marketing',
                    'markVal' => '(                   )',
                ],
                [
                    'mark' => 'Sopir',
                    'markVal' => '(' . (!empty($getDriver) ? $getDriver : '                   ') . ')',
                ],
                [
                    'mark' => 'Operator',
                    'markVal' => '(' . (!empty($getOperator) ? $getOperator : '                   ') . ')',
                ],
                [
                    'mark' => 'Adm. Stok',
                    'markVal' => '(                   )',
                ],
                [
                    'mark' => 'Penyewa',
                    'markVal' => '(' . $RSHeader->MCUS_CUSNM . ')',
                ],
            ];

            $startXTTD = 10;
            $panjangTTD = 37;
            foreach ($listTTD as $keylistTTD => $valuelistTTD) {
                $this->fpdf->SetXY($startXTTD, $Y);
                $this->fpdf->Cell($panjangTTD, 5, $valuelistTTD['mark'], 0, 1, 'C');


                $this->fpdf->SetXY($startXTTD, $Y + 20);
                $this->fpdf->Cell($panjangTTD, 5, $valuelistTTD['markVal'], 0, 1, 'C');
                // $this->fpdf->SetXY($startXTTD * $keylistTTD + 1, $Y + 25);
                // $this->fpdf->Cell(40, 2, '(                   )', 0, 0, 'L');
                $startXTTD += $panjangTTD;
            }


            $this->fpdf->SetXY(5, 140);
            $this->fpdf->Cell(45, 5, 'Putih : Marketing', 0, 0, 'R');
            $this->fpdf->Cell(45, 5, 'Merah : Operator', 0, 0, 'R');
            $this->fpdf->Cell(45, 5, 'Kuning : Adm. Sparepart', 0, 0, 'R');
            $this->fpdf->Cell(40, 5, 'Hijau : Penyewa', 0, 0, 'R');
        }

        $pdfFile = $this->fpdf->Output("", "S");

        $this->incrementPrintCount($doc, 'PRINTCNT_GSH');

        return base64_encode($pdfFile);
    }

    public function cekKwitansiNo()
    {
        $cek = T_DLVORDHEAD::on($this->dedicatedConnection)->where(DB::raw('YEAR(created_at)'), date('Y'))
            ->orderBy(DB::raw('MAX(created_at)'), 'desc')
            ->first();

        return $cek;
    }

    function searchAPIForInvoice(Request $request)
    {
        $RS = T_SLOHEAD::on($this->dedicatedConnection)->select([
            // "TSLO_SLOCD",
            "TSLO_QUOCD",
            "TSLO_CUSCD",
            "MCUS_CUSNM",
            "TSLO_ISSUDT",
            'TQUO_ATTN'
        ])
            ->join('M_CUS', function ($join) {
                $join->on('TSLO_CUSCD', '=', 'MCUS_CUSCD')->on('TSLO_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin('T_QUOHEAD', 'TQUO_QUOCD', 'TSLO_QUOCD')
            ->groupBy(
                // "TSLO_SLOCD",
                "TSLO_QUOCD",
                "TSLO_CUSCD",
                "MCUS_CUSNM",
                "TSLO_ISSUDT",
                'TQUO_ATTN'
            );

        if (!empty($request->searchBy) && !empty($request->searchValue)) {
            $RS->where($request->searchBy, 'like', '%' . $request->searchValue . '%');
        }

        $hasil = [];
        foreach ($RS->get()->toArray() as $key => $value) {
            $salesOrd = T_SLOHEAD::on($this->dedicatedConnection)->where('TSLO_QUOCD', '=', $value['TSLO_QUOCD'])
                ->get()
                ->toArray();

            $hasilSO = [];
            foreach ($salesOrd as $key => $valueSO) {
                $APISLO = $this->searchAPIBySLO($valueSO['TSLO_SLOCD']);
                foreach ($APISLO as $keyDetSO => $valueDetSO) {
                    $hasilSO[] = $valueDetSO;
                }
            }

            if (count($hasilSO) > 0) {
                $hasil[] = array_merge($value, [
                    'dlv' => $hasilSO
                ]);
            }
        }

        return ['data' => $hasil];
        // return ['data' => $RS->get()->toArray()];
    }

    function searchAPIBySLO($sloCD)
    {
        $data = T_DLVORDHEAD::on($this->dedicatedConnection)
            ->select(
                DB::raw("CONCAT(TDLVORD_DLVCD, ' (', MCUS_CUSNM, ' - ', TQUO_ATTN, ')') AS LABEL"),
                'TDLVORD_INVCD',
                'TDLVORD_DLVCD',
                'TDLVORD_ISSUDT',
                'TDLVORD_INVCD',
                'TDLVORD_REC_NO',
                'TDLVORDDETA_SLOCD',
                'TDLVORD_CUSCD',
                'MCUS_CUSNM',
                'MCUS_TELNO',
                'MCUS_PIC_TELNO',
                'MCUS_ADDR1',
                'TSLO_QUOCD',
                'TSLO_POCD',
                'TQUO_SBJCT',
                'TQUO_ATTN'
            )
            ->with([
                'dlvdet' => function ($f) {
                    $f->on($this->dedicatedConnection)->join('M_ITM', 'TDLVORDDETA_ITMCD_ACT', 'MITM_ITMCD');
                },
                'dlvacc',
                'dlvsj',
                'payment' => function ($f) {
                    $f->select('*', DB::raw('branch_payment_accounts.id as TDLVPAYDETA_IDPAY'));
                },
                'condition' => function ($f) {
                    $f->leftjoin('M_CONDITIONS', 'MCOND_ID', 'M_CONDITIONS.id');
                }
            ])
            ->join('T_DLVORDDETA', 'TDLVORD_DLVCD', 'TDLVORDDETA_DLVCD')
            ->join('M_CUS', function ($join) {
                $join->on('TDLVORD_CUSCD', '=', 'MCUS_CUSCD')->on('TDLVORD_BRANCH', '=', 'MCUS_BRANCH');
            })
            ->leftJoin('T_SLOHEAD', 'TSLO_SLOCD', 'TDLVORDDETA_SLOCD')
            ->leftJoin('T_QUOHEAD', 'TQUO_QUOCD', 'TSLO_QUOCD')
            ->where(DB::raw('RTRIM(TDLVORDDETA_ITMCD_ACT)'), '<>', '')
            ->groupBy(
                'TDLVORD_INVCD',
                'TDLVORD_DLVCD',
                'TDLVORD_ISSUDT',
                'TDLVORD_INVCD',
                'TDLVORD_REC_NO',
                'TDLVORD_CUSCD',
                'TDLVORDDETA_SLOCD',
                'MCUS_CUSNM',
                'MCUS_TELNO',
                'MCUS_PIC_TELNO',
                'MCUS_ADDR1',
                'TSLO_QUOCD',
                'TSLO_POCD',
                'TQUO_SBJCT',
                'TQUO_ATTN'
            );

        $data->where('TDLVORDDETA_SLOCD', '=', $sloCD);

        $hasil = [];
        foreach ($data->get()->toArray() as $key => $value) {
            $hasil[] = array_merge(
                $value,
                [
                    'sloDet' => T_SLODETA::on($this->dedicatedConnection)
                        ->where('TSLODETA_SLOCD', $value['TDLVORDDETA_SLOCD'])
                        ->join('M_USAGE', 'M_USAGE.id', 'TSLODETA_USAGE_DESCRIPTION')
                        ->get()
                ]
            );
        }

        return $hasil;
    }

    /**
     * Family members for the "which SO do you want to cancel?" dialog.
     * Read-only; the delete endpoint re-checks every rule server-side.
     */
    function cancelDocs($id)
    {
        $family = $this->deliveryFamilyDocs(base64_decode($id));

        if ($family->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Header not found'], 404);
        }

        $rows = [];
        foreach ($family as $h) {
            // NULL and '' both mean "not confirmed": nothing to cancel there.
            $confirmed = trim((string) $h->TDLVORD_REC_NO) !== '';

            $rows[] = [
                'TDLVORD_DLVCD' => $h->TDLVORD_DLVCD,
                'TDLVORD_ISSUDT' => $h->TDLVORD_ISSUDT,
                'TDLVORD_INVCD' => $h->TDLVORD_INVCD,
                'TDLVORD_REC_NO' => $h->TDLVORD_REC_NO,
                'can_cancel' => $confirmed,
                'reason' => $confirmed
                    ? 'Dikonfirmasi (kwitansi ' . $h->TDLVORD_REC_NO . ')'
                    : 'Belum dikonfirmasi — tidak ada yang bisa dibatalkan',
            ];
        }

        return ['data' => $rows];
    }

    /**
     * One entry per document of the family the given number belongs to.
     * A child resolves through its base, matching the rest of the module.
     */
    private function deliveryFamilyDocs($docNo)
    {
        $base = explode('/', $docNo)[0];

        return T_DLVORDHEAD::on($this->dedicatedConnection)
            ->where(DB::raw("CASE WHEN TDLVORD_TYPE = 4 OR TDLVORD_TYPE = 5
                    THEN TDLVORD_DLVCD
                    ELSE SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)
                END"), $base)
            ->orderBy('TDLVORD_DLVCD')
            ->get();
    }

    /**
     * Cancel a confirmation, not a document: REC_NO and the serial numbers are
     * cleared so the document returns to Outgoing Confirmation.
     *
     * Without `docs` the whole family is cancelled (historic behaviour).
     * With `docs` only the picked documents are touched, and every pick is
     * re-checked server-side — a document that is not confirmed has nothing
     * to cancel, and a number outside the family is refused.
     */
    function cancelInvoice(Request $request, $doc)
    {
        $docNo = base64_decode($doc);
        $family = $this->deliveryFamilyDocs($docNo);

        if ($family->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Header not found'], 404);
        }

        $byDoc = $family->keyBy('TDLVORD_DLVCD');
        $names = $family->pluck('TDLVORD_DLVCD')->all();

        $picked = array_values(array_filter((array) $request->input('docs', []), function ($d) {
            return is_string($d) && trim($d) !== '';
        }));

        $scoped = $picked !== [];

        if ($scoped) {
            $foreign = array_values(array_diff($picked, $names));
            if ($foreign) {
                return response()->json([
                    'status' => false,
                    'message' => implode(', ', $foreign) . ' bukan bagian dari keluarga dokumen ini.',
                ], 422);
            }

            $unconfirmed = [];
            foreach ($picked as $d) {
                if (trim((string) $byDoc[$d]->TDLVORD_REC_NO) === '') {
                    $unconfirmed[] = $d;
                }
            }
            if ($unconfirmed) {
                return response()->json([
                    'status' => false,
                    'message' => implode(', ', $unconfirmed) . ' belum dikonfirmasi, tidak ada yang bisa dibatalkan.',
                ], 422);
            }

            $targets = $picked;
        } else {
            $targets = $names;
        }

        $conn = $this->dedicatedConnection;

        foreach ($targets as $target) {
            $RSHeader = $byDoc[$target];

            if (in_array($RSHeader->TDLVORD_TYPE, ['1', '2', '3'])) {
                // Whole-family cancel keeps the base-number scope it always had;
                // a picked cancel touches only that document.
                $headQ = T_DLVORDHEAD::on($conn);
                $detQ = T_DLVORDDETA::on($conn);

                if ($scoped) {
                    $headQ->where('TDLVORD_DLVCD', $target);
                    $detQ->where('TDLVORDDETA_DLVCD', $target);
                } else {
                    $headQ->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), $docNo);
                    $detQ->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), $docNo);
                }

                $headQ->update(['TDLVORD_REC_NO' => '']);
                $detQ->update(['TDLVORDDETA_ITMCD_ACT' => '']);

                if ($RSHeader->TDLVORD_TYPE == 3) {
                    $itrnQ = C_ITRN::on($conn);
                    $delDetQ = T_DLVORDDETA::on($conn);
                    $delHeadQ = T_DLVORDHEAD::on($conn);

                    if ($scoped) {
                        $itrnQ->where('CITRN_DOCNO', $target);
                        $delDetQ->where('TDLVORDDETA_DLVCD', $target);
                        $delHeadQ->where('TDLVORD_DLVCD', $target);
                    } else {
                        $itrnQ->where('CITRN_DOCNO', $docNo);
                        $delDetQ->where(DB::raw("SUBSTRING_INDEX(TDLVORDDETA_DLVCD, '/', 1)"), $docNo);
                        $delHeadQ->where(DB::raw("SUBSTRING_INDEX(TDLVORD_DLVCD, '/', 1)"), $docNo);
                    }

                    $itrnQ->delete();
                    $delDetQ->delete();
                    $delHeadQ->delete();
                }
            } else {
                T_DLVORDHEAD::on($conn)
                    ->where('TDLVORD_DLVCD', $target)
                    ->delete();

                T_DLVORDDETA::on($conn)
                    ->where('TDLVORDDETA_DLVCD', $target)
                    ->delete();

                if ($RSHeader->TDLVORD_TYPE == 4) {
                    C_ITRN::on($conn)
                        ->where('CITRN_DOCNO', $target)
                        ->delete();

                    $splitDoc = explode('-', $target);

                    $cekHead = T_SRV_HEAD::on($conn)->where('SRVH_DOCNO', $splitDoc[0])->first();
                    if (!empty($cekHead)) {
                        $getDetailID = T_SRV_DET::on($conn)
                            ->where('TSRVH_ID', $cekHead->id)
                            ->where('TSRVD_LINE', $splitDoc[1])
                            ->first();

                        if (!empty($getDetailID)) {
                            T_SRV_DET::on($conn)->where('id', $getDetailID->id)->update([
                                'TSRVD_FLGSTS' => 1,
                                // 'TSRVD_REMARK' => $getDetailID->TSRVD_REMARK. ' - Additional items.'
                            ]);

                            T_SRV_FIXDET::on($conn)->where('TSRVD_ID', $getDetailID->id)
                                ->update([
                                    'TSRVF_ISCONF' => 0,
                                ]);
                        }
                    }
                }
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Invoice is canceled',
            'data' => $family->first(),
            'canceled' => $targets,
            'conn' => $conn
        ]);
    }
}
