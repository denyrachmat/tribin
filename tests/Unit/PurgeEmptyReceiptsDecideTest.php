<?php

namespace Tests\Unit;

use App\Console\Commands\PurgeEmptyReceipts;
use Tests\TestCase;

/**
 * Pure classification guard for inventory:purge-empty-receipts.
 *
 * No database: only decide()/kindOf() - the pair that decides whether a header
 * is safe to soft-delete. A regression here means a header that still owns a
 * stock mutation or a barcode gets deleted, which is not undoable by intuition.
 */
class PurgeEmptyReceiptsDecideTest extends TestCase
{
    private function rcv(string $rcvcd, ?string $docno = null): object
    {
        return (object) ['id' => 1, 'TRCV_RCVCD' => $rcvcd, 'TRCV_DOCNO' => $docno];
    }

    public function test_kind_comes_from_either_code_column(): void
    {
        $this->assertSame('adj', PurgeEmptyReceipts::kindOf($this->rcv('ADJ-20261201-1643')));
        $this->assertSame('stk', PurgeEmptyReceipts::kindOf($this->rcv('STK-20260205')));
        $this->assertSame('stk', PurgeEmptyReceipts::kindOf($this->rcv('0018/JAT/RCV/VII/2025', 'STK-20260205')));
        $this->assertSame('ghost', PurgeEmptyReceipts::kindOf($this->rcv('0018/JAT/RCV/VII/2025')));
        $this->assertSame('ghost', PurgeEmptyReceipts::kindOf($this->rcv('0018/JAT/RCV/VII/2025', null)));
    }

    public function test_clean_header_is_deletable(): void
    {
        $v = PurgeEmptyReceipts::decide($this->rcv('0018/JAT/RCV/VII/2025'), 0, 0);

        $this->assertSame('ghost', $v['kind']);
        $this->assertSame('delete', $v['action']);
    }

    public function test_stock_mutation_blocks_deletion(): void
    {
        $v = PurgeEmptyReceipts::decide($this->rcv('ADJ-20261201-1643'), 1, 0);

        $this->assertSame('refuse', $v['action']);
        $this->assertStringContainsString('C_ITRN=1', $v['reason']);
    }

    public function test_barcode_row_blocks_deletion(): void
    {
        $v = PurgeEmptyReceipts::decide($this->rcv('STK-ZZPROBE-093527'), 0, 1);

        $this->assertSame('refuse', $v['action']);
        $this->assertStringContainsString('BC=1', $v['reason']);
    }

    public function test_both_traces_block_deletion(): void
    {
        $v = PurgeEmptyReceipts::decide($this->rcv('ADJ-20261124-1051'), 3, 2);

        $this->assertSame('refuse', $v['action']);
        $this->assertStringContainsString('C_ITRN=3+BC=2', $v['reason']);
    }
}
