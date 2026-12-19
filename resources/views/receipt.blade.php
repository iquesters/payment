{{--
    The receipt of a paid order (or a tax invoice), a page of its own to print or save as PDF.
    $order, $receipt, $data (seller, lines, tax… as they were when it was made).
--}}
@php
    $money = fn ($v) => ($order->currency === 'INR' || ! $order->currency ? '₹' : $order->currency.' ').number_format((float) $v, 2);
    $seller = $data['seller'];
    $tax = $data['tax'] ?? null;
    $fee = (float) ($data['payment']['fee'] ?? 0);
    $rate = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.').'%';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $data['title'] }} {{ $receipt->number }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px 16px; background: #f2f2f5; color: #1c1c22; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 720px; margin: 0 auto; padding: 32px; background: #fff; border: 1px solid #e4e4ea; border-radius: 12px; }
        h1 { font-size: 1.5rem; margin: 0 0 4px; }
        h2 { font-size: .85rem; margin: 0 0 2px; color: #63636e; font-weight: 500; }
        .top, .two { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 20px; }
        .two { margin: 24px 0; }
        .soft { color: #63636e; }
        .right { text-align: right; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-weight: 500; color: #63636e; font-size: .85rem; }
        th, td { padding: 9px 0; border-bottom: 1px solid #e4e4ea; vertical-align: top; }
        td.right, th.right { white-space: nowrap; padding-left: 12px; }
        .sum td { border-bottom: 0; padding: 4px 0; }
        .sum .total td { font-size: 1.1rem; font-weight: 600; padding-top: 10px; border-top: 2px solid #1c1c22; }
        .address { white-space: pre-line; }
        button { margin: 0 auto 16px; display: block; padding: 10px 20px; border: 0; border-radius: 10px; background: #1c1c22; color: #fff; font: inherit; cursor: pointer; }
        @media (max-width: 480px) { main { padding: 20px; } .right.side { text-align: left; } }
        @media print { body { background: #fff; padding: 0; } main { border: 0; padding: 0; max-width: none; } button { display: none; } }
    </style>
</head>
<body>
<button type="button" onclick="window.print()">Print or save as PDF</button>
<main>
    <div class="top">
        <div>
            <h1>{{ $data['title'] }}</h1>
            <div>{{ $receipt->number }}</div>
        </div>
        <div class="right side">
            <strong>{{ $seller['name'] }}</strong>
            @if ($seller['address'])<div class="soft address">{{ $seller['address'] }}</div>@endif
            @if ($seller['gstin'])<div class="soft">GSTIN {{ $seller['gstin'] }}</div>@endif
        </div>
    </div>

    <div class="two">
        <div>
            <h2>Received from</h2>
            <div>{{ $order->buyer_name }}</div>
            @if ($order->buyer_email)<div class="soft">{{ $order->buyer_email }}</div>@endif
            @if ($order->buyer_phone)<div class="soft">{{ $order->buyer_phone }}</div>@endif
        </div>
        <div class="right side">
            <h2>Paid on</h2>
            <div>{{ \Illuminate\Support\Carbon::parse($data['paid_on'])->format('j F Y') }}</div>
            <div class="soft">Order {{ $order->reference }}</div>
            @if (! empty($data['payment']['how']))<div class="soft">{{ $data['payment']['how'] }}@if (! empty($data['payment']['reference'])) · {{ $data['payment']['reference'] }}@endif</div>@endif
        </div>
    </div>

    @if ($order->notes)<p style="margin: 0 0 8px;"><strong>{{ $order->notes }}</strong></p>@endif
    <table>
        <thead><tr><th>Item</th><th class="right">Quantity</th><th class="right">Amount</th></tr></thead>
        <tbody>
            @foreach ($data['lines'] as $line)
                <tr><td>{{ $line['description'] }}</td><td class="right">{{ $line['quantity'] }}</td><td class="right">{{ $money($line['full']) }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <table class="sum" style="max-width: 320px; margin: 12px 0 0 auto;">
        @if ((float) $data['discount'] > 0)
            <tr><td class="soft">Discount</td><td class="right">-{{ $money($data['discount']) }}</td></tr>
        @endif
        @if ($tax)
            <tr><td class="soft">Taxable value @if ($seller['sac'])(SAC {{ $seller['sac'] }})@endif</td><td class="right">{{ $money($tax['taxable']) }}</td></tr>
            <tr><td class="soft">CGST {{ $rate($tax['rate'] / 2) }}</td><td class="right">{{ $money($tax['cgst']) }}</td></tr>
            <tr><td class="soft">SGST {{ $rate($tax['rate'] / 2) }}</td><td class="right">{{ $money($tax['sgst']) }}</td></tr>
        @endif
        <tr class="total"><td>Total @if ($tax)<span class="soft" style="font-weight: 400; font-size: .85rem;">with GST</span>@endif</td><td class="right">{{ $money($data['total']) }}</td></tr>
        @if ($fee > 0)
            <tr><td class="soft">Payment fee</td><td class="right">{{ $money($fee) }}</td></tr>
            <tr><td>Paid</td><td class="right">{{ $money((float) $data['total'] + $fee) }}</td></tr>
        @endif
    </table>
</main>
</body>
</html>
