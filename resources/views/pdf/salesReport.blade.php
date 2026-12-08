<style>
  body {
    font-family: Helvetica, Arial, sans-serif;
    font-size: 10px;
  }

  table.tg {
    width: 100%;
    border-collapse: collapse;
    table-layout: auto;
  }

  .tg th,
  .tg td {
    border: 1px solid #000;
    padding: 4px;
    vertical-align: top;
    word-break: break-word;
  }

  .text-left {
    text-align: left;
  }

  .text-right {
    text-align: right;
  }

  .text-center {
    text-align: center;
  }

  .nowrap {
    white-space: nowrap;
  }

  .group-title {
    font-size: 12px;
    font-weight: bold;
    padding: 6px 0;
  }

  .tg .cell {
    font-size: 7px;
    vertical-align: top;
  }

  .tg .cell-bold {
    font-size: 7px;
    font-weight: bold;
  }

  thead { display: table-header-group; }

  /* Approval jangan pecah */
  .approval-wrap {
    page-break-inside: avoid;
    margin-top: 2em;
  }

  /* Section title biar konsisten */
  .section-header {
    font-size: 18px;
    font-weight: bold;
    text-align: center;
    margin: 12px 0 6px 0;
  }

  .section-divider {
    border-top: 2px solid #000;
    margin: 6px 0 10px 0;
  }

  .section-title-th{
    font-size: 18px;
    font-weight: bold;
    text-align: center;
    padding: 8px 0;
    border: 0 !important;
  }

  .section-title-line{
    border-top: 2px solid #000 !important;
    padding: 0 !important;
    height: 0;
  }
</style>

@php
  // ---------- Flatten helper ----------
  $flatten = function ($sectionData) {
    $flat = [];
    if (!empty($sectionData)) {
      foreach ($sectionData as $cat => $usages) {
        foreach ($usages as $usage => $rows) {
          foreach ($rows as $r) {
            $flat[] = ['cat' => $cat, 'usage' => $usage, 'r' => $r];
          }
        }
      }
    }
    return $flat;
  };

  // Column count lives in one place: every group-title / section / grand-total
  // colspan depends on it, and a hand-edited number drifts the moment a column is
  // added. 16 while the Cabang column is shown, otherwise 15.
  $showBranchColumn = $showBranchColumn ?? false;
  $COLS = 15 + ($showBranchColumn ? 1 : 0);

  // Helper render list rows (flat). Closures do not inherit the enclosing scope, so
  // anything read inside must be passed in explicitly. $catSubs is the controller's
  // $meta['catsub'][SECTION] rollup: the blade prints *_fmt only, never sums money.
  $renderFlatRows = function ($rows, $catSubs = []) use ($showBranchColumn, $COLS) {
    $prevCat = null;
    $prevUsage = null;
    $last = count($rows) - 1;

    foreach ($rows as $i => $item) {
      $cat = $item['cat'];
      $usage = $item['usage'];
      $r = $item['r'];

      if ($cat !== $prevCat) {
        echo '<tr><td class="text-center group-title" colspan="' . $COLS . '">' . e($cat) . '</td></tr>';
        $prevUsage = null;
      }
      if ($usage !== $prevUsage) {
        echo '<tr><td class="text-left group-title" colspan="' . $COLS . '">' . e($usage) . '</td></tr>';
      }

      echo '<tr>';
      echo '<td class="cell nowrap text-left">' . e($r['MITM_ITMCD'] ?? '') . '</td>';
      echo '<td class="cell text-left">' . e($r['MITM_ITMNM'] ?? '') . '</td>';
      echo '<td class="cell nowrap text-left">' . e($r['TDLVORDDETA_DLVCD'] ?? '') . '</td>';
      if ($showBranchColumn) {
        echo '<td class="cell nowrap text-left">' . e($r['branch_name'] ?? $r['TSLO_BRANCH'] ?? '') . '</td>';
      }
      echo '<td class="cell text-left">' . e($r['TQUO_PROJECT_LOCATION'] ?? '') . '</td>';
      echo '<td class="cell text-left">' . e($r['driver_name'] ?? '') . '</td>';
      echo '<td class="cell text-left">' . e($r['operator_name'] ?? '') . '</td>';
      echo '<td class="cell text-left">' . e($r['MCUS_CUSNM'] ?? '') . '</td>';
      echo '<td class="cell nowrap text-right">' . e($r['qty_fmt'] ?? 'Rp 0') . '</td>';
      echo '<td class="cell nowrap text-right">' . e($r['disc_fmt'] ?? 'Rp 0') . '</td>';
      echo '<td class="cell nowrap text-right">' . e($r['tax_fmt'] ?? 'Rp 0') . '</td>';
      echo '<td class="cell nowrap text-right">' . e($r['total_fmt'] ?? 'Rp 0') . '</td>';
      echo '<td class="cell text-left">' . e($r['payment_status'] ?? '') . '</td>';
      echo '<td class="cell text-left">' . e($r['name'] ?? '') . '</td>';
      echo '<td class="cell nowrap text-left">' . e($r['period_fr_fmt'] ?? '-') . '</td>';
      echo '<td class="cell nowrap text-left">' . e($r['period_to_fmt'] ?? '-') . '</td>';
      echo '</tr>';

      // Per-category subtotal: after the category's last data row, before the next
      // category's title. Same row shape as Grand Total (8:7 label, 4 money, 4 spacer).
      if ($i === $last || $rows[$i + 1]['cat'] !== $cat) {
        $cs = $catSubs[$cat] ?? [];
        echo '<tr>';
        echo '<td class="cell-bold text-left" colspan="' . ($showBranchColumn ? 8 : 7) . '">Subtotal ' . e($cat) . '</td>';
        echo '<td class="cell-bold nowrap text-right">' . e($cs['qty_fmt'] ?? 'Rp 0') . '</td>';
        echo '<td class="cell-bold nowrap text-right">' . e($cs['disc_fmt'] ?? 'Rp 0') . '</td>';
        echo '<td class="cell-bold nowrap text-right">' . e($cs['tax_fmt'] ?? 'Rp 0') . '</td>';
        echo '<td class="cell-bold nowrap text-right">' . e($cs['total_fmt'] ?? 'Rp 0') . '</td>';
        echo '<td colspan="4"></td>';
        echo '</tr>';
      }

      $prevCat = $cat;
      $prevUsage = $usage;
    }
  };

  $renderTableHeader = function () use ($showBranchColumn) {
    echo '<thead><tr>';
    echo '<th class="cell nowrap">Item Code</th>';
    echo '<th class="cell">Item Name</th>';
    echo '<th class="cell nowrap">No Nota</th>';
    if ($showBranchColumn) {
      echo '<th class="cell nowrap">Cabang</th>';
    }
    echo '<th class="cell">Lokasi</th>';
    echo '<th class="cell">Sopir</th>';
    echo '<th class="cell">Operator</th>';
    echo '<th class="cell">Perusahaan</th>';
    echo '<th class="cell nowrap">Jumlah</th>';
    echo '<th class="cell nowrap">Disc</th>';
    echo '<th class="cell nowrap">Pajak</th>';
    echo '<th class="cell nowrap">Total</th>';
    echo '<th class="cell nowrap">Status Bayar</th>';
    echo '<th class="cell nowrap">Marketing</th>';
    echo '<th class="cell nowrap">Tgl Awal</th>';
    echo '<th class="cell nowrap">Tgl Akhir</th>';
    echo '</tr></thead>';
  };
