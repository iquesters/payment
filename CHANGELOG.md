# Changelog

All notable changes to `iquesters/payment` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed (30 Dec): payments are easier to read
- **The Payments list** has the same rows as every other list (record component `payment.summary`), with user-interface's status badge.
- **An opened payment** is the record component `payment.details`: expected and sent as coloured tiles (red when they differ), the payment with its UTR, who sent it, who checked it and when, the screenshot, what an online payment cost, the buyer, the order's items, members and earlier payments, and the receipt. *Verify or reject* stays below it.
- `/payment/payments/data/{uid}` has also what `Support\PaymentDetails` gives; `status_tone` is a variant of the badge (`waiting`, `approved`, `cancel`). `/payment/payments/{uid}/summary` stays for a list that names it. Which attempt a payment is, is counted in one query for the page.
- Needs user-interface 2.16. Run the module's seeder: a list made earlier gets its components, what an admin set stays.

### Changed (28 Dec): messages through hooks
- **Payment says what happened with foundation's `Hook` and declares its 8 messages with `Messages`**, instead of calling `iquesters/notifications` itself. People get the same messages as before.
- **Email is marked *Recommended* too** in *Notification settings*, for all of them but *Payment details received*.
- `PaymentNotifications::available()`, `send()`, `donationMade()`, `payoutAccountChanged()`, `withdrawalAsked()` and `withdrawalHandled()` are gone: the hooks do it.
- Needs foundation 2.9; with `iquesters/notifications`, 1.5.

### Fixed (28 Dec): an old page of *Payment settings*
- **A page opened with test keys and saved once the live keys are in** leaves online payments as they are; before, it turned them off.

### Changed (26 Dec): who turns online payments on
- **With Razorpay's test keys only a super-admin turns online payments on for an organisation.** Its own admins don't see that part of *Payment settings* until Razorpay is on with live keys; where it is on already they do, and can turn it off. With live keys nothing changes.

### Added (24 Dec): record a payment someone made directly to the organisers
- **Record a payment for one order, filled in** (`/payment/orders/{uid}/record`, opened from an event registration): the order can't be changed, the admin adds what they were sent. The order is paid at once.
- **Record a payment takes the screenshot and the day it was paid.** For UPI, the UTR and the screenshot are required, optional or not asked as in the organisation's Payment settings, the same as for payers. Run the module's seeder after the update.
- **When two organisations have an order with the same reference**, the general form asks to choose the organisation at the top first, so the wrong order is never marked paid.
- **The receipt of a payment an admin recorded says the day it was paid**, not the day it was recorded.

### Changed (24 Dec): the organisation is chosen only at the top
- **The Payments and Online money reports have no Organisation filter any more**: with one organisation chosen at the top it shows that one, with *All organisations* every one, and the Organisation column says which.

### Changed (23 Dec): the organisation chosen in the header
- **Payment settings and Money have no list of organisations any more:** they follow the one chosen at the top of the page, and ask to choose one when none is. The older addresses (`/payment/settings/{uid}`, `/payment/money/{uid}`, used in emails) choose that organisation and open the page.
- Needs organisation 2.8.

### Fixed (22 Dec): updating the database
- **The conversion of payment methods and receipts can run again after it stopped halfway** (`php artisan migrate`): nothing is lost and nothing is there twice.

### Added (22 Dec): a new version doesn't break a payment
- **The payment page asks our server again until it answers** (up to about 5 minutes) after someone paid, so a restart in between loses nothing; nobody pays twice.
- **While the database changes for a new version** (foundation `Deploying`), someone who starts to pay waits in line (setting `payment_wait_message`) and goes on by themselves; answers and Razorpay's messages are taken in afterwards. `payment:sync-online --now` also asks about the last minutes' payments.

### Fixed (22 Dec): what a person downloads about themselves
- **A payment is with the buyer's order**, no longer with whoever recorded it: an organiser's file had other people's payments. Run the module's seeder after the update.

