<?php

namespace App\Traits;

use Illuminate\Http\Request;
use App\Models\T_TAX_MAP;
use App\Models\M_TAX;
use App\Models\CompanyGroup;

trait taxesTraits
{

    protected function processTaxes($taxes, $request)
    {
        foreach ($taxes as $tax) {
            $calcTax = $tax->MTAX_TYPE == 'PERCENT'
                ? (float)$request->AMOUNT * ((float)$tax->MTAX_AMT / 100)
                : $tax->MTAX_AMT;

            $this->upsertTaxMap($request, $tax->MTAX_CODE, $calcTax);

            if ($tax->taxes) {
                $this->processTaxes($tax->taxes, $request);
            }
        }
    }

    /**
     * One T_TAX_MAP row per (TTAXM_DOCNO, TTAXM_CG, TTAXM_TYPE) - always.
     *
     * T_TAX_MAP uses SoftDeletes, so a plain updateOrCreate cannot see a row the
     * previous recalculation soft-deleted and INSERTs a second one. Every re-save
     * of a document therefore added a row (043/PT/SLO/V/2025-001 carried four
     * PPN11 rows, three of them trashed). The lookup runs withTrashed() and a
     * found-trashed row is restored, so a recompute revives its own row instead
     * of duplicating it. Same pattern as the transferLoc M_ITM revive.
     */
    protected function upsertTaxMap($request, $taxCode, $calcTax)
    {
        $taxMap = T_TAX_MAP::withTrashed()->updateOrCreate([
            'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
            'TTAXM_CG' => $request->TTAXM_CG,
            'TTAXM_TYPE' => $taxCode,
        ], [
            'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
            'TTAXM_CG' => $request->TTAXM_CG,
            'TTAXM_TYPE' => $taxCode,
            'TTAXM_AMTB4TAX' => $request->AMOUNT,
            'TTAXM_TAXAMT' => $calcTax,
            'TTAXM_AMTAFTAX' => $request->AMOUNT + $calcTax,
        ]);

        if ($taxMap->trashed()) {
            $taxMap->restore();
        }

        return $taxMap;
    }

    public function storeTaxes(Request $request)
    {
        // PPN off for the acting company means no tax rows at all. Placed
        // before the M_TAX lookup on purpose: the early return below only
        // fires for hierarchical tax rows, so a guard after it would not
        // cover flat M_TAX rows.
        if (!CompanyGroup::ppnEnabled($this->dedicatedConnection ?? null)) {
            return null;
        }

        $getTaxes = M_TAX::where('MTAX_CODE', $request->MTAX_CODE)->with('taxes')->first();

        if ($getTaxes && $getTaxes->taxes) {
            $calcTax = $getTaxes->MTAX_TYPE == 'PERCENT'
                ? (float)$request->AMOUNT * ((float)$getTaxes->MTAX_AMT / 100)
                : $getTaxes->MTAX_AMT;

            $this->upsertTaxMap($request, $getTaxes->MTAX_CODE, $calcTax);

            $this->processTaxes($getTaxes->taxes, $request);
        }

        return $getTaxes;
    }

    public function getTaxes($doc, $cg) {
        $data = T_TAX_MAP::where('TTAXM_DOCNO', $doc)
            ->join('M_TAX', 'M_TAX.MTAX_CODE', '=', 'T_TAX_MAP.TTAXM_TYPE')
            ->where('TTAXM_CG', $cg)
            ->get()
            ->toArray();

        return $data;
    }

    /**
     * Pajak untuk DO yang akan dicetak. Tiap baris DO menunjuk SO-nya sendiri
     * lewat TDLVORDDETA_SLOCD, sedangkan UI mengirim TSLO_SLOCD milik SO induk
     * — memakai yang terakhir membuat invoice perpanjangan mencetak PPN
     * seluruh kontrak, bukan PPN periode yang ditagih.
     *
     * Digabung per TTAXM_TYPE: satu invoice boleh memuat beberapa SO, dan blade
     * (invoiceDlv.blade.php) mencetak satu baris per elemen — tanpa penggabungan
     * PPN akan muncul dua kali dan Total Tagihan tidak cocok dengan terbilang.
     */
    public function taxesForPrintedDlv($dataDet, $fallbackSlocd = null, $cg = null)
    {
        $cg = $cg ?: $this->dedicatedConnection;

        $slocds = collect((array) $dataDet)
            ->pluck('TDLVORDDETA_SLOCD')
            ->filter()
            ->unique()
            ->values();

        // Dokumen lama yang detailnya tidak menunjuk SO tetap harus tercetak.
        if ($slocds->isEmpty() && ! empty($fallbackSlocd)) {
            $slocds = collect([$fallbackSlocd]);
        }

        $merged = [];
        foreach ($slocds as $slocd) {
            foreach ($this->getTaxes($slocd, $cg) as $tax) {
                $type = $tax['TTAXM_TYPE'];
                if (isset($merged[$type])) {
                    $merged[$type]['TTAXM_AMTB4TAX'] += (float) $tax['TTAXM_AMTB4TAX'];
                    $merged[$type]['TTAXM_TAXAMT'] += (float) $tax['TTAXM_TAXAMT'];
                    continue;
                }
                $tax['TTAXM_AMTB4TAX'] = (float) $tax['TTAXM_AMTB4TAX'];
                $tax['TTAXM_TAXAMT'] = (float) $tax['TTAXM_TAXAMT'];
                $merged[$type] = $tax;
            }
        }

        return array_values($merged);
    }

    public function deleteTaxes($doc, $cg) {
        $data = T_TAX_MAP::where('TTAXM_DOCNO', $doc)
            ->where('TTAXM_CG', $cg)
            ->delete();

        return $data;
    }
}
