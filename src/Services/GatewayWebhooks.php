<?php

namespace Iquesters\Payment\Services;

use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Gateway\GatewayEvent;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\GatewayMessage;
use Iquesters\Payment\Models\GatewayOrder;

/**
 * The gateway's messages (webhook): a payment went through, failed or was given
 * back. Each is checked (signature) and handled once; one that fails part-way
 * is handled again when the gateway sends it again.
 */
class GatewayWebhooks
{
    use Loggable;

    public function __construct(private OnlineGateway $gateway, private OnlinePayments $payments) {}

    /** False when it isn't the gateway's (a wrong signature). */
    public function handle(string $body, string $signature, string $id): bool
    {
        if (! $this->gateway->webhookSignatureOk($body, $signature)) {
            static::logWarning('Gateway message with a wrong signature refused');

            return false;
        }
        $event = $this->gateway->webhookEvent($body, $id);
        $message = GatewayMessage::query()->firstOrCreate(
            ['gateway' => $this->gateway->name(), 'event_id' => mb_substr($event->id, 0, 100)],
            ['type' => mb_substr($event->type, 0, 64)]
        );
        if ($message->handled_at !== null) {
            static::logDebug('Gateway message already handled', ['event' => $event->id]);

            return true;
        }
        $this->react($event);
        $message->update(['handled_at' => now()]);
        static::logInfo('Gateway message handled', ['type' => $event->type, 'event' => $event->id]);

        return true;
    }

    private function react(GatewayEvent $event): void
    {
        match ($event->kind) {
            GatewayEvent::PAID => $this->paid($event),
            GatewayEvent::FAILED => $event->payment ? $this->payments->failed($event->payment) : null,
            GatewayEvent::REFUNDED => $event->refund ? $this->payments->refunded($event->refund) : null,
            default => null,
        };
    }

    private function paid(GatewayEvent $event): void
    {
        $row = $event->payment ? GatewayOrder::query()->where('gateway_order_id', $event->payment->orderId)->first() : null;
        // Another use of the same gateway account: not ours.
        if ($row) {
            $this->payments->settle($row, $event->payment);
        }
    }
}