@endphp

{{-- ===== HEADER ===== --}}
<div style="text-align: center">
  <div style="font-size: 32px;padding-bottom: 15px">
    <span style="text-decoration: underline;"><strong>{{ $header }}</strong></span>
  </div>
  <div style="font-size: 16px;padding-bottom: 4px"><strong>{{ $subHeader }}</strong></div>
  <div style="font-size: 13px;padding-bottom: 10px"><strong>{{ $addr }}</strong></div>
</div>

<hr>

<div style="text-align: center;">
  <div style="font-weight: bold; font-size: 16px;">Sales Report by Category</div>
  <div style="font-weight: bold;">
    @if(!empty($periodLabel))
      Periode: {{ $periodLabel }}
    @else
      From {{\App\Support\Formatter::date($dateRange[0] ?? null)}} to {{\App\Support\Formatter::date($dateRange[1] ?? null)}}
    @endif
  </div>
  @if(!empty($branchLabel))
    <div style="font-weight: bold;">Cabang: {{ $branchLabel }}</div>
  @endif
</div>

<hr>

{{-- ===================== BRANCH GROUPS ===================== --}}
{{-- Satu grup per cabang saat "Semua Cabang" (masing-masing mulai halaman baru),
     atau satu grup tanpa label saat satu cabang difilter. Header perusahaan di
     atas tidak diulang; APPROVAL tetap sekali di akhir. --}}
@php $firstGroup = true; @endphp
@foreach(($branchGroups ?? []) as $g)
  @php
    $gData = $g['data'] ?? [];
    $gMeta = $g['meta'] ?? [];
    $flatBaru = $flatten($gData['BARU'] ?? []);
    $flatPerpanjangan = $flatten($gData['PERPANJANGAN'] ?? []);
    // Grup tanpa baris tidak menghasilkan halaman kosong.
    $hasRows = count($flatBaru) > 0 || count($flatPerpanjangan) > 0;
  @endphp

  @continue(!$hasRows)

  {{-- Page break sits on the label itself: Dompdf honours page-break-before on a
       non-empty block. A group with no label only happens when a single branch is
       filtered, i.e. the one-group case, so nothing is printed for it. --}}
  @if(!empty($g['label']))
    <div style="font-weight: bold; font-size: 14px; padding: 8px 0;{{ $firstGroup ? '' : ' page-break-before: always;' }}">Cabang: {{ $g['label'] }}</div>
  @endif
  @php $firstGroup = false; @endphp

