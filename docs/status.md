# Status of exported invoices

Your accountant works in Zoho Books: sends an invoice, enters a bank payment, voids or deletes a document. aZoho reads
that back for the invoices it exported.

> Tested against the fake of Zoho Books only. What is assumed is listed in
> [Zoho API notes](zoho-api-notes.md#status-check-srcsync).

## What it does

The check **only reads Zoho** and looks only at invoices aZoho exported. Others are ignored.

| In Zoho the invoice | aZoho |
| --- | --- |
| was sent, viewed, paid, became overdue, got another number | stores the status, number, total and balance. A draft that was sent becomes issued in aFina's documents |
| was voided | stores it and cancels the document in aFina, once. aFina's event wakes deliveries that wait for the order |
| was deleted | stores `deleted_remote`, writes one warning to the log and names the invoice on the [Zoho tab](manager.md). The document in aFina stays as it is |
| was edited to another total | stores the new total and flags the invoice as `edited_in_zoho` when the difference to the order is more than `rounding.tolerance_max`. A flag `order_changed` stays |
| was edited in any other way, also with the same total | compares the [content](invoices.md#changes-made-in-zoho) with the order and asks in aFina's Reviews |

It never creates an invoice again, not for a void or deleted one either. The status `paid` alone never makes the order paid:
a credit note or a write-off closes an invoice, too. What pays the order is a payment entered on the invoice in Zoho, see
[Payments entered in Zoho](payments.md#payments-entered-in-zoho).

An edit in Zoho still counts as one afterwards: a draft whose total you changed is not rewritten when the order changes,
and an invoice with another total is not voided when the order is cancelled.

When an export, a payment, a refund or a cancellation stores an invoice while a check is running, the check leaves that
invoice alone and looks at it again next time.

## When it runs and what it costs

The CMS scheduler queues a check every `poll.interval_minutes` (15) for each active connection that exports and has
exported an invoice; aFina's job worker runs it (`afina:jobs:drain`). `php artisan azoho:poll [key]` queues one now. While a
check waits or runs, no second one is queued.

1. It lists the invoices of the organization changed since the last check, 200 a request, at most `poll.max_pages` (25) a run.
   A longer list goes on in the next run at the page it had reached. The first list of a connection goes back to when aZoho last
   saw its invoices: for paid and void ones as far as that is, for open ones at most `reconcile.stale_days` (7), or as far as
   needed while that is `0`. Later lists start at the last known
   change, or an hour before the last check when that is later, so the long one is read once.
2. It reads up to 5 open invoices by id that it has not seen for `reconcile.stale_days`. A list never names a deleted invoice,
   so this is how aZoho finds one. Paid, void and deleted invoices are not read again; a change of them is in the list.
3. It reads the [payments](payments.md#payments-entered-in-zoho) of up to 10 changed invoices: the invoice, the list of its payments and each
   payment aZoho did not send. An invoice whose paid amount is exactly what aZoho sent needs no request. One with a payment that waits
   for a person is read again once a day, one whose payments Zoho did not tell after 6 hours; the log names it.
4. While `refund.export` is `accountant` or `auto`, it looks for [credit notes made in Zoho](#credit-notes-made-in-zoho).
5. It reads up to 10 invoices by id that Zoho changed since their content was last compared, because a list shows no lines, customer details or taxes of them.
   aZoho's own writes and new payments change an invoice, too. The others wait for the next run, where those not tried for the longest time come first. Invoices from before the
   update are read once Zoho changes them, not all at once.
6. Before these it reads up to 10 invoices by id whose [difference to the order was accepted](manager.md#accepting-a-difference), but only those Zoho
   changed since they were last compared, as the list does not show their lines. One whose total changed is not read: the list says enough.
   An invoice Zoho gives no time of change for is read once a day.
   The others wait for the next run, where those not tried for the longest time come first. Without accepted differences this costs nothing.

| | Requests |
| --- | --- |
| a run without changes | 1 |
| a day of such runs, by default | 96 |
| an invoice, each time it changed, also by an export or a payment | 1 |
| an invoice with payments aZoho did not send, each time it changes | 2, and 1 for each such payment |
| an invoice closed or lowered by a credit or a write-off, each time it changes | 2 |
| the most in one run, by default | 40, 10 more with many accepted differences, and 20 with 1 for each payment entered in Zoho |
| credit notes made in Zoho, `refund.export` not `off` | 1 for each 200 changed, 2 pages a run at most; 3 for each one read, 5 a run at most |
| the first list, once | 1 for each 200 invoices of the organization changed since aZoho last saw its oldest paid or void invoice |

The first list counts every invoice of the organization, also those aZoho did not export. With 10,000 changed invoices it
takes 50 requests in 2 runs; reading as many paid invoices by id would take 10,000. Without older paid or void
invoices it goes back 7 days at most.

They count against the same limits as the exports ([Zoho API limits](rate-limits.md)). Once 75 % of `rate.per_day` is used,
the check stops until the next day and leaves the rest to the exports. After a limit of Zoho it waits as long as Zoho
says and goes on at the page it had reached. A check that failed for good, for example because the sign-in was revoked, is tried
again after 6 hours by itself, or at once with `azoho:poll {key}`. The Zoho tab says why it failed.

Each check leaves one finished row in aFina's table `afina_jobs`, which aFina does not clean up yet.

With many open invoices, a deleted one is found later than after 7 days: 5 a run are 480 a day. A paid invoice deleted in Zoho together with
its payment is not noticed, so a recorded payment is not reported as removed then. If an invoice is deleted in Zoho while a list of several pages is being read, the list can pass over another one;
an open one is then read by id, a paid or void one is seen at its next change.

## Credit notes made in Zoho

For the [accountant's credit notes](refunds.md#your-accountant-makes-the-credit-notes) the check lists the credit notes of the
organization changed since the last list, 200 a request, at most 2 pages a run; the first list goes back to the first invoice aZoho
exported. It keeps those made for a customer aZoho knows, or with a reference `REFUND-…`; credit notes aZoho made itself are left to
the refunds. Each kept one that changed is read with its refunds, and compared with the invoice of the refund it fits: 3 requests,
at most 5 credit notes a run, the others in the next runs. One that cannot be read whole is read again in a later run, and one kept
before its refund came is read again when the refund comes. Those that `azoho:creditnotes:scan` [found](refunds.md#finding-older-credit-notes) are read
only when fewer than 5 others wait. It only reads Zoho, and never gives money back in the shop.

## Switching it off

- `poll.enabled` = `false`, in the package config or in the `azoho` object of one connection: no request is sent for it.
- `poll.interval_minutes` = `0`: only `azoho:poll` starts a check.
- `reconcile.stale_days` = `0`: no open invoices are read by id because of their age, so deleted ones are not found.

Without the check aZoho still updates an invoice whenever it exports, records a payment or cancels, and still compares its content before it writes.

## Not covered yet

The status of aZoho's own credit notes is read only when a refund or a cancellation of their invoice runs, or a credit note made by hand may
replace one; a void it sees in Zoho's list is kept too. A credit note or refund entered
in Zoho never gives money back in the shop; with `refund.export` = `off` it is not looked for at all.
