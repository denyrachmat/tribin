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

            T_TAX_MAP::updateOrCreate([
                'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
                'TTAXM_CG' => $request->TTAXM_CG,
                'TTAXM_TYPE' => $tax->MTAX_CODE,
            ], [
                'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
                'TTAXM_CG' => $request->TTAXM_CG,
                'TTAXM_TYPE' => $tax->MTAX_CODE,
                'TTAXM_AMTB4TAX' => $request->AMOUNT,
                'TTAXM_TAXAMT' => $calcTax,
                'TTAXM_AMTAFTAX' => $request->AMOUNT + $calcTax,
            ]);

            if ($tax->taxes) {
                $this->processTaxes($tax->taxes, $request);
            }
        }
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

            T_TAX_MAP::updateOrCreate([
                'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
                'TTAXM_CG' => $request->TTAXM_CG,
                'TTAXM_TYPE' => $getTaxes->MTAX_CODE,
            ], [
                'TTAXM_DOCNO' => $request->TTAXM_DOCNO,
                'TTAXM_CG' => $request->TTAXM_CG,
                'TTAXM_TYPE' => $getTaxes->MTAX_CODE,
                'TTAXM_AMTB4TAX' => $request->AMOUNT,
                'TTAXM_TAXAMT' => $calcTax,
                'TTAXM_AMTAFTAX' => $request->AMOUNT + $calcTax,
            ]);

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
     * Tax rows for the DO lines actually being printed, merged per TTAXM_TYPE.
     *
     * Diambil per TDLVORDDETA_SLOCD (SO yang ditunjuk baris DO), bukan per SO
     * induk: DO perpanjangan menagih SO anak -001/-002 yang punya baris pajak
     * sendiri, dan membaca SO induk membuat PPN milik periode lain tercetak.
     *
     * Digabung per TTAXM_TYPE: satu invoice boleh memuat beberapa SO, dan blade
     * (invoiceDlv.blade.php) mencetak satu baris per elemen - tanpa penggabungan
     * PPN muncul dua kali dan Total Tagihan tidak cocok dengan terbilang.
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
