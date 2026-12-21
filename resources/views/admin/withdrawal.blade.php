{{-- Record section (Withdrawals): the amount, where it goes, and how it ended. $full: the person sending it sees the whole account. --}}
@php
    $money = fn ($v) => \Iquesters\Payment\Support\Money::format($v, $withdrawal->currency);
@endphp
<div class="small">
    <div class="row g-3 mb-2">
        <div class="col-6 col-md-3">
            <div class="text-muted">Withdrawal</div>
            <div class="fw-semibold font-monospace">{{ $withdrawal->reference }}</div>
            <span class="badge text-bg-{{ $tone }}">{{ $withdrawal->statusLabel() }}</span>
        </div>
        <div class="col-6 col-md-3">
            <div class="text-muted">Amount</div>
            <div class="fs-6 fw-semibold">{{ $money($withdrawal->amount) }}</div>
        </div>
        <div class="col-6 col-md-3">
            <div class="text-muted">Organisation</div>
            <div>{{ $withdrawal->organisation?->name }}</div>
        </div>
        <div class="col-6 col-md-3">
            <div class="text-muted">Asked</div>
            <div>{{ \Iquesters\Foundation\Support\LocalTime::show($withdrawal->created_at, 'datetime') }}</div>
            @if ($askedBy)<div class="text-muted">by {{ $askedBy }}</div>@endif
        </div>
    </div>

    @if ($changedSince)
        <div class="alert alert-warning py-2 mb-2">The organisation changed its bank details after asking. This one goes to the details it had then: check with them before sending.</div>
    @endif
    <div class="text-muted">Send to</div>
    @if ($full)
        <dl class="row mb-3" style="max-width: 30rem;">
            @foreach (['holder' => 'Name', 'account_number' => 'Account number', 'ifsc' => 'IFSC', 'upi_id' => 'UPI ID'] as $key => $label)
                @if (! empty($payout[$key]))
                    <dt class="col-5 fw-normal text-muted">{{ $label }}</dt>
                    <dd class="col-7 mb-1 {{ $key === 'holder' ? '' : 'font-monospace' }} text-break">{{ $payout[$key] }}</dd>
                @endif
            @endforeach
        </dl>
    @else
        <div class="mb-3">{{ $payout['label'] ?? '' }}</div>
    @endif

    @if ($withdrawal->note)<div class="mb-2"><span class="text-muted">Note:</span> {{ $withdrawal->note }}</div>@endif
    @if ($withdrawal->transfer_reference)
        <div class="mb-2"><span class="text-muted">Sent{{ $withdrawal->transferred_on ? ' on '.\Iquesters\Foundation\Support\LocalTime::date($withdrawal->transferred_on) : '' }}, bank reference</span> <span class="font-monospace">{{ $withdrawal->transfer_reference }}</span></div>
    @endif
    @if ($withdrawal->reason)<div class="text-danger-emphasis">Refused: {{ $withdrawal->reason }}</div>@endif
</div>
