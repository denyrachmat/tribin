<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanyGroup extends Model
{
    use HasFactory;
    protected $table = 'COMPANY_GROUPS';
    protected $fillable = ['name', 'connection', 'address', 'phone', 'fax', 'alias_code', 'alias_group_code', 'invoice_number_patter', 'db', 'flg_ppn'];

    /**
     * Is the PPN switch on for the company on this connection?
     *
     * NULL and 0 both mean OFF. An unresolvable connection is OFF too: a
     * document must not pick up a tax line from a company we cannot identify.
     */
    public static function ppnEnabled(?string $connection): bool
    {
        if (empty($connection)) {
            return false;
        }

        return (int) static::where('connection', $connection)->value('flg_ppn') === 1;
    }
}
