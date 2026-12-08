<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Soft-delete T_RCV_HEAD rows that carry no T_RCV_DETAIL at all.
 *
 * These are abandoned receipts: draft headers left behind by a double submit,
 * and ADJ/STK batch headers whose lines were never written. They surface in
 * Incoming with a total of 0 and nothing to open.
 *
 * SAFETY - this command refuses to touch any header that still has a trace of
 * business behind it:
 *   - a C_ITRN stock mutation posted under TRCV_RCVCD  -> deleting the header
 *     would orphan the mutation (no source document),
 *   - a T_RCV_BC_DETAIL barcode row under TRCV_RCVCD  -> the barcode registry
 *     would point at a document that no longer exists.
 * Both are reported as REFUSED. --force overrides and prints a warning.
 *
 * Deletion is a SOFT delete (deleted_at + deleted_by), never DELETE FROM: the
 * rows stay recoverable and every other flow that filters deleted_at keeps
 * working. Undo one batch with:
 *   UPDATE T_RCV_HEAD SET deleted_at = NULL, deleted_by = NULL
 *    WHERE deleted_by = 'inventory:purge';
 *
 * Dry run is the default. Nothing is written without --apply.
 */
class PurgeEmptyReceipts extends Command
{
    /** Stamped into deleted_by so a whole batch can be reverted by one UPDATE. */
    public const MARKER = 'inventory:purge';

    protected $signature = 'inventory:purge-empty-receipts
        {--dry-run : Explicit dry run (this is already the default)}
        {--apply : Actually soft-delete the accepted targets}
        {--schema= : Company connection alias (connect_jos_retail) or database name; default: every configured CG}
        {--type=all : adj | stk | ghost | all}
        {--force : Also soft-delete headers that still own C_ITRN rows or barcode rows}';

    protected $description = 'Soft-delete T_RCV_HEAD rows with no T_RCV_DETAIL rows (dry run by default)';