### Added (22 Dec): History tab
- **Records open with a History tab** for super-admins and the organisation's admins. After the update, run the module's seeder once: it adds the tab to the tables.

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_payment_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0.

### Added (22 Dec)
- **Payments, withdrawals and settings are in the activity log** (`Support\PaymentActivity`): who confirmed, refused or recorded a payment, paid online, asked for, sent, refused or cancelled a withdrawal, changed where withdrawals go or the payment settings (old and new values). Never a UTR, UPI ID, account number, key or note.
- **Payment screenshots go with the account**: when a deleted account's wait is over (user-management `account_deletion_days`, 30 by default), the screenshots of its payments are removed. The payments stay: amount, date, UTR and status.
- **Its tables are registered as entities** (PaymentSeeder): whose record it is, which fields are personal (masked in the activity log, in a person's export), what each belongs to. The generic entity API may only read them, and only platform admins; nothing changes for the module's own pages. Run `payment:seed`.

### Changed (22 Dec): no JSON in the payment tables (team rule)
- **A payment method's settings are columns** (migration `2026_12_22_000001_payment_json_to_columns`): `payment_methods.settings` → `upi_id`, `payee_name`, `instructions`, `utr_field`, `proof_field`, `fee_bearer`. `setting($key)` reads them as before; save them as columns (`'upi_id' => …`, not `'settings' => [...]`).
- **A receipt is columns and lines**: `payment_receipts.data` → title, seller, sums, tax, how it was paid, paid on; its lines → the new `payment_receipt_lines`. `$receipt->toData()` gives what the receipt page shows (the page is unchanged). Every row is converted; `down()` puts the JSON back. Checked on a copy of a database: forward and back gives the same JSON.

### Changed (22 Dec): genders from master data
- **The donation form's genders are master data** (foundation's list `gender`, `MasterList`): an admin renames, reorders or hides one and the form and its check follow at once. A gender kept in words on an order still fills in after a rename. The donate API fills the options in (user-interface `FormSchemaOptions`). `Donations::GENDERS` is deprecated: use `Donations::genders()`.

### Added (21 Dec)
- **Your own gender filled in when donating**, once you have saved it in your profile; until then a tick box under *Gender (optional)* saves it (foundation `PersonGender`). Needs foundation 2.7.

### Fixed (review, 21 Dec)
- **Payments made with Razorpay's test keys are no longer counted as money**: they pay the order, but are left out of an organisation's balance, what it can withdraw, its Money page and the *Online money* report (`LedgerEntry::real()`; also for test payments made before).
- **A refund told before its payment** (Razorpay doesn't keep the order of its messages) was dropped. The payment is now looked up and entered first, then the refund; when Razorpay can't be asked just then, the message isn't marked handled and is told again.

### Fixed (review of #17, 19 Dec)
- **Needs user-interface 2.11, organisation 2.6 and commerce 2.3** (`composer.json`): it uses what those releases add, so an older one is no longer accepted.

### Fixed (19 Dec)
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added (19 Dec): reports
- **Numbers on the Payment dashboard** (`Reports\PaymentNumbers`): *Received* (confirmed this month), *Received so far*, *To check* and *You can withdraw*.
- **Two reports** (shown by `iquesters/report`): **Payments** (`Reports\PaymentsReport`: every payment, how it was paid, UTR, who checked it; filters Status and How they paid; charts over time and by way of paying; a row opens the payment) and **Online money** (`Reports\MoneyReport`: the ledger: payments received, fees, refunds, withdrawals; totals Received, Fees, Refunds, Withdrawn, Net; cards Coming, Sent to you, You can withdraw).

### Added (19 Dec)
- **The phone box on Donate**: the country code in the mobile's box, and *Verify* on the donor's own email and mobile (`codeField`, `verify: "self"`).

### Added (18 Dec)
- **A WhatsApp line for each message to the payer** (details received, confirmed, not accepted, donation due and received), e.g. *Your payment of ₹600.00 for ORD-0001 is confirmed. Thank you, you're all set!* with the pay link; *Recommended* for *Payment confirmed* and *Payment not accepted*. Sent only where iquesters/notifications has WhatsApp set up and the organisation switched the message on (its Notification settings); the buyer's phone (`buyer_phone`) is passed along. The messages to admins stay email only.

### Fixed (18 Dec)
- The status of an order whose time ran out reads *Time's up* (was *Time ran out*).
- **Opening a cancelled order of your own** (18 Dec, UI test): `GET /me/payments/{uid}` answered *not found*, so the pay page said *This payment isn't on your account.* once a booking's time ran out. It now returns the order (status `cancelled`, *Time ran out* when that was why) with the new `not_payable_reason`; the list still leaves cancelled orders out, and paying them is still refused.

### Added (17 Dec)
- **An order's time to pay** (commerce `pay_by`, e.g. an event's time to book): the API's payment has `pay_by` (UTC) for a countdown; after it, it's *Time ran out*, not to pay, and payment details, *Continue to payment* and paying online are refused with the reason (`Order::notPayableReason()`).

