<?php

namespace App\Traits;

use App\Models\M_BRANCH;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Monthly / branch filtering for the Sales Report by Category.
 *
 * The report itself already existed and only ever took a manual fdate/ldate range.
 * This adds two optional inputs on top, without changing the defaults:
 *
 *   mode=month  month=YYYY-MM   -> the range becomes that whole calendar month
 *   branch=                     -> '' (or absent) = every branch the user may see;
 *                                  a code = exactly that branch
 *
 * Two things worth knowing before touching this:
 *
 * 1. The month is NOT computed in JavaScript. Carbon decides the last day, so
 *    February and leap years are correct by construction.
 * 2. The branch filter reads V_SALES_REPORT_TMP, which carries TSLO_BRANCH.
 *    The plain view does not, and there is no way to filter it by branch without
 *    rewriting the view. When the _TMP view is missing for a company DB we fall
 *    back to the plain view and log it, rather than failing the request: a report
 *    with slightly too many rows beats a 500.
 */
trait SalesReportFilterTraits
{
    /** View carrying TSLO_BRANCH, used whenever a branch filter is in play. */
    protected string $salesReportBranchView = 'V_SALES_REPORT_TMP';

    /** Fallback view, kept byte-identical to the previous behaviour. */
    protected string $salesReportPlainView = 'V_SALES_REPORT';

    /**
     * Resolve the requested period into an inclusive [fdate, ldate] pair.
     *
     * Returns null when the request carries neither a usable month nor a usable
     * range, in which case the caller must reject the request (we never silently
     * fall through to "whole table").
     */
    protected function resolveSalesReportPeriod(Request $request): ?array
    {
        $month = trim((string) $request->input('month', ''));
        $mode = trim((string) $request->input('mode', 'range'));

        // The month must be a real YYYY-MM. Checking the 01-12 range explicitly
        // matters because PHP happily rolls "2026-13" over into January 2027,
        // which would print a report for a month nobody asked for.
        $validMonth = preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month) === 1;

        if (($mode === 'month' || $month !== '') && $validMonth) {
            $start = Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfDay();

            return [
                'fdate' => $start->format('Y-m-d'),
                'ldate' => $start->copy()->endOfMonth()->format('Y-m-d'),
                'month' => $month,
            ];
        }

        // A month was asked for but it was malformed: reject rather than fall
        // back to whatever stale range happened to be in the request.
        if ($mode === 'month' || $month !== '') {
            return null;
        }

        $fdate = trim((string) $request->input('fdate', ''));
        $ldate = trim((string) $request->input('ldate', ''));

        if ($fdate === '' || $ldate === '') {
            return null;
        }

        $from = date_create($fdate);
        $to = date_create($ldate);

        if (! $from || ! $to) {
            return null;
        }

        // Tolerate a swapped range instead of returning an empty report.
        if ($from > $to) {
            [$fdate, $ldate] = [$ldate, $fdate];
        }

