{{--
    Record component "payment.details": a payment opened from the Payments list, everything to check it
    against the bank statement: what was expected and what was sent, the UTR, the screenshot, who paid,
    and the order. Filled in the browser from /payment/payments/data/{uid} (Support\PaymentDetails; see
    user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $text = fn (string $path, string|false|null $skeleton = null, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback] + ($skeleton === null ? [] : ['skeleton' => $skeleton]);
    $when = fn (string $path, string $template, array $more = []) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''] + $more;
    $list = fn (string $path, string $template, string $html, array $bindings) => ['type' => 'list', 'paths' => [$path], 'fallback_template' => '', 'skeleton' => false, 'template' => $template, 'item' => ['html' => $html, 'bindings' => $bindings]];

    $amount = '<div class="d-flex justify-content-between gap-3 px-3 py-2 border-top"><span class="text-break">__NAME__</span><span class="fw-semibold text-nowrap">__VALUE__</span></div>';

    $bindings = [
        '__REF__' => $text('reference', '9rem', '—'),
        '__STATUS__' => RecordParts::status(),
        '__ATTEMPT__' => RecordParts::badge(['attempt_label']),
        '__SENT__' => RecordParts::text('calendar', ['submitted_at'], '9rem'),
        '__ORGANISATION__' => RecordParts::text('building', ['organisation'], '9rem'),
        '__REASON__' => $when('reason', RecordParts::section('circle-exclamation', 'Why it was rejected', '<div class="text-break">__VALUE__</div>', ['tone' => 'danger'])),
        '__EXPECTED__' => RecordParts::stat('receipt', 'Expected', ['expected'], 'primary'),
        '__PAID__' => RecordParts::stat('money-bill', 'Sent', ['paid_label'], ['paid_colour']),
        '__MISMATCH__' => $when('mismatch_label', '<div class="text-danger-emphasis"><i class="fas fa-fw fa-triangle-exclamation me-1" aria-hidden="true"></i>__VALUE__</div>'),
        '__PAYMENT_TONE__' => $text('payment_colour', false, 'secondary'),
        '__PAYMENT__' => RecordParts::rows([
            ['hashtag', 'UTR', ['utr_number']],
            ['hashtag', 'Razorpay ID', ['gateway_id']],
            ['calendar-check', 'Paid on', ['paid_on']],
            ['money-bill', 'Paid by', ['kind']],
            ['wallet', 'Payment method', ['method_label']],
            ['user', 'Sent by', ['sent_by_label']],
            ['user-check', 'Checked by', ['checked_by_label']],
            ['clock', 'Checked on', ['checked_at_label']],
            ['note-sticky', 'Note', ['note']],
            ['bag-shopping', 'Order', ['order_status_label']],
        ]),
        '__PROOF__' => $when('proof_image', RecordParts::section('image', 'Screenshot', '<a href="__VALUE__" target="_blank" rel="noopener"><img src="__VALUE__" alt="Payment screenshot" class="img-fluid border rounded" style="max-height: 420px;"></a>')),
        '__FILE__' => [
            'type' => 'template', 'condition' => 'url', 'fallback_template' => '',
            'fields' => ['url' => ['paths' => ['proof_file']], 'name' => ['paths' => ['proof_name']]],
            'template' => RecordParts::section('file-lines', 'Proof', '<a class="text-break text-decoration-none" href="__URL__" target="_blank" rel="noopener"><i class="fas fa-fw fa-file-pdf me-1" aria-hidden="true"></i>__NAME__</a>'),
        ],
        '__ONLINE__' => $list('online_lines', RecordParts::section('credit-card', 'Paid online', '__ITEMS__', ['flush' => true]), $amount, ['__NAME__' => $text('label'), '__VALUE__' => $text('value')]),
        '__BUYER__' => RecordParts::text('user', ['buyer_name', 'buyer_email', 'buyer_phone'], '9rem'),
        '__PHONE__' => $when('buyer_phone', '<a class="text-decoration-none" href="tel:__VALUE__"><i class="fas fa-fw fa-phone me-1" aria-hidden="true"></i>__VALUE__</a>', ['skeleton' => '8rem']),
        '__EMAIL__' => $when('buyer_email', '<a class="text-decoration-none text-break" href="mailto:__VALUE__"><i class="fas fa-fw fa-envelope me-1" aria-hidden="true"></i>__VALUE__</a>'),
        '__ITEMS_LIST__' => ['skeleton' => null] + $list('items', RecordParts::section('bag-shopping', 'Items', '__ITEMS__', ['flush' => true]), $amount, ['__NAME__' => $text('name', '10rem'), '__VALUE__' => $text('total_label', '5rem')]),
        '__MEMBERS__' => $list('members_list', RecordParts::section('users', 'Members', '__ITEMS__', ['flush' => true]),
            '<div class="px-3 py-2 border-top"><div class="fw-semibold text-break">__NAME__</div><div class="text-muted text-break">__DETAILS__</div></div>',
            ['__NAME__' => $text('name'), '__DETAILS__' => $text('details')]),
        '__OTHERS__' => $list('others', RecordParts::section('clock-rotate-left', 'Other payments for this order', '__ITEMS__', ['flush' => true]),
            '<div class="px-3 py-2 border-top"><div class="d-flex justify-content-between gap-3"><span>__STATUS__</span><span class="fw-semibold text-nowrap">__AMOUNT__</span></div><div class="d-flex flex-wrap column-gap-3 text-muted"><span>__WHEN__</span><span>__UTR__</span></div>__WHY__</div>', [
                '__STATUS__' => RecordParts::status(),
                '__AMOUNT__' => $text('amount'),
                '__WHEN__' => RecordParts::text('calendar', ['when']),
                '__UTR__' => RecordParts::text('hashtag', ['utr']),
                '__WHY__' => $when('reason', '<div class="text-danger-emphasis text-break">Rejected: __VALUE__</div>'),
            ]),
        '__RECEIPT__' => $when('receipt_url', '<div><a href="__VALUE__" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="fas fa-file-invoice me-1" aria-hidden="true"></i>Receipt</a></div>'),
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__REF__">
        <div>__SENT__</div>
        <div>__ORGANISATION__</div>
        <x-slot:badge>__STATUS__ __ATTEMPT__</x-slot:badge>
    </x-userinterface::record-header>

    __REASON__

    <div class="d-flex flex-wrap gap-2">__EXPECTED__ __PAID__</div>
    __MISMATCH__

    <x-userinterface::record-section icon="wallet" title="Payment" tone="__PAYMENT_TONE__" flush>__PAYMENT__</x-userinterface::record-section>

    __PROOF__ __FILE__

    __ONLINE__

    <x-userinterface::record-section icon="address-card" title="Buyer">
        <div class="fw-semibold text-break">__BUYER__</div>
        <div class="d-flex flex-wrap column-gap-3">__PHONE__ __EMAIL__</div>
    </x-userinterface::record-section>

    __ITEMS_LIST__

    __MEMBERS__

    __OTHERS__

    __RECEIPT__
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
