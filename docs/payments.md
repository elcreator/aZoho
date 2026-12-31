# Payments

Back to the [README](../README.md). See also [Invoices](invoices.md), [Refunds](refunds.md), [Mappings](mappings.md) and
[Configuration](configuration.md#payments).

Every payment aFina records as captured becomes one customer payment in Zoho Books, applied to the invoice of its
order, so the invoice of a paid order closes by itself. That includes money aFina did not take: an sCommerce order marked
as paid and a receipt recorded on it reach aZoho the same way (aFina 0.1.74 and later).

## Set it up first

Two mappings are needed. They are looked up by the payment method code of the shop, then by `*`:

| Domain | Target |
| --- | --- |
| `payment_mode` | the Zoho payment mode: `cash`, `check`, `banktransfer`, `creditcard`, `bankremittance`, `autotransaction`, `others` |
| `azoho.deposit_account` | the id of the Zoho account the money came to, from the `accounts` of the organization snapshot |

Until a method is mapped, its invoice is created as before and the payment is parked; it goes on when you save the
mapping. `payments.export = false` keeps aZoho from recording payments at all.

## What is recorded

- The amount, the day of the capture in the time zone of the organization, the provider's reference (or aFina's payment
  id when it is longer than 50 characters), mode, account and a description. The description ends with a short mark such as
  `#1a2b3c4d5e6f`: leave it there, aZoho recognizes its payment by it after a lost answer.
- A deposit and the rest are two payments of the same invoice.
- One payment for several orders of one customer is one Zoho payment applied to all their invoices. A payment of orders
  of several customers is not split: it is parked.
