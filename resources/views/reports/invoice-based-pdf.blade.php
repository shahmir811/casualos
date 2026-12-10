<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    @page { margin: 10mm 12mm; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 9px; color: #1D1D1F; background: #fff; }
    .header { margin-bottom: 14px; border-bottom: 1.5px solid #0071E3; padding-bottom: 8px; display: table; width: 100%; }
    .header-left { display: table-cell; vertical-align: middle; width: 80px; }
    .header-right { display: table-cell; vertical-align: middle; text-align: right; }
    .header h1 { font-size: 15px; font-weight: 700; color: #1D1D1F; }
    .header p { font-size: 9px; color: #6E6E73; margin-top: 2px; }
    .meta { font-size: 8px; color: #86868B; margin-top: 2px; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #1D1D1F; color: #FFFFFF; font-size: 7.5px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; padding: 5px 6px; border: 1px solid #1D1D1F; }
    th.right, td.right { text-align: right; }
    th.left, td.left { text-align: left; }
    td { padding: 5px 6px; border: 1px solid #D2D2D7; font-size: 8.5px; }
    tr:nth-child(even) td { background: #FAFAFA; }
    tfoot td { background: #E8E8ED !important; font-weight: 700; font-size: 8.5px; border: 1px solid #D2D2D7; }
    .muted { color: #86868B; }
    .cancelled-tag { color: #B91C1C; font-size: 7px; font-weight: 700; text-transform: uppercase; }
</style>
</head>
<body>

<div class="header">
    <div class="header-left">
        @if($logoDataUri)
        <img src="{{ $logoDataUri }}" style="height:40pt; width:auto; display:block;">
        @endif
    </div>
    <div class="header-right">
        <h1>Invoice Based Report</h1>
        <p>
            Casualite · All catalogues
            · Order # {{ $filters['from'] ?? 'start' }} to {{ $filters['to'] ?? 'latest' }}
            · {{ $filters['sort'] === 'desc' ? 'Descending' : 'Ascending' }}
        </p>
        <p class="meta">Generated: {{ now()->format('d M Y, h:i A') }}</p>
    </div>
</div>

<table>
    <thead>
        <tr>
            <th class="left">Sr#</th>
            <th class="left">Order #</th>
            <th class="left">Order Date</th>
            <th class="left">Volume Name</th>
            <th class="left">Customer</th>
            <th class="left">City</th>
            <th class="right">Total Qty Suits</th>
            <th class="right">Rate</th>
            <th class="right">Total Bill</th>
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $i => $row)
        <tr>
            <td class="muted">{{ $i + 1 }}</td>
            <td>
                {{ $row->order_number }}
                @if($row->cancelled)<span class="cancelled-tag"> Cancelled</span>@endif
            </td>
            <td class="muted">{{ $row->order_date->format('d M Y') }}</td>
            <td>{{ $row->catalogue_name }}</td>
            <td>{{ $row->customer_name }}</td>
            <td>{{ $row->city }}</td>
            <td class="right">{{ number_format($row->qty) }}</td>
            <td class="right">{{ $row->rate !== null ? number_format($row->rate) : '—' }}</td>
            <td class="right">{{ number_format($row->bill, 0) }}</td>
        </tr>
        @empty
        <tr><td colspan="9" class="muted" style="text-align:center; padding:20px;">No orders found for this range.</td></tr>
        @endforelse
    </tbody>
    @if($rows->count())
    <tfoot>
        <tr>
            <td colspan="6" class="right">{{ 'TOTAL (' . number_format($totals->orders) . ' ' . Str::plural('order', $totals->orders) . ($totals->cancelled ? ', ' . $totals->cancelled . ' cancelled' : '') . ')' }}</td>
            <td class="right">{{ number_format($totals->qty) }}</td>
            <td></td>
            <td class="right">{{ number_format($totals->bill, 0) }}</td>
        </tr>
    </tfoot>
    @endif
</table>

</body>
</html>
