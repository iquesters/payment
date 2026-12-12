{{-- My payments: one order (record section of payment-mine-table). $order, $payments, $given (donations to this organisation in $year), $year. --}}
@php
    $money = fn ($v) => ($order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $v, 2);
    $payable = in_array($order->status, [\Iquesters\Commerce\Models\Order::STATUS_AWAITING_PAYMENT, \Iquesters\Commerce\Models\Order::STATUS_REJECTED], true);
@endphp
<div class="d-grid gap-3 small">
    <div class="d-flex flex-wrap justify-content-between gap-2">
        <div>
            <div class="text-muted">{{ $order->organisation?->name }}</div>
            <div class="fw-semibold fs-6">{{ \Iquesters\Payment\Http\Controllers\MyPaymentsController::what($order) }}</div>
            <div class="text-muted">Order <span class="font-monospace">{{ $order->reference }}</span> · {{ \Iquesters\Foundation\Support\LocalTime::show($order->paid_at ?? $order->created_at, 'date') }}</div>
        </div>
        <div class="text-end">
            <div class="fs-5 fw-semibold">{{ $money($order->total) }}</div>
            <span class="badge {{ $order->isPaid() ? 'text-bg-success' : ($order->status === \Iquesters\Commerce\Models\Order::STATUS_UNDER_REVIEW ? 'text-bg-info' : 'text-bg-warning') }}">
                {{ $order->isPaid() ? 'Paid' : ($order->status === \Iquesters\Commerce\Models\Order::STATUS_UNDER_REVIEW ? 'Being checked' : 'Waiting for payment') }}
            </span>
        </div>
    </div>

    <ul class="list-unstyled mb-0">
        @foreach ($order->groupedLines() as $line)
            <li class="d-flex justify-content-between gap-2 py-1 border-top">
                <span>{{ $line['quantity'] }} × {{ $line['description'] }}</span>
                <span class="text-nowrap">{{ $money($line['total']) }}</span>
            </li>
        @endforeach
    </ul>

    @if ($payments->isNotEmpty())
        <div>
            <div class="fw-semibold mb-1">Payments</div>
            @foreach ($payments as $payment)
                <div class="d-flex flex-wrap justify-content-between gap-2 py-1 border-top">
                    <span>{{ \Iquesters\Foundation\Support\LocalTime::show($payment->created_at, 'date') }} · {{ $payment->kindLabel() }}@if ($payment->utr) · {{ $payment->kind === \Iquesters\Payment\Models\PaymentMethod::KIND_RAZORPAY ? 'ID' : 'UTR' }} <span class="font-monospace">{{ $payment->utr }}</span>@endif</span>
                    <span>{{ $money($payment->amount) }} · {{ $payment->statusLabel() }}</span>
                </div>
            @endforeach
        </div>
    @endif

    @if ($given !== null && $given > 0)
        <div class="alert alert-success mb-0 py-2"><i class="fas fa-heart me-1"></i>You have given {{ $money($given) }} to {{ $order->organisation?->name }} in {{ $year }}. Thank you!</div>
    @endif

    <div>
        <a href="{{ route('payment.pay', $order->uid) }}" class="btn btn-sm {{ $payable ? 'btn-primary' : 'btn-outline-secondary' }}">
            @if ($payable)<i class="fas fa-indian-rupee-sign me-1"></i>Pay now @else<i class="fas fa-receipt me-1"></i>See the order @endif
        </a>
        @if ($order->isPaid() && (float) $order->total > 0)
            <a href="{{ route('payment.receipt', $order->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-file-invoice me-1"></i>Receipt</a>
        @endif
    </div>
</div>