### Fixed (review of #13 and #14, issues #15 and #16)
- **A withdrawal can't be cancelled while it is being sent.** New step *Sending it now* (status `sending`, "Being sent") that the super-admin sets before transferring by hand; the organisation can cancel only while it is waiting, so it can't take the money back and ask for it again. Then *Sent* or *Refuse* as before. Counted as waiting in *Money*.
- **One payment the gateway refuses no longer stops `payment:sync-online`**: it is logged and skipped, the others are still checked; three refused in a row (the gateway is down) stops until the next run. Any refused one makes the run fail at the end.
- **A checkout used again days later is still synced**: using it again marks it, and the sync looks back from its last use (`updated_at`), not when it was made.
- **Refunds in parts of a payment to give back are added up**, each once (by its refund id), up to what was paid. Was: the largest single refund.
- **The checkout page says so when the payment will be returned** (the order was already paid or cancelled), instead of "confirming".
- **A donation alone gets a receipt, not a tax invoice with zero GST**, also when the organisation charges GST.
- **My payments with `public_pages` off**: its rows, record and summary stay on (its menu item stays); only the pay and donate pages go to the public site.
- **The donate API refuses to change a donation that can't change any more** (gone on to pay, or not theirs) with the reason, instead of offering a new donation's form.

### Added
- **Pay online with Razorpay**, next to manual UPI and cash. Off until a super-admin turns it on (**Online payments**, `/payment/online`: on / off, keys, fees), and each organisation ticks *Take payments online* in its payment settings. The operator's own Razorpay account collects for every organisation. A paid order is confirmed at once, nobody checks a screenshot. The payer gets a page of its own (`/payment/checkout/{order}`, a signed link, so the apps and the public site can send people to it). Payments are confirmed by the gateway's signature, by its webhook (`POST /payment/webhooks/razorpay`) and, when neither reached us, by `payment:sync-online` every ten minutes. A refund made in Razorpay's dashboard is taken from the organisation's balance.
- **Fees**: Razorpay's 2% and the operator's own fee (0% by default), both with GST. They are paid by the organiser (taken from its money, the default) or by the payer (added to what they pay), for the site or per organisation.
- **Money** (`/payment/money`, organisation admins): what came in online, the fees, what is left, what can be withdrawn now and what is still held, and every entry. The organisation saves where to send it (a bank account or a UPI ID, encrypted) and asks for a **withdrawal**. A super-admin sends it by hand and marks it sent (with the bank reference) or refuses it, under **Withdrawals**; both sides are emailed.
- **Money is held until the event is over**: money paid online for something another module says is still to happen (the event module: an event not over yet) can't be withdrawn until it is over, then the usual wait. Modules say so through `Contracts\MoneyHold` (`Services\MoneyHolds` asks each one bound); each ledger entry keeps `available_at`. *Money* says what is held, and while paused, from when withdrawals can start again.
- **Bank details are protected**: when an organisation changes where its money goes (bank account or UPI ID), withdrawals pause for 48 hours (setting `payout_pause_hours` on *Online payments*) and every admin of the organisation is emailed (`payment.payout_changed`), so a stolen login can't send the money elsewhere unnoticed. A withdrawal asked for before the change warns the super-admin that the details changed after it was asked for (it goes to the details it had then). New columns `payment_ledger.available_at`, `payment_payout_accounts.paused_until` (migration `2026_12_11_000002`, adds only). `Services\PayoutAccounts`.
- **Receipts**: every paid order has one, numbered per organisation and financial year (`RCT-2627-0001`). With a GSTIN and a GST rate in its payment settings, an organisation gives tax invoices (`INV-2627-0001`), with the GST taken as included in its prices; donations have none. On the pay page, in My payments, and as `receipt_url` in the API.
- **API**: `GET /me/payments/{uid}` also answers `online` (what they pay online, and the fee in it), `receipt_url` and each payment's `kind_label`; `POST /me/payments/{uid}/checkout` gives the page to pay on.
- New tables `payment_gateway_orders`, `payment_gateway_events`, `payment_ledger`, `payment_withdrawals`, `payment_payout_accounts`, `payment_receipts`; new permission `manage-online-payments`. Run `php artisan migrate` and `php artisan payment:seed`.
- Merging accounts (foundation `AccountLifecycle`, `Support\AccountData`): payments sent or checked move to the kept account. Deleting one keeps its payments as they are.
- **Setting `public_pages`** (on by default): off, the pay page (`/pay/{uid}`), Donate (`/donate/{uid}`) and my payments go to the public site (foundation `public_site_url`) at the same path; checking payments and screenshots stay. *Donate* buttons, `pay_url` in the API and the links in emails point to the public site. Needs foundation 2.6.
- **Donate from the apps** (`/api/payment/v1/me/donate/{organisation uid}`, Bearer token): `GET` the website's donate form (form schema) filled in, `may_give` (a verified email or phone) and its reason; `POST` makes the donation order (`order_uid`, to pay with `/me/payments/{order_uid}`); with `order` it changes a donation not yet gone on to pay (the same order). The website's `/donate/{uid}` and the API share `Support\DonationOrders` (prefill, rules, the order).
- **My payments API for the apps** (`/api/payment/v1/me/payments`, Bearer token): the person's own orders for any organisation, things to pay first (`status=pending|paid`); one order with its items, the payments sent and how to pay it (UPI link with the exact amount and reference, what the organisation asks for); `POST …/{uid}/start` (Continue to payment) and `POST …/{uid}/proof` (the transaction ID, optionally a screenshot). Same rules as the website's My payments and pay page. The module now declares its API in `composer.json` (`extra.platform.api`). See `docs/developer/payments.md`.

