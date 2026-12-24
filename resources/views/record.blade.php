@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Record a payment', $order->reference]))

@section('content')
<div class="d-grid gap-3">
    @if ($returnUrl)
        <a href="{{ $returnUrl }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Back</a>
    @endif
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                <div>
                    <h5 class="fs-6 mb-1">Record a payment</h5>
                    <div class="small text-muted">{{ $order->buyer_name }}</div>
                </div>
                <div class="small text-end">
                    <div class="font-monospace">{{ $order->reference }}</div>
                    <div>₹{{ number_format((float) $order->total, 2) }} · {{ $order->statusLabel() }}</div>
                </div>
            </div>

            {{-- Form schema payment-mark-paid-{organisation uid}: the order filled in; UTR and screenshot as the organisation's Payment settings ask. --}}
            @if ($formId)
            @include('userinterface::components.form', [
                'id' => $formId,
                'entity_uid' => $order->uid,
                'form_mode' => 'edit',
                'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ])
            @endif
        </div>
    </div>
</div>
@endsection
