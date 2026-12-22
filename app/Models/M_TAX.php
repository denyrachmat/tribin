<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class M_TAX extends Model
{
    use HasFactory;
    protected $table = 'M_TAX';
    protected $fillable = [
        'MTAX_CODE',
        'MTAX_DESC',
        'MTAX_CODEH',
        'MTAX_TYPE',
        'MTAX_AMT',
        'MTAX_EFFDT',
        'MTAX_TAXMIN',
        'MTAX_TAXMAX',
    ];

    /**
     * Company PPN rate as a fraction (0.11 for 11%).
     *
     * Single owner of the rate for every document path: MTAX_AMT is editable
     * data, so no caller may hardcode the percentage. Returns 0.0 when the row
     * is missing - a deleted tax row must not silently restore 11%.
     */
    public static function ppnRate(): float
    {
        // Not memoised: MTAX_AMT is editable data, and a cached rate would keep
        // printing the old percentage for the rest of the process after an edit.
        $amount = static::where('MTAX_CODE', 'PPN11')->value('MTAX_AMT');

        return $amount === null ? 0.0 : (float) $amount / 100;
    }

    /** The rate as the percentage printed on documents: '11', '12'. */
    public static function ppnPercent(): string
    {
        return rtrim(rtrim(number_format(static::ppnRate() * 100, 4, '.', ''), '0'), '.');
    }

    /** Document label in front of the tax amount: 'PPN 11%'. */
    public static function ppnLabel(): string
    {
        return 'PPN ' . static::ppnPercent() . '%';
    }

    public function childTaxes()
    {
        return $this->hasMany(M_TAX::class, 'MTAX_CODEH', 'MTAX_CODE');
    }

    public function taxes()
    {
        return $this->childTaxes()->with('taxes');
    }
}