@if(count($flatBaru) > 0)
  <table class="tg">
    <thead>
      {{-- Judul section: ini akan repeat kalau tabel lanjut page berikutnya --}}
      <tr>
        <th colspan="{{ $COLS }}" class="section-title-th">BARU</th>
      </tr>
      <tr>
        <th colspan="{{ $COLS }}" class="section-title-line"></th>
      </tr>

      {{-- Header kolom --}}
      <tr>
        <th class="cell nowrap">Item Code</th>
        <th class="cell">Item Name</th>
        <th class="cell nowrap">No Nota</th>
        @if($showBranchColumn)
          <th class="cell nowrap">Cabang</th>
        @endif
        <th class="cell">Lokasi</th>
        <th class="cell">Sopir</th>
        <th class="cell">Operator</th>
        <th class="cell">Perusahaan</th>
        <th class="cell nowrap">Jumlah</th>
        <th class="cell nowrap">Disc</th>
        <th class="cell nowrap">Pajak</th>
        <th class="cell nowrap">Total</th>
        <th class="cell nowrap">Status Bayar</th>
        <th class="cell nowrap">Marketing</th>
        <th class="cell nowrap">Tgl Awal</th>
        <th class="cell nowrap">Tgl Akhir</th>
      </tr>
    </thead>

    <tbody>
      @php $renderFlatRows($flatBaru, $gMeta['catsub']['BARU'] ?? []); @endphp

      <tr>
        <td class="cell-bold text-left" colspan="{{ $showBranchColumn ? 8 : 7 }}">Grand Total</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['BARU']['grand']['qty_fmt'] }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['BARU']['grand']['disc_fmt'] ?? 'Rp 0' }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['BARU']['grand']['tax_fmt'] }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['BARU']['grand']['total_fmt'] }}</td>
        <td colspan="4"></td>
      </tr>
    </tbody>
  </table>
@endif


{{-- ===================== PERPANJANGAN (HEAD) ===================== --}}
{{-- ===================== PERPANJANGAN ===================== --}}
@if(count($flatPerpanjangan) > 0)
  <table class="tg">
    <thead>
      <tr>
        <th colspan="{{ $COLS }}" class="section-title-th">PERPANJANGAN</th>
      </tr>
      <tr>
        <th colspan="{{ $COLS }}" class="section-title-line"></th>
      </tr>

      <tr>
        <th class="cell nowrap">Item Code</th>
        <th class="cell">Item Name</th>
        <th class="cell nowrap">No Nota</th>
        @if($showBranchColumn)
          <th class="cell nowrap">Cabang</th>
        @endif
        <th class="cell">Lokasi</th>
        <th class="cell">Sopir</th>
        <th class="cell">Operator</th>
        <th class="cell">Perusahaan</th>
        <th class="cell nowrap">Jumlah</th>
        <th class="cell nowrap">Disc</th>
        <th class="cell nowrap">Pajak</th>
        <th class="cell nowrap">Total</th>
        <th class="cell nowrap">Status Bayar</th>
        <th class="cell nowrap">Marketing</th>
        <th class="cell nowrap">Tgl Awal</th>
        <th class="cell nowrap">Tgl Akhir</th>
      </tr>
    </thead>

    <tbody>
      @php $renderFlatRows($flatPerpanjangan, $gMeta['catsub']['PERPANJANGAN'] ?? []); @endphp

      <tr>
        <td class="cell-bold text-left" colspan="{{ $showBranchColumn ? 8 : 7 }}">Grand Total</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['PERPANJANGAN']['grand']['qty_fmt'] }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['PERPANJANGAN']['grand']['disc_fmt'] ?? 'Rp 0' }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['PERPANJANGAN']['grand']['tax_fmt'] }}</td>
        <td class="cell-bold nowrap text-right">{{ $gMeta['PERPANJANGAN']['grand']['total_fmt'] }}</td>
        <td colspan="4"></td>
      </tr>
    </tbody>
  </table>
@endif

@endforeach


{{-- ===================== APPROVAL (SELALU TAMPIL) ===================== --}}
<div class="approval-wrap">
  <table class="group-title" style="width:100%;text-align:center;border:0;">
    <tr>
      @foreach ($approvalList as $approval)
        <td style="height: 60px">{{ $approval['remarks'] ?? '' }}</td>
      @endforeach
    </tr>
    <tr>
      <td colspan="{{ max(count($approvalList), 1) }}">&nbsp;</td>
    </tr>
    <tr>
      <td colspan="{{ max(count($approvalList), 1) }}">&nbsp;</td>
    </tr>
    <tr>
      <td colspan="{{ max(count($approvalList), 1) }}">&nbsp;</td>
    </tr>
    <tr>
      @foreach ($approvalList as $approval)
        <td>{{ $approval['name'] ?? '' }}</td>
      @endforeach
    </tr>
  </table>
</div>