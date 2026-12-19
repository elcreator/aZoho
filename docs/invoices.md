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

## What the invoice holds

- **Lines**: the order lines at the prices the shop stored, gross or net as the tax mapping says. A line discount is
  passed on as a discount of the line. A price the shop stored only in the other form is refused
  (`azoho.invoice.price_mode`), never converted.
- **Shipping**: a line of its own, named by `shipping.line_name` or the delivery method, with the item mapped as
  `azoho.account` `shipping`. `shipping.mode` = `shipping_charge` uses Zoho's shipping field
  instead, unless the shipping is tax exempt: that needs a line.
- **Rounding**: the lines and shipping must add up to the order total. A gap of up to `rounding.tolerance_per_line` per
  line, at most `rounding.tolerance_max`, becomes the invoice's adjustment. A larger gap stops the export
  (`azoho.invoice.cost_mismatch`). The usual cause is a discount on the whole order that the shop does not spread over
  the lines. `cost_mismatch.policy` = `adjustment_line` adds a line for it instead, taxed by the `adjustment` line kind
  and with the item mapped as `azoho.account` `adjustment`. Ask your accountant first.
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
(`invoice.mark_sent`), or lets Zoho email it to the customer (`invoice.send_email`). Before that it
reads the draft again, so one you edited, sent or deleted in Zoho meanwhile is not finalized blindly. It stays a draft
when:

- it was exported by hand, or `invoice.create_as_draft_only` is on;
- the totals differ by more than the tolerance. The invoice is then flagged (`drift_flag` in `azoho_documents`) and left
  to you.

## When the order changes

- A **draft** is rewritten from the order (`policy.update_draft`); its number and date stay. One whose total you
  changed in Zoho is left as it is and flagged, until its total is the one of the order again.
- An invoice that is **sent or paid** is never rewritten, only flagged as `order_changed`. Correct it in Zoho. The flag
  goes away if the order returns to what was invoiced.
- Payment and delivery changes do not touch the invoice; captured money is [recorded on it](payments.md).

## No second invoice

Every step is recorded before it is sent. After a timeout or a crash aZoho looks in Zoho for an invoice with the
reference and the customer it sent, even if the order changed since, and adopts it. It sends again only when Zoho has none. If Zoho has several, it
chooses none and waits (`azoho.operation.in_doubt_ambiguous`): delete or re-reference the wrong one. With
`dedupe.custom_field_api_name` aZoho also writes its own key into that custom field and recognises its invoice by it.

## When an export stops

A delivery that needs you (a missing mapping, a total that does not add up, a missing fixed rate) is parked, not lost: see
Deliveries in aFina. It runs again when you save an aZoho mapping or the order changes, and otherwise by itself
after a growing pause of up to six hours, for up to 90 days. A configuration change alone does not wake it; redeliver it
to run it at once.

## Links into Zoho Books

With an aFina that shows links, the Connections tab links the organization, and the Documents tab links each exported
invoice and its Zoho contact. They open Zoho Books in a new tab with your own Zoho login.
`azoho:invoice:export` prints the link of the invoice.

## For developers

aZoho publishes `InvoiceCreated` once per invoice, also for an adopted one: source `azoho`, entity type
`zoho_books_invoice`, entity id = the Zoho invoice id. The payload has the number, status, currency, `total_minor`,
`balance_minor`, date, reference, trigger, `adopted`, `drift_amount_minor` and the local order (`local.type`,
`local.id`), and no customer data. `organization_id`, `invoice_number` and `reference_number` are null when their digits
could be taken for a card number, which aFina refuses in a payload. A later change of the invoice is not published.
