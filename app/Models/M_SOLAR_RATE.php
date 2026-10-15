<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Owner-configurable Solar rate per branch and supplier type (SPBU / NON-SPBU).
 * Lives per company database next to M_DISTANCE_PRICE; same shape, including the
 * explicit deleted_at column instead of the SoftDeletes trait.
 */
class M_SOLAR_RATE extends Model
{
    use HasFactory;

    protected $table = 'M_SOLAR_RATE';

    protected $fillable = [
        'created_by', 'updated_by', 'deleted_at', 'deleted_by',
        'BRANCH', 'MSLR_SUPPLIER_TYPE', 'MSLR_RATE_PER_LITER', 'MSLR_ACTIVE',
    ];
}
