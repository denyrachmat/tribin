<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class T_RCV_HEAD extends Model
{
    use HasFactory, SoftDeletes;
    protected $table = 'T_RCV_HEAD';
    protected $fillable = [
        'deleted_at', 'deleted_by',
        'TRCV_RCVCD',  'TRCV_BRANCH', 'TRCV_SUPCD', 'TRCV_ISSUDT',
        'TRCV_SUBMITTED_AT', 'TRCV_SUBMITTED_BY',
        'created_by', 'updated_by',
        'TRCV_DOCNO',
        'TRCV_REFFNO',
        // Stock Take / Adjustment approval gate (migration
        // 2026_10_06_000002). These MUST be mass-assignable: stageStockAdjustment
        // passes them via create(), and when they were missing here Eloquent
        // silently dropped them - the header was saved with TRCV_STK_STATUS NULL
        // (orphan ids 550/551 on staging) while the log insert then 500'd.
        'TRCV_STK_STATUS', 'TRCV_STK_APPROVAL_NOTE', 'TRCV_STK_POSTED_AT',
        'TRCV_REMARK',
    ];

    public function det() {
        return $this->hasMany(T_RCV_DETAIL::class, 'id_header');
    }

    public function bc() {
        return $this->hasMany(T_RCV_BC_DETAIL::class, 'TRCVBC_DOCNO', 'TRCV_RCVCD');
    }
}
