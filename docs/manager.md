# The Zoho tab

aZoho has no module of its own: opening **aZoho** in the manager leads to the **Zoho** tab of aFina's module. The tab
needs the permission `azoho_view`; its buttons need `azoho_manage`, and who lacks it sees the data without them. The accountant's buttons on
[Refunds](#refunds) need `azoho_credit_notes` instead, which gives no access to the connection settings; give the accountant's role
`azoho_view` and `azoho_credit_notes`. A role that should open it
also needs `afina_view` and `exec_module` of the CMS, without which the manager opens no module, and, like every role that signs in to the
manager, `access_permissions`, `home`, `frames` and `logout`. The tab shows
what aZoho has stored and never calls Zoho while it opens. Connections, mappings, deliveries and documents stay on
aFina's own tabs, and the Zoho tab links to them.

It has five parts: **Connections** (readiness, status check and organization, below), [Orders](#orders), [Refunds](#refunds),
[Sync log](#sync-log) and [Tasks](#tasks).

On an aFina without package tabs there is no Zoho tab, and the module leads to aFina's Connections tab.

## Ready to export

For each connection the tab lists what the invoice export needs and links to where you set it:

| Point | Met when |
| --- | --- |
| Zoho account | The account is connected with every scope aZoho needs, in the data centre of the connection, and the connection is active. A degraded connection gets no orders: test it first. |
| Organization | An organization is chosen and the connection check has confirmed it. |
| Zoho reference data | The snapshot of taxes, currencies and accounts is less than 24 hours old. |
| Currencies | `azoho.currency` maps the currency of the organization, or every currency in `readiness.currencies`, to a currency the organization has. |
| Payment methods | `payment_mode` and `azoho.deposit_account` map every payment method aFina can take payments with now, or `*`. Not asked for with `payments.export` = `false`; the account not with `payments.allow_default_account`. |
| Taxes | Every country, customer kind and line kind in use has a complete `azoho.tax` mapping ([Taxes](taxes.md)). `readiness.countries` sets the countries. |
| Service items | `azoho.account` maps `shipping` when the shop can charge for delivery ([below](#the-shipping-item)); `adjustment` with `cost_mismatch.policy` = `adjustment_line`; `adhoc` with `items.mode` = `adhoc`. |
| Gift cards used to pay | Only with a gift card package: the [mappings for gift cards](payments.md#the-mappings) are there. A missing one is a warning, as your shop may not have cards of that kind. A minimisation policy of the site that hides the treatment blocks. |
| Order routing | Without `azoho.route` mappings, no other connection of the environment exports. With them, one leads to this connection and none names a connection that does not exist. |

Two more points always show as **Not confirmed** and never block, because aZoho has nothing to check them with yet: your
accountant's approval of the tax mappings, and how you handle deposits. A third, **Invoice e-mails**, shows while `invoice.send_email` is on
and aFina decides about e-mails, so that the setting [has no effect](invoices.md#e-mails-to-the-buyer).

What the check cannot see:

- Which currencies the shop sells in. List them in `readiness.currencies`, else only the currency of the
  organization is checked.
- The shop's own payment methods, such as cash or a bank transfer. aFina names the methods of its payment providers
  only, and only while their connection is active. Map the others too, or add a `*` row: a payment taken earlier
  through a connection that is paused now is still exported and needs its mapping. When
  aFina names no method at all, one mapping of each kind is enough.
- Whether a mapped tax or account is the right one. Only your accountant knows.

Routes are shared by all connections, and aFina's Mappings tab edits the mappings of one connection. Add and correct
routes with `azoho:mappings:import` ([Mappings](mappings.md)).

### The shipping item

An invoice needs a Zoho item for shipping only when the buyer pays for delivery. aZoho reads the active delivery methods of
sCommerce (the table `s_delivery_methods`) to see whether that can happen:

| Delivery methods | Shipping item |
| --- | --- |
| None is active: everything is delivered electronically | not asked for |
| Every one is free: sCommerce's pickup, or its courier without a cost and without a charge for a city | not asked for |
| One has a cost (pickup aside), sCommerce's courier charges for a city, or a method of another class has a minimum or a formula | asked for |
| A method of another class without a cost, whose price only its own code knows, or sCommerce's table cannot be read | **Not confirmed**, which does not block |

With `shipping.mode` = `shipping_charge` the item is asked for only when a tax mapping of shipping is an exemption or has a
`tax_treatment_code`, because that needs a line. It is **Not confirmed** when only a row of `azoho.tax_rate` is, or when the project
has its own tax resolver.

The check can miss a method that a package adds in code, without a row in the table. Nothing is lost then: an order that
needs the item waits with `AZOHO_SHIPPING_UNMAPPED`, and the other orders go on.

## Switching the export on

**Export orders as invoices** can be switched on only when every point is met. aFina's connection form,
`afina:connection:update` and the agent tools refuse it otherwise and name what is missing. This needs an aFina whose
connection form has the **Organization** field; an older one does not ask aZoho before it saves.

An export that is on already is never switched off by the check, and its other settings save as usual, whatever the
tab says. The tab then shows a warning, except when only the reference data is old: no export waits for that. Once you switch such an export off, it can be switched on again only
when every point is met.

## Status of exported invoices

For a connection that exports: when its invoices were last checked in Zoho, why a check waits or failed, and the
invoices that were deleted in Zoho. See [Status of exported invoices](status.md).

## Organization

The details of the organization, when they were read, what Zoho did not make available, and a link into Zoho Books.

**Refresh reference data** queues the job `azoho.metadata`, which reads the organization and its snapshot again. It
runs with aFina's job worker (`afina:jobs:drain`), so reload the page after a moment; the tab says while a refresh is
waiting, is tried again or has failed. `php artisan azoho:metadata [key]` does the same at once. Nothing refreshes the
snapshot by itself.

Scripts can queue it with `POST connections/{id}/metadata/enqueue` of the aZoho module and
`Accept: application/json`, which answers `{"ok": true, "job": "..."}`.

## Orders

The invoices aZoho exported over a connection, newest first, 20 a page: status, total and amount due as aZoho last saw them,
with links to the invoice in Zoho and to the deliveries, documents and log of the order. Filter by status, by **Differs from the
order**, or by **Differs, accepted** for those somebody [accepted](#accepting-a-difference). Void and deleted invoices are in neither. The list shows one connection at a time; an order id is looked up in all of them, also when the order has no invoice yet.
A link to one order is `?tab=zoho&q={order id}` of aFina's module.

Above the first page the list counts the deliveries of the connection that wait or failed and links to them in aFina. An order
whose first export waits, for example for a mapping, has no invoice and so no row of its own; it is found there or by its id.

**To do** says what an order needs and leads to where it is solved:

| Shown | Solved in |
| --- | --- |
| The order changed after its invoice, the total was changed in Zoho, or the two differ | Zoho. A draft that differs is not sent by aZoho. The note goes once an export or the status check finds them equal, not always at once, or when you [accept the difference](#accepting-a-difference) |
| The content of the invoice differs from what was agreed, with the names of the fields, also at equal totals | aFina's **Reviews** tab, which the link opens; it shows the values. See [Changes made in Zoho](invoices.md#changes-made-in-zoho) |
| The invoice was deleted in Zoho | your accountant decides; aZoho creates no second one ([Status](status.md)) |
| Another service issues the documents of the order | nothing to do without an open Zoho invoice. With one, void it in Zoho if it should not count; until then both exist |
| **Waits for you** or **Failed**, with the code of an order change, payment or refund | the delivery in aFina, which the link opens |

Only the latest 200 waiting or failed payments and refunds of a connection are matched to orders; the list says so when there are
more. aFina's Deliveries shows all. Above 100 the counts say `100+`. The orders that need somebody are marked.

**Waits for you** goes on by itself once the cause is solved. **Failed** does not: redeliver it in aFina.

A list ends at page 500; the filter finds older records.

Buttons, which only queue work, except for **Accept the difference** ([below](#accepting-a-difference)), and only for a connection that is active with the export switched on:

- **Export now** / **Export again** queues the job `azoho.push`, as `azoho:invoice:export` does at once
  ([Invoices](invoices.md#when-an-order-is-invoiced)). Not offered for a void or deleted invoice, nor for an
  order that [another service invoices](routing.md#zoho-or-another-invoicing-service): the order then names that service.
- **Try the void again** is offered only while the cancellation of an order waits. It asks for a reason and makes that
  delivery run now, with the same event, checks and refund hold as before, so it voids nothing that the cancellation itself would not: an invoice
  with money on it, a changed one, one left to you by `cancel.draft` / `cancel.unpaid` = `manual`, or one whose cancellation aFina
  cannot confirm goes on waiting. While the try is due, the order says so and the button is gone; afterwards it shows when the last try ran. A cancellation that **failed** is redelivered in aFina's Deliveries. aFina keeps the manager and the reason with the delivery. The invoice of an order that is not
  cancelled can be voided in Zoho only ([When the order is cancelled](invoices.md#when-the-order-is-cancelled)).

Scripts use `POST orders/scommerce.order/{order}/void` of the aZoho module with `reason` and `Accept: application/json`, which answers
`{"ok": true, "delivery": "..."}`, or `azoho.order.void_not_waiting` when there is nothing to run.

### Accepting a difference

Sometimes the invoice is right although it differs from the order. **Accept the difference** says so: the order no longer counts as one
that needs you, and the list shows who accepted it, when and why. A reason is required.

You accept one pair: the order as the shop has it and the invoice as Zoho has it at that moment. aZoho reads both again first. If either
no longer has the total the page showed, nothing is accepted; reload the page and look again. This is the only button
that reads Zoho at once. It changes nothing there.

**It stops nothing but the note.** The invoice still counts as different wherever aZoho decides something:

- aZoho never sends or rewrites an accepted draft, and it does not void an accepted invoice. Do that in Zoho by hand.
- The payments and refunds of the order go as they would without it.

**aFina gets the decision, too**, with the person and the reason, so its **Reviews** tab does not ask about the same pair again. That tab can also accept a difference itself, and it
shows the fields. What is accepted there is not listed here: a difference of the totals stays marked on the Orders list until you accept it here as well. An acceptance here says nothing about the dates, the
reference, or an account that changed on its own; aFina asks about those separately.

Differences accepted before the update to this version stay accepted. The first status check after it reads those invoices and passes the decision on to aFina, if the order and the
invoice are still exactly the accepted ones. If not, the acceptance ends as described below.

**When it ends.** It holds while the content of both sides stays the same. Then the note is back with the new amounts, and you can
accept the new difference. It is back also when the totals are equal and only the content is another one:

| What happens | The acceptance |
| --- | --- |
| A payment or credit on the invoice, another amount due | holds |
| The invoice is sent, viewed or becomes overdue; another due date, invoice date, number, note or template | holds |
| The order is saved without a change, or gets another status or payment status | holds |
| Another delivery method, delivery address or tracking number, at the same price and in the same country | holds |
| Another phone number, language or site of the order | holds |
| The total of the order or of the invoice changes, even by one cent | ends |
| Other lines: name, SKU or item, quantity, price, discount or, on the invoice, description | ends, also with the same total |
| Other taxes, delivery price or adjustment | ends, also with the same total |
| Another buyer: customer, name, company, VAT or company id, or email of the order | ends, also with the same total |
| Another currency or billing address, or a delivery country that is not the billing one | ends, also with the same total |
| The total is changed in Zoho to the one of the order, or within the rounding tolerance of it | ends; nothing is left to accept, unless the order changed and the invoice did not follow: that is asked about again |
| The order gets the total of the invoice | ends. A sent invoice is marked as not following the order, with equal amounts, and you can accept that. A draft is not rewritten: aFina asks first |
| The order is again as it was invoiced, with the total of the invoice | ends; there is nothing to accept any more |
| The invoice is voided or deleted in Zoho | ends; nothing is asked about such an invoice. A void one opened again in Zoho asks again |

An ended acceptance never comes back, also when the old amounts do. A change of the order counts once aFina delivered it; a change in Zoho
once the [status check](status.md) saw it, so without the check only what an export, a payment or a cancellation finds ends it. The order
of the lines does not matter. When you accept while aZoho is just rewriting the draft, it holds only if it was made for the rewritten one.

When the order changes after an acceptance, a draft does not follow it by itself, as that would undo what was accepted. aFina asks in its Reviews tab; enter the change in Zoho, or accept again.

**Earlier acceptances** on the order lists the ended ones with their amounts, reason, and when and why they ended. They are kept in
`azoho_accepted_differences`. The content itself is kept as a hash only; do not write personal data into the reason.

Scripts use `POST orders/scommerce.order/{order}/accept-difference` of the aZoho module with `reason`, the totals that were looked at as
`order_total` and `invoice_total`, and `Accept: application/json`. It answers `{"ok": true, "accepted": 12}`, or with status 409
`azoho.difference.changed` (other totals by now), `azoho.difference.none` (nothing to accept), `azoho.difference.currency` (the invoice has
another currency than the order) or `azoho.difference.accepted` (accepted already by somebody else or for another reason).

## Refunds

The refunds left to the accountant while `refund.export` is `accountant` ([how it works](refunds.md#your-accountant-makes-the-credit-notes)),
newest first, with a filter by order and state: waits for the accountant, differs, fits, approved. *Reconciliation* opens one: what the
credit note should be, the credit note found in Zoho, and each compared field with the refund's value, Zoho's and the result. Whoever has
`azoho_credit_notes` approves it there with a reason, [dismisses](refunds.md#dismissing-a-task) a task that is to get no credit note, and can make tasks of the refunds skipped while refunds were off. The Orders view
names the task on the invoice it is for.

## Sync log

What aZoho wrote to Zoho over one connection, newest first: time, action, what it was for, state, Zoho id and number, attempts and
about how long it took, as aFina stores whole seconds. An order id finds the writes to the invoice of an sCommerce order; payments, refunds, contacts and items have ids of their own. The log holds no names,
addresses, request contents or texts Zoho answered, only codes with aZoho's explanation. Reading from Zoho is not logged.

**Not done** means that Zoho did not take the write. The log does not know whether it is tried again; for the invoice of an order it
says when a delivery of the order waits for you or failed for good, and links to it.

**Outcome not known** means that Zoho gave no answer. aZoho looks in Zoho before it sends such a write again. An e-mail cannot be looked up, so aZoho never sends it again by itself: see the **E-mail** tab of aFina and its Reviews.

With aFina 0.1.91 or newer every e-mail has a write of its own, and its recipient is shown in the E-mail tab only.

## Tasks

aZoho's background jobs that wait, run, will be tried again or failed: exports asked for by hand, refreshes of the reference data
and status checks, of all connections. Finished ones are not listed. A failed export can be queued again here. aFina keeps a failed job, so it stays listed
also after a later one succeeded, and does not run again by itself; the order shows how things are now.

> The check, the refresh, the exports and the voids are tested against the fake of Zoho Books only, not against a real organization.
