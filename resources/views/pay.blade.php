@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Pay', $order->reference]))

@section('content')
@php
    $money = fn ($v) => $order->currency.' '.number_format((float) $v, 2);
    $lastRejected = $payments->firstWhere('status', \Iquesters\Payment\Models\Payment::STATUS_REJECTED);
@endphp
<div class="d-grid gap-3">
    @if (session('success'))
        <div class="alert alert-success small mb-0">{{ session('success') }}</div>
    @endif

    @php($mine = \Illuminate\Support\Facades\Schema::hasTable('table_schemas') ? \Illuminate\Support\Facades\DB::table('table_schemas')->where('slug', 'payment-mine-table')->value('uid') : null)
    @if ($mine && (int) $order->user_id === (int) auth()->id())
        <a href="{{ url('/list/'.$mine) }}" class="small text-decoration-none"><i class="fas fa-receipt me-1"></i>All my payments</a>
    @endif

    {{-- Our emails (payment received, confirmed…) sometimes land in Spam. --}}
    <div class="alert alert-info small d-flex gap-2 align-items-start mb-0" role="note">
        <i class="fas fa-envelope mt-1"></i>
        <div>We email you about this order (payment received, payment confirmed). <strong>Can't find our emails? Please check your Spam or Junk folder</strong> too.</div>
    </div>

    {{-- The order --}}
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <div class="small text-muted">{{ $order->organisation?->name }}</div>
                    <h5 class="fs-6 mb-1">Order <span class="font-monospace">{{ $order->reference }}</span></h5>
                    <span class="badge {{ $order->isPaid() ? 'text-bg-success' : ($order->status === \Iquesters\Commerce\Models\Order::STATUS_UNDER_REVIEW ? 'text-bg-info' : ($order->isPayable() ? 'text-bg-warning' : 'text-bg-secondary')) }}">{{ $order->statusLabel() }}</span>
                </div>
                <div class="text-end">
                    <div class="small text-muted">To pay</div>
                    <div class="fs-4 fw-semibold">{{ $money($order->total) }}</div>
                </div>
            </div>
            <ul class="list-unstyled small mt-3 mb-0">
                {{-- The same item at the same price once, with its count (2 × Membership 2027); the order keeps a line per person. --}}
                @foreach ($order->groupedLines() as $line)
                    <li class="d-flex justify-content-between gap-2 py-1 border-top">
                        <span>{{ $line['quantity'] }} × {{ $line['description'] }}</span>
                        <span class="text-nowrap">
                            @if ($line['full'] - $line['total'] > 0.004)<s class="text-muted me-1">{{ $money($line['full']) }}</s>@endif
                            {{ $money($line['total']) }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    @if ($order->isPaid())
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <p class="mb-0"><i class="fas fa-circle-check text-success me-1"></i>Paid. Thank you!</p>
                @if ($receiptUrl)
                    <a href="{{ $receiptUrl }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary mt-2"><i class="fas fa-file-invoice me-1"></i>Receipt</a>
                @endif
            </div>
        </div>
    @elseif ($order->status === \Iquesters\Commerce\Models\Order::STATUS_UNDER_REVIEW)
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <p class="mb-0"><i class="fas fa-hourglass-half text-info me-1"></i>We received your payment details. The organisers will check them against their bank statement; this page shows when it's done.</p>
            </div>
        </div>
    @elseif ($order->isPayable())
        @if ($lastRejected && $order->status === \Iquesters\Commerce\Models\Order::STATUS_REJECTED)
            <div class="alert alert-danger small mb-0">
                Your last payment details weren't accepted{{ $lastRejected->reason ? ': '.$lastRejected->reason : '.' }}
                Please check and send them again.
            </div>
        @endif

        @if ($reviewing)
            {{-- First check the order: once they continue, it can't change (one order, one amount, one payment). --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">Check your order before paying</h6>
                    <p class="small text-muted mb-3">The order above is what you'll pay for: {{ $money($order->total) }}.</p>
                    <div class="alert alert-warning small d-flex gap-2 mb-3" role="note">
                        <i class="fas fa-circle-info mt-1"></i>
                        <div>
                            <strong>Once you continue to payment, this order can't be changed:</strong>
                            you won't be able to add or remove people or change what's in it. Names and contact details can still be corrected.
                            @if ($change) Need a change? Do it now. @endif
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center pay-start-actions">
                        @if ($change)
                            <a href="{{ $change['url'] }}" class="btn btn-outline-secondary"><i class="fas fa-pen me-1"></i>{{ $change['label'] }}</a>
                        @endif
                        {{-- Form schema payment-start ({uid} = the order): fixes the order, then the QR and the details form show. --}}
                        <div>@include('userinterface::components.form', ['id' => $startFormId, 'entity_uid' => $order->uid, 'formData' => ''])</div>
                    </div>
                    <style>
                        /* A button-only form: its action bar sits in line with "Change", no line or gap above it. */
                        .pay-start-actions .lab-form-actions { margin-top: 0; padding: 0; border-top: 0; position: static; background: transparent; justify-content: flex-start; }
                        /* The developers' "Form Rendered by Form Schema" note would push the button out of line here. */
                        .pay-start-actions .ui-form-schema-label { display: none; }
                        .pay-start-actions > .btn { min-height: 2.5rem; padding-left: 1.1rem; padding-right: 1.1rem; border-radius: 0.6rem; font-weight: 500; display: inline-flex; align-items: center; }
                    </style>
                </div>
            </div>
        @elseif ($online || $upiLink)
            @if ($online)
                {{-- Online (Razorpay): confirmed at once, nothing to send. --}}
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <h6 class="fs-6 mb-1">Pay online</h6>
                        <p class="small text-muted mb-3">UPI, card or net banking on Razorpay's secure page. Confirmed at once; nothing to send.@if ($online['payer_fee'] > 0) Includes a payment fee of {{ $money($online['payer_fee']) }}.@endif</p>
                        <a href="{{ $online['url'] }}" class="btn btn-primary"><i class="fas fa-lock me-1"></i>Pay {{ $money($online['charge']) }}</a>
                    </div>
                </div>
            @endif
            @if ($upiLink)
            @if ($online)<div class="small text-muted text-center">or pay by UPI yourself and send the details</div>@endif
            {{-- Step 1: pay by UPI --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">1. Pay {{ $money($order->total) }} by UPI</h6>
                    <p class="small text-muted mb-3">Scan with any UPI app (GPay, PhonePe, Paytm, your bank's app). The amount and the reference <span class="font-monospace">{{ $order->reference }}</span> are filled in for you.</p>
                    <div class="row g-3 align-items-center">
                        <div class="col-12 col-md-auto text-center">
                            <div id="upi-qr" class="d-inline-block p-2 bg-white border rounded" aria-label="UPI QR code"></div>
                            <div class="d-md-none mt-2">
                                <a href="{{ $upiLink }}" class="btn btn-primary btn-sm"><i class="fas fa-mobile-screen me-1"></i>Open in a UPI app</a>
                            </div>
                        </div>
                        <div class="col small">
                            <dl class="row mb-0">
                                <dt class="col-5 col-sm-4 fw-normal text-muted">UPI ID</dt>
                                <dd class="col-7 col-sm-8 font-monospace text-break">{{ $method->setting('upi_id') }}</dd>
                                <dt class="col-5 col-sm-4 fw-normal text-muted">Name</dt>
                                <dd class="col-7 col-sm-8">{{ $method->setting('payee_name') }}</dd>
                                <dt class="col-5 col-sm-4 fw-normal text-muted">Amount</dt>
                                <dd class="col-7 col-sm-8 fw-semibold">{{ $money($order->total) }}</dd>
                                <dt class="col-5 col-sm-4 fw-normal text-muted">Reference</dt>
                                <dd class="col-7 col-sm-8 font-monospace">{{ $order->reference }}</dd>
                            </dl>
                            @if ($method->setting('instructions'))
                                <p class="mb-0 mt-2">{!! nl2br(e($method->setting('instructions'))) !!}</p>
                            @endif
                            <p class="text-muted mb-0 mt-2">Pay the exact amount, once. If the app doesn't fill the amount, type it in.</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Step 2: send the UTR and the screenshot (form schema payment-proof; {uid} = the order) --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">2. Send the payment details</h6>
                    <p class="small text-muted mb-3">{{ $proofInstruction ?? 'After paying, enter the transaction ID (UTR) from your UPI app and attach a screenshot.' }}</p>
                    {{-- "Paid on" starts at today (most people pay and send the details the same day). --}}
                    @include('userinterface::components.form', ['id' => $formId, 'entity_uid' => $order->uid, 'formData' => json_encode(['paid_on' => now()->toDateString()])])
                </div>
            </div>
            @endif
        @else
            <div class="card border-0 shadow-sm">
                <div class="card-body small">
                    <p class="mb-0">Online payment isn't set up for {{ $order->organisation?->name }} yet. Please pay the organisers directly (cash or UPI at the desk) and quote <span class="font-monospace">{{ $order->reference }}</span>.</p>
                </div>
            </div>
        @endif
    @else
        <div class="card border-0 shadow-sm">
            <div class="card-body small"><p class="mb-0">This order is {{ strtolower($order->statusLabel()) }}; nothing to pay.</p></div>
        </div>
    @endif

    @if ($payments->isNotEmpty())
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <h6 class="fs-6 mb-2">Payments</h6>
                <ul class="list-unstyled mb-0">
                    @foreach ($payments as $payment)
                        <li class="py-1 border-top d-flex flex-wrap justify-content-between gap-2">
                            <span>{{ \Iquesters\Foundation\Support\LocalTime::show($payment->created_at, 'datetime') }} · {{ $payment->kindLabel() }}@if ($payment->utr) · {{ $payment->kind === \Iquesters\Payment\Models\PaymentMethod::KIND_RAZORPAY ? 'ID' : 'UTR' }} <span class="font-monospace">{{ $payment->utr }}</span>@endif</span>
                            <span>{{ $money($payment->amount) }} · {{ $payment->statusLabel() }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    @if ($refundPolicy)
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <h6 class="fs-6 mb-1">Refund and cancellation</h6>
                <p class="mb-0 text-muted">{!! nl2br(e($refundPolicy)) !!}</p>
            </div>
        </div>
    @endif
</div>

@if ($order->isPayable() && $upiLink && ! $reviewing)
    {{-- QR drawn in the browser (qrcodejs 1.0.0), served by the app itself (user-interface's copy; else the CDN). --}}
    @if (class_exists(\Iquesters\UserInterface\Support\VendorLibraries::class) && method_exists(\Iquesters\UserInterface\Support\VendorLibraries::class, 'script'))
        {!! \Iquesters\UserInterface\Support\VendorLibraries::script('qrcodejs') !!}
    @else
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    @endif
    <script>
        (function () {
            const box = document.getElementById('upi-qr');
            try {
                new QRCode(box, { text: @json($upiLink), width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });
            } catch (e) {
                // The QR couldn't be drawn (e.g. the script was blocked): say so; the UPI ID and the button still work.
                box.innerHTML = '<div class="small text-muted p-3" style="max-width: 220px;">The QR code couldn\'t load. Use the UPI ID beside it, or “Open in a UPI app” on your phone.</div>';
            }
        })();
    </script>
@endif
@endsection