- The share of an order that [another service invoices](routing.md#zoho-or-another-invoicing-service) is left out. If you give that order
  to Zoho later, its share becomes a Zoho payment of its own. While nobody is chosen for one of the orders, the whole payment waits.
- The share of an order cancelled before it got an invoice is not recorded. While that invoice is on its way, the payment is retried.
- Provider fees are not recorded.

## Gift cards used to pay

With aFina 0.1.85 or later and a gift card package that says how each card is treated (aVoucher), aZoho books the use of a card by
that treatment. A gift card payment without a treatment, and every one with an older aFina, is an ordinary payment as before.

So is a card payment from before the connection existed, whatever its treatment: aZoho got no event of it and cannot read the
treatment. An invoice made later has no line for the card, and nobody is asked. The payment itself is not sent either. If the card was
promotional or single-purpose, correct that invoice in Zoho with your accountant.

| Treatment | On the invoice | Payment in Zoho | What to map |
| --- | --- | --- | --- |
| Multi-purpose card, customer credit | nothing: the order is taxed as usual | yes, to the account of gift cards | `azoho.voucher_account` |
| Promotional card | a discount line that lowers the total | none | `azoho.account` `promotional_use` |
| Single-purpose card | the part it paid is taken off at the tax of the goods and put back with the tax you map, so the total stays and that part is not taxed again | yes, to the account of gift cards | `azoho.voucher_account`, `azoho.account` `single_purpose_use`, `azoho.tax_code` `voucher:single_purpose` |
| Not known | nothing is sent | nothing is sent | a person decides ([below](#a-card-of-unknown-treatment)) |

**Not confirmed by a tax adviser.** How each treatment is taxed and booked is aZoho's reading of
[the rules](legal-basis.md), not advice. Show your accountant this table and an invoice of each kind before you use it. That Zoho
takes a line with a negative price, and a liability account for a payment, is not verified against a real organization either.

### The mappings

- **`azoho.voucher_account`**: `multi_purpose`, `single_purpose`, `customer_credit` or `*` to the id of a Zoho account, for example the
  liability for gift cards sold. Without one, the `azoho.deposit_account` of exactly the card's payment method (`giftcard`) is taken. The
  `*` row of `azoho.deposit_account` and `payments.default_account_id` never are: that is where real money arrives. `payment_mode` works
  as for any other method. A refund of the payment comes from the same account.
- **`azoho.account`** `promotional_use` and `single_purpose_use`: the Zoho item of the added lines. Its income account decides where the
  discount is booked.
- **`azoho.tax_code`** `voucher:single_purpose`: the 0 % tax or the exemption of the part a single-purpose card paid, for example
  `{"tax_id": "…", "exemption_reason": "…"}`; the reason goes into the notes of the invoice. A tax above 0 % is refused. When an order
  has lines with several taxes (goods or delivery without tax count, too), aZoho cannot tell which of them the card paid: add
  `"sold_with_tax_id": "…"`, the tax your cards are sold with, or the order waits.

An order with no tax, or 0 %, on every line, delivery and adjustment line included, gets no lines for a single-purpose card, so their
item and tax need no mapping for it. The card must still have paid no more than the order costs, or the order waits
(`AZOHO_POLICY_VOUCHER_UNPLACED`).

A card can pay what the order costs, to the cent, and no more. When rounding leaves cents between the lines and the order total, a
promotional card that covers the lines takes those cents off the invoice's rounding adjustment, not off a taxed line; a single-purpose card
pays them as money without a tax to leave out. With net prices, a card that covers such an order takes the lines off one by one where their
taxes round differently than the tax of their sum, so nothing is left whichever way your Zoho organization rounds. With net prices and a Zoho
organization that rounds the tax by line, a cent may still stay due when the order total is the one rounded by sum, or when a promotional and a
single-purpose card cover the order together.
When a promotional card is worth more than net-price lines but less than the order, the cents it leaves become the invoice's adjustment, so the
customer can still pay them. With prices that include tax and an order total a few cents below its lines, a few cents of tax may stay on the invoice of 0.00: such invoices
are kept as they were always made, so that those issued before still agree with Zoho.

A promotional discount is shared between the taxes of the order in proportion to what is charged at each, delivery and the
[adjustment line](invoices.md) included. aZoho does not know which lines of an order sell a gift card, so such a line takes part,
too. An adjustment line that raises the order with a tax of its own is one more tax of the order: a single-purpose card then needs
`sold_with_tax_id`. One that lowers the order is not one of the taxes to choose from.

### When the invoice exists already

aZoho looks at all payments of an order when it makes the invoice, so the order in which they arrive does not matter. A draft gets the
lines of a card used later. An issued invoice is never changed: the payment waits with `AZOHO_POLICY_VOUCHER_INVOICED`. Correct the
invoice in Zoho with your accountant, enter the payment there unless the card was promotional, and ignore the delivery.

`payments.export` = `false` stops the payments only; the lines of the invoice are made all the same.

### A card of unknown treatment

Nothing of the order goes to Zoho that is not there yet: no invoice, no payment, also none of its other payments. aFina's **Reviews**
asks *A gift card paid an order and it is not known how it is treated*. Choose one of the four treatments with your accountant; it holds for this one payment
and is kept as an `azoho.voucher_treatment` mapping of the payment id, with the person and the reason. The deliveries go on by themselves.

A person decides this, signed in to the manager: the invoice and the payment are booked by it. An AI agent sees the question in
`afina.review.list` and can suggest an answer to you, but aZoho refuses its decision with every version of aFina. With aFina 0.1.86 or newer
the four choices are also marked `people_only` for agents.

[The import](mappings.md#import-and-export) of a mappings file, on the console or by `azoho:connections:sync`, neither sets nor changes a
treatment. This does not guard aFina's own mapping store: whoever may save mappings there, an agent with that right included
(`afina.mapping.save`), can still write the mapping itself. Leave this one to a person there, too.

Classifying the card later in the gift card package changes nothing for a payment already made.

If your site has its own minimisation policy in aFina for the consumer `azoho/<connection>/payments.v1`, allow `/treatment/role`,
`/treatment/voucher_treatment` and `/treatment/movement_ref` in it. Without the first two every such card is unknown and waits
for a person; the readiness check of the connection says so.

### A card in another currency than the order

A card payment whose currency is not the one of the order stops the order with `AZOHO_POLICY_VOUCHER_CURRENCY`, whether its treatment is
known or not: aZoho does not convert the amount, and no decision and no mapping changes that, so Reviews asks nothing. A question an earlier
version opened for such a card closes by itself when the payment is delivered again; an answer given before that is kept as a mapping, and
the deliveries then wait under this code. If the currency of the order was wrong, the deliveries go on once it is corrected in the shop.
If both are right, make the invoice and its payments in Zoho by hand with your accountant and ignore the waiting deliveries of the order
and its payments.

An invoice that exists already is not changed by such a card; the payment waits under the same code, or under
`AZOHO_PAYMENT_CURRENCY_MISMATCH` for a card that only pays.

### Refunds

The return of a promotional card books nothing: nobody paid the discount. The money paid for the rest is credited as usual. With
`refund.export` = `auto`, a refund of a part of an invoice with gift card lines waits for a person, as the part of the tax in it is not known.

### Expired cards

aZoho books **nothing** when a gift card expires. The liability stays in your books until a person releases it, and no income is recorded by
itself: when that is allowed differs by country. Ask your accountant and make the entry in Zoho by hand.

## When a payment waits for you

It is parked in aFina's Deliveries with the reason:

| Code | What happened |
| --- | --- |
| `AZOHO_PAYMENT_MODE_UNMAPPED`, `AZOHO_DEPOSIT_ACCOUNT_UNMAPPED` | a mapping is missing |
| `AZOHO_VOUCHER_ACCOUNT_UNMAPPED`, `AZOHO_VOUCHER_ITEM_UNMAPPED`, `AZOHO_VOUCHER_TAX_UNMAPPED` | a mapping for [gift cards](#gift-cards-used-to-pay) is missing |
| `AZOHO_POLICY_VOUCHER_TREATMENT` | a gift card paid the order and nobody has decided how it is treated |
| `AZOHO_POLICY_VOUCHER_CURRENCY` | a gift card paid in [another currency](#a-card-in-another-currency-than-the-order) than the order |
| `AZOHO_POLICY_VOUCHER_INVOICED` | a gift card that changes the invoice was used after it was issued |
| `AZOHO_POLICY_VOUCHER_UNPLACED` | the lines of a gift card cannot be told: a promotional card is worth more than the order; a single-purpose card paid more than the order, or than its lines with the card's tax, cost; several taxes fit, or no line has the `sold_with_tax_id` tax; the mapped tax is not 0 %; or the organization data has no rate of a Zoho tax |
| `AZOHO_PAYMENT_INVOICE_MISSING` | the order has no invoice yet; the payment goes on once it has one |
| `AZOHO_POLICY_PAYMENT_ON_DRAFT` | the invoice is a draft whose order changed or whose [content](invoices.md#changes-made-in-zoho) you changed in Zoho, or drafts are left to you (`payments.finalize_draft_on_payment`). Edits aZoho does not compare, such as the notes, are kept and do not stop the payment |
| `AZOHO_POLICY_PAYMENT_ON_VOID` | the invoice was voided or deleted in Zoho |
| `AZOHO_POLICY_INVOICE_CUSTOMER` | an invoice belongs to another Zoho customer than the order, or Zoho does not tell whose it is ([below](#whose-invoice-it-is)) |
| `AZOHO_POLICY_PAYMENT_ALLOCATION` | the answer to a payment was lost, and Zoho has it for another customer, amount or day, or on other invoices, than it was sent |
| `AZOHO_POLICY_OVERPAYMENT` | nothing is left to pay, for example because you entered the payment by hand: then ignore the delivery, and answer "Duplicate" when aZoho [asks about that payment](#when-azoho-asks) |
| `AZOHO_PAYMENT_CURRENCY_MISMATCH` | the money is in another currency than the invoice; aZoho does not convert it |
| `AZOHO_POLICY_SPLIT_PAYMENT` | the orders belong to several customers, or one of them goes to another Zoho connection, their invoices have different exchange rates, or the payment does not say how much of it is for each order |
| `AZOHO_POLICY_PAYMENT_RATE` | the payment is in a foreign currency and Zoho does not tell the exchange rate of its invoice |

## Whose invoice it is

Before money goes to an invoice, and before a draft is marked as sent or mailed, aZoho reads the invoice and compares its
id and its customer with what it keeps: the [contact](contacts-and-items.md#contacts) of the order's customer or, when
it keeps none (for example after an erasure), the contact the invoice was exported for, as long as the order still has the
same customer. An order given to another customer aZoho has no contact for yet is held. For a payment of several orders
all invoices are checked first. If one is held, none is sent or paid, and an invoice the payment would
create for another of its orders waits too.

The delivery names the order, the invoice and the ids of both Zoho contacts. To solve it:

- when it is the same customer, for example after you merged two contacts in Zoho, link the customer to that contact in aFina's
  [Reviews](contacts-and-items.md#a-customer-moved-to-another-contact); or
- give the invoice back to the customer of the order in Zoho; or
- correct the customer of the order in the shop, if the invoice is right. That helps when aZoho already keeps that
  customer's contact; or
- if neither fits, record the payment in Zoho by hand and ignore the delivery.

aFina looks again by itself after a growing pause; redeliver to check at once. aZoho never changes which contact belongs
to a customer by itself because of what an invoice in Zoho shows, also not after two contacts were merged there: it asks a person.

## No second payment

A payment is never sent twice: after a timeout or a crash aZoho looks in Zoho for a payment with the same
reference, customer, day, amount and mark before it sends again, and waits when it cannot tell. It takes the payment it finds as done only if Zoho has it
on the same invoices with the same amounts. If you changed the payment in Zoho on purpose, ignore the delivery.

Orders paid before this was installed are not recorded by themselves, and aFina does not repeat a delivery that has
succeeded. Record those payments in Zoho by hand.

## Payments entered in Zoho

A buyer pays the invoice by bank transfer, and your accountant enters the payment in Zoho Books or matches it in the bank
feed. aZoho then records it in aFina as money for the order, and the shop shows the order as paid. The
[status check](status.md) does it, so it takes up to `poll.interval_minutes`, and only for invoices aZoho exported.

Only a payment counts, and only the part of it applied to the invoice. An invoice that is `paid` because of a credit note or a
write-off does not pay the order. Parts are added up, and one payment for several invoices gives each order its share. The
payment has the day Zoho has for it and the method of `payments.import_methods`.

A buyer who pays by transfer needs the invoice first. By default aZoho makes it only once the order is paid, so map `azoho.trigger` of that payment
method to `on_order` ([Invoices](invoices.md)).

Nothing goes around in a circle: payments aZoho sent are known and not recorded again, and a payment recorded from Zoho is not
sent back. While the answer to a payment aZoho sent is missing, other new payments of that invoice wait until it is settled.

### When aZoho asks

A payment that is not certain is not recorded. It waits in aFina's **Reviews** with the reason:

- the shop has received money for the order that Zoho does not show, for example the buyer paid on the site and the accountant entered the same
  payment by hand;
- the order would be overpaid ([aFina's ledger](#with-afinas-ledger-of-external-money) asks about that itself), more was paid than is applied to invoices, or a part was given back or withheld as tax;
- the payment mode is not in `payments.import_methods`;
- the order is cancelled or not confirmed;
- it may be a payment aZoho sent, or one from before the update.

Choose **Real payment** to record it or **Duplicate** to leave it out for good. If the payment is changed in Zoho before it is recorded, aZoho asks
again. When the payment does not fit the order at all, such as another currency or customer or an amount Zoho does not tell, only
the second choice is offered: correct the cause and aZoho looks again within a day, or at once when the invoice changes.

If a recorded payment is changed or removed in Zoho, or its invoice deleted, aZoho reports it there too and leaves aFina and the shop
as they are: correct the order by hand. The report closes by itself when the payment is in Zoho again as it was. A refund you enter in
Zoho is not read.

### With aFina's ledger of external money

An aFina that keeps money recorded in an accounting service (`ExternalMoneyLedger`, aFina 0.1.82 and later) decides on a
payment entered in Zoho itself, after aZoho's own checks above passed or you chose **Real payment**:

- aZoho reports the payment for each invoice it is applied to: the Zoho payment id, the invoice id as its allocation, the
  amount applied, the day, the reference number and the order of the invoice. aFina adopts it once, when the invoice is bound to
  that one order and the amount fits what the order still owes. Otherwise it waits in aFina's Reviews under *Money recorded in
  an accounting service*, where a person counts it for an order or not.
- aZoho takes over what the person decided at once with aFina 0.1.86 or later, which tells it: the payment is marked as recorded,
  not counted, or, when it left the invoice, taken out of the order, aZoho's own question about it closes, and a cancellation or refund of the order that waits
  looks again. Zoho is not asked for it. When other payments of the order, or the same payment on another invoice, still wait, a
  status check that reads them again is queued. aFina's message can be lost and an older aFina sends none: aZoho then takes the
  decision over when it reads the invoice again, within a day for a payment that waits.
- A payment of more than the order still owes is asked about by aFina alone, not by aZoho first. aZoho still asks when the shop
  received money that Zoho does not show, as this may be the same money.
- A payment that pays a part of what the order owes counts by itself while `payments.import_parts` is `true`, as without the
  ledger; with `false` each part waits for a person in aFina.
- A payment deleted in Zoho is reported as reversed, one taken off the invoice as deallocated, and another amount is reported as
  it is now. aFina keeps the money it recorded and asks the accountant to settle the difference there, instead of aZoho's report.
- A payment that waits in aFina's review and later fails an import check in Zoho (another customer, another currency, a date ahead) is
  reported as deallocated, which closes the review so nobody approves it; it opens again when the payment passes the checks.
  With aFina 0.1.84 or later aZoho first asks the ledger how it holds the payment, also when its order was cancelled or deleted
  since: a review that waits there is closed this way, and aZoho asks you about the payment in its own review instead. A list of
  the invoice's payments that came back short, or shop payments not known yet, never close it.
- With aFina 0.1.84 or later, a counted payment that Zoho moves to another customer is reported as taken off the invoice: aFina
  keeps the payment and asks the accountant (*an adopted payment was taken off its invoice*), and it counts again when the customer is
  back. Finance keeps the payment as recorded either way.
- Another day in Zoho for a counted payment: from aFina 0.1.86 (with its migrations run) aFina asks the accountant itself
  (`EXTERNAL_MONEY_CASH_REDATED`) and aZoho raises nothing of its own. A question aZoho asked before the upgrade closes at
  the next reading of the invoice. With an older aFina aZoho asks (*A recorded payment was changed in Zoho*); the question
  closes when the day is back.
- aFina is told the day of a counted payment only once Zoho shows another one than aZoho recorded, and from then on
  (`azoho_payments.day_changed`; run the migrations). An earlier version could date a payment the day before when it read it
  east of UTC early in the local day, and an unchanged day must not look like a change. Such a payment keeps aFina's question
  after a change and back, as aFina counted the earlier day; settle it there.
- Zoho keeps a day without a time. From aFina 0.1.87 (with its migrations run) aFina is told that day as it is, and the website's
  time zone (`site_timezone` in the system settings) decides when it begins, also when the organization in Zoho has another one:
  - a payment dated today counts at once when that day has begun on the site, even while the organization is still on the day before;
  - a payment whose day has begun for the organization but not on the site waits without a question and is read again soon, as
    Finance takes no time ahead. One that waits in aFina's *Reviews* and is moved to such a day leaves the list and comes back with
    the new day;
  - a day that has begun for neither is a date ahead, which aZoho asks you about.

  Payments reported before the update raise no question about their day. One exception: an earlier aZoho on aFina 0.1.87 told it
  noon, which on a site many hours away can fall on the day before or after. If the day of such a payment also changed in Zoho,
  aFina asks about it once more; settle it there. Update aZoho together with aFina to avoid it.
- With an older aFina, or before its migrations have run, the ledger is told noon of the day in the organization's time zone, the
  same at every reading (more than 12 hours ahead of UTC: the start of that day in UTC). Where that time zone is ahead of UTC, a
  new payment waits until its day begins in UTC, and one moved to such a day leaves aFina's *Reviews* until then (an aFina before
  0.1.86 keeps showing the first day it was told).
- Payments aZoho sends to Zoho are recorded as aFina's own (`ExternalOrigins`), so they are never adopted back, also when they
  are read before aZoho knows their answer. A payment applied to several invoices is recorded with each invoice's order and
  amount, so aFina holds each part while Zoho's answer is missing (aFina 0.1.84 or later and its migrations run; before, the
  first part only, and aZoho's own wait covers the others). A payment aFina adopted from Zoho is never sent there.
- While the migrations of an updated aFina (0.1.96 or newer) have not run, no payment is sent to Zoho. It waits as
  `AZOHO_PAYMENT_AFINA_NOT_MIGRATED` and is sent within minutes after they ran.
- aFina 0.1.84 and later read the invoice reference of an order (`zoho.books.invoice` to `<source>.order`) as that order.
  Before, aZoho wrote a second reference per invoice (`zoho.books.invoice_order`) for it; those rows stay and are not read any
  more. A payment on an invoice whose order has no live invoice reference waits in aFina's review instead of counting itself.

A payment aZoho recorded from Zoho before the update keeps aZoho's own path: it is never reported to the ledger, so it is not
counted twice, and its changes in Zoho are aZoho's reports as before. With an older aFina everything works as described above.

Credit notes applied in Zoho and write-offs are not reported to the ledger yet.

### Settings

`payments.import` is `auto`, `review` (asks about every payment) or `off`. What is entered while it is `off` is not recorded later
either. When it is not set, it is `auto` while `payments.export` is on and `off` while it is off: the shop's own payments then get into Zoho another way than by
aZoho, for example with bank feeds for card payouts, and aZoho cannot tell them from new money and would ask about each one. Set `auto` or `review` to read
payments back all the same.

On a site that exported invoices before the update, only payments entered after the migrations ran are recorded. For older ones nothing happens; where
Zoho does not tell when a payment was entered, its day decides, and one of the day of the update or before is asked about.

While nothing is done about a payment on the site at the same moment, all this is exact. If a buyer pays on the site in the very second a check
records a transfer for the same order, both are recorded, as both may be real: see the payments of the order.
