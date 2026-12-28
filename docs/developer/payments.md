# Payments for developers

## Send a buyer to pay

Create the order with commerce's `OrderService`, then redirect to the pay page:

```php
$order = app(OrderService::class)->create($organisation, ['user_id' => $user->id, 'name' => …, 'phone' => …], $items, ['prefix' => 'TTV-MEET', 'source' => 'event_registration']);

return redirect()->route('payment.pay', ['uid' => $order->uid, 'return' => '/events/'.$event->uid]);
```

`return` must be a path on the site (`/…`); other values are ignored. A free order (total 0) is paid at once by commerce and needs no pay page.

React to payment in your module with commerce's events, not with payment's:

```php
Event::listen(OrderPaid::class, fn (OrderPaid $e) => …); // $e->order
```

## Who manages payments

`PaymentAccess::canManage($user, $order)`: super-admins and org-admins of the order's organisation, plus any rule another module registers (in its service provider's `boot`):

```php
PaymentAccess::allow(fn ($user, Order $order): bool => $order->ref_type === 'event' && EventAccess::isEventAdmin($user, $order->ref_id));
```

The Payments table and Payment settings themselves are for org-admins (`ensure.payment.manager`); a rule only opens verifying the payments of the matching orders.

## My payments API, for the apps (`/api/payment/v1`)

Declared in `composer.json` (`extra.platform.api`), routes in `routes/api.v1.php`; `Authorization: Bearer {token}` (Sanctum). Only the person's own orders; cancelled ones are left out; someone else's answers 404. Times are UTC (ISO 8601).

| | |
|---|---|
| `GET /me/payments` | The person's orders, any organisation: things to pay first, then the newest. `status=pending\|paid`, `page`, `per_page` (max 50). |
| `GET /me/payments/{uid}` | One order: `items`, the `payments` sent for it, and, while it's still to pay, `can_pay`, `changeable`, `upi` (`link` with the exact amount and reference, `upi_id`, `payee`), `proof_fields` (`utr`: required / optional / hidden; `screenshot`: required / optional), `proof_instruction`, `refund_policy`, `pay_url` (the website's pay page). `online` (`amount`, `amount_label`, `fee`, `fee_label`) when it can be paid online, else null. `receipt_url` once paid (a signed link, good for a day). |
| `POST /me/payments/{uid}/start` | "Continue to payment": the order can't change from now on (as on the pay page). |
| `POST /me/payments/{uid}/checkout` | Pay online: `{url}`, a signed page to open in a browser (good for an hour, no sign-in there). `return`: where to go back to, a page of this site or the public site, or the app's own link (`myapp://…`); anything else is dropped. 422 when it can't be paid online. |
| `POST /me/payments/{uid}/proof` | After paying: `utr`, optional `proof` (a file, multipart), `paid_on`. As the organisation's settings ask. Answers the order (now *Being checked*). |

A list row: `uid`, `reference`, `what` ("Alumni Meet: 2 × Pass", "Donation"), `kind` (event / membership / donation / other), `organisation`, `amount`, `currency`, `amount_label` ("₹600"), `status`, `status_label` (To pay / Being checked / Paid / Not accepted, pay again), `to_pay`, `created_at`, `paid_at`.

The Shoz app sends the transaction ID itself; an organisation that requires a screenshot is sent to `pay_url`.

After adding or changing routes on a server that caches routes, run `php artisan route:cache` again (deploys do).

## Online payments

One gateway at a time, behind `Gateway\OnlineGateway` (bound to `RazorpayGateway` in the service provider). Another gateway is another class with the same interface.

| Class | Does |
|---|---|
| `Services\OnlinePayments` | Starts, confirms, settles, fails and refunds an online payment. `offeredFor(Order)`, `charge(Order)`. |
| `Services\GatewayWebhooks` | The gateway's messages: signature checked, each handled once. |
| `Services\FeeCalculator` | What the payer pays and what the organisation gets. |
| `Services\Ledger` | Each organisation's money. Entries are only added (once per `key`); a balance is their sum. |
| `Services\Withdrawals` | `request`, `paid`, `reject`, `cancel`. |
| `Services\Receipts` | The receipt of a paid order (`Listeners\MakeReceipt` on `OrderPaid`). |

A payment counts as paid only when the gateway's signature or webhook says so, for the right order, amount and currency. `payment:sync-online` (scheduled every ten minutes; the app's scheduler must run) asks the gateway about payments it couldn't tell us about. All of them log through foundation's `Loggable`.

Fees, for an order of ₹600 at 2% + 18% GST: when the organiser pays, ₹600 is charged, ₹14.16 is the fee and the organisation gets ₹585.84. When the payer pays, ₹614.51 is charged and the organisation gets ₹600.

## Holding money (`Contracts\MoneyHold`)

Another module can hold an order's money until something is over: implement `MoneyHold::holdFor(Order): ?Hold` (`Hold::until($time)`, `Hold::withNoEnd()`, null when it isn't yours) and tag the class with `MoneyHold::TAG`. `Services\MoneyHolds` asks every tagged class when the money comes in and writes `payment_ledger.available_at` (the latest hold, plus `withdrawal_hold_days`); call `MoneyHolds::refresh($orderIds)` when the thing moves or is cancelled. The event module's `EventMoneyHold` holds an event's money until it is over, and with no end when it is cancelled.

