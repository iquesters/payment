# Taking payments

## Set up (once per organisation)

**Payment settings** (org-admins and super-admins) → Edit:

- **Take payments by UPI**: the UPI ID and the payee name exactly as the UPI app shows them. A committee member's UPI ID is fine until the organisation's bank account is ready. Optional instructions appear next to the QR.
- **Take cash**: admins record cash themselves (below).
- **Refund and cancellation policy**: shown on every pay page.

The page is for the organisation chosen at the top of the screen. With *All organisations*, it asks you to choose one.

- **Take payments online**: shown once the site's super-admin has turned Razorpay on with its live keys (below), or when it is on for your organisation already: you can always turn it off. People pay by UPI, card, net banking or wallet and are confirmed at once. You can keep UPI and cash on as well; the payer chooses.
- **Who pays the online payment fee**: you (it is taken from the money collected) or the payer (it is added to what they pay).
- **Receipts**: the name, address and GSTIN shown on receipts. Fill in the GST rate only if your organisation charges GST: receipts then become tax invoices.

## How someone pays

1. After registering (or buying a membership) they reach the **pay page** of their order, e.g. reference `TTV-MEET-0042`.
2. They scan the **QR** with any UPI app (on a phone: **Open in a UPI app**). The amount and the reference are filled in.
3. They enter the **transaction ID (UTR)**, the 12-digit number in the UPI app's payment details, and attach a **screenshot**.
4. The order shows **Payment under review** until an admin checks it.

Paying **online** is shorter: **Pay online**, pay on the secure page, and the order is *Paid* right away.

## Money collected online

Online payments go to the site operator's Razorpay account and are kept for your organisation. **Money** shows what came in, the fees, what is left, and how much you can withdraw now (new money is held for a few days first).

1. **Where to send the money**: save the bank account or UPI ID once.
2. **Ask for the money**: the amount is set aside at once.
3. The operator transfers it and marks it sent, with the bank reference. You get an email. If it is refused, the money is back in your balance, with the reason.

You can cancel a request until it is handled.

**Money for an event is held until the event is over** (then the usual few days). If the event is cancelled, its money stays held so people can be refunded. *Money* shows how much is held.

**Changing where the money goes is protected.** When the bank account or UPI ID changes, withdrawals pause for 48 hours and every admin of the organisation gets an email. If nobody in your organisation changed them, tell the site operator at once. A withdrawal asked for before the change still goes to the details it had then; the operator is warned to check with you.

## Receipts

Every paid order has a numbered receipt, on the pay page and in My payments. Numbers run per organisation and financial year (April to March).

## For super-admins: turning Razorpay on

**Online payments**:

1. Put in the **Key ID** and **Key secret** (Razorpay dashboard → Account & Settings → API keys). Start with the test keys (`rzp_test_…`): the payment page then says *Test mode*, and only a super-admin can turn **Take payments online** on for an organisation (choose it at the top, then *Payment settings*). Those payments confirm orders without real money, so turn it off there again before you enter the live keys.
2. In the Razorpay dashboard → Webhooks, add `https://<this site>/payment/webhooks/razorpay` with a secret of your choice and the events **payment.captured**, **order.paid**, **payment.failed** and **refund.processed**. Put the same secret in **Webhook secret**.
3. Set the fees and who pays them, how long money is held and the smallest withdrawal.
4. Tick **Razorpay on**. Untick it to stop all online payments at once; manual UPI and cash go on as they are.

**Withdrawals** lists what organisations asked for, waiting ones first. Open one and choose *Sending it now* before you transfer: from then on the organisation can't cancel it (so the same money can't be asked for twice). After the transfer, choose *Sent* with the bank reference, or *Refuse* with a reason (the money goes back to their balance).

To refund an online payment, refund it in the Razorpay dashboard. The amount is taken from the organisation's balance; the order itself stays paid, so cancel the registration too if it should be.

## Verify payments

**Payments** lists what people sent, waiting ones first. Open one and compare with the bank statement or the UPI app's history:

- the **amount** (shown in red if it differs from the order total),
- the **UTR**, and the **reference** in the payment note.

The opened payment shows everything about it: expected and sent (red when they differ), the UTR, who sent and who checked it, the screenshot, the buyer, the items and earlier payments for the same order. Then choose **Verify** (the order is paid, the registration or membership goes ahead) or **Reject** with a reason. The payer sees the reason on their pay page and can send the details again.

## Cash or UPI at the desk

**Payments → Record a payment**: the order reference, Cash or UPI, the amount received and the day it was paid. For UPI, also the UTR and the screenshot, required or optional as in your Payment settings. It is verified at once and the order is paid. If the amount is less than the total, add a note why.
