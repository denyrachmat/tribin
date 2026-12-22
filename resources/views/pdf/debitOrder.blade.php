<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Debit Order {{ $header->TRCV_RCVCD }}</title>
    <style>
        @page { margin: 12px 14px; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 9px; color: #000; }
        /* Header: no border, no background - the yellow box was a legacy app artifact. */
        .barcode { text-align: center; margin-bottom: 6px; }
        .plain { border: 0; }
        .vendor { margin-bottom: 8px; line-height: 1.35; }
        .vendor .label { display: inline-block; width: 70px; vertical-align: top; }
        .fields { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .fields td { border: 0; padding: 1px 0; vertical-align: top; }
        .fields .lbl { width: 70px; }
        .sep { width: 10px; }
        /* Only the item table carries a grid. */
        table.items { width: 100%; border-collapse: collapse; }
        table.items th, table.items td { border: 0.6px solid #000; padding: 2px 3px; }
        table.items th { font-weight: bold; text-align: center; }
        .r { text-align: right; }
        table.signs { width: 100%; border-collapse: collapse; margin-top: 14px; }
        table.signs td { border: 0; vertical-align: bottom; }
        .sign-cell { width: 40%; text-align: center; }
        .sign-gap { width: 20%; }
        .sign-space { height: 60px; }
        .sign-line { border-top: 0.6px solid #000; padding-top: 2px; white-space: pre; }

        .sign-role { font-size: 8px; }
        .c { text-align: center; }
    </style>
</head>
<body>
    <div class="barcode plain">
        <img src="data:image/png;base64,{{ $barcode }}" alt="barcode">
    </div>

    <div class="vendor plain">
        <div><span class="label">{{ $partyLabel }}</span>{{ $vendorName ?: '-' }}@if ($isReturn) <b>(RETUR)</b>@endif</div>
        @foreach ($vendorAddress as $line)
            <div><span class="label"></span>{{ $line }}</div>
        @endforeach
        <div><span class="label"></span>Tel:({{ $vendorTel ?: '-' }})</div>
        <div><span class="label"></span>Fax:({{ $vendorFax ?: '-' }})</div>
    </div>

    <table class="fields plain">
        <tr>
            <td class="lbl">Purchase Rep</td>
            <td>: {{ $purchaseRep ?: '-' }}</td>
            <td class="sep"></td>
            <td class="lbl">Schedule Date</td>
            <td>: {{ $scheduleDate ?: '-' }}</td>
        </tr>
        <tr>
            <td class="lbl">Debit Order</td>
            <td>: {{ $header->TRCV_RCVCD }}</td>
            <td class="sep"></td>
            <td class="lbl">Page</td>
            <td>: {{ $page }}</td>
        </tr>
        <tr>
            <td class="lbl"></td>
            <td></td>
            <td class="sep"></td>
            <td class="lbl">Printed</td>
            <td>: {{ $printedAt }}</td>
        </tr>
        <tr>
            <td class="lbl">Remark</td>
            <td colspan="4">: {{ ($header->TRCV_REMARK ?? '') ?: '-' }}</td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width:4%">L</th>
                <th style="width:15%">Item</th>
                <th style="width:31%">Description</th>
                <th style="width:8%">Ordered</th>
                <th style="width:9%">Received</th>
                <th style="width:13%">Price</th>
                <th style="width:6%">M</th>
                <th style="width:14%">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $i => $row)
                <tr>
                    <td class="c">{{ $loop->iteration }}</td>
                    <td>{{ $row->item_code }}</td>
                    <td>{{ $row->MITM_ITMNM }}</td>
                    <td class="r">{{ $row->ordered === null ? '-' : rtrim(rtrim(number_format((float) $row->ordered, 2, '.', ','), '0'), '.') }}</td>
                    <td class="r">{{ rtrim(rtrim(number_format((float) $row->quantity, 2, '.', ','), '0'), '.') }}</td>
                    <td class="r">{{ number_format((float) $row->unit_price, 2, '.', ',') }}</td>
                    <td class="c">{{ $row->MITM_STKUOM }}</td>
                    <td class="r">{{ number_format((float) $row->quantity * (float) $row->unit_price, 2, '.', ',') }}</td>
                </tr>
            @endforeach
            @php
                $totalQty = 0;
                $totalAmount = 0;
                foreach ($items as $row) {
                    $totalQty += (float) $row->quantity;
                    $totalAmount += (float) $row->quantity * (float) $row->unit_price;
                }
            @endphp
            <tr>
                <td colspan="3" class="r"><b>TOTAL</b></td>
                <td></td>
                <td class="r"><b>{{ rtrim(rtrim(number_format($totalQty, 2, '.', ','), '0'), '.') }}</b></td>
                <td></td>
                <td></td>
                <td class="r"><b>{{ number_format($totalAmount, 2, '.', ',') }}</b></td>
            </tr>
            @for ($f = 0; $f < $fillerRows; $f++)
                <tr>
                    <td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td>
                </tr>
            @endfor
        </tbody>
    </table>

    {{-- Two wet-signature blocks. Names come from the Receipt Approval block
         in Company > Company Profile; the empty space above the line is where
         the physical signature goes. A name that is not configured leaves the
         parentheses blank - no placeholder text. --}}
    <table class="signs plain">
        <tr>
            <td class="sign-cell">
                <div class="sign-space"></div>
                <div class="sign-line">( {{ $signPembuat ?: str_repeat(' ', 24) }} )</div>
                <div class="sign-role">Pembuat</div>
            </td>
            <td class="sign-gap"></td>
            <td class="sign-cell">
                <div class="sign-space"></div>
                <div class="sign-line">( {{ $signPenerima ?: str_repeat(' ', 24) }} )</div>
                <div class="sign-role">Diketahui{{ ($signRemarks ?? '') ? ' - ' . $signRemarks : '' }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
