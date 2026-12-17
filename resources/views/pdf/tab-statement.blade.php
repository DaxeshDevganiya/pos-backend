<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #222; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    table { width: 100%; border-collapse: collapse; margin-top: 12px; }
    th, td { padding: 6px; border-bottom: 1px solid #ddd; text-align: left; }
    td.n, th.n { text-align: right; }
    .total { font-weight: bold; }
</style>
</head>
<body>
    <h1>{{ $customer->cafe }}</h1>
    <div>Tab statement for {{ $customer->name ?: $customer->phone }} · {{ $from->format('d M Y') }} to {{ $to->format('d M Y') }}</div>
    <table>
        <thead><tr><th>Date</th><th>Details</th><th class="n">Amount (₹)</th></tr></thead>
        <tbody>
            <tr><td>{{ $from->format('d M') }}</td><td>Opening balance</td><td class="n">{{ number_format((float) $opening, 2) }}</td></tr>
            @foreach ($rows as $row)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->entry_date)->format('d M') }}</td>
                    <td>{{ ucfirst($row->type) }}{{ $row->reference ? ' · '.$row->reference : '' }}</td>
                    <td class="n">{{ number_format((float) $row->amount, 2) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td></td><td>Balance due</td><td class="n">{{ number_format((float) $balance, 2) }}</td></tr>
        </tbody>
    </table>
</body>
</html>
