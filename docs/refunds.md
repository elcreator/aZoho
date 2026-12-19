# Refunds and credit notes

Back to the [README](../README.md). See also [Payments](payments.md), [Invoices](invoices.md),
[Mappings](mappings.md) and [Configuration](configuration.md#refunds).

A refund aFina records becomes a credit note in Zoho Books that corrects the invoice of its order. aZoho never gives
money back itself: it only records a refund that happened. aFina reports the refunds of payments it took. A refund
entered in sCommerce for money aFina did not take makes no event, so make its credit note in Zoho by hand.

> **Off by default.** `refund.export` is `false`. Credit notes were checked against aZoho's own fake of Zoho Books only, never
> against a real organization. Turn it on with your accountant, for one refund first, and compare the result in Zoho.
> While it is off, refunds are skipped, and aFina does not repeat them later by itself.

## Set it up first

1. Map `payment_mode` and `azoho.deposit_account` as for [payments](payments.md#set-it-up-first). The account is the one the
   money goes back from. Without them no credit note is made that would need a refund.
2. Set `refund.export` to `true`, for the package or for one connection.
3. Decide about partial refunds (below).
4. If your site has its own minimisation policy in aFina for the consumer `azoho/<connection>/payments.v1`, allow
   `/refunded_at` and `/lines` there. Without them the credit note has the day of the event, and the lines a refund names are not seen.

## What is recorded

For each order the refund returns money of:

1. **A credit note** for the customer of the invoice, in its currency and at its exchange rate, dated on the day of the
   refund in the time zone of the organization. Its reference is `REFUND-` and the identity of the refund: leave it
   there, aZoho recognizes the credit note by it after a lost answer.
2. **Its application to the invoice**, as far as something is left to pay on it.
3. **A refund of the rest** with your payment mode, your account and the provider's reference of the refund.

The credit note also appears in aFina's documents, linked to the invoice it corrects and to its place in Zoho Books.

When a partly paid invoice is refunded, the credit note first lowers what is still open. The part that went to the
invoice is not recorded as money going out, although the customer got it back. If your accountant wants that
differently, leave partial refunds at `manual`.

### Which lines

| The refund | Lines of the credit note |
| --- | --- |
| the whole invoice | all lines of the invoice as Zoho has them, with their taxes |
| a part, naming order lines | those lines with the taxes of the invoice; a part of a line needs its quantity at the invoiced price of a piece, without a discount; not from an invoice with a discount outside its lines |
| a part, without lines | `refund.partial_mode`: `manual` (default) leaves it to you, `single_line` makes one line |

`single_line` takes the Zoho item of the `azoho.account` mapping `refund_line` and the tax of your
[tax rows](taxes.md) for the line kind `refund`. Splitting a refund over the lines in proportion is not built;
`refund.partial_mode=proportional` is refused.

An order line is matched to the invoice by its place, name, quantity and price. If the order or the invoice was changed
since, nothing is guessed.

## Never twice, never too much

- A refund delivered again finds its credit note. After a timeout or a crash aZoho reads Zoho before it sends a step
  again, and waits for you when Zoho does not give a clear answer.
- All credit notes of an invoice together never exceed the invoice. One you made by hand counts as far as it is applied
  to the invoice; one you made and refunded by hand is not seen, so ignore the delivery of that refund. A credit note
  of aZoho that you voided or deleted no longer counts. If you undo the application or the refund of one but keep the
  credit note, the next refund of that invoice waits for you.
- A credit note whose total, currency or customer differs from the refund is neither applied nor refunded.
- A refund waits while the payment it belongs to is parked. If you entered that payment by hand, ignore its
  delivery, and the refund goes on.
- A refund of several orders is one delivery. While one of them needs you, `payments.defer_max_days` does not end it for
  another that waits for its invoice; only aFina's `delivery.park.max_days` does. If all its orders were
  waiting for their invoices first, that deadline stays, because aFina never moves one later.

## When a refund waits for you

It is parked in aFina's Deliveries with the reason:

| Code | What happened |
| --- | --- |
| `AZOHO_REFUND_INVOICE_MISSING` | the order has no invoice yet; the refund goes on once it has one |
| `AZOHO_REFUND_INVOICE_VOIDING` | the order was cancelled and its invoice is being voided; aZoho looks again every minute, until the void is settled or 10 minutes after it was last sent |
| `AZOHO_POLICY_REFUND_ON_DRAFT` | the invoice is still a draft |
| `AZOHO_POLICY_REFUND_ON_VOID`, `AZOHO_POLICY_REFUND_INVOICE_DELETED` | the invoice was voided or deleted in Zoho |
| `AZOHO_PAYMENT_MODE_UNMAPPED`, `AZOHO_DEPOSIT_ACCOUNT_UNMAPPED`, `AZOHO_REFUND_LINE_UNMAPPED` | a mapping is missing |
| `AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION` | a part was refunded without lines and `refund.partial_mode` is `manual` |
| `AZOHO_CREDITNOTE_LINES_MISMATCH` | the lines of the refund do not match the invoice or do not add up to the refund |
| `AZOHO_CREDITNOTE_NET_PRICES` | the invoice has prices without tax and only a part of a line, or an amount without lines, was refunded |
| `AZOHO_CREDITNOTE_NOT_COPYABLE` | the invoice has a shipping charge, an adjustment or a discount outside its lines |
| `AZOHO_CONFIG_REFUND_PARTIAL_MODE` | `refund.partial_mode` has a value that is not built |
| `AZOHO_REFUND_CURRENCY_MISMATCH` | the refund is in another currency than the invoice; aZoho does not convert it |
| `AZOHO_POLICY_REFUND_RATE` | the refund is in a foreign currency and Zoho does not tell the rate of the invoice |
| `AZOHO_POLICY_SPLIT_REFUND` | the refund covers several orders and does not say how much of it is for each |
| `AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE` | the credit notes would be larger than the invoice, for example because you made one by hand |
| `AZOHO_POLICY_CREDITS_UNCLEAR` | the credits on the invoice in Zoho do not match the credit notes aZoho applied, for example because an application was undone |
| `AZOHO_CREDITNOTE_MISMATCH`, `AZOHO_CREDITNOTE_DRAFT`, `AZOHO_CREDITNOTE_CHANGED` | Zoho has the credit note, but with other amounts, as a draft, or already used, voided or deleted |
| `AZOHO_CREDITNOTE_SETTLEMENT_REFUSED` | Zoho has the credit note and refused to apply or refund it |
| `AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS` | an answer was lost and Zoho does not tell what became of the request |

A refund of an order cancelled before it was invoiced has nothing to correct and is skipped. While that invoice is on its
way, the refund is retried.

When a paid order is cancelled, its invoice is not voided. The [cancellation](invoices.md#when-the-order-is-cancelled) waits and ends by
itself once settled credit notes cover the whole invoice.

## Not verified against Zoho

Only the endpoints are confirmed by Zoho's documentation. What aZoho assumes about their fields and answers is listed in
[Zoho API notes](zoho-api-notes.md#refunds-srcrefunds). Wherever an answer differs from that, aZoho stops and parks the refund.
