# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

**A gift card that covers a whole order is right to the cent.** When rounding left cents between the lines and the order total, a card for the whole
order was refused (`AZOHO_POLICY_VOUCHER_UNPLACED`), or one worth a few cents more was accepted. A card may now pay exactly what the order costs, and the
invoice of an order above its lines adds up to it. Every order that was invoiced before gets the same invoice, except with a card worth more than the order.
See [Gift cards used to pay](docs/payments.md#gift-cards-used-to-pay).

**A gift card in another currency than its order has a message of its own**, `AZOHO_POLICY_VOUCHER_CURRENCY`. Until now it was reported as a card of
unknown treatment and sent you to Reviews, where no answer helped; such a question is no longer asked, and an open one closes at the next delivery.
A promotional card in another currency, used after the invoice was issued, was skipped without a word and now waits, too. If you filter
or alert on `AZOHO_POLICY_VOUCHER_TREATMENT`, add the new code.
See [A card in another currency](docs/payments.md#a-card-in-another-currency-than-the-order).

**A task for the accountant can be dismissed.** A refund that is to get no credit note no longer waits for ever: a person with the permission
`azoho_credit_notes` dismisses its task on the Refunds view, with a reason. What it held in aFina's correction ledger is free again. Nothing is sent to
Zoho, the refund delivered again makes no new task, and a credit note found for it later is reported with the name of the dismissed task. Agents and
console commands cannot do it. A migration adds the columns for it. See [Dismissing a task](docs/refunds.md#dismissing-a-task).

**A credit note you make in place of a voided one of aZoho is settled by its refund.** Until now it was reported as fitting no refund. When its reference,
or its invoice, currency and amount, tell for certain which one it replaces, the refund becomes a task and the credit note is compared, recorded and
settled. See [When you replace a credit note of aZoho by hand](docs/refunds.md#when-you-replace-a-credit-note-of-azoho-by-hand).

**Older credit notes in Zoho can be found.** `azoho:creditnotes:scan {connection} --apply` looks through all credit notes, stops at a limit and goes on at the
next run. The status check compares what it stores after everything newer. See [Finding older credit notes](docs/refunds.md#finding-older-credit-notes).

**A link that is only busy is tried again, and an erased customer stops the export.** With aFina 0.1.86 or newer aZoho tells apart why aFina
refused to link a shop record to its Zoho record. When another worker was changing the link, the export runs again by itself (`AZOHO_REFERENCE_BUSY`) and
links the record Zoho already made. When the customer was erased it stops for good (`AZOHO_REFERENCE_ERASED`), before a contact is made or its address is
sent. Until now both were reported as `AZOHO_REFERENCE_CONFLICT`, which now means only that another Zoho record is linked. A refund stopped this way
no longer keeps its amount of the invoice. See [When aFina refuses a link](docs/contacts-and-items.md#when-afina-refuses-a-link).

**A refund that only has to wait goes on by itself.** While another credit note of the invoice is on its way, a refund that needs its room waits under
`AZOHO_REFUND_CREDIT_NOTE_RUNNING` and looks again within a minute; until now it waited for a person under `AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE`. A
credit note that aFina's correction ledger refuses has a code and a text of its own, `AZOHO_REFUND_LEDGER_REFUSED`, and is tried again every hour,
also for the rest of a cancelled order. See [When a refund waits for you](docs/refunds.md#when-a-refund-waits-for-you).

**No credit note for money that only follows Zoho.** When a payment entered in Zoho is reversed or lowered there and a person takes the money or the
difference out of aFina, nothing was sold back. With aFina 0.1.96 or newer aZoho makes no credit note and no task for the accountant for it.

**No payment is sent before aFina's migrations ran.** aFina 0.1.96 refuses to note such a payment, so aZoho waits (`AZOHO_PAYMENT_AFINA_NOT_MIGRATED`)
and sends it once they ran. A refund waits too (`AZOHO_REFUND_AFINA_NOT_MIGRATED`): until then aFina cannot tell whether it needs a credit note.

**An invoice a person e-mailed from Zoho is not e-mailed a second time by aFina.** With an aFina newer than 0.1.93 it is shown as sent elsewhere, and a person can still
send it again. This counts only for an invoice that aZoho did not mark as sent itself, because marking may set the same flag in Zoho. For
the same reason Zoho as the sender no longer refuses an invoice that aZoho marked as sent with `EMAIL_SENT_IN_ZOHO`. See
[E-mails to the buyer](docs/invoices.md#e-mails-to-the-buyer).

**aFina can ask for a missing PDF.** An aFina newer than 0.1.93 asks aZoho for the PDF of an invoice whose e-mail waits for it, also after aZoho had given up
and when a person sends the e-mail again.

**Changed default: payments are not read back where aZoho does not send them.** `payments.import` is not set by default now, which is `auto` while
`payments.export` is on, as before, and `off` while it is off, for the package or for one connection. **Before you update a site with
`payments.export` = `false` that relies on payments entered in Zoho, set `payments.import` to `auto` there**: what is entered while it is off
is not recorded later either. A site whose own copy of the configuration names `payments.import` keeps its value. See
[Settings](docs/payments.md#settings).

**The unpaid rest of a cancelled order waits for a person more often.** This changes what `refund.export` = `auto` does. With `cancel.unpaid` = `manual` aZoho no longer makes a credit note
for the part of an invoice nobody paid; until now it did when refunds had returned all the money. With `void`, the default, it makes one only
when the shop has the order as refunded: with "partially paid", "partially refunded" or "refund requested" the cancellation waits, also when aFina and Zoho agree that all
was returned. A refund after the cancellation is recorded without the rest then. See [A partly paid invoice](docs/refunds.md#a-partly-paid-invoice).

**Link a customer again after contacts were merged in Zoho.** When Zoho shows an invoice under another contact than the one aZoho keeps for the
customer, aFina's Reviews asks whether it is the same customer. A person can link the customer to that contact; until now nothing in the
manager could, and the payments of the invoice waited. An AI agent cannot decide it. See
[A customer moved to another contact](docs/contacts-and-items.md#a-customer-moved-to-another-contact).

**One question about an overpaid order.** With aFina's ledger of external money (aFina 0.1.82 or newer) aZoho no longer asks whether a payment entered in Zoho pays more than the
order owes before aFina asks the same. A question already open closes at the next reading of the invoice, and aFina asks
instead. aZoho still asks when the shop received money that Zoho does not show. See
[With aFina's ledger of external money](docs/payments.md#with-afinas-ledger-of-external-money).

**aFina decides about invoice e-mails.** With aFina 0.1.91 or newer the e-mail about an invoice is switched on, and its sender chosen, in the
**E-mail** tab of aFina. **All are off after the update, also when `invoice.send_email` is on**: that setting has no effect any more, and the
readiness check says so. An e-mail never finalizes an invoice; it goes out after `invoice.mark_sent`, a payment or a person in Zoho finalized it.
Zoho sends each e-mail once, to the address of the order, and never the invoice of another customer; one whose answer was lost is left to a
person. When aFina sends, aZoho fetches the PDF from Zoho once and attaches it. Invoices emailed by an earlier version are not e-mailed again. Stop the workers while you update, and
run the migrations (`azoho_documents.mail_told`). With an older aFina nothing changes. See [E-mails to the buyer](docs/invoices.md#e-mails-to-the-buyer).

**A request in flight stays one when the website's time zone changes.** Before it voids a draft, aZoho waits up to 10 minutes for a
sending of the invoice that got no answer. After a change of the time zone to one further east it could take that sending for settled at
once. With aFina 0.1.89 and its migrations run, aZoho counts from the moment aFina keeps; after a change to a zone further west it can
wait longer, by up to the hours between the two zones. Stop the workers while you update. With an older aFina nothing changes. See
[When the order is cancelled](docs/invoices.md#when-the-order-is-cancelled).

**A person decides how a gift card is treated.** The question about a gift card of unknown treatment in aFina's Reviews takes its answer
from a person signed in to the manager only, because the invoice and the payment are booked by it. An AI agent still sees the question;
its decision is refused with every supported aFina, and with aFina 0.1.86 or newer the choices are marked `people_only`. The mapping keeps
who decided and why. Decisions taken earlier stay as they are. `azoho:mappings:import` and a declared `mappings_file` no longer set or
change a treatment: such rows are skipped and listed, the other rows are imported as before. See [A card of unknown treatment](docs/payments.md#a-card-of-unknown-treatment).

**A payment counts when its day begins on the site.** With aFina 0.1.87 and its migrations run, a payment entered in Zoho with
today's date counts at once when that day has begun in the website's time zone, instead of waiting for it to begin in UTC. When the
organization in Zoho has another time zone, the website's day decides: a payment whose day has not begun on the site yet waits
without a question. Payments reported before the update raise no question about their day; update aZoho together with aFina, as an
earlier aZoho on aFina 0.1.87 can report a neighbouring day on a site many hours away. With an older aFina nothing changes. See
[With aFina's ledger of external money](docs/payments.md#with-afinas-ledger-of-external-money).

**A changed day is left to aFina.** With aFina 0.1.86 and its migrations run, another day in Zoho for a counted payment is asked
about by aFina alone, and a question aZoho had asked about it closes at the next reading. An older aFina is asked about as before.
The day reported for a payment no longer depends on when it is read: east of UTC, a payment entered early in the local day waits
until that day begins in UTC instead of being counted with the day before. A payment an earlier version counted with the day
before raises no question while its day in Zoho stays the same. Run the migrations (`azoho_payments.day_changed`). See
[With aFina's ledger of external money](docs/payments.md#with-afinas-ledger-of-external-money).

**A person's decision on Zoho money counts at once.** With aFina 0.1.86, when a person decides in aFina's Reviews on a payment entered
in Zoho, aZoho takes the decision over at once instead of within a day: it marks the payment, closes its own question about it, wakes
what waits for the money of the order, and queues a status check when other payments of the order still wait. A payment that
left its invoice in Zoho and is taken out of the order in aFina no longer counts as recorded there, so one moved to another invoice
is recorded for that one without a question about it. If aFina's message is lost, the next reading of the invoice takes the decision over, as with an older aFina. See
[With aFina's ledger of external money](docs/payments.md#with-afinas-ledger-of-external-money).

**Gift cards by treatment.** With aFina 0.1.85 and a gift card package that says how a card is treated, a multi-purpose card pays the
invoice from an account of its own, a promotional card is a discount line and no payment, and the part a single-purpose card paid is
not taxed again. An adjustment line of `cost_mismatch.policy` counts as part of what the order costs. A card of unknown treatment sends nothing to Zoho until a person decides it in aFina's Reviews. An issued invoice is
never changed. Nothing is booked for expired cards. Before you update the gift card package, add the mappings: an order that needs a
missing one waits. Gift card payments without a treatment, and every one with an older aFina, are booked as before. See
[Gift cards used to pay](docs/payments.md#gift-cards-used-to-pay).

**Only the order's own payments.** The import of a payment entered in Zoho and the check before the unpaid rest of a cancelled
order is credited counted also the payments of a record of another type with the order's id. Such money could make a payment
entered in Zoho look like one the shop had already recorded, or keep the rest from being credited. Only the order's own payments
count now. The check before the credit also reads all of them, not only the newest 500, so money the shop holds from an older
payment is no longer missed.

**Returns recorded in the shop.** With aFina 0.1.85 a return of cash or a transfer that a person records in sCommerce corrects the
invoice like a refund of a gateway payment: a credit note, a task for the accountant or a wait for a decision, by the same settings,
once for each return, settled in aFina's correction ledger by that refund. aZoho needed no change for it; tests now cover it with
the events aFina stores, and the documentation no longer says that such a return has to be entered in Zoho by hand. See
[Refunds](docs/refunds.md#returns-recorded-in-the-shop).

**More of the same aFina refund.** With aFina 0.1.85, when your accountant refunds more from a credit note the same aFina refund
settled before, such as the rest of an approved difference, aZoho settles the difference in aFina's correction ledger too, once.
With an older aFina it stays outstanding (`top_up_unsupported`), as before; after an update,
`azoho:corrections:backfill {connection} --apply` settles it for a matched or approved task. See
[Refunds](docs/refunds.md#afinas-correction-ledger).

**A withdrawn credit note and aFina's refund.** With aFina 0.1.85 a withdrawn correction no longer holds its refund, so the credit
note your accountant makes in place of one voided in Zoho is settled by the same refund. With aFina 0.1.84 the refund stays with the
withdrawn one, as before; after an update, `azoho:corrections:backfill {connection} --apply` settles the replacement of a matched or
approved task. The test suite passes on both. See [Refunds](docs/refunds.md#afinas-correction-ledger).

**aFina 0.1.84's ledger calls for Zoho payments.** With aFina 0.1.84 or later a payment entered in Zoho binds to the invoice
reference itself, so no `zoho.books.invoice_order` reference is written any more (the rows written before stay). Before aZoho holds
a payment back for another customer, currency or day, or for a cancelled order, it asks the ledger how it holds it, and closes a
review that waits there, so nobody adopts the money in aFina; aZoho's own review opens instead. A payment aZoho sends to several
invoices holds money of each order while Zoho's answer is missing, not only of the first (the first only while aFina's migrations
have not made the allocations table). A counted payment moved to another customer in Zoho is reported as taken off the invoice,
and one whose day changed opens aZoho's *A recorded payment was changed in Zoho* where aFina does not ask about it itself;
Finance keeps the payment either way. With an older aFina everything works as before.
See [Payments](docs/payments.md#with-afinas-ledger-of-external-money).

**Older credit notes in aFina's correction ledger.** `azoho:corrections:backfill {connection}` lists the credit notes of exported
invoices that the ledger holds no correction for, made before aZoho used it or by the accountant for no task, and with `--apply` records
each by the external route: aZoho's own under its refund's key, a matched task's as the match does, one for no task under a key of its
own. Void, deleted and draft credit notes, and those still waiting for a task or the status check, are skipped and counted; a refusal of
the ledger is printed per credit note. A credit note changed in Zoho since the status check read it is left to the status check, which
reads it again: a task's it compares again and records as Zoho has it now, one for no task the next run records. A change of its
tax by rate counts too, also at the same total. A credit note of aZoho applied to several invoices since is skipped (`several_invoices`), as one found. A credit note the status check read before this version has no tax by rate stored:
a dry run counts it `unread`, the first `--apply` hands it back to the status check, and a run after the next `azoho:poll` records it.
Run the migrations. A settlement the ledger refused for a task's credit note it recorded is printed,
and a later run tries it again. It reads Zoho within the status check's share of the day's budget and goes on where it stopped.
See [Refunds](docs/refunds.md#recording-older-credit-notes).

**An accountant's task reserves its credit note.** With `refund.export=accountant`, a task for a refund of the whole invoice, or of an
invoice with a single tax rate, reserves its credit note in aFina's correction ledger when it opens, with the tax base and VAT of the
invoice in Zoho, blocked as `accountant_issues`; the accountant's credit note then issues that reservation. Other tasks reserve nothing.
A refusal of the ledger is kept with the task and shown on its reconciliation and review; the task opens all the same. See
[Refunds](docs/refunds.md#what-a-task-holds-in-afinas-correction-ledger).

**Voided credit notes leave aFina's correction ledger.** With aFina 0.1.84, a credit note voided or deleted in Zoho, of aZoho or of the
accountant, is cancelled in aFina's documents and withdrawn from the correction ledger once (`issuer_voided`). The next credit note of the
invoice is reserved in the same lock, so a replacement larger than the voided one no longer waits when the ledger has room, and a credit
note the accountant made in place of a voided one is recorded under the next key instead of being refused. A withdrawal the ledger refused, or one aFina could not make before an update, is
tried again before the next credit note of the invoice. aZoho no longer sends a credit
note unreserved beside a voided one: with an older aFina, such a credit note waits under `AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE`. The part
of a credit note applied to its own invoice, such as the unpaid rest of a cancelled order, settles its correction as `applied`; a refusal
shows as `correction_applied_error` in the receipt. A voided credit note opened again in Zoho, also the accountant's, holds the next credit note of its invoice
and the cancellation of its order under `AZOHO_POLICY_CREDITS_UNCLEAR`. A top-up under the same aFina refund still cannot be settled in the ledger. See
[Refunds](docs/refunds.md#afinas-correction-ledger).

**Payments entered in Zoho through aFina's ledger of external money.** With an aFina that has it, a payment entered in Zoho that passes
aZoho's checks is reported to that ledger per invoice instead of being captured by aZoho, so aFina adopts it once or asks a person in its
Reviews. A payment deleted in Zoho or taken off the invoice is withdrawn there, another amount reported again. Payments aZoho sends are
recorded as aFina's own and never adopted back; a payment adopted from Zoho is never sent there. Payments aZoho captured before keep their
own path and are never reported. The new setting `payments.import_parts` (default `true`) keeps adding up parts by themselves. Run the
migrations. See [Payments](docs/payments.md#with-afinas-ledger-of-external-money).

**Credit notes in aFina's correction ledger.** With an aFina that has it, aZoho reserves each credit note there before it asks Zoho,
records it once Zoho made it, takes the reservation back when Zoho refuses it, and settles it with the aFina refund that paid it back; a
credit note the accountant made in Zoho is recorded by the external route. A reservation the ledger refuses sends nothing and parks the
refund, and so does a credit note whose lines do not tell its tax base and VAT per rate. The payments consumer now also reads `refund_id`: add `/refund_id` to a minimisation policy of your own. Run the migrations. See
[Refunds](docs/refunds.md#afinas-correction-ledger).

**`refund.export` takes `off`, `accountant` or `auto`.** `false` and `true` keep working as `off` and `auto`. With `accountant` a refund
becomes a task for your accountant, who makes the credit note in Zoho; the status check finds it, also one made without aZoho's reference,
and compares invoice, customer, currency, amount, tax by rate, what was applied, refunded and left, day, payment mode, account and status.
A fitting one closes the task, is linked to the refund and appears in aFina's documents; one that differs keeps the exact difference; one
without a refund is reported and never refunded in the shop. A Refunds view on the Zoho tab and `azoho:refund:report` show the
reconciliation, which the accountant approves with a reason; `azoho:refund:queue` and a button make tasks of refunds skipped while refunds
were off. The new permission `azoho_credit_notes` allows this without `azoho_manage`; run the migrations. Switching to `auto` never makes a
credit note for a refund the accountant has, and parks one a hand-made credit note may cover (`AZOHO_CREDITNOTE_SIMILAR`). See
[Refunds](docs/refunds.md#your-accountant-makes-the-credit-notes).

**Upgrade note: aFina now chooses the invoicing service of each order.** Update aFina to 0.1.81 or later
and run its migrations; aZoho does not work with an older one and Composer refuses it.

- If Zoho Books is your only invoicing service, set nothing. One thing changes: an order without the buyer's country now waits in
  aFina's Reviews instead of getting an invoice.
- If another package issues documents too, such as aFinaFakturoid, set `document_issuers.rules` of aFina **before updating**. Without rules
  every new order waits in the Reviews, unless a service has to issue for it by law. Orders that have a Zoho invoice stay with Zoho; those with
  documents of two services are shown there as conflicts.
- A new scheduled command, `azoho:issuer:refresh`, runs every minute. It sends nothing to Zoho.

**Upgrade note:** add aFina's OAuth callback URL (`https://your-site/afina/oauth/callback`, or the one aFina's
connection card shows) as a redirect URI of your client in the Zoho API Console. Connections connected with 0.1.7
keep working without a reconnect; press Test on their aFina card once, so it shows them as connected.

**Upgrade note: payments check whose the invoice is.** A payment now waits in aFina's Deliveries (`AZOHO_POLICY_INVOICE_CUSTOMER`)
when its Zoho invoice belongs to another customer than the order. This also covers invoices exported before the update, for example
one you moved to another customer, or one whose order got another customer afterwards; payments of such invoices were recorded for the customer Zoho showed. An invoice exported before
the update whose customer's contact was erased in aFina also waits if its order changed since, as nothing tells any more whether it is the same customer. Payments
already recorded are not looked at. There is no setting and no migration. See [Payments](docs/payments.md#whose-invoice-it-is).

**Upgrade note for sites that already export:** from this version a cancelled order voids its invoice in Zoho Books by
itself when nothing was paid on it. Before, the invoice stayed open. This is on by default and also covers invoices made
by earlier versions. To decide about each one yourself, set `cancel.draft` and `cancel.unpaid` to `manual` **before
updating**. Orders cancelled before the update are left alone: nothing is voided by the update, and editing such
an order voids nothing. A cancellation event still waiting in aFina, or redelivered, is acted on. The invoices still open for earlier
cancellations have to be voided in Zoho by hand. The cancellation of an order that was paid now waits in aFina's Deliveries.
While `refund.export` is off, which is the default, it ends only when you ignore it after settling the case in Zoho, or
when aFina's limit for parked deliveries is reached.

**Upgrade note: a check that starts by itself.** For every connection that exports and has exported an invoice, aZoho now asks
Zoho every 15 minutes what became of its invoices. It only reads. It needs at least 1 request a run (96 a day), one more for each
further 200 changed invoices of the organization, and up to 5 for open invoices not seen for 7 days; it stops for the day
at 75 % of `rate.per_day`. The first list goes back to when aZoho last saw its oldest paid or void invoice, so on a site that
exports for long it takes, once, 1 request for each 200 invoices of the organization changed since then, at most `poll.max_pages` (25) a
run until it is through. So the first runs also learn what happened before the update: a paid invoice opened again is open here too, an
invoice voided in Zoho meanwhile becomes cancelled in aFina's documents and one sent there becomes issued, each with
aFina's usual event once, and deleted ones are named on the Zoho tab. To switch it off, set `poll.enabled` to `false`, for all or for one connection,
**before updating**. If your Zoho plan allows few requests, set `rate.per_day` to it or raise `poll.interval_minutes`. Run the migrations: exports need
the new column `azoho_documents.exported_total`.

**Upgrade note for sites that turned `refund.export` on:** a refund of a partly paid invoice is now recorded as money given back. Before,
the credit note went to the open part of the invoice first, and that part of the money did not show in Zoho. Credit notes begun
before the update are finished the old way; settled ones are not changed, so check those of partly paid invoices with your
accountant. A refund of money Zoho does not show as paid, for example with `payments.export` off, now waits under
`AZOHO_POLICY_REFUND_UNPAID`. A partly paid order that is cancelled gets all of its invoice credited once the money is refunded. Run the migrations:
refunds need the new column `azoho_documents.refund_total`.

**Upgrade note for sites that already export and charge for delivery:** map `azoho.account` `shipping` to a Zoho item **before
updating**. Until now the shipping line went to Zoho without an item when none was mapped; now such an order, and a change of its
draft, waits with `AZOHO_SHIPPING_UNMAPPED` until you map one. Finished invoices are not touched.

**Upgrade note for accepted differences:** run the migrations; exports, payments, cancellations and the status check need the new table
`azoho_accepted_differences`. Nothing is accepted by the update. The Orders list no longer shows a difference on void or deleted invoices.

**Upgrade note: the content of invoices is compared.** Run the migrations; one adds two columns to `azoho_documents`. The status check makes 1 more request for each invoice that changed, at most 10
a run. Old invoices are not read all at once. Accepted differences stay accepted and are passed on to aFina. Three things behave differently: a draft you edited in Zoho is no longer sent, rewritten or voided
when its total still fits; a draft with an accepted difference no longer follows its order by itself, aFina asks first; and an invoice with an accepted difference is not voided when its order is cancelled.
A draft exported before the update whose order changes is asked about once in aFina's Reviews. Listeners of `aZoho.InvoicePayload` now also run for comparisons.

**Upgrade note: payments entered in Zoho now pay the order in the shop.** A payment your accountant enters in Zoho Books on an invoice aZoho
exported is recorded in aFina, and the order counts as paid. This is on by default. On a site that has exported invoices it starts with the day of the
update: payments entered before are not recorded. Run the migrations with the update, as their time is that start. If you enter such payments in
the shop by hand as well, stop doing so, or set `payments.import` to `off` or `review`, for all or for one connection, **before updating**. Do the same when payments of
the shop reach Zoho another way than by aZoho (`payments.export` = `false`). It needs aFina Finance, the status check
(`poll.enabled`), and 2 more requests for each changed invoice with such payments plus 1 for each of them. New tables: `azoho_payments`, `azoho_payment_imports`, `azoho_reviews`.

### Added

- **Changes of an invoice in Zoho are found at equal totals too.** Before aZoho rewrites, sends, emails or voids an invoice, and after each change in Zoho, it compares the customer, currency, dates,
  lines, discounts, taxes and accounts with the order and with what was last agreed on. One somebody changed is left alone, and aFina's Reviews tab shows the fields. See
  [Changes made in Zoho](docs/invoices.md#changes-made-in-zoho).
- **One invoicing service per order.** aZoho is a document issuer of aFina: it creates an invoice, on its trigger or by hand, only for an
  order aFina gave to Zoho Books. Payments, refunds and cancellations of another service's order end without a request to Zoho, without waiting and
  without stopping the orders after it, and run again when the order is given to Zoho. A payment of several orders records the shares of the orders
  Zoho invoices; before, it was refused. The Orders list names the other service and offers no export. `azoho.route` still chooses between Zoho
  connections. See [Zoho or another invoicing service](docs/routing.md#zoho-or-another-invoicing-service).
- **Payments entered in Zoho pay the order.** The status check records a payment entered in Zoho Books on an exported invoice as money for its order: in
  full, in parts, or the share of a payment for several invoices. Payments aZoho sent are never recorded again, and recorded ones never sent back. What is not certain,
  such as an order paid on the site too, an excess or an unknown payment mode, waits in aFina's Reviews with the answers **Real payment** and
  **Duplicate**; a recorded payment changed or removed in Zoho is reported there. Settings `payments.import` (`auto`, `review`, `off`) and
  `payments.import_methods`. See [Payments entered in Zoho](docs/payments.md#payments-entered-in-zoho).
- **The Zoho item for shipping is asked for only when needed.** The readiness check reads the active delivery methods of
  sCommerce: a shop that delivers only electronically, or always for free, can switch the export on without it. When aZoho
  cannot tell, it warns and does not block. It now also asks for the item in `shipping_charge` mode when the tax of shipping
  needs a line. An order with paid delivery and no item mapped (`azoho.account` `shipping`) waits with `AZOHO_SHIPPING_UNMAPPED`
  instead of getting a line without an item; other orders go on. See [The shipping item](docs/manager.md#the-shipping-item).
- **Accept the difference** on the Orders list: a manager with `azoho_manage` says with a reason that an invoice may differ from its
  order. It holds for exactly that content of both and ends when either changes, also at the same total; payments, sending and delivery
  changes do not end it. aZoho still does not send or rewrite such a draft, and cancellations and refunds go as before. The
  order shows who accepted what and why, also for ended ones, and the new filter **Differs, accepted** lists them. For scripts
  `POST orders/{type}/{order}/accept-difference`. The status check reads an accepted invoice by id, at most 10 a run, only after Zoho changed it.
  See [Accepting a difference](docs/manager.md#accepting-a-difference).
- **Orders, Sync log and Tasks on the Zoho tab.** Orders lists the exported invoices with their status in Zoho and what each order needs:
  an invoice that differs from its order or was deleted in Zoho, and deliveries that wait or failed, with the reason and a link to
  where it is solved. **Export now** queues an export; **Try the void again** runs the waiting cancellation of an order with all its
  checks (`POST orders/{type}/{order}/void`). The log shows what aZoho wrote to Zoho without personal data, and Tasks the jobs that wait
  or failed. Opening them never calls Zoho. See [The Zoho tab](docs/manager.md#orders).
- **Status of exported invoices.** aZoho reads back when an invoice was sent, paid, voided, edited or deleted in Zoho and
  keeps its status, number, total and balance. aFina's documents follow a void and a sent draft once. A paid invoice never
  becomes a payment of the order, and a void or deleted one is never created again. Invoices aZoho did not export are ignored. Runs as the job `azoho.sync`, every
  `poll.interval_minutes` or with `azoho:poll`. New option `poll.enabled`; `poll.interval_minutes`, `poll.overlap_seconds`, `poll.max_pages` and
  `reconcile.stale_days` are read now. Checked against the fake only. See [Status of exported invoices](docs/status.md).
- `POST orders/{type}/{order}/push` of the aZoho module queues the export of one order, as `azoho:invoice:export` does at once.
- **A Zoho tab in aFina's manager module** (aFina with package tabs, permission `azoho_view`): for each connection a
  readiness check that says what the invoice export still needs and links to where it is set, the organization as Zoho
  described it, and **Refresh reference data**, which queues the new job `azoho.metadata`. Opening the tab never calls
  Zoho. The aZoho module now opens this tab. See `docs/manager.md`. `readiness.currencies` is read now.
- **Cancelled orders.** The cancellation of an order reads its invoice from Zoho again and voids it when it is a draft or unpaid
  and unchanged (`cancel.draft`, `cancel.unpaid`: `void` or `manual`). An invoice with payments or credits is never touched:
  the delivery waits for a person, or for settled credit notes that cover the whole invoice. A changed invoice, an unknown
  status and a refusal of Zoho wait too, each with its own code. A void and a credit note of the same invoice exclude each
  other, also when both are handled at once (new column `azoho_documents.voiding_until`, run the migrations). An export
  running while its order is cancelled creates or sends nothing more, or the cancellation waits for what is on its way. A create without an
  answer that left no invoice in Zoho is sent again after 10 minutes, no longer at once. An order taken back from its cancellation gets no second
  invoice. Voiding was checked against the fake only. See [When the order is cancelled](docs/invoices.md#when-the-order-is-cancelled).
- **Credit notes for refunds**, off by default (`refund.export`). A refund becomes one Zoho credit note per order, built from
  the invoice as Zoho has it and refunded from your mapped account by exactly what the customer got back, never more than Zoho
  shows as paid. For a cancelled order it covers all that is left of the invoice, and the unpaid part is applied to it, so the
  cancellation ends by itself; also when the refund came before the cancellation. Refunds of
  the whole invoice and of named order lines are covered; a partial refund without lines is left to you or becomes one mapped
  line (`refund.partial_mode`). Each step is done once even after a lost answer, and credit notes never exceed their
  invoice. The answers of Zoho were checked against the fake only. See [Refunds and credit notes](docs/refunds.md).
- **Payment export.** A captured payment becomes one Zoho customer payment applied to the invoice of its order, so a paid
  order's invoice closes by itself; partial payments, several orders of one customer, excess as credit and foreign currencies
  at the invoice's rate are covered. A payment that comes before its invoice waits for it, and a lost answer is looked up in
  Zoho before anything is sent again. **Before updating**, map `payment_mode` and `azoho.deposit_account` for your payment
  methods (or `*`): payments without them are parked until you do. Set `payments.export` to `false` if payments get into
  Zoho another way, such as bank feeds. `payments.defer_interval_minutes` is gone; aFina decides when to look again.
- **The customer of an invoice is checked** before a payment is put on it and before a draft is marked as sent or mailed, for all
  invoices of the payment before the first change in Zoho. After a lost answer a payment found in Zoho counts as done only with the
  invoices and amounts it was sent with (`AZOHO_POLICY_PAYMENT_ALLOCATION` otherwise), and one that was held meanwhile is looked up again before it is sent.
- **Export orders as invoices** (`export_enabled`) on aFina's connection form and in `afina:connection:update`. It could
  only be set in the config before.
- Invoice export: an order becomes one Zoho invoice on payment, on order or with `azoho:invoice:export {order}`
  (`azoho.trigger`, `invoice.trigger`), with shipping as a line, a check of the totals before and after the create, Zoho's
  or the shop's numbers, Zoho's or fixed exchange rates, and texts by language. A lost answer is looked up in Zoho, so
  it makes no second invoice. A changed order updates a draft and flags a finalized invoice. Connections with
  `export_enabled` subscribe to aFina's order and payment events; what needs the owner is parked and runs again after a
  mapping or the order changes. Publishes `InvoiceCreated` and records the invoice in aFina's documents. Needs `ext-bcmath`.
- Links into Zoho Books on aFina's screens (aFina with `LinkingConnectionSource`): the organization of a connection,
  an exported invoice and its contact.
- The `azoho.account` mapping takes `adjustment`.
- The Zoho organization is chosen on aFina's connection form (aFina with choices after connect): the **Organization**
  field lists the organizations of the connected login. aZoho refuses one another Zoho connection holds, and a change
  or clearing once the connection has Zoho documents; the check after the save claims it, records it and takes the
  snapshot, undoes it if the claim is lost, and until it is finished nothing is sent to that organization. aZoho's
  module page names aFina's connections screen. `GET connections/{id}/organizations` and
  `POST connections/{id}/organization` are deprecated and work as before.
- Connect a Zoho account from aFina's connection card (aFina with its public OAuth callback, token endpoint
  choice and grant check): aFina runs the sign-in, takes the token endpoint of the login's data centre from Zoho's
  `accounts-server` (Zoho's accounts hosts only) and keeps it for refresh and revoke. aZoho refuses a grant of
  another data centre than the chosen organization, and one that cannot reach it (asking Zoho with the new token),
  so the stored grant keeps working; it records the data centre and `api_domain` of an accepted one. A connection whose OAuth client comes from the environment keeps aZoho's own connect.
- Package skeleton: service provider, `config/aZoho.php` merged under `cms.settings.aZoho`, English messages.
- Migrations for the aZoho tables (`azoho_documents`, `azoho_oauth_states`, `azoho_rate_windows`) and the
  `azoho_view` / `azoho_manage` manager permissions.
- `FakeZohoBooks`: an in-process and HTTP fake of Zoho Books and Zoho Accounts with a call journal and fault
  injection, for tests and the demo.
- `ZohoHttpClient`: every Zoho data centre, `organization_id` and token handling with one refresh on 401, a rate
  limiter shared across processes (per minute and per day per organization), a daily throttle, typed errors
  (`RateLimitException`, `ZohoAuthException`, `TransientException`, `InDoubtException`, `ValidationException`,
  `PolicyException`, `ConfigurationException`), their mapping to kernel delivery outcomes, and redaction of
  tokens and OAuth secrets in logs, errors and the fake journal.
- Connecting Zoho Books: connections in the aFina connection store (created in the UI or mirrored from config with
  `azoho:connections:sync`), OAuth for server-based and self clients in every data centre with a one-time state,
  an accounts-host allowlist and a public callback announced to aCloudflare (`azoho.WebhookRejected` on refusals),
  access-token renewal once per connection under the kernel lock, `needs_reauth` when Zoho refuses the grant, and
  disconnect with revoke. A reconnect keeps the organization only if the new login reaches it; otherwise it is
  cleared, or the grant is refused when the connection has Zoho documents.
- Organization choice and a metadata snapshot (taxes, currencies, accounts, templates, tax exemptions, payment
  modes) with `azoho:metadata` to refresh it; the organization's time zone drives the daily budget.
- Manager JSON endpoints for these steps, each checked against `azoho_manage` from the stored role.
- Routing of orders to connections (`azoho.route`, recorded connection, single active connection), with a free
  wait while no connection or several take an order.
- Zoho contacts per customer, guest (hashed email) and currency, with B2B/B2C, VAT number, billing address and
  country mapping, email dedupe and an address refresh; Zoho items by SKU in `match_or_create`, `match_only` and
  `adhoc` modes. Both kept as aFina external references and created through the kernel operation runner.
- Mapping domains over the aFina mapping store, `azoho:mappings:export` and `azoho:mappings:import` (validation,
  dry run, strict mode, no secrets) and a declared `mappings_file` imported by `azoho:connections:sync`.
- The Zoho connection kind for aFina's connection screen, CLI and MCP (`ZohoConnectionSource`).
- Tax decisions (§13):
  - the port `TaxResolverInterface` with its contexts and decisions;
  - the default `MappedTaxResolver`: the seven-level `azoho.tax` lookup, document rows, `tax.country_strategy`,
    `tax.line_data_mode` (`prefer`, `verify` or `ignore`) over the shop's line tax data, and placeholders;
  - the customer kind classifier (`tax.b2b_detection`: `never`, `vat_present` or `vat_validated`);
  - consistency checks on every decision;
  - `OrderTaxes`, the tax step the invoice export uses.

  Errors: `azoho.tax.unmapped`, `azoho.tax.incomplete_decision`, `azoho.tax.unknown_tax_id` and
  `azoho.tax.rate_mismatch`. A project can bind its own resolver.
- The mappings import checks the keys of `azoho.tax` (country, customer kind, line kind) and of `azoho.tax_rate`
  (`{country}|{rate with 2 decimals}`). It warns about `azoho.tax` keys that no lookup reaches, such as
  `SK|*|*|shipping`.

### Changed

- An order whose first export got no answer stays with its connection when the routes change, so it cannot get a second invoice in another one.
- A cancellation is confirmed through aFina's public order status history instead of its internal table.
- **The invoice export can be switched on only when the readiness check is passed**, on aFina's form,
  in `afina:connection:update` and in the agent tools alike (aFina with the organization field on its form). An export that is on already stays on and keeps
  exporting, and its other settings save as before; the tab warns about what is missing. Once switched off, it needs
  the check like any other.
- `azoho_documents` is rebuilt with text ids for the aFina connection and reference. No version wrote the table before.
- The grant is stored under aFina's OAuth keys (`expires_at`, `oauth_issued_at`, `grant_client`, `oauth_scope`,
  `oauth_claims`) by every path: aFina's Connect, the self-client code, aZoho's callback and the token refresh. A
  grant stored by 0.1.7 (`access_token_expires_at`, `api_domain`, `granted_scopes`) is moved under the row lock on
  its first refresh or check; its refresh token stays. A token refresh no longer raises `credentials_revision`.
- The connection check reports missing scopes from the stored scope list, and lifts `needs_reauth` for a grant
  stored after it.
- aFina's connection screen, CLI and MCP tools refuse a Zoho account key out of form (1 to 64 lower-case letters,
  digits, `-` or `_`, starting with a letter or digit) before saving, and the form says so: aZoho declares the form as
  the schema's account pattern. It needs an aFina with account patterns; with an older one the connection is saved
  and its check reports the key as an error, as before.

- The manager menu icon is the Tabler `file-invoice` when the installed blade-tabler-icons has it (then `receipt`,
  then Font Awesome): Evolution 3.6 no longer loads Font Awesome, so the old icon showed blank there.
- `enabled` reads `AZOHO_ENABLED`; when off, the package registers nothing in the core (also the Zoho connection kind and console commands).
- README shortened; the manuals moved to `docs/` pages.
- New `docs/configuration.md`: every option of the package, where it is set and its default.
- New `docs/configuration.md`: every option of the package, where it is set and its default.

- The daily throttle is kept on the kernel connection (`throttled_until`, aFina K33) instead of `azoho_rate_windows`.
- `azoho_oauth_states.connection_id` holds the kernel connection uuid.
- Connections have the environment `live` or `test` instead of an empty one; existing connections must be
  recreated (nothing was released with the empty environment).
- `azoho:connections:sync` creates connections through the kernel `ConnectionManager` as ordinary UI-managed
  connections (marked `config_declared`) instead of `managed_by=config` rows, so aFina's config sync never disables
  them and aFina's screen can edit them.
- `azoho_organization_claims` keeps one connection per data centre and organization, so two concurrent choices of
  the same organization cannot both succeed.

### Deprecated

- `POST connections/{id}/oauth/start` and the public `azoho/oauth/callback`: use aFina's Connect. Kept for one
  release. A state the callback does not know goes on to aFina's callback, which shows the outcome on its card.

### Fixed

- A draft that did not follow a change of its order stays marked as differing after it was sent in Zoho by hand and a payment came, also when
  the totals are equal. Before, the mark was lost although the lines still differed.
- **The aZoho module in the manager showed raw JSON.** It now takes you to aFina's Connections tab, where Zoho
  connections are made and managed. With aFina's manager module turned off it lists the connections on a plain page,
  and a failed sign-in through the old aZoho callback is shown there in words. Scripts asking for JSON get the same
  answer as before.
- A refresh of the organization lost its country code, which Zoho gives only in the list of organizations, and every
  invoice then stopped with `azoho.org.not_selected`. Run `php artisan azoho:metadata` once after updating.
- After connecting, the connection card kept the check from before ("Connect the Zoho account in aZoho (OAuth) to
  use this connection", `connected` false) until a manual test. A new grant is now checked at once.

- Back from Zoho's consent screen, the manager answered "Request blocked: the browser did not confirm it came from
  this site" instead of the aZoho page with the outcome: the redirect kept Zoho's Referer, and a `Referrer-Policy`
  header on it loses to one the web server adds. A callback reached from another site now answers with a page that
  carries no referrer and navigates on to the same URL.
