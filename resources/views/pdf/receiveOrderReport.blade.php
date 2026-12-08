<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <style type="text/css">
        @page {
            margin: 15mm 12mm 15mm 12mm;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 8px;
            color: #000;
        }

        .title {
            text-align: center;
            font-size: 15px;
            font-weight: bold;
            padding-bottom: 2px;
        }

        .period {
            text-align: center;
            font-size: 10px;
            padding-bottom: 1px;
        }

        .printed {
            text-align: center;
            font-size: 8px;
            padding-bottom: 8px;
        }

        /* Lines only inside the table; the header above has no box. */
        table.items {
            width: 100%;
            border-collapse: collapse;
        }

        table.items thead {
            display: table-header-group;
        }

        table.items th {
            font-size: 8px;
            font-weight: bold;
            text-align: center;
            padding: 3px 3px;
            border: 1px solid #000;
            background-color: #eee;
        }

        table.items td {
            font-size: 8px;
            padding: 2px 3px;
            border: 1px solid #000;
            vertical-align: top;
        }

        .c {
            text-align: center;
        }

        .r {
            text-align: right;
            white-space: nowrap;
        }

        .nw {
            white-space: nowrap;
        }

        .b {
            font-weight: bold;
        }

        .empty {
            padding: 12px 3px;
            text-align: center;
        }
    </style>
</head>

@php
    // Formatting only: subtotals and grand totals arrive already summed from the
    // controller, so the view never adds money on its own.
    $money = fn ($n) => number_format((float) $n, 0, ',', '.');
    $qtyFmt = fn ($n) => number_format((float) $n, 2, ',', '.');
@endphp

<body>
    <div class="title">{{ $header }}</div>
    <div class="period">Periode: {{ \App\Support\Formatter::date($dateFrom) }} s/d {{ \App\Support\Formatter::date($dateTo) }}</div>
    <div class="printed">Dicetak: {{ $printedAt }}</div>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 4%">No</th>
                <th style="width: 14%">No Dokumen</th>
                <th style="width: 9%">Tgl Terima</th>
                <th style="width: 18%">Customer</th>
                <th style="width: 11%">Kode Item</th>
                <th style="width: 20%">Nama Item</th>
                <th style="width: 6%">Qty</th>
                <th style="width: 8%">Harga (Rp)</th>
                <th style="width: 10%">Jumlah (Rp)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($documents as $doc)
                @foreach($doc['lines'] as $i => $line)
                    <tr>
                        {{-- Document columns print once, on the document's first item line. --}}
                        <td class="c">{{ $i === 0 ? $doc['no'] : '' }}</td>
                        <td class="nw">{{ $i === 0 ? $doc['doc'] : '' }}</td>
                        <td class="c nw">{{ $i === 0 ? \App\Support\Formatter::date($doc['date']) : '' }}</td>
                        <td>{{ $i === 0 ? $doc['cust'] : '' }}</td>
                        <td class="nw">{{ $line['itmcd'] }}</td>
                        <td>{{ $line['itmnm'] }}</td>
                        <td class="r">{{ $qtyFmt($line['qty']) }}</td>
                        <td class="r">{{ $money($line['price']) }}</td>
                        <td class="r">{{ $money($line['amount']) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td class="b" colspan="6" style="text-align: right">Subtotal {{ $doc['doc'] }}</td>
                    <td class="b r">{{ $qtyFmt($doc['qty']) }}</td>
                    <td class="b r"></td>
                    <td class="b r">{{ $money($doc['amount']) }}</td>
                </tr>
            @empty
                <tr>
                    <td class="empty" colspan="9">Tidak ada data penerimaan pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
        @if(count($documents) > 0)
            <tfoot>
                <tr>
                    <td class="b" colspan="6" style="text-align: right">GRAND TOTAL</td>
                    <td class="b r">{{ $qtyFmt($grandQty) }}</td>
                    <td class="b r"></td>
                    <td class="b r">{{ $money($grandAmount) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</body>

</html>
