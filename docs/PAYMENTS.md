# Payments and advertising: rules the code relies on

For people who change this part of the program. How to set a provider up is in the panel and, for
Przelewy24, in [P24.md](P24.md). Everything below is covered by tests; the reason is given where a "simpler"
version of the code would lose somebody's money.

## Where things are

| Class | What it does |
|---|---|
| `PaymentCheckout` | chooses the provider, checks the order, sends the buyer to pay |
| `PaymentRepository` | the orders themselves: creating, statuses, history |
| `PaymentReconciler` | finds out whether an order was paid and delivers it |
| `GrantLedger` | the lease that lets one process at a time deliver an order |
| `PaymentRefunds`, `RefundLedger` | asking the provider for a refund, and what the refund takes back |
| `PaymentStats` | lists, revenue, subscribers |
| `PayU`, `P24`, `ProviderHttp` | talking to the providers |
| `PlanRepository`, `PromoCodeRepository` | plans, giving and taking them, discount codes |
| `AdPricing`, `AdLifecycle`, `AdReview`, `AdPackageRepository`, `AdBanner`, `AdStats` | bought ads: price, life, approval, packages, pictures, numbers |

## Orders

- The row in `payments` exists before the buyer leaves for the provider. Without it nothing could deliver the
  order afterwards, so a checkout that cannot write the row stops.
- The order number is ours (`ext_order_id`, random, at most 64 characters because of PayU). It is the only thing a
  notification can be trusted to bring back.
- Statuses move one way: `NEW` → `PENDING` → `PROCESSING` → `COMPLETED` → `REFUNDING` → `REFUNDED`, or `CANCELED`
  from the first two. `PaymentRepository::setStatus()` handles only `NEW`, `PENDING` and `CANCELED`. A late message
  from the provider can neither bring a cancelled order back nor take a delivered one away.
- Amounts are whole minor units (grosze, cents), never fractions. Revenue is kept per currency and never added up
  across currencies. Orders made in a provider's test mode (`is_test`) and entries made by hand are not revenue.
- `product_snapshot` freezes the product, its price, the buyer and the seller's texts at checkout. Delivery and
  receipts read the snapshot, not the price list, so an edited or deleted plan changes nothing for an order that is
  already on its way.

## Finding out that an order was paid

- There are two ways: the provider's notification, and asking the provider (housekeeping, and the buyer's return to
  the page). Both end in `PaymentReconciler::settle()`, so they cannot disagree. A lost notification is a delay, not a
  lost sale.
- An order nobody paid for is given up after 72 hours. When the provider does not answer at all, PayU orders wait
  7 days.
- Too small an amount or another currency is never delivered. No later answer can change it, so the order is parked for
  an administrator (**Needs attention**) instead of being asked about for ever. The same goes for every error that
  starts with `permanent:`; all others are tried again.
- The housekeeping asks at most 60 seconds per run, the longest unasked orders first, and leaves a provider alone after
  three unanswered questions in a row.

## Delivering exactly once

1. `GrantLedger::claim()` gives one process a lease with a random token for 300 seconds. A crashed process loses it by
   itself, and one that lost it can no longer finish or release somebody else's.
2. In one transaction: lock the payment row, lock the target, deliver, `GrantLedger::complete()`, commit. `granted_at`
   is the proof of delivery and never serves as a lock.
3. The target is locked in the order **group, then account** (or the whole family of an ad). Every place that changes an
   account's plan uses this order, deleting a group too; another order means deadlocks. Without the account lock two
   renewals paid at the same moment read the same end date and one of them disappears.
4. After a failed commit the row is read again, because the commit may have reached the server. If even the rollback
   failed, the lease is left to run out.
5. Messages to the buyer are sent after the commit. A message that fails must not undo or repeat a delivery.

## Plans

- Buying the plan one already has extends it; another plan replaces it, which the buyer confirms before paying. An
  account that holds a group without an end keeps it without an end.
- The period an order paid for is written to its `meta._grant`. A refund takes back exactly that: the unused part, or the
  whole plan with the earlier one restored when it is still valid. A group changed by hand meanwhile is left alone.
- A discount code is reserved at checkout and spent at delivery; an abandoned order hands it back. When such an order is
  paid after all, the use is counted even above the limit, because the price was already promised.

## Providers

- **PayU** answers a new order with 302. It must not be followed: the body carries the address for the buyer. The
  signature covers the raw body of a notification, so it is checked before anything decodes and encodes it again.
  A shop without automatic collection leaves paid orders waiting, and the program collects the money before it
  delivers. Refunds carry our `extRefundId`, so asking twice gives one refund.
- **Przelewy24** signs JSON in a fixed order of fields. A notification only says that somebody paid; without the call to
  `transaction/verify` the money does not reach the shop, and nothing is delivered before it succeeds. The field for
  the time limit is `timeLimit`; the `ttl` in the published list of required fields is a leftover.
- A refund that was accepted is not a refund that happened. The order stays `REFUNDING` until the provider says so, by
  itself or when asked.
- The buyer is taken to the provider by a page of our own whose script moves on (`CheckoutHtml::handOffPage()`). A plain
  redirect does not work: Chromium checks every hop of a sent form against `form-action 'self'` and refuses the last
  one without a word.
- For the same reason the HTML block of a plan may not contain scripts, forms or frames. They would be dead on the plans
  page.

## Advertising

- One purchase is one main ad and the extra places as its children. Payments always belong to the main ad. The order
  lists the children it pays for (`meta.children`) and, for a top-up, the date it pays to (`meta.paid_until`); delivery
  touches only those. A place added while the buyer was paying stays a draft and needs its own order.
- Paid time starts at the approval, not at the payment. Editing a running ad sends it back to the queue, its end date
  stays, and a decision that takes longer than `ads_review_comp_days` is added to it.
- A pause by an administrator gives the time back. Hiding the ad by its owner does not, and the panel says so first.
- What a reviewer approves is what the reviewer saw: the decision carries `AdReview::version()`, and a changed ad has to
  be looked at again.
- Buyers can only make picture ads. HTML and AdSense put somebody's code on every public page, so only an administrator
  may write them, not everybody with the permission to manage ads.
- The type of a banner comes from its content, never from its name. Its size in pixels is checked before it is decoded,
  because a small file can unpack to more memory than PHP has.
- Views and clicks are counted with one-use tokens tied to the session. This keeps the numbers honest enough for a buyer,
  it is not a protection against fraud.