### Changed
- **Payment and payment method uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place. Screenshots keep their folders.
- **Donate prefills the mobile only when it is the person's own**: verified (they signed in with it by code) or saved by them in Settings (foundation `PersonPhone`); a number an admin typed is left for them to type. The country code and number are read right however the number was stored (`+919800000001` was put whole in *Mobile*). Needs foundation 2.5.

## [1.5.2] – 2026-12-02

### Fixed
- **Every column header sorts**, by what the column shows (a status by its status, an amount by the amount, a date by the date), not only a few; **Shift-click sorts by several columns** (`?sort=status_label,-created_at`). Columns worked out per row (My payments: What, Type) no longer show a sort arrow that did nothing. Payments (admin) and My payments ignored the header click before; the admin list still puts payments to check first when no column is chosen.

## [1.5.1] – 2026-12-01

### Fixed
- **Name is prefilled only when it's a real name**: an account made with a sign-in code gets a name guessed from its email (`pritam@…` → *Pritam*) or phone (*User 0001*); the donate form now leaves *Name* empty for such an account, so the person types their real name (a name they typed, or from Google, is still filled in). Needs foundation 2.4 (`PersonName`).

## [1.5.0] – 2026-12-01

### Changed
- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): The pay page's earlier payments, the Payments list (submitted), My payments. Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [1.4.0] – 2026-12-01