    public function handle(): int
    {
        $type = strtolower((string) $this->option('type'));
        if (!in_array($type, ['adj', 'stk', 'ghost', 'all'], true)) {
            $this->error("Invalid --type={$type}; expected adj, stk, ghost or all.");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('--apply and --dry-run contradict each other.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $connections = $this->targetConnections($this->option('schema'));

        if (empty($connections)) {
            $this->error('No company connection matched --schema=' . ($this->option('schema') ?? '(none)'));

            return self::FAILURE;
        }

        if ($apply && $force) {
            $this->warn('*** --force IS SET: headers that still own C_ITRN or barcode rows WILL be soft-deleted.');
            $this->warn('*** That leaves stock mutations and registry rows pointing at a removed document.');
        }

        $this->line($apply
            ? 'MODE: APPLY (soft delete: deleted_at + deleted_by)'
            : 'MODE: DRY RUN (nothing written; pass --apply to soft-delete)');
        $this->line('TYPE: ' . strtoupper($type) . '   FORCE: ' . ($force ? 'yes' : 'no'));

        $totals = ['accepted' => 0, 'refused' => 0, 'skipped_type' => 0, 'written' => 0];

        foreach ($connections as $cg) {
            $result = $this->processSchema($cg, $type, $apply, $force);
            foreach ($totals as $k => $_) {
                $totals[$k] += $result[$k];
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'TOTAL: accepted=%d refused=%d skipped_wrong_type=%d %s',
            $totals['accepted'],
            $totals['refused'],
            $totals['skipped_type'],
            $apply ? 'soft_deleted=' . $totals['written'] : 'would_soft_delete=' . $totals['accepted']
        ));

        if ($totals['refused'] > 0 && !$force) {
            $this->warn(sprintf(
                '%d header(s) refused: they still own C_ITRN or T_RCV_BC_DETAIL rows. Do NOT --force those '
                . 'without deciding what happens to the mutation they carry.',
                $totals['refused']
            ));
        }

        return self::SUCCESS;
    }

    /** @return array<string> connection aliases */
    private function targetConnections(?string $schema): array
    {
        $all = array_values(array_filter(
            array_keys(config('database.connections')),
            fn ($name) => str_starts_with($name, 'connect_jos_')
        ));

        if ($schema === null || $schema === '') {
            return $all;
        }

        return array_values(array_filter($all, function ($name) use ($schema) {
            return $name === $schema
                || config("database.connections.{$name}.database") === $schema;
        }));
    }

    /**
     * Classify one header. Pure - no query, no write, so it is directly testable.
     *
     * @param  object  $head   T_RCV_HEAD row (needs id, TRCV_RCVCD, TRCV_DOCNO, TRCV_SUBMITTED_AT)
     * @param  int     $itrn   live C_ITRN rows under this TRCV_RCVCD
     * @param  int     $bc     T_RCV_BC_DETAIL rows under this TRCV_RCVCD
     * @return array{kind:string, action:string, reason:string}
     */
    public static function decide(object $head, int $itrn, int $bc): array
    {
        $kind = self::kindOf($head);

        if ($itrn > 0 && $bc > 0) {
            return ['kind' => $kind, 'action' => 'refuse', 'reason' => "C_ITRN={$itrn}+BC={$bc}"];
        }
        if ($itrn > 0) {
            return ['kind' => $kind, 'action' => 'refuse', 'reason' => "C_ITRN={$itrn} (stock mutation without a source line)"];
        }
        if ($bc > 0) {
            return ['kind' => $kind, 'action' => 'refuse', 'reason' => "BC={$bc} (barcode registry points here)"];
        }

        return ['kind' => $kind, 'action' => 'delete', 'reason' => 'no detail, no C_ITRN, no barcode'];
    }

    /** adj | stk | ghost, from either the document number or the receipt code. */
    public static function kindOf(object $head): string
    {
        foreach ([$head->TRCV_RCVCD ?? '', $head->TRCV_DOCNO ?? ''] as $code) {
            if (str_starts_with(strtoupper((string) $code), 'ADJ-')) {
                return 'adj';
            }
            if (str_starts_with(strtoupper((string) $code), 'STK-')) {
                return 'stk';
            }
        }

        return 'ghost';
    }

    /**
     * @return array{accepted:int, refused:int, skipped_type:int, written:int}
     */
    private function processSchema(string $cg, string $type, bool $apply, bool $force): array
    {
        $db = DB::connection($cg);

        $heads = $db->table('T_RCV_HEAD as h')
            ->whereNull('h.deleted_at')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('T_RCV_DETAIL as d')
                ->whereColumn('d.id_header', 'h.id'))
            ->orderBy('h.id')
            ->get([
                'h.id', 'h.TRCV_RCVCD', 'h.TRCV_DOCNO', 'h.TRCV_REFFNO', 'h.TRCV_SUPCD',
                'h.TRCV_ISSUDT', 'h.TRCV_SUBMITTED_AT', 'h.TRCV_STK_STATUS', 'h.created_at', 'h.created_by',
            ]);

        // One grouped query for the two traces, instead of 2 queries per header.
        $codes = $heads->pluck('TRCV_RCVCD')->filter()->unique()->values()->all();
        $itrn = $this->countByDoc($db, 'C_ITRN', 'CITRN_DOCNO', $codes);
        $bc = $this->countByDoc($db, 'T_RCV_BC_DETAIL', 'TRCVBC_DOCNO', $codes);

        $accepted = [];
        $refused = [];
        $skipped = 0;

        foreach ($heads as $head) {
            $code = (string) $head->TRCV_RCVCD;
            $verdict = self::decide($head, $itrn[$code] ?? 0, $bc[$code] ?? 0);

            if ($type !== 'all' && $verdict['kind'] !== $type) {
                $skipped++;
                continue;
            }
            if ($verdict['action'] === 'refuse' && !$force) {
                $refused[] = [$head, $verdict['reason']];
                continue;
            }
            $accepted[] = [$head, $verdict['reason']];
        }

        $this->newLine();
        $this->line(sprintf(
            '== %s (%s) empty_heads=%d accepted=%d refused=%d skipped_wrong_type=%d',
            $cg,
            config("database.connections.{$cg}.database"),
            $heads->count(),
            count($accepted),
            count($refused),
            $skipped
        ));

        if (!empty($accepted)) {
            $this->table(
                ['id', 'TRCV_RCVCD', 'REFFNO', 'SUPCD', 'created_at', 'created_by', 'submitted', 'status', 'why'],
                array_map(fn ($p) => [
                    $p[0]->id,
                    $p[0]->TRCV_RCVCD,
                    $p[0]->TRCV_REFFNO ?? '-',
                    $p[0]->TRCV_SUPCD ?: '-',
                    $p[0]->created_at,
                    $p[0]->created_by,
                    $p[0]->TRCV_SUBMITTED_AT ?? 'no',
                    $p[0]->TRCV_STK_STATUS ?? '-',
                    $p[1],
                ], $accepted)
            );
        }

        if (!empty($refused)) {
            $this->warn('REFUSED (' . count($refused) . ') - still owns stock ledger or barcode rows:');
            $this->table(
                ['id', 'TRCV_RCVCD', 'created_at', 'why'],
                array_map(fn ($p) => [$p[0]->id, $p[0]->TRCV_RCVCD, $p[0]->created_at, $p[1]], $refused)
            );
        }

        $written = 0;
        if ($apply && !empty($accepted)) {
            $ids = array_map(fn ($p) => $p[0]->id, $accepted);
            $now = date('Y-m-d H:i:s');

            $db->transaction(function () use ($db, $ids, $now, &$written) {
                // Re-check the "no detail" condition inside the transaction: a
                // line may have been inserted between the read and this write.
                $written = $db->table('T_RCV_HEAD')
                    ->whereIn('id', $ids)
                    ->whereNull('deleted_at')
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                        ->from('T_RCV_DETAIL as d')
                        ->whereColumn('d.id_header', 'T_RCV_HEAD.id'))
                    ->update(['deleted_at' => $now, 'deleted_by' => self::MARKER, 'updated_at' => $now]);
            });
        }

        $this->line($apply ? "SOFT DELETED this run: {$written}" : 'WOULD SOFT DELETE: ' . count($accepted) . ' (dry run)');

        return [
            'accepted' => count($accepted),
            'refused' => count($refused),
            'skipped_type' => $skipped,
            'written' => $written,
        ];
    }

    /**
     * @param  array<int,string>  $codes
     * @return array<string,int>
     */
    private function countByDoc($db, string $table, string $column, array $codes): array
    {
        if (empty($codes)) {
            return [];
        }

        $rows = $db->table($table)
            ->whereIn($column, $codes)
            ->when(
                $db->getSchemaBuilder()->hasColumn($table, 'deleted_at'),
                fn ($q) => $q->whereNull('deleted_at')
            )
            ->groupBy($column)
            ->select($column, DB::raw('COUNT(*) AS N'))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->{$column}] = (int) $row->N;
        }

        return $out;
    }
}
