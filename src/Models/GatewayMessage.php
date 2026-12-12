<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;

/** A message from the gateway (webhook), so the same one is never handled twice. Its contents are not kept. */
class GatewayMessage extends Model
{
    protected $table = 'payment_gateway_events';

    protected $fillable = ['gateway', 'event_id', 'type', 'handled_at'];

    protected $casts = ['handled_at' => 'datetime'];
}