### Added
- **Setting `donation_label`** (default *Donate*): the word for giving to an organisation, e.g. *Contribute*. Used for the public page's button, the donate page's title and the form's heading, *{word} to {organisation}* (was *Support {organisation}*).

## [1.3.0] – 2026-11-30

### Changed
- **The pay page's *Change* button also for orders made before their type was recorded**: found by the order's source (e.g. older membership orders get *Change membership*).

### Added (My payments)
- **My payments** (menu, for everyone signed in; generic table `payment-mine-table`): the person's own orders for any organisation (donations, event passes, memberships), newest first, with *what*, organisation, amount, status (Paid / Being checked / Waiting for payment) and type; filters `?status=paid|pending` and search. A row opens the order: its items, payments (UTR) and, for a donation, what they have given that organisation that year; *Pay now* or *See the order*. Cancelled orders are left out; only their own orders. New permission `view-own-payments` (users, members, admins); the module is now assigned to `user` and `member` too. The pay page links to it (*All my payments*).

### Added (donations)
- **Donate** (`/donate/{organisation uid}`, form `payment-donation-{organisation uid}`): anyone signed in with a **verified email (or phone)** gives to the organisation's donation product (commerce): its suggested amounts as buttons or *Other amount* within its limits, then name, mobile, optional gender and address; the account's email is used (not a typed one). An order (source and ref_type `donation`), then the usual pay page; the organisers verify the payment as usual.
- **Change donation** (pay page, until *Continue to payment*): back to the donate form filled in (amount, name, mobile, gender, address); saving updates the **same order** (its number and pay link) with the new amount. Only the donor's own order; after *Continue to payment* it can't change (409).
- **"Donation: please pay" email** (`payment.donation_due`): when a donation is made, and again when its amount is changed: the amount, the reference and the pay link.
- **"Donation received" email** (`payment.donation_received`): sent instead of *Payment confirmed* when a donation's payment is verified; a thank-you with the amount and reference (a formal receipt comes later).
- **On the organisation's public page** (organisation `PublicPage`, when installed): a *Donate* button (with *Sign in to give.* for visitors). `/donate/{uid}?amount=1000` opens the form with that amount chosen.
- Requires foundation `^2.2` (mobile numbers) and user-interface `^2.5` (amount buttons).

### Changed
- **"Paid on" starts at today** on the pay page (most people pay and send the details the same day) and can't be a future date.
- The email previews' sample data is generic, not one app's.

## [1.2.0] – 2026-11-30

### Added
- **The pay page reminds payers to check Spam / Junk** for the order's emails (payment received, payment confirmed).

### Added (each organisation chooses what payers send)
- **Payment settings → What payers send after paying**: *Transaction ID (UTR)* — Required / Optional / Don't ask — and *Screenshot of the payment* — Required / Optional. The pay page's details form (`payment-proof-{organisation}`, rebuilt on save and when the pay page opens), its wording and the checks follow them. Not set: the module settings `require_utr` / `require_proof_file`, as before. `ProofFields`.

### Fixed
- **The UPI QR code no longer depends on an outside CDN**: it loads user-interface's local copy; if it still can't be drawn, the box says so (the UPI ID and *Open in a UPI app* still work).

