# Invoices

One order becomes one Zoho Books invoice, in the connection the order is routed to. aZoho creates it when its trigger
happens, keeps its Zoho id in aFina, marks it as sent and records it with the order's documents in aFina.

> Creating a draft and marking it as sent are checked against a real organization, changing one only against the Zoho fake. What is left is listed in
> [Zoho API notes](zoho-api-notes.md#invoices-srcinvoices). Try it with one order first
> (`azoho:invoice:export`), or with `invoice.create_as_draft_only`.

## Before the first invoice

1. Connect the organization, then map every currency you sell in (`azoho.currency`) and the taxes your accountant
   approved (`azoho.tax`). See [Mappings](mappings.md) and [Taxes](taxes.md). The
   [readiness check](manager.md#ready-to-export) on the Zoho tab lists everything that is missing.
2. Switch on **Export orders as invoices** on the connection's form in aFina, or run
   `php artisan afina:connection:update <connection> --config=export_enabled=true`. It is refused until the readiness check
   is passed. Without it the connection has no consumers, and what happens meanwhile is not exported later by itself.
3. Export one order by hand: `php artisan azoho:invoice:export 813`. It stays a draft, so you can check it in Zoho
   and delete it.

## When an order is invoiced

The mapping `azoho.trigger` of the order's payment method decides, then its `default` row, then `invoice.trigger`.

| Trigger | The invoice is created when |
| --- | --- |
| `on_payment` (default) | aFina records a captured payment of the order |
| `on_order` | the order is placed |
| `manual` | you run `azoho:invoice:export {order}` |
| `on_shipment`, `on_completion` | not built yet: treated as `manual` |

Never exported: deleted, cancelled and failed orders, the old orders aFina imports when it is installed, and the old
payments a provider imports.
`azoho:invoice:export` works for any other order, whatever its trigger.

In a shop with several invoicing services an order gets its Zoho invoice only when aFina chose Zoho Books for it. An export by hand of
another order is refused and names the service that has it (`azoho.order.other_issuer`), or says that nobody is chosen yet
(`azoho.order.issuer_undecided`) or that you decided on no service (`azoho.order.no_issuer`). See
[Zoho or another invoicing service](routing.md#zoho-or-another-invoicing-service).

Scripts can queue the same export with `POST orders/scommerce.order/{order}/push` of the aZoho module
(`azoho_manage`, `Accept: application/json`), as **Export now** on the [Zoho tab](manager.md#orders) does, which answers `{"ok": true, "job": "..."}`. It uses the keys of an event, so
the order never gets a second invoice; payments and other deliveries that wait for the order run again afterwards.

## What the invoice holds

- **Lines**: the order lines at the prices the shop stored, gross or net as the tax mapping says. A line discount is
  passed on as a discount of the line. A price the shop stored only in the other form is refused
  (`azoho.invoice.price_mode`), never converted.
- **Shipping**: a line of its own, named by `shipping.line_name` or the delivery method, with the item mapped as
  `azoho.account` `shipping`. `shipping.mode` = `shipping_charge` uses Zoho's shipping field
  instead, unless the shipping is tax exempt or has a tax treatment: that needs a line. Without the mapping, an order
  that needs the line waits with `AZOHO_SHIPPING_UNMAPPED`; other orders go on. Free delivery, electronic delivery
  included, makes no line and needs no item.
- **Rounding**: the lines and shipping must add up to the order total. A gap of up to `rounding.tolerance_per_line` per
  line, at most `rounding.tolerance_max`, becomes the invoice's adjustment. A larger gap stops the export
  (`azoho.invoice.cost_mismatch`). The usual cause is a discount on the whole order that the shop does not spread over
  the lines. `cost_mismatch.policy` = `adjustment_line` adds a line for it instead, taxed by the `adjustment` line kind
  and with the item mapped as `azoho.account` `adjustment`. Ask your accountant first.
- **Gift cards**: a promotional card that paid the order adds a discount line, a single-purpose card two lines that take the tax off its
  part ([Gift cards used to pay](payments.md#gift-cards-used-to-pay)). The order total is checked before them, and a card is measured
  against what the order costs, the adjustment line and the rounding included.
- **Number**: Zoho's own series (`zoho_auto`), or the shop's (`evo`) from `invoice.number_template`. Use the shop's
  only if nobody creates invoices in Zoho by hand. A number Zoho already has stops the export.
- **Reference**: `invoice.reference_template`, the order number by default. Keep it unique per order: aZoho finds its
  own invoice by it after a lost answer.
- **Exchange rate**: Zoho's rate of the day (`fx.source` = `zoho`), or yours (`fixed`, with `fx.fixed_rates`).
- **Language**: `invoice.notes`, `invoice.terms` and `azoho.template` are chosen by the order's language, then
  `invoice.default_lang`. Templates also take `{language}|invoice` and `*`.

Templates know `{reference}`, `{order_id}`, `{domain}` and `{payment_method}`;
`invoice.line_description_template` knows `{sku}` and `{title}`.

A project can change the payload in a listener of `aZoho.InvoicePayload`, which gets it by reference with the order and
the connection. It may not change the customer, the currency or the reference.

## Draft, sent and the total check

After the create aZoho compares Zoho's total with the order's. When they agree it marks the invoice as sent
(`invoice.mark_sent`). With an aFina before 0.1.91 it can let Zoho email it to the customer instead (`invoice.send_email`);
with a newer one [aFina decides about e-mails](#e-mails-to-the-buyer). Before that it
reads the draft again, so one you edited, sent or deleted in Zoho meanwhile is not finalized blindly. It stays a draft
when:

- it was exported by hand, or `invoice.create_as_draft_only` is on;
- the totals differ by more than the tolerance. The invoice is then flagged (`drift_flag` in `azoho_documents`) and left
  to you.

## E-mails to the buyer

With aFina 0.1.91 or newer aFina decides which e-mails buyers get and who sends them. All are off until a person chooses them in
the **E-mail** tab of aFina, for live and test separately. `invoice.send_email` has no effect then, and the readiness check says so while it is on.

- **An e-mail never finalizes an invoice.** In Zoho, emailing a draft would. So the e-mail goes out only after the invoice was
  finalized: by `invoice.mark_sent`, by a payment that opens it, or by a person in Zoho. aZoho finds the last one with the
  [status check](status.md) or when the order changes or is paid. aFina gives an e-mail up 3 days after it learned of the issue.
- **On payment.** The e-mail about an invoice issued on payment waits up to an hour for the payment to be recorded in Zoho. Not when `payments.export` is off.
- **Not e-mailed:** credit notes, the invoice of a cancelled order, and one that belongs to another contact in Zoho than the customer of the order.

| Sender | What happens |
| --- | --- |
| Service (Zoho) | Zoho emails the invoice to the address of the order, with Zoho's own text. aZoho reads the invoice right before. |
| aFina | aFina sends its own text. aZoho fetches the PDF from Zoho once (two requests: the invoice, then its PDF) and attaches it to the document in aFina. When that fails it is tried again for 3 days, less and less often. |

**E-mailed in Zoho already.** When a person e-mailed the invoice from Zoho before the e-mail went out, the buyer does not get it a second time. An
aFina newer than 0.1.93 shows it as sent elsewhere, whoever sends; an older one only stops Zoho, with `EMAIL_SENT_IN_ZOHO`. Use **Send again** if
the buyer still needs it. aZoho goes by Zoho's `is_emailed`, and only for an invoice it did not mark as sent itself: whether marking sets that too
is not known. So with `invoice.mark_sent` on, the default, an invoice that somebody also e-mails from Zoho may reach the buyer twice.
aZoho looks when it fetches the PDF and at each status check, not at the moment aFina sends: what is e-mailed in Zoho in between is not seen in time.

**The PDF on request.** An aFina newer than 0.1.93 asks for a PDF that is still missing, also for an e-mail that a person sends again. aZoho then fetches it again
even if it had given up: at once for another e-mail, after 6 hours for the same one. A PDF that an erasure removed is not fetched again.

When Zoho does not send, the E-mail tab shows a code:

| Code | Meaning, and what you do |
| --- | --- |
| `EMAIL_INVOICE_NOT_FINAL` | A draft again, or an approval is open. Finalize it in Zoho; it is tried again. |
| `EMAIL_INVOICE_VOID_OR_DELETED` | Nothing to send. |
| `EMAIL_ORDER_CANCELLED` | The order is cancelled, deleted or failed. |
| `EMAIL_OTHER_CUSTOMER` | The invoice belongs to another contact in Zoho. Correct it there; it is tried again. |
| `EMAIL_SENT_IN_ZOHO` | Only with aFina 0.1.93 or older: a person e-mailed it from Zoho already. Use **Send again** in aFina if the buyer still needs it. |
| `EMAIL_CONNECTION_INACTIVE`, `EMAIL_NO_CONNECTION`, `EMAIL_NO_ORGANIZATION` | Resume or complete the connection. |
| `EMAIL_ZOHO_REFUSED_…` | Zoho refused, with its own code at the end. It is not tried again by itself. |
| `EMAIL_NO_ANSWER` | The answer was lost, so it may have been sent. aFina asks a person in Reviews; nothing is sent again by itself. |

**When you update** an aZoho that emailed invoices itself: stop the workers, update, run the migrations. An invoice aZoho had Zoho email
before, or may have, is recorded in aFina as history and not e-mailed again by itself. An e-mail whose answer was lost is settled by what Zoho shows: a
draft that is still one after 10 minutes was not emailed, and its order goes on as any other.

If the job worker or the CMS scheduler does not run, aFina sends nothing and no PDF is fetched.

## When the order changes

- A **draft** is rewritten from the order (`policy.update_draft`); its number and date stay. One whose total you
  changed in Zoho is left as it is and flagged, until its total is the one of the order again. One with any other
  [change of its content](#changes-made-in-zoho) is left as it is, too.
- An invoice that is **sent or paid** is never rewritten, only flagged as `order_changed`. Correct it in Zoho. The flag
  goes away if the order returns to what was invoiced.
- A difference you [accepted](manager.md#accepting-a-difference) leaves the invoice as it is, also a draft. When the order or the invoice changes
  afterwards, aFina asks again; the draft does not follow its order by itself then.
- A **cancelled** order voids its unpaid invoice, see below.
- Payment and delivery changes do not touch the invoice; captured money is [recorded on it](payments.md).

## Changes made in Zoho

An equal total does not mean an equal invoice: 100.00 with 20.00 of VAT and 120.00 without VAT are both 120.00. So before aZoho rewrites a draft, marks
it as sent, emails it or voids an invoice, it reads the invoice by id and compares its content with two things: the invoice aZoho would make of the order
now, and the content both sides last agreed on, which is what Zoho answered to the create or the rewrite. The [status check](status.md) does the same for
every invoice Zoho changed. It only reads.

| Compared | Told by |
| --- | --- |
| customer, currency, reference, date, whether prices include tax, total | the order and Zoho |
| due date, VAT and tax treatment, place of supply, exemption, discount, shipping charge and its tax, adjustment, exchange rate | Zoho, and the order as far as aZoho sends them |
| each line: item, name, description, quantity, price, discount, tax, exemption | the same |
| VAT number; for each line the tax rate, tax treatment and account | Zoho only: a change of them is found, what aZoho would have expected is not known |
| whether the invoice is void | Zoho; a void is expected only for a cancelled order |

Numbers are compared as amounts, so `120` and `120.00` are equal. Lines are compared without their order, but each one counts: two equal lines are not one.
The tax rate, tax treatment, exemption, description and account of a line are compared together with the rest of that line, so a value
that moves from one line to another is a change too.
The number, status and amount due of an invoice are Zoho's and may change. A total within the rounding tolerance of the order is equal.

**When Zoho changed something**, aZoho leaves the invoice alone: a draft stays a draft and is not emailed, and a cancellation waits with
`AZOHO_POLICY_CANCEL_INVOICE_CHANGED`. aFina's **Reviews** tab lists the fields with the values of both sides and the ones agreed on, and the
[Orders list](manager.md#orders) marks the order. There are three ways on:

- Undo the change in Zoho, then **Read both sides again** in Reviews, or wait for the status check. Nothing is asked any more, and **Export again** on
  the Orders list sends the draft. A waiting cancellation looks again by itself.
- Change the order in the shop so that it matches the invoice.
- Accept the difference, in Reviews or on the [Orders list](manager.md#accepting-a-difference). That never makes aZoho write: send or void such an invoice in Zoho yourself.

**What cannot be read is unknown**, never zero, empty or deleted. When Zoho leaves out a field both sides must tell, such as the lines, the customer or a tax, nothing is
written and Reviews names the field. When the order cannot be turned into an invoice, for example because a mapping is missing, its delivery waits with that reason as before.

A change of the order alone is no difference anybody has to decide: a draft follows it, an issued invoice is flagged as `order_changed`.

**Not covered:**

- The billing and delivery address, notes, terms, template, custom fields and attachments of the invoice. Zoho may show the address of the contact as it is now.
- An edit made in the moment between the reading and the write. A rewrite replaces it; after a sending or a void the next reading finds it.
- What was in Zoho before. An invoice from before this version, or one whose create got no answer and which no longer is as it was sent, has nothing agreed on. If it is equal to the order, that becomes
  the agreed content; otherwise Reviews asks once, without telling which side changed. A draft from before the update whose order changed meanwhile is such a case.
  "As it was sent" covers everything aZoho sends: the customer, dates, reference, currency and exchange rate, taxes, discount, shipping, adjustment, and each line's item, name,
  description, quantity, rate, discount and tax. What it does not send, such as the account of a line, or the description when no `line_description_template` is set, is taken as Zoho has it.
- Credit notes, payments and contacts. They are not compared this way.
- The time Zoho does not tell: the check finds a changed invoice by its `last_modified_time`. A change that leaves that as it was is found before the next write only.

Listeners of `aZoho.InvoicePayload` run for each comparison, too, so they must only change the payload and give the same result each time. One that adds a
time or a random value would make every invoice look different.

## When the order is cancelled

When aFina reports that an order was cancelled, aZoho reads its invoice from Zoho again and decides by what it finds:

| The invoice in Zoho | What aZoho does |
| --- | --- |
| none, deleted or void | nothing to void |
| a draft | voids it (`cancel.draft` = `void`), or waits for you (`manual`) |
| sent, viewed, overdue or unpaid, with nothing paid or credited | voids it (`cancel.unpaid` = `void`), or waits for you (`manual`) |
| with any payment or credit | never voids it: waits for you, or for credit notes that cover the whole invoice. When refunds already returned all the money, it [credits the unpaid rest](refunds.md#a-partly-paid-invoice) itself (`refund.export` = `auto` only), but not with `cancel.unpaid` = `manual` |
| with another status | waits for you |

Apart from that credit note, void is the only change it makes; it never deletes an invoice. The document in aFina becomes cancelled too. After a lost answer aZoho
reads the invoice before it sends anything again.

A cancellation and a [refund](refunds.md) of the same invoice at the same moment exclude each other: once a credit note is on its
way, the invoice is not voided, and while it is being voided, no credit note is sent. A refund held back by that looks again after a
minute by itself. A void that never got an answer, or whose delivery was ignored, holds refunds back for 10 minutes after it was last
sent, not longer.

An export that is running when the order is cancelled, whether by an event, a payment or by hand, reads the order once more right before
it creates the invoice and right before it sends it, and stops when the order is cancelled. When the request was on its way already,
the cancellation is retried by itself until it can see what became of it, then decides by the table above. After a request
that got no answer and left no trace in Zoho, that takes up to 10 minutes plus the pause to the next retry. With aFina 0.1.89 or later (with
its migrations run) a change of the website's time zone meanwhile does not end that wait early; after a change to a zone further west it can
last longer, by up to the hours between the two zones.

An order taken back while its cancellation is being handled keeps its invoice: aZoho reads the order once more right before it
voids. When the void was on its way already, the change that took the order back looks again every minute, until the invoice is void
or 10 minutes after the void was last sent.

Only the change that cancelled the order counts. Orders that were cancelled before are not looked for, and editing
such an order voids nothing. To void the invoice of one on purpose, do it in Zoho. Redelivering its old cancellation
event in aFina acts on it as well. **Try the void again** on the [Zoho tab](manager.md#orders) runs a waiting cancellation now. Deleted and failed orders void nothing, also when the order was cancelled first and
deleted before the cancellation was handled.

The delivery is parked with a reason when a person has to decide. It looks again when the order changes and by itself
after a growing pause, and ends once the invoice is void in Zoho:

| Code | What happened |
| --- | --- |
| `AZOHO_POLICY_CANCEL_WITH_PAYMENTS` | the invoice has payments or credits, or the shop says money was received for the order although Zoho shows none. [Refunds](refunds.md) whose credit notes cover the whole invoice end it, once they are settled in Zoho. When the unpaid rest could not be credited, the details say why |
| `AZOHO_POLICY_CANCEL_MANUAL` | `cancel.draft` or `cancel.unpaid` is `manual`. Void the invoice, or when payments on it were returned, credit its unpaid rest in Zoho |
| `AZOHO_POLICY_CANCEL_INVOICE_CHANGED` | the total, currency, customer or reference or any other [content](#changes-made-in-zoho) was changed in Zoho or cannot be told, the total is not the one of the order, a difference was accepted, or the invoice was opened again after its void |
| `AZOHO_POLICY_CANCEL_INVOICE_STATUS` | Zoho shows a status aZoho does not know as unpaid |
| `AZOHO_POLICY_CANCEL_UNCONFIRMED` | the order is cancelled, but aFina cannot tell when: it sees the order for the first time, or it comes from another source than sCommerce |
| `AZOHO_POLICY_CANCEL_REFUSED` | Zoho refused the void, for example in a locked period |
| `AZOHO_CONFIG_CANCEL_MODE` | `cancel.draft` or `cancel.unpaid` has another value than `void` or `manual` |
| `AZOHO_ORDER_INVOICE_VOIDING` | the order is no longer cancelled, but its invoice was being voided; aZoho looks again by itself |
| `AZOHO_REFUND_LEDGER_REFUSED`, `AZOHO_REFUND_CREDIT_NOTE_RUNNING` | the credit note for the unpaid rest is refused by aFina's correction ledger, or another credit note needs the room; aZoho [tries again by itself](refunds.md#when-a-refund-waits-for-you) |
| `AZOHO_POLICY_ORDER_REINSTATED` | the order is no longer cancelled, but its invoice is void or deleted |

A paid order that is cancelled stays parked under `AZOHO_POLICY_CANCEL_WITH_PAYMENTS` while `refund.export` is `off`, which is the
default. aZoho does not see a credit note you made and refunded by hand for a paid invoice. Once you have settled the case in Zoho,
ignore the delivery in aFina; otherwise it expires after aFina's limit for parked deliveries (90 days by default).

An order taken back from its cancellation gets no second invoice. Turn the void invoice back into a draft in Zoho and
finish it there, or create an invoice by hand and ignore the delivery. aFina keeps the document of a voided invoice
cancelled even when you open the invoice again.

> Voiding was checked against the Zoho fake only. Set both options to `manual` if you want to see the first cancellations
> yourself. What is assumed is listed in [Zoho API notes](zoho-api-notes.md#cancellations).

## No second invoice

Every step is recorded before it is sent. After a timeout or a crash aZoho looks in Zoho for an invoice with the
reference and the customer it sent, even if the order changed since, and adopts it. It sends again only when Zoho still has none 10 minutes after the request. If Zoho has several, it
chooses none and waits (`azoho.operation.in_doubt_ambiguous`): delete or re-reference the wrong one. With
`dedupe.custom_field_api_name` aZoho also writes its own key into that custom field and recognises its invoice by it.

## When an export stops

An invoice that was moved to another customer in Zoho while it was a draft is not marked as sent or mailed
(`AZOHO_POLICY_INVOICE_CUSTOMER`, see [Payments](payments.md#whose-invoice-it-is)).

A delivery that needs you (a missing mapping, a total that does not add up, a missing fixed rate) is parked, not lost: see
Deliveries in aFina. It runs again when you save an aZoho mapping or the order changes, and otherwise by itself
after a growing pause of up to six hours, for up to 90 days. A configuration change alone does not wake it; redeliver it
to run it at once.

## Links into Zoho Books

With an aFina that shows links, the Connections tab links the organization, and the Documents tab links each exported
invoice and its Zoho contact. They open Zoho Books in a new tab with your own Zoho login.
`azoho:invoice:export` prints the link of the invoice.

## What happens to the invoice in Zoho later

aZoho looks every 15 minutes what became of its invoices. See [Status of exported invoices](status.md).

## For developers

aZoho publishes `InvoiceCreated` once per invoice, also for an adopted one: source `azoho`, entity type
`zoho_books_invoice`, entity id = the Zoho invoice id. The payload has the number, status, currency, `total_minor`,
`balance_minor`, date, reference, trigger, `adopted`, `drift_amount_minor` and the local order (`local.type`,
`local.id`), and no customer data. `organization_id`, `invoice_number` and `reference_number` are null when their digits
could be taken for a card number, which aFina refuses in a payload. A later change of the invoice is not published.
