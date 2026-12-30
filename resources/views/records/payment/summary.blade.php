{{--
    Record component "payment.summary": one row of the Payments list. The order with its status badge,
    who paid, the amount and when, the UTR; a rejected one with its reason, a later attempt for the same
    order marked. Filled in the browser from the row (see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $line = fn (string $path, string $template) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''];

    $bindings = [
        '__REF__' => ['type' => 'text', 'paths' => ['reference'], 'fallback' => '—', 'skeleton' => '6rem'],
        '__STATUS__' => RecordParts::status(),
        '__BUYER__' => RecordParts::text('user', ['buyer'], '9rem'),
        '__AMOUNT__' => ['type' => 'text', 'paths' => ['amount_label'], 'fallback' => '', 'skeleton' => '5rem'],
        '__KIND__' => RecordParts::text('money-bill', ['kind'], '4rem'),
        '__SENT__' => ['type' => 'text', 'paths' => ['submitted_at_label', 'submitted_at'], 'fallback' => '', 'skeleton' => '6rem'],
        '__UTR__' => $line('utr', '<div class="text-truncate"><i class="fas fa-fw fa-hashtag me-1 opacity-75" aria-hidden="true"></i>__VALUE__</div>'),
        '__ATTEMPT__' => $line('attempt_label', '<div><i class="fas fa-fw fa-clock-rotate-left me-1 opacity-75" aria-hidden="true"></i>__VALUE__</div>'),
        '__MISMATCH__' => $line('mismatch_label', '<div class="text-danger-emphasis"><i class="fas fa-fw fa-triangle-exclamation me-1" aria-hidden="true"></i>__VALUE__</div>'),
        '__REASON__' => $line('reason', '<div class="text-danger-emphasis"><i class="fas fa-fw fa-circle-exclamation me-1" aria-hidden="true"></i>Rejected: __VALUE__</div>'),
    ];
@endphp
<x-userinterface::record-summary title="__REF__">
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__BUYER__</span>
        <span class="fw-semibold text-body text-nowrap">__AMOUNT__</span>
    </div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__KIND__</span>
        <span class="text-nowrap">__SENT__</span>
    </div>
    __UTR__ __ATTEMPT__ __MISMATCH__ __REASON__
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
