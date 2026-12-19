# The Zoho tab

aZoho has no module of its own: opening **aZoho** in the manager leads to the **Zoho** tab of aFina's module. The tab
needs the permission `azoho_view` (and `afina_view` for the module itself); its button needs `azoho_manage`. It shows
what aZoho has stored and never calls Zoho while it opens. Connections, mappings, deliveries and documents stay on
aFina's own tabs, and the Zoho tab links to them.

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
| Service items | `azoho.account` maps `shipping`, unless `shipping.mode` is `shipping_charge`; `adjustment` with `cost_mismatch.policy` = `adjustment_line`; `adhoc` with `items.mode` = `adhoc`. |
| Order routing | Without `azoho.route` mappings, no other connection of the environment exports. With them, one leads to this connection and none names a connection that does not exist. |

Two more points show as **Not confirmed** and never block, because aZoho has nothing to check them with yet: your
accountant's approval of the tax mappings, and how you handle deposits.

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

> The check and the refresh are tested against the fake of Zoho Books only, not against a real organization.
