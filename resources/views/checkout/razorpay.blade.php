{{--
    Paying an order online with Razorpay (a page of its own: people come from the pay page,
    the public site or an app, often without being signed in here).
    $order, $gatewayOrder (null: can't be paid), $problem, $return, $test, $account, $amount (paise), $seconds (the window closes itself).
--}}
@php
    $money = fn ($v) => \Iquesters\Payment\Support\Money::format($v, $order->currency);
    $organisation = (string) $order->organisation?->name;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Pay {{ $organisation }}</title>
    <style>
        :root { color-scheme: light dark; --page: #f5f5f7; --card: #fff; --text: #1c1c22; --soft: #63636e; --line: #e4e4ea; --main: #4f46e5; --ontop: #fff; --good: #15803d; --bad: #b91c1c; }
        @media (prefers-color-scheme: dark) { :root { --page: #121216; --card: #1c1c22; --text: #f2f2f5; --soft: #a3a3ae; --line: #303039; --main: #7c75ff; --ontop: #0f0f14; --good: #4ade80; --bad: #f87171; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: var(--page); color: var(--text); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: 100%; max-width: 420px; background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 24px; }
        h1 { font-size: 1.1rem; margin: 0; }
        .soft { color: var(--soft); font-size: .9rem; }
        ul { list-style: none; margin: 16px 0; padding: 0; }
        li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-top: 1px solid var(--line); }
        li.total { font-weight: 600; }
        li span:last-child { white-space: nowrap; }
        .button { display: block; width: 100%; padding: 14px; border: 0; border-radius: 12px; background: var(--main); color: var(--ontop); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; }
        .button[disabled] { opacity: .6; cursor: default; }
        .back { display: block; margin-top: 14px; text-align: center; color: var(--soft); font-size: .9rem; }
        #message { margin: 14px 0 0; text-align: center; font-size: .95rem; }
        #message:empty { display: none; }
        .good { color: var(--good); }
        .bad { color: var(--bad); }
        .test { display: inline-block; margin-bottom: 12px; padding: 2px 10px; border-radius: 999px; border: 1px solid var(--line); font-size: .8rem; color: var(--soft); }
    </style>
</head>
<body>
<main>
    @if ($test && ! $order->isPaid())
        <div class="test">Test mode: no real money</div>
    @endif
    <h1>{{ $organisation }}</h1>
    <div class="soft">{{ $order->notes ?: 'Order' }} · {{ $order->reference }}</div>

    @if ($order->isPaid())
        <p id="message" class="good">This order is paid. Thank you!</p>
        @if ($return)<a class="button" style="margin-top: 16px;" href="{{ $return }}">Go back</a>@else<p class="soft" style="text-align: center;">You can close this page.</p>@endif
    @elseif (! $gatewayOrder)
        <p id="message" class="bad">{{ $problem }}</p>
        <a class="button" style="margin-top: 16px;" href="">Try again</a>
        @if ($return)<a class="back" href="{{ $return }}">Go back</a>@endif
    @else
        <ul>
            @foreach ($order->groupedLines() as $line)
                <li><span>{{ $line['quantity'] }} × {{ $line['description'] }}</span><span>{{ $money($line['total']) }}</span></li>
            @endforeach
            @if ((float) $gatewayOrder->payer_fee > 0)
                <li><span>Payment fee</span><span>{{ $money($gatewayOrder->payer_fee) }}</span></li>
            @endif
            <li class="total"><span>To pay</span><span>{{ $money($gatewayOrder->amount) }}</span></li>
        </ul>
        <button type="button" class="button" id="pay">Pay {{ $money($gatewayOrder->amount) }}</button>
        <p id="message" role="status" aria-live="polite"></p>
        <a class="back" id="back" href="{{ $return ?: '#' }}" @if (! $return) hidden @endif>Go back without paying</a>

        @php
            $pageData = [
                'confirm' => route('payment.checkout.confirm', $gatewayOrder->uid, false),
                'status' => route('payment.checkout.status', $gatewayOrder->uid, false),
                'window' => route('payment.checkout.window', $gatewayOrder->uid, false),
                'return' => $return,
                'token' => csrf_token(),
            ];
            $checkoutData = [
                'key' => $account,
                'order_id' => $gatewayOrder->gateway_order_id,
                'amount' => $amount,
                'currency' => $gatewayOrder->currency,
                'timeout' => $seconds,
                'name' => $organisation,
                'description' => mb_substr((string) ($order->notes ?: $order->reference), 0, 200),
                'prefill' => array_filter([
                    'name' => (string) $order->buyer_name,
                    'email' => (string) $order->buyer_email,
                    'contact' => (string) preg_replace('/[^0-9+]/', '', (string) $order->buyer_phone),
                ]),
            ];
        @endphp
        <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
        <script>
            (function () {
                const page = {{ \Illuminate\Support\Js::from($pageData) }};
                const options = {{ \Illuminate\Support\Js::from($checkoutData) }};
                const button = document.getElementById('pay');
                const message = document.getElementById('message');
                const back = document.getElementById('back');
                const label = button.textContent;

                // Whether the payment window is open: a new version of the site waits until nobody is paying.
                let paying = true;
                function closed() {
                    if (! paying) { return; }
                    paying = false;
                    const data = new FormData();
                    data.append('_token', page.token);
                    navigator.sendBeacon(page.window, data);
                }
                async function reopened() {
                    if (paying) { return true; }
                    try {
                        const response = await fetch(page.window, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': page.token },
                            body: JSON.stringify({ open: '1' }),
                        });
                        if ((await response.json()).ready === false) { window.location.reload(); return false; }
                    } catch (e) { /* only counted: never in the way of paying */ }
                    paying = true;
                    return true;
                }
                window.addEventListener('pagehide', closed);

                function say(text, kind) {
                    message.textContent = text;
                    message.className = kind || '';
                }
                function again(text) {
                    say(text, 'bad');
                    button.disabled = false;
                    button.textContent = label;
                }
                // Paid: nothing more to do here.
                function done() {
                    say('Paid. Thank you!', 'good');
                    button.hidden = true;
                    if (page.return) {
                        back.hidden = false;
                        back.textContent = 'Go back';
                        back.className = 'button';
                        setTimeout(function () { window.location.replace(page.return); }, 1500);
                    } else {
                        back.hidden = true;
                        message.textContent += ' You can close this page.';
                    }
                }
                // Paid, but the order had already been paid or cancelled: the money goes back.
                function toGiveBack() {
                    say('This order was already paid or cancelled, so your payment will be returned to you. There is no need to pay again.', 'bad');
                    button.hidden = true;
                    back.hidden = false;
                    back.textContent = 'Go back';
                }
                // Taken but not confirmed yet: ask for a minute, then leave it to the gateway's message.
                async function wait(left) {
                    say('Confirming your payment…');
                    button.hidden = true;
                    for (let i = left; i > 0; i--) {
                        await new Promise(function (r) { setTimeout(r, 3000); });
                        try {
                            const answer = await (await fetch(page.status, { headers: { Accept: 'application/json' } })).json();
                            if (answer.status === 'paid') { return done(); }
                            if (answer.status === 'refund_due') { return toGiveBack(); }
                        } catch (e) { /* asked again in a moment */ }
                    }
                    say('We received your payment and are confirming it. We will email you; there is no need to pay again.');
                    back.textContent = 'Go back';
                }
                async function confirmed(answer) {
                    button.disabled = true;
                    say('Confirming your payment…');
                    try {
                        const response = await fetch(page.confirm, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': page.token },
                            body: JSON.stringify({ payment_id: answer.razorpay_payment_id, signature: answer.razorpay_signature }),
                        });
                        const result = await response.json();
                        if (response.status === 422) { return again(result.message || 'The payment could not be confirmed.'); }
                        if (result.status === 'refund_due') { return toGiveBack(); }
                        return result.status === 'paid' ? done() : wait(20);
                    } catch (e) {
                        return wait(20);
                    }
                }
                async function open() {
                    if (typeof Razorpay === 'undefined') {
                        return again('The payment page could not load. Check your connection and try again.');
                    }
                    say('');
                    button.disabled = true;
                    button.textContent = 'Opening…';
                    if (! await reopened()) { return; }
                    const checkout = new Razorpay(Object.assign({}, options, {
                        handler: confirmed,
                        modal: { ondismiss: function () { closed(); again('Not paid yet.'); } },
                    }));
                    checkout.on('payment.failed', function (response) {
                        say((response.error && response.error.description) || 'That payment did not go through. You can try again.', 'bad');
                    });
                    checkout.open();
                }
                button.addEventListener('click', open);
                open();
            })();
        </script>
    @endif
</main>
</body>
</html>
