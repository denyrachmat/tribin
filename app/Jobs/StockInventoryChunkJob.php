<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

use App\Models\M_ITM;
use App\Models\C_ITRN;
use Illuminate\Support\Facades\DB;
use App\Traits\LocationTraits;
use Illuminate\Http\Request;
use App\Http\Controllers\PriceBuyController;
use App\Events\StockTakeProgress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

class StockInventoryChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, LocationTraits;

    public int $timeout = 900; // chunk bisa lebih lama, sesuaikan
    public int $tries = 3;

    private string $date;
    private string $id;
    private bool $isUpdateItem;
    private string $conn;
    private array $rows;
    private array $user;

    public function __construct($date, $id, $isUpdateItem, $conn, array $rows, array $user)
    {
        date_default_timezone_set('Asia/Jakarta');
        $this->date = $date;
        $this->id = $id;
        $this->isUpdateItem = (bool) $isUpdateItem;
        $this->conn = $conn;
        $this->rows = $rows;
        $this->user = $user;
        logger('StockInventoryChunkJob - Processing chunk with ' . count($this->rows) . ' rows.');
    }

    public function handle(): void
    {
        try {
            logger('StockInventoryChunkJob - Started processing chunk. Date: ' . $this->date . ', ID: ' . $this->id . ', isUpdateItem: ' . ($this->isUpdateItem ? 'true' : 'false') . ', Connection: ' . $this->conn);

            $validRows = collect($this->rows)
                ->filter(fn($row) => !empty($row[0]) || !empty($row[1]))
                // dedupe: keep last row per (item, location) so the same pair nested-by-chunk
                // is not adjusted multiple times against the live V_STOCK_CHECK view
                ->reverse()
                ->unique(fn($row) => ($row[0] ?? '') . '|' . ($row[5] ?? ''))
                ->reverse()
                ->values();

            $totalRowsKey = 'stocktake_total_' . $this->id;
            $currentRowKey = 'stocktake_current_' . $this->id;
            $total = Cache::get($totalRowsKey, $validRows->count());
            $chunkTotal = $validRows->count();

            $stkDocNo = (string) DB::connection($this->conn)
                ->table('T_RCV_HEAD')
                ->where('id', $this->id)
                ->value('TRCV_DOCNO');

            foreach ($validRows as $row) {
                $current = Cache::increment($currentRowKey);
                $itemCode = $row[0] ?? 'unknown';

                try {
                    // === STOCK-TAKE ADJUSTMENT (per row) ===
                    $itemCode = $row[0] ?? '';
                    $loc = $row[5] ?? '';
                    $targetQty = (float) ($row[2] ?? 0);
                    $price = (float) ($row[3] ?? 0);

                    if ($targetQty < 0) {
                        throw new \InvalidArgumentException('Qty cannot be negative');
                    }

                    $cekItem = M_ITM::on($this->conn)
                        ->where('MITM_ITMCD', $row[0])
                        ->first();

                    if ($this->isUpdateItem === true && empty($cekItem)) {
                        M_ITM::on($this->conn)->updateOrCreate([
                            'MITM_ITMCD' => $row[0]
                        ], [
                            'MITM_ITMCD' => $row[0],
                            'MITM_ITMNM' => $row[1] ?? '',
                            'MITM_STKUOM' => $row[6] ?? '',
                            'MITM_BRANCH' => $this->user['branch'] ?? ''
                        ]);
                        $cekItem = M_ITM::on($this->conn)->where('MITM_ITMCD', $row[0])->first();
                    }

                    if (empty($cekItem)) {
                        logger('StockInventoryChunkJob - Item code ' . $itemCode . ' not found in M_ITM. Skipping row.');
                        throw new \RuntimeException('Item not found in M_ITM');
                    }

                    // REPLACE prior staged rows for this item+loc in this batch, so a
                    // re-upload overwrites the counted target instead of stacking.
                    DB::connection($this->conn)->table('T_STK_STAGE')
                        ->where('STK_DOCNO', $stkDocNo)
                        ->where('STK_ITMCD', $itemCode)
                        ->where('STK_LOC', $loc)
                        ->where('STK_STATE', 0)
                        ->delete();

                    // Stage the COUNTED TARGET only. The stock ledger is not touched
                    // here: approveStockTake() recomputes the diff against live stock
                    // at approval time and posts the ADJ rows. Writing C_ITRN here
                    // would change stock before anyone approved it, and would leave
                    // the review screen empty because it reads T_STK_STAGE.
                    DB::connection($this->conn)->table('T_STK_STAGE')->insert([
                        'STK_DOCNO'    => $stkDocNo,
                        'STK_HEADID'   => (int) $this->id,
                        'STK_ITMCD'    => $itemCode,
                        'STK_ITMNM'    => $row[1] ?? '',
                        'STK_LOC'      => $loc,
                        'STK_TARGET'   => $targetQty,
                        'STK_PRC_BUY'  => $price,
                        'STK_PRC_SELL' => (float) ($row[4] ?? 0),
                        'STK_UOM'      => $row[6] ?? '',
                        'STK_BRANCH'   => $this->user['branch'] ?? '',
                        'STK_STATE'    => 0,
                        'created_by'   => $this->user['nick_name'] ?? null,
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]);

                    logger(sprintf('StockInventoryChunkJob - Staged %s loc %s target=%s (awaiting approval)', $itemCode, $loc, $targetQty));

                    // Update price beli per item jika ada harga di kolom price
                    if (!empty($row[3]) && $row[3] > 0) {
                        $priceData = [
                            'MITMBPRC_ITMCD' => $row[0],
                            'MITMBPRC_PRC' => (float) $row[3],
                            'MITMSPRC_PRC' => (float) $row[4],
                            'MITMSPRC_TYPE' => 'RTL',
                            'MITMBPRC_STARTDT' => $this->date,
                            'MITMBPRC_ENDDT' => '',
                            'MITMBPRC_ACTIVE' => 'Y',
                            'MITMBPRC_CG' => $this->conn,
                            'MITMBPRC_BRANCH' => $this->user['branch'] ?? '',
                            'created_by' => $this->user['nick_name'] ?? '',
                        ];

                        logger(json_encode($priceData));

                        $controller = new PriceBuyController();
                        $request = new Request($priceData);
                        $controller->store($request);
                    }

                    // === END logic per row ===

                    event(new StockTakeProgress(
                        (int) $this->id,
                        $current,
                        $total,
                        $itemCode,
                        'ok'
                    ));

                } catch (\Exception $rowEx) {
                    logger('StockInventoryChunkJob - Error processing item ' . $itemCode . ': ' . $rowEx->getMessage());

                    event(new StockTakeProgress(
                        (int) $this->id,
                        $current,
                        $total,
                        $itemCode,
                        'error',
                        $rowEx->getMessage()
                    ));
                }
            }

            $this->handoverIfDrained();
        } catch (\Exception $e) {
            logger('StockInventoryChunkJob - Error processing chunk. Date: ' . $this->date . ', ID: ' . $this->id . '. Error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Flip DRAFT -> PENDING_APPROVAL when the last chunk of a batch finishes.
     *
     * The controller only flips synchronously when the whole import ran with no
     * queue; with a worker every upload left the header stuck on DRAFT, so the
     * approval screen (which filters PENDING_APPROVAL) never listed it.
     * The worker runs one process (numprocs=1), so an empty stockTake list here
     * means this was the last chunk. markStockTakePending() owns the flip and
     * is idempotent, so a straggler chunk calling it again does nothing.
     */
    protected function handoverIfDrained(): void
    {
        if (Queue::size('stockTake') > 0) {
            return;
        }

        app(\App\Http\Controllers\InventoryController::class)
            ->markStockTakePending((string) $this->id, $this->conn, $this->user['nick_name'] ?? null);
    }

    public function failed(\Throwable $e): void
    {
        logger('StockInventoryChunkJob FAILED: ' . $e->getMessage());
    }
}
