@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Online payments']))

@section('content')
{{-- Super-admins: online payments for the whole site. $formData, $saved (which secrets are kept), $ready, $test, $webhookUrl, $refunds. --}}
<div class="d-grid gap-3">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                    <h5 class="fs-6 mb-1">Online payments</h5>
                    <p class="text-muted small mb-0">Razorpay for every organisation that turns it on in its payment settings.</p>
                </div>
                <div class="d-flex gap-1">
                    @if ($ready && $test)<span class="badge text-bg-warning">Test keys</span>@endif
                    <span class="badge {{ $ready ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $ready ? 'On' : 'Off' }}</span>
                </div>
            </div>

            <dl class="row small mb-3">
                <dt class="col-sm-3 fw-normal text-muted">Key secret</dt>
                <dd class="col-sm-9 mb-1">{{ $saved['razorpay_key_secret'] ? 'Saved (encrypted)' : 'Not set' }}</dd>
                <dt class="col-sm-3 fw-normal text-muted">Webhook secret</dt>
                <dd class="col-sm-9 mb-1">{{ $saved['razorpay_webhook_secret'] ? 'Saved (encrypted)' : 'Not set' }}</dd>
                <dt class="col-sm-3 fw-normal text-muted">Webhook URL for Razorpay</dt>
                <dd class="col-sm-9 mb-1"><span class="font-monospace text-break">{{ $webhookUrl }}</span><div class="text-muted">Events: payment.captured, payment.failed, order.paid, refund.processed</div></dd>
            </dl>

            {{-- Form schema payment-online. Read-only first, Edit switches. --}}
            @include('userinterface::components.form', [
                'id' => $formId,
                'entity_uid' => 'online',
                'form_mode' => 'view',
                'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ])
        </div>
    </div>

    @if ($refunds->isNotEmpty())
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <h6 class="fs-6 mb-1">Payments to give back</h6>
                <p class="text-muted mb-2">Paid when their order was already paid or cancelled. Refund each one in Razorpay; it leaves this list by itself.</p>
                <ul class="list-unstyled mb-0">
                    @foreach ($refunds as $row)
                        <li class="d-flex flex-wrap justify-content-between gap-2 py-1 border-top">
                            <span><span class="font-monospace">{{ $row->gateway_payment_id }}</span> · {{ $row->order?->reference }} · {{ $row->order?->buyer_name }} <span class="text-muted">{{ $row->error }}</span></span>
                            <span>{{ \Iquesters\Payment\Support\Money::format($row->amount) }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
@endsection
