<?php

namespace App\Traits;

use App\Models\ApprovalHistory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Single, append-only approval event log shared by every module.
 *
 * Design contract:
 * - One row per transition, never update, never delete.
 *   Latest (MAX id) per (form, code, branch) is the current status.
 * - `action` is the unambiguous vocabulary:
 *   SUBMITTED | APPROVED | REJECTED | REVISED | REVOKED | POSTED
 *   (`type` is left untouched - legacy forms already disagree on its
 *   meaning, and historical rows must stay readable.)
 * - `note` carries the human reason (rejection reason, revision note ...).
 * - `meta` carries an optional machine snapshot (qty, amount, previous
 *   status, ...).
 *
 * Requires the host controller to expose $this->dedicatedConnection.
 */
trait ApprovalLogTraits
{
    public const APRV_SUBMITTED = 'SUBMITTED';
    public const APRV_APPROVED = 'APPROVED';
    public const APRV_REJECTED = 'REJECTED';
    public const APRV_REVISED = 'REVISED';
    public const APRV_REVOKED = 'REVOKED';
    public const APRV_POSTED = 'POSTED';

    /**
     * Largest batch that may be approved in one click. Cloudflare caps the
     * single request, so anything bigger must be split into smaller batches.
     * The review blades fall back to 3000 when this is not passed; the value
     * here is the single source of truth for the approve-side guard.
     */
    public const SYNC_POST_ROW_LIMIT = 3000;

    /**
     * Refuse an approve whose batch is too large to post in one request.
     * Returns the refusal message, or null when the batch may proceed.
     */
    public function syncPostGuard($label, $docno, $rows)
    {
        if ((int) $rows > self::SYNC_POST_ROW_LIMIT) {
            return "{$label} {$docno} has " . number_format((int) $rows) .
                " rows - over the " . number_format(self::SYNC_POST_ROW_LIMIT) .
                " rows that can be approved in one click (Cloudflare request limit). Split the batch instead.";
        }

        return null;
    }

    /**
     * Live stock of one item at one location for one branch.
     *
     * Reads the C_ITRN ledger TABLE, not V_STOCK_CHECK: the view does not
     * project CITRN_BRANCH (its column list is DOCNO/LOCCD/ITMCD/PRCPER/
     * id_reff/ITMQT only), so filtering the view by branch fails with
     * "Unknown column 'CITRN_BRANCH' in 'WHERE'" on every box. The table
     * carries the column, and a plain SUM over it nets the same figure the
     * grouped view returns for one item+location (zero verified on staging:
     * BL/WH1/101 summed -18.00 both ways, 2026-10-14).
     */
    public function liveStock($cg, $item, $loc, $branch)
    {
        return (float) DB::connection($cg)->table('C_ITRN')
            ->where('CITRN_ITMCD', $item)
            ->where('CITRN_LOCCD', $loc)
            ->where('CITRN_BRANCH', $branch)
            ->whereNull('deleted_at')
            ->sum('CITRN_ITMQT');
    }

    /**
     * Append one event. Returns the created row.
     */
    public function approvalLog($form, $code, $action, $note = null, array $meta = [], $cg = null, $branch = null, $type = null, $by = null)
    {
        $cg = $cg ?: ($this->dedicatedConnection ?? null);
        $branch = $branch ?: (Auth::check() ? Auth::user()->branch : null);

        // approval_histories.type is varchar(1) NOT NULL with no default: a
        // null $type (the default for every STK caller) fails the insert with
        // "Column 'type' cannot be null" under strict sql_mode. The history
        // screen reads `action` for status (type is write-only there), so map
        // the action to the legacy single-char vocabulary and never send null.
        // remark is varchar(50) NOT NULL; code is varchar(50).
        $legacyType = ['SUBMITTED' => '1', 'REVISED' => '2', 'APPROVED' => '3'];

        // $by may be supplied by a caller with no session (a queue worker): Auth
        // is empty there and created_by is NOT NULL, so leaving it to Auth alone
        // threw "Column 'created_by' cannot be null" from inside the job.
        $by = $by ?: (Auth::check() ? Auth::user()->nick_name : null);

        return ApprovalHistory::on($cg)->create([
            'created_by' => $by,
            'form' => substr((string) $form, 0, 15),
            'code' => substr((string) $code, 0, 50),
            'type' => $type !== null && $type !== '' ? substr((string) $type, 0, 1) : ($legacyType[$action] ?? '1'),
            'action' => $action,
            'remark' => substr((string) ($note ?? ''), 0, 50),
            'note' => $note,
            'meta' => empty($meta) ? null : json_encode($meta),
            'branch' => $branch,
        ]);
    }

    /**
     * Ordered timeline for one document (oldest first).
     */
    public function approvalTimeline($form, $code, $cg = null, $branch = null)
    {
        $cg = $cg ?: ($this->dedicatedConnection ?? null);

        $q = ApprovalHistory::on($cg)
            ->where('form', $form)
            ->where('code', (string) $code);

        if ($branch !== null) {
            $q->where('branch', $branch);
        }

        return $q->orderBy('id', 'asc')->get();
    }

    /**
     * Current status = action of the latest event. Returns null when no
     * events exist for the document.
     */
    public function approvalStatus($form, $code, $cg = null, $branch = null)
    {
        $cg = $cg ?: ($this->dedicatedConnection ?? null);

        $q = ApprovalHistory::on($cg)
            ->where('form', $form)
            ->where('code', (string) $code);

        if ($branch !== null) {
            $q->where('branch', $branch);
        }

        $latest = $q->orderBy('id', 'desc')->first();

        return $latest->action ?? null;
    }

    /**
     * Guard used by APPROVE/REJECT handlers: only allow transitions from an
     * expected prior status (prevents double-approve / approve-after-reject).
     * Returns [ok(bool), message].
     */
    public function approvalTransitionGuard($form, $code, array $allowedPrior, $cg = null, $branch = null)
    {
        $status = $this->approvalStatus($form, $code, $cg, $branch);

        if (!in_array($status, $allowedPrior, true)) {
            return [
                false,
                "Document {$code} is currently " . ($status ?? 'UNKNOWN') .
                " and cannot be processed (expected: " . implode('/', $allowedPrior) . ").",
            ];
        }

        return [true, null];
    }
}
