<?php

namespace App\Http\Controllers;

use App\Models\M_SOLAR_RATE;
use App\Models\CompanyGroup;
use App\Support\Solar\SolarRateResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;

/**
 * Master > Solar Price: the owner-configurable per-litre Solar rate per branch.
 *
 * Modeled on DistancePriceController (the sibling master screen) on purpose: same
 * shape, same legacy blade + jQuery convention, so nothing here needs a SPA
 * rebuild and the two master screens stay recognisable to whoever maintains them.
 *
 * The rate saving SPKs use is resolved by App\Support\Solar\SolarRateResolver,
 * which reads M_SOLAR_RATE; this controller is only the CRUD front end.
 */
class SolarPriceController extends Controller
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
        return view('master.solar_price', [
            'companies' => CompanyGroup::select('*')->where('connection', '!=', $this->dedicatedConnection)->get(),
            'CurrentCompanies' => CompanyGroup::select('*')->where('connection', $this->dedicatedConnection)->get(),
            // The two supplier types are fixed vocabulary, not user input.
            'supplierTypes' => [SolarRateResolver::TYPE_SPBU, SolarRateResolver::TYPE_NON_SPBU],
        ]);
    }

    /** Rates for the acting branch. */
    public function search()
    {
        return ['data' => M_SOLAR_RATE::on($this->dedicatedConnection)->select('*')
            ->where('BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->orderBy('MSLR_SUPPLIER_TYPE')
            ->get()];
    }

    /** Copy rates from another company group for branches that have none here. */
    public function importFromAnotherCompany(Request $request)
    {
        $from = $request->fromConnection;
        // Only a known company connection may be read from - never a caller string.
        if (!CompanyGroup::where('connection', $from)->exists()) {
            return response()->json(['message' => 'Unknown source company'], 406);
        }

        $RSTosave = M_SOLAR_RATE::on($from)->select('*')
            ->where('BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->get()
            ->map(fn ($row) => [
                'created_by' => Auth::user()->nick_name,
                'BRANCH' => $row->BRANCH,
                'MSLR_SUPPLIER_TYPE' => $row->MSLR_SUPPLIER_TYPE,
                'MSLR_RATE_PER_LITER' => $row->MSLR_RATE_PER_LITER,
                'MSLR_ACTIVE' => $row->MSLR_ACTIVE,
            ])
            ->reject(fn ($row) => M_SOLAR_RATE::on($this->dedicatedConnection)
                ->where('BRANCH', $row['BRANCH'])
                ->where('MSLR_SUPPLIER_TYPE', $row['MSLR_SUPPLIER_TYPE'])
                ->whereNull('deleted_at')
                ->exists())
            ->values()
            ->all();

        if (!empty($RSTosave)) {
            M_SOLAR_RATE::on($this->dedicatedConnection)->insert($RSTosave);

            return ['message' => 'Done, ' . count($RSTosave) . ' imported'];
        }

        return ['message' => 'no new data'];
    }

    public function update(Request $request)
    {
        // The row is keyed by base64(supplier type), same idiom as Distance Price.
        $type = base64_decode($request->id, true);
        if (!in_array($type, [SolarRateResolver::TYPE_SPBU, SolarRateResolver::TYPE_NON_SPBU], true)) {
            return response()->json([['Unknown supplier type']], 406);
        }

        $validator = Validator::make($request->all(), [
            'MSLR_RATE_PER_LITER' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        $affectedRow = M_SOLAR_RATE::on($this->dedicatedConnection)
            ->where('MSLR_SUPPLIER_TYPE', $type)
            ->where('BRANCH', Auth::user()->branch)
            ->whereNull('deleted_at')
            ->update([
                'MSLR_RATE_PER_LITER' => $request->MSLR_RATE_PER_LITER,
                'MSLR_ACTIVE' => $request->has('MSLR_ACTIVE') ? (int) (bool) $request->MSLR_ACTIVE : 1,
                'updated_by' => Auth::user()->nick_name,
            ]);

        return ['msg' => $affectedRow ? 'OK' : 'No changes'];
    }

    public function simpan(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'MSLR_SUPPLIER_TYPE' => 'required|in:SPBU,NON-SPBU',
            'MSLR_RATE_PER_LITER' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 406);
        }

        // One row per branch + type: re-saving edits the existing row.
        $existing = M_SOLAR_RATE::on($this->dedicatedConnection)
            ->where('BRANCH', Auth::user()->branch)
            ->where('MSLR_SUPPLIER_TYPE', $request->MSLR_SUPPLIER_TYPE)
            ->whereNull('deleted_at')
            ->first();

        if ($existing) {
            $existing->update([
                'MSLR_RATE_PER_LITER' => $request->MSLR_RATE_PER_LITER,
                'MSLR_ACTIVE' => 1,
                'updated_by' => Auth::user()->nick_name,
            ]);

            return ['msg' => 'OK'];
        }

        M_SOLAR_RATE::on($this->dedicatedConnection)->create([
            'created_by' => Auth::user()->nick_name,
            'BRANCH' => Auth::user()->branch,
            'MSLR_SUPPLIER_TYPE' => $request->MSLR_SUPPLIER_TYPE,
            'MSLR_RATE_PER_LITER' => $request->MSLR_RATE_PER_LITER,
            'MSLR_ACTIVE' => 1,
        ]);

        return ['msg' => 'OK'];
    }
}
