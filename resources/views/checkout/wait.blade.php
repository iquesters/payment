{{-- In line to pay: a new version of the site is going live (Support\PaymentWindow). It goes on by itself. $order, $return, $link (this page again, fresh), $message --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Waiting to pay</title>
    <style>
        :root { color-scheme: light dark; --page: #f5f5f7; --card: #fff; --text: #1c1c22; --soft: #63636e; --line: #e4e4ea; --main: #4f46e5; }
        @media (prefers-color-scheme: dark) { :root { --page: #121216; --card: #1c1c22; --text: #f2f2f5; --soft: #a3a3ae; --line: #303039; --main: #7c75ff; } }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; box-sizing: border-box; background: var(--page); color: var(--text); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { box-sizing: border-box; width: 100%; max-width: 420px; background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 24px; text-align: center; }
        h1 { font-size: 1.1rem; margin: 0 0 8px; }
        p { margin: 0 0 8px; color: var(--soft); }
        a { color: var(--main); }
        .dots { display: flex; gap: 6px; justify-content: center; margin: 20px 0; }
        .dots i { width: 9px; height: 9px; border-radius: 50%; background: var(--main); animation: dot 1.2s infinite; }
        .dots i:nth-child(2) { animation-delay: .2s; }
        .dots i:nth-child(3) { animation-delay: .4s; }
        @keyframes dot { 0%, 100% { opacity: .2; } 50% { opacity: 1; } }
        @media (prefers-reduced-motion: reduce) { .dots i { animation: none; } }
    </style>
</head>
<body>
<main role="status">
    <h1>You are next in line to pay</h1>
    <p>{{ $message }}</p>
    <div class="dots" aria-hidden="true"><i></i><i></i><i></i></div>
    <p>Keep this page open: it goes on by itself. Your booking is kept, and nothing was charged.</p>
    @if ($return)<a href="{{ $return }}">Go back without paying</a>@endif
</main>
<script>
    (function () {
        const link = {{ \Illuminate\Support\Js::from($link) }};
        const ready = {{ \Illuminate\Support\Js::from(route('payment.checkout.ready', [], false)) }};
        const since = Date.now();
        async function ask() {
            try {
                const answer = await (await fetch(ready, { headers: { Accept: 'application/json' }, cache: 'no-store' })).json();
                // Not everyone in the same second. After half an hour: this page again, before its link ends.
                if (answer.ready === true) { return setTimeout(function () { window.location.replace(link); }, Math.random() * 3000); }
                if (Date.now() - since > 1800000) { return window.location.replace(link); }
            } catch (e) { /* the site is switching: asked again in a moment */ }
            setTimeout(ask, 5000);
        }
        setTimeout(ask, 5000);
    })();
</script>
</body>
</html>