## Bank details (`Services\PayoutAccounts`)

Saving different payout details (`PayoutAccount::matches()` compares them) sets `paused_until` to now + `payout_pause_hours` and emails every admin of the organisation (notification `payment.payout_changed`). `Withdrawals::request()` refuses while paused. The super-admin's withdrawal page warns when the account changed after the withdrawal was asked for (`PayoutAccount::isWhere()`).

## Service

`PaymentService`: `submitProof(Order, ?userId, utr, ?UploadedFile, ?paidOn)`, `verify(Payment, adminId, ?note)`, `reject(Payment, reason, adminId)`, `markPaid(Order, kind, amount, adminId, ?utr, ?note, ?UploadedFile, ?paidOn)`. Each throws `DomainException` with a message for the user when the order or payment can't move.

## Messages (`Support\PaymentNotifications`)

Each is declared once with foundation's `Support\Messages` and sent when its hook is fired (`Support\Hook`). `iquesters/notifications` sends them; without it nothing is sent.

| Hook (subject; data) | Message | To |
|---|---|---|
| `payment.submitted` (payment) | `payment.under_review` | The buyer |
| `payment.verified` (payment) | `payment.verified`; for a donation `payment.donation_received` | The buyer |
| `payment.rejected` (payment) | `payment.rejected` | The buyer |
| `payment.donation.placed` (order; `changed`) | `payment.donation_due` | The donor |
| `payment.payout_account.changed` (payout account; `organisation`, `by`) | `payment.payout_changed` | Every admin of the organisation, and who changed it |
| `payment.withdrawal.asked` (withdrawal) | `payment.withdrawal_asked` | The super-admins |
| `payment.withdrawal.paid`, `payment.withdrawal.rejected` (withdrawal) | `payment.withdrawal_handled` | Who asked for it |

## Settings (`PaymentConf`, DB conf)

| Key | Default | Meaning |
|---|---|---|
| `require_utr` | `true` | The payer must enter the UTR |
| `require_proof_file` | `true` | The payer must attach a screenshot |
| `proof_max_kb` | `5120` | Largest screenshot (KB) |
| `donation_label` | `Donate` | The word for giving to an organisation (e.g. `Contribute`): the public page's button, the donate page's title, the form's heading "{word} to {organisation}" |
| `razorpay_enabled` | `false` | Online payments for the whole site |
| `razorpay_key_id`, `razorpay_key_secret`, `razorpay_webhook_secret` | empty | The operator's Razorpay account (secrets are stored encrypted) |
| `gateway_fee_percent` | `2` | The gateway's fee; its own figure is used when it gives one |
| `platform_fee_percent` | `0` | The operator's own fee |
| `fee_gst_percent` | `18` | GST on both fees |
| `fee_bearer` | `organiser` | `organiser` or `payer`; an organisation can choose for itself |
| `withdrawal_hold_days` | `3` | Days before money can be withdrawn (after any module's hold, below) |
| `payout_pause_hours` | `48` | After the bank details change: hours before a withdrawal can be asked for |
| `withdrawal_min` | `100` | Smallest withdrawal |

## Tables

- `payment_methods`: per organisation and kind (`upi_manual`, `cash`, `razorpay`), with each setting a column: `upi_id`, `payee_name`, `instructions`, `utr_field`, `proof_field` (UPI), `fee_bearer` (online); `is_active`. Read with `$method->setting('upi_id')`.
- `payment_gateway_orders`: one try at paying an order online (amounts, fees, the gateway's ids). `payment_gateway_events`: the gateway's messages, handled once.
- `payment_ledger`: each organisation's online money (collected, fees, refunds, withdrawals); `available_at`: when it can be withdrawn. `payment_withdrawals`, `payment_payout_accounts` (encrypted; `paused_until` after a change).
- `payment_receipts`: number and what it said when issued, as columns (title, `seller_*`, subtotal, discount, total, `tax_*` on a tax invoice, `paid_how`, `paid_reference`, `payer_fee`, `paid_on`); its lines in `payment_receipt_lines` (description, quantity, total, full). `$receipt->toData()` gives it as the receipt page shows it. No JSON columns (team rule).
- `payments`: order, kind, amount, UTR, paid on, proof file, status (`submitted`, `verified`, `rejected`), note / reason, who sent and who verified.

## Donate (apps)

| | |
|---|---|
| `GET /me/donate/{organisation uid}?amount=&order=` | `{organisation, label, may_give, reason, form: {fields, submit_label}, values}`: the website's donate form and its prefill. 404 when the organisation takes no donations. |
| `POST /me/donate/{organisation uid}` | The filled form (`donation_choice`, `amount` for Other, `name`, `phone_code`, `phone`, `gender`, `address`; `order` to change one). Answers `{order_uid, reference, total, message}`; pay it with `/me/payments/{order_uid}`. 422 with `errors` by field. |

Both use `Support\DonationOrders`, as the website's `DonationController` does.
