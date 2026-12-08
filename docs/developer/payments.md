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
| `GET /me/payments/{uid}` | One order: `items`, the `payments` sent for it, and, while it's still to pay, `can_pay`, `changeable`, `upi` (`link` with the exact amount and reference, `upi_id`, `payee`), `proof_fields` (`utr`: required / optional / hidden; `screenshot`: required / optional), `proof_instruction`, `refund_policy`, `pay_url` (the website's pay page). |
| `POST /me/payments/{uid}/start` | "Continue to payment": the order can't change from now on (as on the pay page). |
| `POST /me/payments/{uid}/proof` | After paying: `utr`, optional `proof` (a file, multipart), `paid_on`. As the organisation's settings ask. Answers the order (now *Being checked*). |

A list row: `uid`, `reference`, `what` ("Alumni Meet: 2 × Pass", "Donation"), `kind` (event / membership / donation / other), `organisation`, `amount`, `currency`, `amount_label` ("₹600"), `status`, `status_label` (To pay / Being checked / Paid / Not accepted, pay again), `to_pay`, `created_at`, `paid_at`.

The Shoz app sends the transaction ID itself; an organisation that requires a screenshot is sent to `pay_url`.

After adding or changing routes on a server that caches routes, run `php artisan route:cache` again (deploys do).

## Service

`PaymentService`: `submitProof(Order, ?userId, utr, ?UploadedFile, ?paidOn)`, `verify(Payment, adminId, ?note)`, `reject(Payment, reason, adminId)`, `markPaid(Order, kind, amount, adminId, ?utr, ?note)`. Each throws `DomainException` with a message for the user when the order or payment can't move.

## Settings (`PaymentConf`, DB conf)

| Key | Default | Meaning |
|---|---|---|
| `require_utr` | `true` | The payer must enter the UTR |
| `require_proof_file` | `true` | The payer must attach a screenshot |
| `proof_max_kb` | `5120` | Largest screenshot (KB) |
| `donation_label` | `Donate` | The word for giving to an organisation (e.g. `Contribute`): the public page's button, the donate page's title, the form's heading "{word} to {organisation}" |

## Tables

- `payment_methods`: per organisation and kind (`upi_manual`, `cash`), `settings` JSON (`upi_id`, `payee_name`, `instructions`), `is_active`.
- `payments`: order, kind, amount, UTR, paid on, proof file, status (`submitted`, `verified`, `rejected`), note / reason, who sent and who verified.

## Donate (apps)

| | |
|---|---|
| `GET /me/donate/{organisation uid}?amount=&order=` | `{organisation, label, may_give, reason, form: {fields, submit_label}, values}`: the website's donate form and its prefill. 404 when the organisation takes no donations. |
| `POST /me/donate/{organisation uid}` | The filled form (`donation_choice`, `amount` for Other, `name`, `phone_code`, `phone`, `gender`, `address`; `order` to change one). Answers `{order_uid, reference, total, message}`; pay it with `/me/payments/{order_uid}`. 422 with `errors` by field. |

Both use `Support\DonationOrders`, as the website's `DonationController` does.
