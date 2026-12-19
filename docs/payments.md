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
- The share of an order cancelled before it got an invoice is not recorded. While that invoice is on its way, the payment is retried.
- Provider fees are not recorded.

## When a payment waits for you

It is parked in aFina's Deliveries with the reason:

| Code | What happened |
| --- | --- |
| `AZOHO_PAYMENT_MODE_UNMAPPED`, `AZOHO_DEPOSIT_ACCOUNT_UNMAPPED` | a mapping is missing |
| `AZOHO_PAYMENT_INVOICE_MISSING` | the order has no invoice yet; the payment goes on once it has one |
| `AZOHO_POLICY_PAYMENT_ON_DRAFT` | the invoice is a draft whose order changed or whose total you changed in Zoho, or drafts are left to you (`payments.finalize_draft_on_payment`). Other edits of a draft, such as its texts, are kept and do not stop the payment |
| `AZOHO_POLICY_PAYMENT_ON_VOID` | the invoice was voided or deleted in Zoho |
| `AZOHO_POLICY_INVOICE_CUSTOMER` | an invoice belongs to another Zoho customer than the order, or Zoho does not tell whose it is ([below](#whose-invoice-it-is)) |
| `AZOHO_POLICY_PAYMENT_ALLOCATION` | the answer to a payment was lost, and Zoho has it for another customer, amount or day, or on other invoices, than it was sent |
| `AZOHO_POLICY_OVERPAYMENT` | nothing is left to pay, for example because you entered the payment by hand: then ignore the delivery |
| `AZOHO_PAYMENT_CURRENCY_MISMATCH` | the money is in another currency than the invoice; aZoho does not convert it |
| `AZOHO_POLICY_SPLIT_PAYMENT` | the orders belong to several customers or connections, their invoices have different exchange rates, or the payment does not say how much of it is for each order |
| `AZOHO_POLICY_PAYMENT_RATE` | the payment is in a foreign currency and Zoho does not tell the exchange rate of its invoice |

## Whose invoice it is

Before money goes to an invoice, and before a draft is marked as sent or mailed, aZoho reads the invoice and compares its
id and its customer with what it keeps: the [contact](contacts-and-items.md#contacts) of the order's customer or, when
it keeps none (for example after an erasure), the contact the invoice was exported for, as long as the order still has the
same customer. An order given to another customer aZoho has no contact for yet is held. For a payment of several orders
all invoices are checked first. If one is held, none is sent or paid, and an invoice the payment would
create for another of its orders waits too.

The delivery names the order, the invoice and the ids of both Zoho contacts. To solve it:

- give the invoice back to the customer of the order in Zoho; or
- correct the customer of the order in the shop, if the invoice is right. That helps when aZoho already keeps that
  customer's contact; or
- if neither fits, record the payment in Zoho by hand and ignore the delivery.

aFina looks again by itself after a growing pause; redeliver to check at once. aZoho never changes which contact belongs
to a customer because of what an invoice in Zoho shows. A contact you merged into another in Zoho is not followed either.

## No second payment

A payment is never sent twice: after a timeout or a crash aZoho looks in Zoho for a payment with the same
reference, customer, day, amount and mark before it sends again, and waits when it cannot tell. It takes the payment it finds as done only if Zoho has it
on the same invoices with the same amounts. If you changed the payment in Zoho on purpose, ignore the delivery.

Orders paid before this was installed are not recorded by themselves, and aFina does not repeat a delivery that has
succeeded. Record those payments in Zoho by hand.