### Added (check the order, then pay)
- **The pay page shows the order to check first**, with *Once you continue to payment, this order can't be changed* and the module's **Change** button (`OrderChangeLinks`, e.g. the event's *Change registration*); **Continue to payment** (form `payment-start`, `POST /pay/{uid}/start`) fixes the order, then the UPI QR and the details form show.
- Sending payment details also fixes the order (pages opened before this release). Requires commerce `^2.1`.

### Changed
- The payment settings page says *orders (event registrations, memberships)* instead of *event tickets*, so it fits apps that call them passes.

### Fixed
- **"Open in a UPI app" and the QR work in Google Pay**: the link wrote the UPI ID's `@` as `%40` (`name%40okaxis`), which Google Pay showed as is and the payment failed. `@` is now written as is; spaces and other characters stay encoded.
- **A mobile-number UPI ID** (e.g. `9876543210@ybl`) works as before; typed with spaces or capitals (`98765 43210@YBL`) it is now tidied when saved (and in the link) instead of being refused. The field's hint shows both forms.

## [1.1.0] - 2026-11-27

### Added (emails, with iquesters/notifications)
- **The payer gets an email** when their payment details are received (*under review*), when the payment is confirmed (verified, or recorded at the desk), and when it is not accepted (with the reason and the pay link). The messages are declared by `PaymentNotifications` and sent by the notifications module, whose templates each organisation can reword. Without that module nothing is sent (`suggest`).

### Fixed
- **Each member once in the payment panel**: a bundle's lines (the pass and the membership) both carry the member's details, so their batch showed twice.

## [1.0.0] – 2026-11-27

### Changed (the pay page)
- **Payments list rows are cards** (record component `payment.summary`): the order, a **coloured status badge** (yellow *Waiting for verification*, green *Verified*, red *Rejected*), who paid, amount, UTR, when; a resend marked *2nd attempt*; a rejected one with *Rejected: {reason}*; a warning when the amount differs from the order. Waiting payments stay first. The seeder gives existing Payments tables the card (an admin's own `row_component` is kept).
- **The payment panel lists the order's other payments** (e.g. the one rejected before), with their status, UTR and reason, and **the members' details** given at registration (e.g. *Priya Sen · ISC 2005*), when the event asked for them.
- **No *Done* button** under *Paid* or *payment details received*: it only went back to the page they came from.
- **The same item at the same price shows once, with its count** (*2 × Membership 2027*), on the pay page and in the admin's payment summary (`Order::groupedLines()`). The order record keeps a line per person.


### Added
- **Payment methods per organisation** (`payment_methods`): UPI to a UPI ID (a person's UPI ID is fine until the organisation's bank account is ready) and cash at the desk. Set in **Payment settings** (form schema `payment-settings`), with the organisation's **refund policy** (organisation meta `refund_policy`).
- **The pay page** of a commerce order, `GET /pay/{order uid}` (the buyer, or an admin of the order): the items and total, a **UPI QR with the exact amount and the order reference** (`UpiLink`: `upi://pay?pa=…&pn=…&am=…&cu=INR&tn=TTV-MEET-0042`; drawn in the browser with qrcodejs), "Open in a UPI app" on phones, the instructions, the refund policy, and the payments so far. `?return=/path` adds a Done button back to where the buyer came from (e.g. the event).
- **Proof of payment** (form schema `payment-proof`, `POST /pay/{order uid}`): the UPI transaction ID (UTR) and a screenshot (JPG, PNG, WEBP or PDF; both required by default, see `PaymentConf`). The order moves to *Payment under review*. A UTR already used for another live payment in the organisation is refused; one from a rejected payment may be sent again.
- **Payments** (generic table `payment-table`, waiting ones first): expected vs sent amount, UTR, screenshot, the order's items. **Verify** (the order is paid; commerce fires `OrderPaid`) or **Reject** with a reason the buyer sees (form schema `payment-decision`); the buyer can send the details again.
- **Record a payment** (form schema `payment-mark-paid`): cash or UPI at the desk, by order reference; verified at once. Less than the total needs a note. Any proof still waiting for that order is closed as "Paid at the desk".
- **Who:** super-admins and each organisation's org-admins, for their organisations. Other modules can let more people manage the payments of their orders: `PaymentAccess::allow(fn ($user, Order $order): bool => …)` (e.g. event admins).
- Screenshots are stored on the private `local` disk (`payment/proofs/{payment uid}/…`) and served only to the buyer and the order's admins.
- `payment:seed`: the module, the `manage-payments` permission (role `admin`), the Payments and Payment settings menu items, the form schemas.
