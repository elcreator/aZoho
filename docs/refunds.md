# Refunds and credit notes

Back to the [README](../README.md). See also [Payments](payments.md), [Invoices](invoices.md),
[Mappings](mappings.md) and [Configuration](configuration.md#refunds).

A refund aFina records becomes a credit note in Zoho Books that corrects the invoice of its order. aZoho never gives
money back itself: it only records a refund that happened. aFina reports the refunds of payments it took and, from 0.1.85 on,
the returns a person records in sCommerce of [money the shop received itself](#returns-recorded-in-the-shop).

> **Off by default.** `refund.export` is `off`. Credit notes were checked against aZoho's own fake of Zoho Books only, never
> against a real organization. Start with `accountant` ([below](#your-accountant-makes-the-credit-notes)): your accountant makes the
> first credit notes in Zoho and approves aZoho's reconciliation of one before you consider `auto`.
> While it is off, refunds are skipped, and aFina does not repeat them later by itself.

| `refund.export` | A refund of the shop |
| --- | --- |
| `off` (default; `false` means the same) | is skipped |
| `accountant` | becomes a task for your accountant, who makes the credit note in Zoho; aZoho compares it with the refund |
| `auto` (`true` means the same) | becomes a credit note aZoho makes, as described from [Set it up first](#set-it-up-first) on |

Any other value counts as `off`.

**No credit note for money that only follows Zoho.** When a payment entered in Zoho is reversed or lowered there and a person takes the money, or
the difference, out of aFina, aFina records a refund, but nothing was sold back. With aFina 0.1.96 or newer aZoho makes neither a credit note nor
a task for it (`follows_accounting_service` in the receipt of the delivery). An older aFina cannot tell such a refund from any other.
While the migrations of an updated aFina have not run, a refund waits as `AZOHO_REFUND_AFINA_NOT_MIGRATED` and goes on within minutes after they ran.

### Returns recorded in the shop

Cash or a transfer that was given back and recorded in sCommerce reaches aZoho with aFina 0.1.85 or later. It is handled like
any other refund, by the same `refund.export` and `refund.partial_mode`, with the payment mode and account mapped for the
method of the receipt. aZoho only records it: no payment provider is called and nobody is asked to pay the customer again.

- Its reference in Zoho is `ledger:` and the number of the refund row in the shop's payments, as nobody else has an id of it.
- Each part is a refund of its own. One delivered again finds its credit note or its task.
- A return of a receipt Zoho does not know, such as one recorded while `payments.export` was off, waits like a refund of any payment Zoho
  does not show: under `AZOHO_POLICY_REFUND_UNPAID`, or `AZOHO_REFUND_INVOICE_MISSING` while the order has no invoice. With
  `accountant` an order that has an invoice gets a task.
- aFina reports no return that is more than one receipt still holds, none of a receipt it did not count, and none the shop
  records for a payment aFina took, whose refund the payment provider reports. Make the credit note of the first two in Zoho by hand if the
  money went back.
- With an older aFina a return in the shop makes no event: make its credit note in Zoho by hand. Should aFina
  still report one after an update, aZoho treats that credit note as [one that may already cover the refund](#never-twice).

## Your accountant makes the credit notes

With `refund.export` = `accountant` aZoho creates **nothing** in Zoho for a refund, and it never gives money back in the shop because of a credit
note. For each refund of an order it keeps a task: *credit note to invoice N for X, of which Y was given back on day D with payment method M,
reference `REFUND-…`*. The task is on the **Refunds** view of the [Zoho tab](manager.md#refunds), on the invoice in the Orders view, and in aFina's
Reviews (`ZOHO_CREDIT_NOTE_TASK`), with a link to the invoice in Zoho. Payment mode and account are those of your mappings, as far as they are
mapped; otherwise they are not compared.

The accountant makes the credit note in Zoho, best from the invoice and with the reference in **Reference#**, and records the refund from it.
The [status check](status.md#credit-notes-made-in-zoho) finds it, also without the reference, and compares:

| Field | Fits when |
| --- | --- |
| invoice | the credit note was made from the invoice; or, made from no invoice, it is applied to it or has the reference of the refund; and it is applied to no other invoice |
| customer, currency, amount | they are those of the invoice and the refund |
| tax by rate | the whole invoice credited: the tax of each rate as on the invoice. A part: only rates of the invoice, none larger than there, and some tax when the invoice has tax, unless only at a rate it has untaxed |
| applied, refunded, left | refunded from it what the shop gave back, the rest applied to the invoice, nothing left on it |
| day, payment mode, account | each refund from it has the day of the refund in the organization's time zone and the mapped mode and account |
| status | open or closed, not a draft or void |

- **Everything fits:** the task closes by itself. The credit note is linked to the refund, appears in aFina's documents as correcting the invoice
  (`corrects`), and a cancellation of the order that waits for credit notes to cover the invoice goes on.
- **Something differs:** the task stays open with each difference (`ZOHO_CREDIT_NOTE_DIFFERS`); the next change of the credit note in Zoho is
  compared again. The task keeps this credit note: another one made for the same refund is reported as fitting no refund until the first is
  voided or deleted, and is compared then.
- **No refund in the shop fits it** (`ZOHO_CREDIT_NOTE_UNMATCHED`): a person is told, and nothing is given back in the shop. When several
  refunds fit equally well, aZoho does not guess: give the credit note the reference of the right one.
- A credit note found for a task that is voided or deleted later opens the task again, also an approved one; who approved it stays recorded.
- An approved credit note that is changed in Zoho so that its reconciliation is no longer the one approved is compared as a new one: it
  closes the task when it fits, or asks for a new approval with its differences.
- A credit note that cannot be read whole (Zoho does not answer the credit note, its refunds or its invoice) is read again at the next
  check, also when nothing changes in Zoho.

### What a task holds in aFina's correction ledger

When the lines of the credit note are known before the accountant makes it, the task holds its amount in aFina's
[correction ledger](#afinas-correction-ledger) from the moment it opens, so no other package or manager takes that room of the invoice
meanwhile. That is so in two cases: the whole invoice is refunded, or the invoice has a single tax rate. The tax base and VAT come from
the invoice in Zoho: its taxes and line totals per rate, which must add up to its total; a part of a single-rate invoice is split at that
rate. The reservation is blocked as `accountant_issues` at once, so aFina shows it as due by the accountant, not as free room.

Any other task reserves nothing, as before: a part of an invoice with several rates (the accountant chooses the lines), and an invoice
whose taxes or totals do not add up, such as one with a shipping charge or an adjustment outside its lines, a tax whose rate its lines
do not tell, or a taxed line whose tax the invoice does not list with an amount. Its credit note is recorded from its own total once it is found.

The task's reconciliation (and `azoho:refund:report`) shows what the task holds there. When the ledger refuses the reservation, for
example because a correction of a manager took the invoice first, the task still opens; the reason is kept with it and shown there and
in its review (`ledger_refusal`). The same refund delivered again reserves nothing twice.

### Approving the first one

The reconciliation of one refund is on the Zoho tab (Refunds, *Reconciliation*) and on the console:

```bash
php artisan azoho:refund:report 12
php artisan azoho:refund:report 12 --approve --user=5 --name="Accountant" --reason="First one checked against the bank statement"
```

Approving records who, when and why, with the reconciliation as it was shown, also when it shows a difference the accountant accepts. The
task closes; a credit note approved with a difference is then recorded in aFina's documents and lets a waiting cancellation go on, like one
that fits. Nothing changes in Zoho or in the shop. Approving needs the permission `azoho_credit_notes`, which gives no access to the
connection settings.

### Dismissing a task

When a refund is to get no credit note in Zoho, for example because it is corrected elsewhere, a person dismisses its task: Zoho tab,
Refunds, *Reconciliation*, *Dismiss*, with a reason and the permission `azoho_credit_notes`. Only a signed-in person can: there is no
console option, and an agent is refused. It cannot be undone.

- Only a task that waits, or whose credit note differs, can be dismissed. One whose credit note fits or was approved cannot: the
  correction exists. Void that credit note in Zoho first; the task then waits again.
- Who dismissed it, when and why is kept and shown. Its question in aFina closes. Nothing is sent to Zoho.
- What the task reserved in aFina's [correction ledger](#afinas-correction-ledger) is free again (`accountant_task_ended`). A credit note that
  fitted once and differs now still stands in Zoho, so it keeps counting there. When the ledger fails or
  is not there, the dismissal stands, the task shows that its amount is still to be released, and each status check tries again.
- The refund delivered again makes no new task and, also with `auto`, no credit note.
- A credit note found for it later, or the one that differed, is not lost: it is reported as `ZOHO_CREDIT_NOTE_UNMATCHED`, which names the dismissed
  task. The task stays dismissed. A credit note with the reference of a dismissed refund is given to no other task. As it belongs to no task,
  `azoho:corrections:backfill` records it as one made for no task.

### Refunds skipped while refunds were off

They become tasks only when somebody asks: the button on the Refunds view, or `php artisan azoho:refund:queue {connection}`. aZoho looks
through all the refund deliveries aFina still has, page by page, and runs each skipped one again as the consumer saw it. A refund that is a task
already, or that aZoho credited, is not taken twice. aFina lists deliveries by offset, so a delivery that changes while they are read shifts the
pages. aZoho therefore reads the whole list at least twice and up to four times, until two readings in a row are the same. If they never are,
the Refunds view and the command say so; make the tasks again.

### Never twice

Switching from `accountant` to `auto` makes no credit note for a refund that has a task, whatever its state: the delivery ends with
`accountant_task`. Neither does a refund that a credit note made by hand may already cover, one of the same customer or invoice with the same
amount and currency that belongs to no task; that refund waits under `AZOHO_CREDITNOTE_SIMILAR` until you decide. As the status check may not
have found such a credit note yet, aZoho also lists the customer's credit notes in Zoho before it makes one (one request for each 200, at most
three): one that is not its own with the amount of the refund, or with its reference whatever the amount, holds the refund the same way, and
so do more than 600 credit notes for the customer or an invoice whose Zoho customer aZoho does not know. Switching from `auto` to
`accountant` makes no task for a refund aZoho made a credit note of already; one it had not finished stays as it is, finish it in Zoho.

## Set it up first

1. Map `payment_mode` and `azoho.deposit_account` as for [payments](payments.md#set-it-up-first). The account is the one the
   money goes back from. Without them no credit note is made that would need a refund.
2. Set `refund.export` to `auto`, for the package or for one connection.
3. Keep the payments of your orders in Zoho (`payments.export`, on by default, or entered by hand). aZoho pays out no more
   than Zoho shows as paid on the invoice.
4. Decide about partial refunds (below).
5. If your site has its own minimisation policy in aFina for the consumer `azoho/<connection>/payments.v1`, allow
   `/refunded_at`, `/lines` and `/refund_id` there. Without them the credit note has the day of the event, the lines a refund names are not
   seen, and aFina's [correction ledger](#afinas-correction-ledger) does not learn which refund paid the credit note back.

## What is recorded

For each order the refund returns money of:

1. **A credit note** for the customer of the invoice, in its currency and at its exchange rate, dated on the day of the
   refund in the time zone of the organization. Its reference is `REFUND-` and the identity of the refund: leave it
   there, aZoho recognizes the credit note by it after a lost answer.
2. **A refund from it** of exactly what the shop gave back, with your payment mode, your account and the provider's
   reference of the refund.
3. **Its application to the invoice**, only for a cancelled order: the part nobody paid.

The credit note also appears in aFina's documents, linked to the invoice it corrects and to its place in Zoho Books.

### A partly paid invoice

An invoice of 123, of which 50 was paid, and the shop gives the 50 back:

| | Credit note | Given back | Applied to the invoice | Left to pay |
| --- | ---: | ---: | ---: | ---: |
| the order goes on | 50 | 50 | 0 | 73 |
| the order is cancelled | 123 | 50 | 73 | 0 |
| refunded first, cancelled later | 50, then 73 | 50 | 73 | 0 |

A refund alone never counts as a cancellation: the shop must have the order as cancelled when the credit note is made, which
aZoho reads right before. It then credits all that is left of the invoice when this refund returns the last of what was paid,
whatever lines it names. While the shop still keeps some of the money, the refund is treated like one of an order that goes on.

In the last row no refund comes after the cancellation, so the [cancellation](invoices.md#when-the-order-is-cancelled)
itself makes the second credit note, dated on its day. It does so only when all money on the invoice was returned by refunds aZoho
recorded, nothing was credited by hand or written off, and the shop knows of no other money for the order. Otherwise the
cancellation waits for you. Ask your accountant whether this is how your corrections are booked.

In both cases of a cancelled order the unpaid part is credited only when the shop holds no other money for it, by the payments aFina has
for the order, and has the order as refunded. With every other payment status, "partially paid", "partially refunded" and "refund requested"
too, the unpaid part waits for you, also when aFina and Zoho agree that all was returned: a refund that comes after the cancellation is then
credited like one of an order that goes on, and the cancellation waits. When aFina has no payment of the order, for example because one
payment paid several orders, that refund waits as well. Set the order to refunded in the shop and this goes on, or credit the rest in Zoho by hand.

With `cancel.unpaid` = `manual` aZoho never credits the unpaid part: it records what the shop gave back, and the cancellation waits under
`AZOHO_POLICY_CANCEL_MANUAL` until credits you made in Zoho cover the invoice.

### Which lines

| The refund | Lines of the credit note |
| --- | --- |
| the whole invoice | all lines of the invoice as Zoho has them, with their taxes |
| all that is left for a cancelled order, after earlier credit notes | the lines of the invoice less those of the credit notes; when these are not parts of invoice lines, like a part without lines |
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
- What is given back never exceeds what Zoho shows as paid on the invoice, less what earlier credit notes gave back. If a
  payment is missing in Zoho, the refund waits and looks again by itself.
- What goes back and what goes to the invoice is decided before the credit note is made and kept with it. A payment, a
  cancellation or a setting changed in between does not change it; if it no longer fits, aZoho stops and asks.
- A credit note whose total, currency or customer differs from the refund is neither applied nor refunded.
- A refund waits while the payment it belongs to is parked. If you entered that payment by hand, ignore its
  delivery, and the refund goes on.
- A refund of several orders is one delivery. While one of them needs you, `payments.defer_max_days` does not end it for
  another that waits for its invoice; only aFina's `delivery.park.max_days` does. If all its orders were
  waiting for their invoices first, that deadline stays, because aFina never moves one later.

## When you replace a credit note of aZoho by hand

You void or delete a credit note aZoho made for a refund, and make another in Zoho. The next status check finds yours, reads what became of
aZoho's, and makes the refund a task for the accountant, also with `auto`: your credit note is compared, recorded and settled by that
refund like any other of a [task](#your-accountant-makes-the-credit-notes). The voided one is withdrawn from aFina's correction ledger and yours takes its room. How the
money went back is not kept, so the payment mode and the account are not compared. The refund delivered again makes no second credit note.

That happens only when it is certain which one you replaced:

- your credit note has the reference of aZoho's (`REFUND-…`): use it whenever you can; or
- exactly one voided or deleted credit note of aZoho has the same invoice, currency and amount and no replacement yet, and no other credit note
  you made for that customer has that currency and amount.

Anything else is reported as fitting no refund (`ZOHO_CREDIT_NOTE_UNMATCHED`), as before. So is the replacement of a credit note for the
rest of a cancelled order, which no refund settles. The order of the two steps does not matter when you void: aZoho sees the void in Zoho's list and
reads yours again. When you make yours first and *delete* aZoho's later, Zoho's list does not tell; change something in yours, and it is read again.

## aFina's correction ledger

With an aFina that has the correction ledger (`Documents\Corrections`) and its migrations run, aZoho tells it what each credit note
changes, apart from the money that settles it. With an older aFina, or before its migrations ran, aZoho works as before and records
nothing there. Each correction has the source `zoho` and the key `refund/<connection>/<refund>`, so a refund delivered again finds it;
a credit note made in Zoho for no task and recorded [later](#recording-older-credit-notes) has `creditnote/<connection>/<credit note>`.

| When | In the ledger |
| --- | --- |
| right before aZoho asks Zoho for a credit note | reserved (`pending`) with its tax base and VAT per rate, estimated from the lines it sends; the amount is held until it is issued or taken back |
| the ledger refuses the reservation, for example because a correction of another package or a manager took the invoice already | nothing is sent; the refund waits under `AZOHO_REFUND_LEDGER_REFUSED`, with the reason of the ledger in its message, and is tried again every hour. So is the cancellation of an order whose rest the ledger refuses |
| the lines of the credit note do not tell its tax base and VAT per rate, such as a percentage discount or a tax whose rate neither Zoho's invoice nor the tax mappings tell | nothing is sent, as the ledger cannot hold it; the refund waits under `AZOHO_POLICY_CREDITS_UNCLEAR` |
| Zoho made it | issued with the credit note's document; its own total counts, and a reservation it does not match is taken back (`issued_total_differs`) |
| Zoho refused it | taken back (`issuer_refused`; `not_sent` when Zoho did not take the request, such as a rate limit); the next attempt reserves under the next key (`…/2`) |
| the answer of Zoho was lost | stays reserved until aZoho finds the credit note in Zoho or Zoho says it does not have it |
| the money went back | settled by the aFina refund of the event (`refund_id`), for what was given back |
| part of the credit note went to what its own invoice still had open (the unpaid rest of a cancelled order) | settled as `applied` for exactly that amount, once; no money moved, so it never counts as cash or a refund |
| aZoho sees one of its credit notes voided or deleted in Zoho, when it next reads the credit notes of the invoice (its next credit note, or the cancellation of the order) | the credit note is cancelled in aFina's documents and its correction withdrawn (`issuer_voided`), once; the next credit note of the invoice is reserved in the same lock, so nothing takes that room meanwhile |
| a task opens for a refund of the whole invoice, or of an invoice with a single tax rate ([above](#what-a-task-holds-in-afinas-correction-ledger)) | reserved under the refund's key with the tax base and VAT of Zoho's invoice, and blocked (`accountant_issues`) at once; a refusal is kept with the task, which opens all the same. A task whose credit note aZoho matches meanwhile reserves nothing, and one reserved in that moment is taken back (`accountant_task_matched`); one that another delivery of the refund stored with the task first stays the task's |
| `refund.export` became `accountant` while a credit note aZoho reserved was not finished | blocked (`accountant_issues`): it stays due until the accountant's credit note is found |
| a person [dismisses](#dismissing-a-task) the task | the reservation is taken back (`accountant_task_ended`) |
| the accountant's credit note fits the refund, or a person approved it | the task's reservation, if any, is issued with it; one of another total is taken back (`issued_total_differs`) and the credit note recorded with its own total under the next key. Issued by the external route: the actor is `accountant`, or `manager:<id>` of who approved it; the evidence names the credit note in Zoho; settled by the aFina refund of the task, for what the credit note gave back as money and at most the refund |
| the accountant's credit note of a task is voided or deleted in Zoho | cancelled in aFina's documents and withdrawn (`issuer_voided`); a credit note found for the task after it is recorded under the next key (`…/2`). A withdrawal the ledger refused, or one an older aFina could not make, is tried again before the next credit note of the invoice is recorded or reserved, and when its credit notes are next counted |

A refusal of the ledger after the credit note was made never stops the refund: the receipt of the delivery shows `correction_error` or
`correction_settlement_error`, and aFina shows the credit note among the corrections a person has to look at.

**A withdrawn credit note and aFina's refund.** The withdrawn correction keeps the record of what settled it, and the ledger asks a
person where that money belongs (`withdrawn_settled`). With aFina 0.1.87 or later that question closes by itself once the credit note made in its
place uses the whole refund; with an older one a person closes it. Whether the credit note your accountant makes in its place for the same task is
settled by the same refund depends on aFina:

- **0.1.85 or later:** yes. The withdrawn correction no longer holds the refund.
- **0.1.84:** no. The refund stays allocated to the withdrawn correction, so the ledger refuses, and shows the replacement as due for
  settlement. After aFina is updated, `azoho:corrections:backfill {connection} --apply` settles the replacement of a matched or approved
  task.

**More of the same aFina refund.** When the accountant refunds more from a credit note settled before by that refund, such as the rest
of an approved difference, what happens to the rest depends on aFina:

- **0.1.85 or later:** the difference is a settlement of its own, under the ref `<refund id>#after-<minor units settled before it>`,
  recorded once however often or by how many workers it is tried. All settlements of the refund count together, never above the credit
  note. When the difference is more than the refund has left, the ledger refuses it (`refund_exhausted`) and it stays outstanding.
- **0.1.84 or earlier:** the ledger keeps the first amount, and the rest stays outstanding there. aZoho logs `top_up_unsupported`. After
  aFina is updated, `azoho:corrections:backfill {connection} --apply` settles the rest for a matched or approved task.

Not covered yet:

- **With an aFina whose ledger cannot withdraw a correction** (before 0.1.84), a credit note voided in Zoho keeps counting there. A credit
  note of the same invoice that needs its room is never sent unreserved: it waits under `AZOHO_REFUND_LEDGER_REFUSED`.
- **A voided credit note opened again in Zoho**, aZoho's or the accountant's, stays cancelled in aFina and withdrawn from the ledger, which cannot count it again. The
  next credit note of that invoice, and the cancellation of its order, wait under `AZOHO_POLICY_CREDITS_UNCLEAR` for a person to look at.
- **A credit note of the accountant that no longer fits its task but still stands in Zoho** keeps counting. Another credit note found for
  the task is not recorded in the ledger until the first is voided or deleted.
- **A refund taken back in the shop ends no task**: aFina tells aZoho of none. The reservation stays due by the accountant until a person
  [dismisses](#dismissing-a-task) the task.
- **A task's reservation is tried once**, when the task opens. If Zoho does not answer its invoice then, it is tried again only when the
  refund is delivered again. A task opened again because its credit note was voided reserves nothing new: the next credit note is
  recorded from its own total.
- **A replacement matched while the voided one could not be withdrawn yet**: the ledger refused to record it, and the task stays matched.
  Once the voided one is withdrawn, the replacement is recorded only when it changes in Zoho and is read again.
- **Credit notes of a version before the ledger, or made for no task**, are recorded only when you ask
  ([below](#recording-older-credit-notes)). Until then aFina counts them from their own totals as documents without a correction.
- **A credit note recorded for no task that a task matches later**: the task's key differs from the one it was recorded under, so the
  ledger refuses it there as `conflict` and aZoho logs that. The correction stands under the credit note's own key.
- **What settled an older credit note** is not told to the ledger: aZoho does not know the aFina refund of a credit note recorded by
  the command below, so the ledger shows it as `settlement_due` until a person names it there. A task's credit note is settled by the
  task's refund, as when it is matched.
- **Credit notes the status check never found**, such as those made before its first list that did not change since, are not looked at by
  the backfill below: it knows only aZoho's own credit notes and those the status check found. [Scan for them](#finding-older-credit-notes) first.

### Finding older credit notes

The status check lists only the credit notes that changed since aZoho exported its first invoice over the connection. To find the older ones:

```bash
php artisan azoho:creditnotes:scan {connection}                      # looks, writes nothing
php artisan azoho:creditnotes:scan {connection} --apply --pages=10   # stores them and keeps its place
```

It reads the list of all credit notes in Zoho, 200 with each request, the oldest first, and stores those of the shop's customers and those with a
reference `REFUND-…`. It stops after `--pages` lists, at Zoho's rate limit, when three quarters of the day's budget are used, and when another run goes on at the same
time. Each run says how many it looked at and up to which day. Run it again and it goes on there; once it reached the end, the next one starts from the
oldest again and stores nothing twice. A dry run looks at the pages the next run would, and does not move the place. If a credit note is deleted in Zoho
between two runs, the ones after it move up and one may be passed over: scan once more to be sure.

The status check then reads and compares what was stored, up to 5 at a check and only after everything that changed now. At a check every 15 minutes
that is at most 20 an hour, 480 a day: 1000 older credit notes take two days or more, with two or three requests each. **Each one that fits no refund of the
shop becomes a question for a person** (`ZOHO_CREDIT_NOTE_UNMATCHED`), so expect many when your accountant always made credit notes by hand. Until they are read, `azoho:corrections:backfill`
counts them as `unread`; and in `auto`, a stored one for the same customer and amount holds a new refund under `AZOHO_CREDITNOTE_SIMILAR`.

### Recording older credit notes

`php artisan azoho:corrections:backfill {connection}` lists the credit notes of exported invoices that the ledger holds no correction
for: those made before aZoho used the ledger, and those the accountant made in Zoho for no task. It writes nothing. With `--apply` it
records each of them by the external route, with its document, its issue day and the evidence `Zoho credit note <number> (id <id>)`:

| The credit note | Key | Actor |
| --- | --- | --- |
| aZoho made it for a refund | `refund/<connection>/<refund>`, so the refund delivered again finds it | `azoho` |
| the accountant made it for a task, matched or approved | the task's, as when it is matched; settled by the task's aFina refund | `accountant`, or `manager:<id>` of who approved it |
| the accountant made it for no task | `creditnote/<connection>/<credit note>`, one per credit note; recorded in aFina's documents first, linked to the invoice and its order | `accountant` |

Its tax base and VAT per rate come from the credit note's own lines when they add up to its total; otherwise its total counts.

It skips, and counts in its last line: credit notes void, deleted or still a draft in Zoho (`void`, `deleted`, `draft`); one of a task
that is still open, which is recorded when its comparison fits or is approved (`task_open`); one the status check has not compared yet
(`unread`: run `azoho:poll` first), or one changed in Zoho since
the status check read it, its tax by rate included, which `--apply` hands back to the status check to read again (`unread` too): a task's it compares and records as
Zoho has it now, one for no task the next backfill records with the invoices and tasks it has then (so does one the status check read
before aZoho stored its tax by rate: run `--apply`, `azoho:poll`, then `--apply` again); one of aZoho whose refund is still being delivered, which records it itself (`in_flight`); one applied
to several invoices, aZoho's own included, as what it took from each is not known (`several_invoices`); one of aZoho that aFina's documents do not hold
(`no_document`); and one whose answer from Zoho cannot be read (`unreadable`). A credit note left unlinked while a task of its invoice,
reference or customer is still open counts as `task_open` too, as it may still be that task's. A refusal of the ledger, such as `exceeds_correctable` when the invoice has no room left for it, is printed for that
credit note and the run goes on; a later run tries it once more, never in a loop.
A task's credit note the ledger records but whose settlement by the task's aFina refund, or by more of it, it refuses, such as `refund_unknown`, is printed
as recorded with its settlement refused; a later run records it again, which settles it. A credit note for no task stays in aFina's documents
when the ledger refuses it, and counts from its own total there.

Each credit note it records is read once from Zoho, for its state now; one the ledger holds already is not read again, unless it is a task's still waiting for that
settlement. The run stops
before the share of the day's budget the status check keeps (three quarters), and says so; run it again with `--apply` to go on after
the last credit note it looked at. When Zoho does not answer, the run stops with the error and the next one goes on with that credit
note. A dry run always starts from the first and moves nothing, so it reads the same credit notes again each time. A run that reaches the end starts from the first one next time, and once everything is recorded it
prints `nothing to record`.

## When a refund waits for you

It is parked in aFina's Deliveries with the reason:

| Code | What happened |
| --- | --- |
| `AZOHO_REFUND_INVOICE_MISSING` | the order has no invoice yet; the refund goes on once it has one |
| `AZOHO_REFUND_INVOICE_VOIDING` | the order was cancelled and its invoice is being voided; aZoho looks again every minute, until the void is settled or 10 minutes after it was last sent |
| `AZOHO_REFUND_CREDIT_NOTE_RUNNING` | another credit note of the invoice is not finished, and this one needs its room or has to know what it leaves; aZoho looks again every minute, or every hour once the credit notes of the invoice are all older than 10 minutes. Then look at the other refund: its answer was lost, or it waits for you |
| `AZOHO_REFUND_LEDGER_REFUSED` | aFina's correction ledger refuses the credit note (see above); aZoho tries again every hour |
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
| `AZOHO_POLICY_REFUND_UNPAID` | Zoho shows less paid on the invoice than the shop returned, for example because `payments.export` is off; or the order is cancelled and the shop has money for it that Zoho does not show, or does not tell that all of it was returned |
| `AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE` | the credit notes would be larger than the invoice, for example because you made one by hand |
| `AZOHO_POLICY_CREDITS_UNCLEAR` | the credits on the invoice in Zoho do not match the credit notes aZoho applied, for example because an application was undone; or the rest of a cancelled order's invoice is not certain: a part was written off; or the lines of the credit note do not tell its tax, so aFina's correction ledger cannot hold it (see above) |
| `AZOHO_CREDITNOTE_MISMATCH`, `AZOHO_CREDITNOTE_DRAFT`, `AZOHO_CREDITNOTE_CHANGED` | Zoho has the credit note, but with other amounts, as a draft, or already used, voided or deleted |
| `AZOHO_CREDITNOTE_SETTLEMENT_REFUSED` | Zoho has the credit note and refused to apply or refund it |
| `AZOHO_CREDITNOTE_SIMILAR` | `auto`: a credit note made by hand for the same customer or invoice has the amount or the reference of this refund and may be its own, or aZoho could not read all of the customer's credit notes |
| `AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS` | an answer was lost and Zoho does not tell what became of the request |

A refund of an order that [another service invoices](routing.md#zoho-or-another-invoicing-service) is skipped, and runs again if you give
the order to Zoho. An order Zoho has an invoice of is corrected here in any case.

A refund of an order cancelled before it was invoiced has nothing to correct and is skipped. While that invoice is on its
way, the refund is retried.

When a paid order is cancelled, its invoice is not voided. The [cancellation](invoices.md#when-the-order-is-cancelled) waits and ends by
itself once settled credit notes cover the whole invoice. When the money of a cancelled order goes back in several refunds, each one
before the last is a part of the invoice: without lines it follows `refund.partial_mode`, so with `manual` it waits for you, and the last
one with it. An order taken back from its cancellation keeps its credit notes.

## Credit notes of an earlier version

Earlier versions put a credit note on the open part of the invoice first and gave back only the rest. One that was made so and is
not settled yet is finished that way. Settled ones are not changed: if a refund of a partly paid invoice was booked like
that, correct it in Zoho with your accountant.

## Not verified against Zoho

Only the endpoints are confirmed by Zoho's documentation. What aZoho assumes about their fields and answers is listed in
[Zoho API notes](zoho-api-notes.md#refunds-srcrefunds). Wherever an answer differs from that, aZoho stops and parks the refund.