        return ['fdate' => $fdate, 'ldate' => $ldate, 'month' => null];
    }

    /**
     * Whether a branch filter was asked for.
     *
     * A branch code must be a non-empty string, so '0' is honoured as a real code.
     */
    protected function wantsSalesReportBranch(Request $request): bool
    {
        $branch = $request->input('branch');

        return $branch !== null && $request->filled('branch');
    }

    /**
     * Resolve the branch to filter on.
     *
     * An empty result means "do not filter". A user who names a branch they may
     * not open does not get an error - the filter degrades to their own branch,
     * mirroring how the header branch switcher behaves.
     */
    protected function resolveSalesReportBranch(Request $request): string
    {
        if (! $this->wantsSalesReportBranch($request)) {
            return '';
        }

        /** @var User|null $user */
        $user = Auth::user();
        $requested = (string) $request->input('branch');

        if (! $user) {
            return '';
        }

        // A code that is not registered in M_BRANCH is not a branch: treat it like
        // a branch the user may not open (fall back + warn) instead of rendering an
        // empty report under a label that names nothing. An unreadable map must not
        // reject every branch, so the check is skipped when M_BRANCH yields nothing.
        $known = $this->salesReportBranchNames();

        if ($user->canAccessBranch($requested) && ($known === [] || isset($known[$requested]))) {
            return $requested;
        }

        $fallback = (string) $user->branch;

        Log::warning('sales-report: branch filter refused, falling back', [
            'requestedBranch' => $requested,
            'fallbackBranch' => $fallback,
            'user' => $user->nick_name,
        ]);

        return $fallback;
    }

    /**
     * Pick the view to query.
     *
     * _TMP is preferred whenever it exists: it is output-identical to the plain view
     * for the groups that only gained a branch column, and carries independent fixes
     * (the service money column) that should apply even when no branch is filtered.
     * Falling back to the plain view only when _TMP is genuinely absent.
     *
     * Whether the branch filter itself can be honoured is decided separately, by
     * checking for the column, because a _TMP view may exist without one (service).
     */
    protected function resolveSalesReportView(bool $filteringByBranch = false): string
    {
        if ($this->salesReportViewExists($this->salesReportBranchView)) {
            return $this->salesReportBranchView;
        }

        Log::warning('sales-report: bridge view missing, using the plain view', [
            'connection' => $this->dedicatedConnection,
            'wanted' => $this->salesReportBranchView,
            'filteringByBranch' => $filteringByBranch,
        ]);

        return $this->salesReportPlainView;
    }

    /**
     * Branch code => branch name for the active company, for the Cabang column.
     *
     * Deliberately NOT limited to the user's allowed branches: a report showing
     * every branch must be able to name every branch. Access control lives on the
     * filter, not on labelling.
     */
    protected function salesReportBranchNames(): array
    {
        try {
            return M_BRANCH::on($this->dedicatedConnection)
                ->pluck('MBRANCH_NM', 'MBRANCH_CD')
                ->map(fn ($name) => (string) $name)
                ->all();
        } catch (\Throwable $e) {
            Log::warning('sales-report: branch name map failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Whether the given view actually exposes TSLO_BRANCH.
     *
     * All four company groups expose TSLO_BRANCH in V_SALES_REPORT_TMP, service
     * included. Its POS leg has no stored branch (T_POS carries no branch column
     * at all), so the view derives it at query time from the creating user's
     * users.branch, via LEFT JOIN users u ON tp.created_by = u.nick_name.
     * Caveats of that derivation: it reflects the CURRENT user record, not the
     * branch at sale time; a renamed/deleted nick_name yields NULL and a branch
     * filter silently drops the row; nick_name is not unique (MKT_JATPT exists
     * twice in the central users table). Ask the view rather than assuming that
     * "is _TMP" implies "is branch-capable".
     */
    protected function salesReportViewHasBranchColumn(string $view): bool
    {
        try {
            return DB::connection($this->dedicatedConnection)
                ->table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', $this->salesReportSchema())
                ->where('TABLE_NAME', $view)
                ->where('COLUMN_NAME', 'TSLO_BRANCH')
                ->exists();
        } catch (\Throwable $e) {
            Log::warning('sales-report: branch column lookup failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whether the given view exists on the active company connection.
     */
    protected function salesReportViewExists(string $view): bool
    {
        try {
            return $this->salesReportViews()
                ->where('TABLE_SCHEMA', $this->salesReportSchema())
                ->where('TABLE_NAME', $view)
                ->exists();
        } catch (\Throwable $e) {
            // information_schema can itself be unreadable; treat that as "absent".
            Log::warning('sales-report: view lookup failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The database the active company connection actually points at.
     *
     * $dedicatedConnection is a CONNECTION name such as "connect_jos_service",
     * while information_schema identifies objects by SCHEMA name
     * ("jatpower_jos_service"). Comparing the two directly never matches, which
     * silently disables anything guarded by an object lookup, so resolve the real
     * database through the connection instead of assuming the names are equal.
     */
    protected function salesReportSchema(): string
    {
        try {
            return (string) DB::connection($this->dedicatedConnection)->getDatabaseName();
        } catch (\Throwable $e) {
            Log::warning('sales-report: could not resolve schema, falling back to connection name', [
                'connection' => $this->dedicatedConnection,
                'error' => $e->getMessage(),
            ]);

            return (string) $this->dedicatedConnection;
        }
    }

    /** Query builder over information_schema.VIEWS on the active connection. */
    protected function salesReportViews()
    {
        return DB::connection($this->dedicatedConnection)
            ->table('information_schema.VIEWS');
    }

    /**
     * Procedure carrying the date predicate BELOW the view's GROUP BY.
     *
     * The report's view materialises before an outer `whereBetween` applies (a
     * grouped view is not mergeable), which is the report's dominant cost.
     * Measured on PROD (MySQL 5.7.43, one-month window, rows byte-identical):
     * retail 22.1s -> 1.7s, jatpt 14.6s -> 0.8s, jatcv 6.2s -> 0.4s.
     */
    protected string $salesReportPushdownProc = 'P_SALES_REPORT_TMP_PUSHDOWN';

    /** Whether that procedure exists on the active company database. */
    protected function salesReportPushdownAvailable(): bool
    {
        try {
            return DB::connection($this->dedicatedConnection)
                ->table('information_schema.ROUTINES')
                ->where('ROUTINE_SCHEMA', $this->salesReportSchema())
                ->where('ROUTINE_NAME', $this->salesReportPushdownProc)
                ->where('ROUTINE_TYPE', 'PROCEDURE')
                ->exists();
        } catch (\Throwable $e) {
            Log::warning('sales-report: routine lookup failed, using the view', [
                'connection' => $this->dedicatedConnection,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The report's rows for one window, in render order.
     *
     * Uses the pushdown procedure where the company database has one and the old
     * view query everywhere else, so a database without the procedure behaves
     * exactly as before.
     *
     * The category / role / branch filters cannot be delegated to the procedure (a
     * CALL has no outer WHERE) and the ordering cannot be done by strcmp (the view
     * orders under utf8mb4_unicode_ci, which is case-insensitive), so they run
     * here, over $project(), for BOTH paths in one place — the two paths cannot
     * drift into different row shapes. Each filter tests a GROUP BY grain column,
     * so post-group filtering drops whole rows only, never splits a group; that is
     * the same parity argument that justifies the pushdown itself.
     *
     * @param  array  $selectColumns  the controller's own column list; a
     *                   DB::raw("COALESCE(...) as ALIAS") entry is honoured by
     *                   coalescing null to its default in $project().
     * @return array<int,array>  rows in buffer/render order
     */
    protected function salesReportRowsForWindow(
        string $view,
        array $selectColumns,
        string $from,
        string $to,
        array $listCat,
        array $activeRole,
        bool $branchFilterApplied,
        string $branch,
        int $maxRows
    ): array {
        $roleScoped = ! in_array(
            $activeRole['code'] ?? '',
            ['root', 'accounting', 'director', 'manager', 'general_manager'],
            true
        );
        $nick = $roleScoped ? (string) (Auth::user()->nick_name ?? '') : '';

        $rows = null;

        // The pushdown procedure does not return TSLO_BRANCH (verified: its column
        // list carries SLODET_DATE, TSLODETA_ITMQT, created_by, totalTax but no
        // branch), so the branch predicate in the filter pass below would drop every
        // row and the report would come back EMPTY. Branch filtering therefore has to
        // read the view, which carries the column. Slower, but a filtered report that
        // is empty is worse than a slow one that is right.
        if (! $branchFilterApplied && $this->salesReportPushdownAvailable()) {
            try {
                $rows = DB::connection($this->dedicatedConnection)->select(
                    'CALL `' . $this->salesReportSchema() . '`.`' . $this->salesReportPushdownProc . '`(?, ?)',
                    [$from, $to]
                );
            } catch (\Throwable $e) {
                // Never take the report down for an optimisation: fall back.
                Log::warning('sales-report: pushdown call failed, using the view path', [
                    'connection' => $this->dedicatedConnection,
                    'error' => $e->getMessage(),
                ]);
                $rows = null;
            }
        }

        if ($rows === null) {
            $rows = [];
            // Deliberately NOT ->select($selectColumns): the filter pass below reads
            // created_by / TSLO_BRANCH / raw MITM_ITMCAT, which that projection
            // drops. The projection is applied after filtering instead, so both
            // fetch paths emit identical rows. The SQL filters stay too, so this
            // path keeps exactly the semantics it had before this method existed.
            $q = $this->salesReportRowsQuery($view, $listCat, $activeRole, $branchFilterApplied, $branch)
                ->whereBetween('SLODET_DATE', [$from, $to])
                ->orderBy('MITM_ITMCAT')
                ->orderBy('MUSAGE_ALIAS');

            foreach ($q->cursor() as $rowObj) {
                $rows[] = (array) $rowObj;
            }
        }

        $out = [];
        foreach ($rows as $rowObj) {
            $raw = (array) $rowObj;

            // Filter on the RAW row: the role filter needs created_by, and the view
            // path's own $selectColumns does not carry it. (Filtering after the
            // GROUP BY is safe for the same reason the pushdown is: every predicate
            // here tests a grouping column, so it drops whole rows only.)
            //
            // The SQL filters compare under utf8mb4_unicode_ci (case- and
            // accent-insensitive); strcasecmp is the faithful PHP equivalent, === is
            // not. The view path already applied these in SQL; re-applying them
            // there is idempotent, and the procedure path needs them.
            if (! empty($listCat)) {
                $hit = false;
                foreach ($listCat as $cat) {
                    if (0 === strcasecmp((string) ($raw['MITM_ITMCAT'] ?? '-'), (string) $cat)) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    continue;
                }
            }
            if ($roleScoped && 0 !== strcasecmp((string) ($raw['created_by'] ?? ''), $nick)) {
                continue;
            }
            if ($branchFilterApplied && 0 !== strcasecmp((string) ($raw['TSLO_BRANCH'] ?? ''), $branch)) {
                continue;
            }

            // Project AFTER filtering, so both paths emit exactly the requested
            // columns in the same shape (the view path has already applied its own
            // COALESCE in SQL; re-applying it here is idempotent).
            $out[] = $this->projectSalesReportRow($raw, $selectColumns);
        }

        // Both paths must hand the renderer the same row order. The procedure's CALL
        // carries no ORDER BY of its own (the deployed procedures return scan order),
        // and the view path's SQL order only covers (cat, usage) under
        // utf8mb4_unicode_ci. Sorting here is the one place that holds for both.
        // Rows a tie leaves in unspecified order get a total order from their own
        // content, so the same window renders the same PDF twice.
        usort($out, function (array $a, array $b): int {
            foreach (['MITM_ITMCAT', 'MUSAGE_ALIAS'] as $col) {
                $x = strtolower((string) ($a[$col] ?? ''));
                $y = strtolower((string) ($b[$col] ?? ''));
                if ($c = strcmp($x, $y)) {
                    return $c;
                }
            }

            return strcmp(
                json_encode($a, JSON_UNESCAPED_UNICODE),
                json_encode($b, JSON_UNESCAPED_UNICODE)
            );
        });

        // Truncate AFTER ordering: cutting the first $maxRows of an unordered buffer
        // would pick a different subset per fetch path.
        return $maxRows > 0 ? array_slice($out, 0, $maxRows) : $out;
    }

    /**
     * Whether the buffered rows can prove a branch at all.
     *
     * The grouping decision is taken from the VIEW's schema, but the rows can come
     * from P_SALES_REPORT_TMP_PUSHDOWN, whose column list on production carries no
     * TSLO_BRANCH. Grouping such rows per branch buckets all of them under '' and
     * prints them under a "Tanpa Cabang" label. Only the view path (and a procedure
     * that does select the column) can supply a branch, so ask the rows themselves
     * rather than the schema.
     */
    protected function salesReportRowsCarryBranch(array $buffer): bool
    {
        foreach ($buffer as $row) {
            if (trim((string) ($row['TSLO_BRANCH'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Shape one raw view/procedure row into exactly what the controller's
     * $selectColumns asks for, so both fetch paths yield identical rows.
     *
     * A raw("COALESCE(X, 'y') as ALIAS") entry maps X with nulls replaced by 'y'
     * (the coalesce default is parsed from the raw itself — one place, no drift);
     * a plain name is copied as-is; anything not selected is dropped.
     */
    protected function projectSalesReportRow(array $row, array $selectColumns): array
    {
        $out = [];
        foreach ($selectColumns as $col) {
            if ($col instanceof \Illuminate\Contracts\Database\Query\Expression) {
                $expr = (string) $col->getValue(new \Illuminate\Database\Query\Grammars\Grammar);
                if (preg_match("/COALESCE\(\s*(\w+)\s*,\s*'([^']*)'\)\s+as\s+(\w+)/i", $expr, $m)) {
                    $val = $row[$m[1]] ?? null;
                    $out[$m[3]] = $val === null || $val === '' ? $m[2] : $val;
                }
                continue;
            }
            $out[$col] = $row[$col] ?? null;
        }

        return $out;
    }

    /**
     * Human-readable period for the report header, e.g.
     * "01 - 30 September 2026 (bulan penuh)" for a whole month, or the plain range.
     *
     * Labelled explicitly so nobody has to guess whether the last day is included.
     */
    protected function salesReportPeriodLabel(array $period): string
    {
        $from = date_create($period['fdate']);
        $to = date_create($period['ldate']);

        if (! $from || ! $to) {
            return '';
        }

        if (! empty($period['month'])) {
            $isWholeMonth = $from->format('d') === '01'
                && $to->format('Y-m-d') === (clone $from)->modify('last day of this month')->format('Y-m-d');

            return $isWholeMonth
                ? $from->format('d') . ' - ' . $to->format('d F Y') . ' (bulan penuh)'
                : $from->format('d M Y') . ' - ' . $to->format('d M Y');
        }

        return $from->format('d M Y') . ' - ' . $to->format('d M Y');
    }

    /**
     * Branch line for the report header: the branch filtered on, or a note that
     * every branch the user may see is included.
     */
    protected function salesReportBranchLabel(bool $branchFilterApplied, string $branch): string
    {
        if (! $branchFilterApplied || $branch === '') {
            return 'Semua Cabang';
        }

        $name = null;

        try {
            $name = M_BRANCH::on($this->dedicatedConnection)
                ->where('MBRANCH_CD', $branch)
                ->value('MBRANCH_NM');
        } catch (\Throwable $e) {
            Log::warning('sales-report: branch name lookup failed', ['error' => $e->getMessage()]);
        }

        return trim(($name ?: $branch) . ' (' . $branch . ')');
    }

    /**
     * Branch options the signed-in user may pick, for the report's dropdown.
     *
     * Same rule as the header switcher (BranchController::options): full-access
     * roles see every branch, everyone else only their assigned list.
     */
    protected function salesReportBranchOptionList(): array
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user || empty($this->dedicatedConnection) || $this->dedicatedConnection === '-') {
            return [];
        }

        $query = M_BRANCH::on($this->dedicatedConnection)->select('MBRANCH_CD', 'MBRANCH_NM');

        if (! $user->hasFullBranchAccess()) {
            $codes = $user->allowedBranches();

            if (empty($codes)) {
                return [];
            }

            $query->whereIn('MBRANCH_CD', $codes);
        }

        return $query->orderBy('MBRANCH_CD')
            ->get()
            ->map(function ($branch) {
                return [
                    'code' => (string) $branch->MBRANCH_CD,
                    'name' => (string) $branch->MBRANCH_NM,
                ];
            })
            ->all();
    }
}
