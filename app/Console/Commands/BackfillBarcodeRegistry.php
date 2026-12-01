<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Register ledger barcodes that never reached the barcode registry.
 *
 * Stock take (and older flows: SA, TRF-INC, INC-SHP) wrote C_ITRN.id_reff but
 * no T_RCV_BC_DETAIL row, so Incoming Barcode - which reads the registry - does
 * not list them. This command writes the missing rows. Dry-run by default.
 *
 * Only barcodes carrying exactly ONE item are registered. A barcode covering
 * several items cannot be represented: the registry has no item column and the
 * screen guesses the item from T_RCV_DETAIL (NULL for stock take) or falls back
 * to `C_ITRN ORDER BY id DESC LIMIT 1`, which would show an arbitrary item.
 * Those are printed under SKIPPED_MULTI_ITEM and left alone.
 *
 * Every written row is stamped TRCVBC_ORIGIN='BACKFILL', so the whole batch can
 * be undone with:
 *   DELETE FROM T_RCV_BC_DETAIL WHERE TRCVBC_ORIGIN = 'BACKFILL';
 */
class BackfillBarcodeRegistry extends Command
{
    /** Origin stamped on rows written by this command (rollback marker). */
    public const ORIGIN = 'BACKFILL';

    protected $signature = 'inventory:backfill-barcode-registry
        {--apply : Actually write the registry rows (default is a dry run)}
        {--schema= : Company connection alias (connect_jos_retail) or database name (jatpower_jos_retail); default: every configured CG}';

    protected $description = 'Backfill T_RCV_BC_DETAIL from C_ITRN.id_reff (single-item barcodes only)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $connections = $this->targetConnections($this->option('schema'));

        if (empty($connections)) {
            $this->error('No company connection matched --schema=' . ($this->option('schema') ?? '(none)'));

            return self::FAILURE;
        }

        $this->line($apply ? 'MODE: APPLY (rows will be written)' : 'MODE: DRY RUN (nothing written; pass --apply)');

        $totals = ['written' => 0, 'skipped' => 0, 'already' => 0];

        foreach ($connections as $cg) {
            $result = $this->processSchema($cg, $apply);
            $totals['written'] += $result['written'];
            $totals['skipped'] += count($result['multi']);
            $totals['already'] += $result['already'];
        }

        $this->newLine();
        $this->line(sprintf(
            'TOTAL: written=%d already_registered=%d skipped_multi_item=%d',
            $totals['written'],
            $totals['already'],
            $totals['skipped']
        ));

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
     * @return array{written:int, already:int, multi:array}
     */
    private function processSchema(string $cg, bool $apply): array
    {
        $ledger = DB::connection($cg)->table('C_ITRN')
            ->whereNotNull('id_reff')
            ->where('id_reff', '<>', '')
            ->whereNull('deleted_at')
            ->groupBy('id_reff')
            ->select(
                'id_reff',
                DB::raw('SUM(CITRN_ITMQT) AS QTY'),
                DB::raw('COUNT(DISTINCT CITRN_ITMCD) AS ITEM_COUNT'),
                DB::raw('MIN(id) AS REF_ID'),
                DB::raw('GROUP_CONCAT(DISTINCT CITRN_ITMCD ORDER BY CITRN_ITMCD) AS ITEMS')
            )
            ->orderBy('id_reff')
            ->get();

        // A barcode whose stock nets to zero is spent; it must not be registered
        // as if it still held stock.
        $ledger = $ledger->filter(fn ($r) => abs((float) $r->QTY) > 0.0001);

        $registered = DB::connection($cg)->table('T_RCV_BC_DETAIL')
            ->pluck('TRCVBC_BCCD')
            ->flip();

        $pending = [];
        $multi = [];
        $already = 0;

        foreach ($ledger as $row) {
            if (isset($registered[$row->id_reff])) {
                $already++;
                continue;
            }
            if ((int) $row->ITEM_COUNT > 1) {
                $multi[] = $row;
                continue;
            }
            $pending[] = $row;
        }

        // Doc number comes from the ledger row the registry row points at.
        $docno = [];
        if (!empty($pending)) {
            $docno = DB::connection($cg)->table('C_ITRN')
                ->whereIn('id', array_map(fn ($r) => $r->REF_ID, $pending))
                ->pluck('CITRN_DOCNO', 'id')
                ->all();
        }

        $written = 0;
        if ($apply && !empty($pending)) {
            $now = date('Y-m-d H:i:s');
            DB::connection($cg)->transaction(function () use ($cg, $pending, $docno, $now, &$written) {
                foreach ($pending as $row) {
                    // Re-check inside the transaction: another run may have
                    // registered the same barcode in between.
                    $exists = DB::connection($cg)->table('T_RCV_BC_DETAIL')
                        ->where('TRCVBC_BCCD', $row->id_reff)
                        ->exists();
                    if ($exists) {
                        continue;
                    }

                    DB::connection($cg)->table('T_RCV_BC_DETAIL')->insert([
                        'TRCVBC_BCCD' => $row->id_reff,
                        'TRCVBC_DOCNO' => $docno[$row->REF_ID] ?? null,
                        'TRCVBC_BCQT' => (int) round((float) $row->QTY),
                        'TRCVBC_DETID' => null,
                        'TRCVBC_ORIGIN' => self::ORIGIN,
                        'TRCVBC_REF' => $row->REF_ID,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $written++;
                }
            });
        }

        $this->newLine();
        $this->line(sprintf(
            '== %s (%s) ledger_bc=%d missing_in_registry=%d already_registered=%d to_write=%d multi_item=%d',
            $cg,
            config("database.connections.{$cg}.database"),
            $ledger->count(),
            count($pending) + count($multi),
            $already,
            count($pending),
            count($multi)
        ));

        if (!empty($pending)) {
            $this->table(
                ['barcode', 'item', 'qty', 'docno', 'ref_id'],
                array_map(fn ($r) => [
                    $r->id_reff,
                    $r->ITEMS,
                    (int) round((float) $r->QTY),
                    $docno[$r->REF_ID] ?? '-',
                    $r->REF_ID,
                ], $pending)
            );
        }

        if (!empty($multi)) {
            $this->warn('SKIPPED_MULTI_ITEM (' . count($multi) . ') - one barcode, several items; needs a separate fix:');
            $this->table(
                ['barcode', 'items', 'qty', 'ref_id'],
                array_map(fn ($r) => [
                    $r->id_reff,
                    $r->ITEMS,
                    (int) round((float) $r->QTY),
                    $r->REF_ID,
                ], $multi)
            );
        }

        $this->line($apply
            ? "WRITTEN this run: {$written}"
            : 'WOULD WRITE: ' . count($pending) . ' (dry run)');

        return ['written' => $written, 'already' => $already, 'multi' => $multi];
    }
}
