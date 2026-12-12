@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Money', $organisation->name]))

@section('content')
{{-- An organisation's online money. $money (Services\Ledger::balance), $account (where it is sent), $table (its movements). --}}
@php
    $show = fn ($v) => \Iquesters\Payment\Support\Money::format($v);
    $cards = array_filter([
        ['Collected online', $money['collected'], null],
        ['Payment fees', $money['fees'], null],
        $money['refunded'] > 0 ? ['Refunded', $money['refunded'], null] : null,
        ['Coming', $money['upcoming'], $holdDays > 0 ? "Ready {$holdDays} ".($holdDays === 1 ? 'day' : 'days').' after each payment, or after the event is over' : 'Ready when the event is over'],
        $money['waiting'] > 0 ? ['Asked for', $money['waiting'], 'Being sent'] : null,
        ['Sent to you', $money['withdrawn'], null],
    ]);
@endphp
<div class="d-grid gap-3">
    @if (session('success'))
        <div class="alert alert-success small mb-0">{{ session('success') }}</div>
    @endif

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="small text-muted">{{ $organisation->name }}: you can withdraw</div>
                    <div class="fs-3 fw-semibold lh-sm">{{ $show($money['available']) }}</div>
                </div>
                @if ($organisations->count() > 1)
                    <select class="form-select form-select-sm w-auto" aria-label="Organisation" onchange="if (this.value) window.location = this.value">
                        @foreach ($organisations as $org)
                            <option value="{{ route('payment.money.show', $org->uid) }}" @selected($org->uid === $organisation->uid)>{{ $org->name }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <div class="row g-3 small">
                @foreach ($cards as [$label, $amount, $note])
                    <div class="col-6 col-md-4 col-xl">
                        <div class="text-muted">{{ $label }}</div>
                        <div class="fs-6 fw-semibold">{{ $show($amount) }}</div>
                        @if ($note)<div class="text-muted">{{ $note }}</div>@endif
                    </div>
                @endforeach
            </div>
            <p class="small text-muted mb-0 mt-3">Only payments made online. Money paid to your own UPI ID or in cash is with you already. An event's money is held until it is over; a cancelled event's, until people are refunded.</p>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">Withdraw</h6>
                    @if (! $account)
                        <p class="small text-muted mb-0">First say where to send the money.</p>
                    @elseif ($account->isPaused())
                        <p class="small mb-0"><span class="badge text-bg-warning">Paused</span> The bank details changed, so to keep your money safe you can withdraw from {{ \Iquesters\Foundation\Support\LocalTime::show($account->paused_until, 'datetime') }}. If nobody here changed them, tell us right away.</p>
                    @elseif ($money['available'] <= 0)
                        <p class="small text-muted mb-0">Nothing to withdraw yet. It goes to {{ $account->label }}.</p>
                    @else
                        <p class="small text-muted mb-2">It goes to {{ $account->label }}. We send it by hand and email you when it is done.</p>
                        {{-- Form schema payment-withdraw ({uid} = the organisation). --}}
                        @include('userinterface::components.form', ['id' => $withdrawFormId, 'entity_uid' => $organisation->uid, 'formData' => json_encode(['amount' => $money['available']])])
                    @endif
                    @if ($withdrawalsTable)
                        <a href="{{ url('/list/'.$withdrawalsTable) }}" class="small d-inline-block mt-2">All withdrawals</a>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">Where we send it</h6>
                    <details @if (! $account) open @endif>
                        <summary class="small mb-2">{{ $account ? $account->label : 'Add a bank account or UPI ID' }}@if ($account) <span class="text-primary">Change</span>@endif</summary>
                        {{-- Form schema payment-payout ({uid} = the organisation). --}}
                        @include('userinterface::components.form', ['id' => $payoutFormId, 'entity_uid' => $organisation->uid, 'formData' => json_encode($payoutFormData, JSON_UNESCAPED_UNICODE)])
                    </details>
                </div>
            </div>
        </div>
    </div>

    @if ($table)
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h6 class="fs-6 mb-2">Every movement</h6>
                @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
            </div>
        </div>
    @endif
</div>
@endsection
