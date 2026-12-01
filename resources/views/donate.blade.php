@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make([\Iquesters\Payment\Support\Donations::label(), $organisation->name]))

@section('content')
{{-- Full width, like every other page in the app layout. --}}
<div class="d-grid gap-3">
    @if ($publicUrl)
        <a href="{{ $publicUrl }}" class="small text-decoration-none"><i class="fas fa-arrow-left me-1"></i>{{ $organisation->name }}</a>
    @endif

    @if (! $verified)
        {{-- A donation is recorded against a verified email or phone (who gave, for the organisers' books). --}}
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h5 class="fs-6 mb-1"><i class="fas fa-envelope-circle-check text-primary me-1"></i>Please verify your email first</h5>
                <p class="small text-muted mb-3">Donations are recorded against a verified email or phone, so the organisers know who gave and can thank you.</p>
                @if ($verifyUrl)<a href="{{ $verifyUrl }}" class="btn btn-primary">Verify my email</a>@endif
            </div>
        </div>
    @else
        @if ($changing)
            <div class="alert alert-info small mb-0"><i class="fas fa-pen me-1"></i>Changing your donation <span class="font-monospace">{{ $changing->reference }}</span>: save, and the same order is updated (you have not paid yet).</div>
        @endif
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                {{-- Form schema payment-donation-{organisation uid}: the amount, then who gives → an order and the pay page. --}}
                @include('userinterface::components.form', ['id' => $formId, 'entity_uid' => $organisation->uid, 'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE)])
            </div>
        </div>
        <p class="small text-muted mb-0"><i class="fas fa-lock me-1"></i>Next you pay by UPI to {{ $organisation->name }} and send the transaction details. The organisers check the payment and we email you when your donation is received.</p>
    @endif
</div>
@endsection
