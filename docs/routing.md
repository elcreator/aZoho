# Environments and routing

## Environments

Every connection, mapping, Zoho reference and operation belongs to one environment, `live` or `test`, the same as
the order's (`OrderSnapshot::environment`). A test order never reaches a live connection, a default mapping of
`test` never applies to `live`, and a contact created in a test organization is never reused for a live order.

## Zoho or another invoicing service

A shop can have several invoicing packages, such as aZoho and aFinaFakturoid. **aFina chooses one of them for each order**, by
`document_issuers.rules` in its own config; aZoho asks it before it creates an invoice, also when you export by hand. The first choice
stays for good, until somebody gives the order to another service. See "One invoicing service per order" in aFina's documentation.

- **Zoho is the only service:** there is nothing to set, and every order is invoiced as before. An order without the buyer's country
  waits in aFina's Reviews.
- **Another service has the order:** aZoho sends nothing to Zoho for it and its deliveries end as done (`skipped: other_issuer`), also
  when no route or no active connection would take the order. If you give the order to Zoho later, aFina runs them again.
- **Nobody is chosen yet:** the delivery waits with a code of aFina (`ISSUER_...`) and goes on once the service is chosen.

When aFina asks whether Zoho Books can invoice an order, aZoho answers from the connections and routes below:

| The order | Answer |
| --- | --- |
| leads to a connection with exports enabled, also while that one is down | yes |
| matches no `azoho.route` mapping, and there are some | no, so the next rule of aFina is tried |
| has no domain, country or currency, or two different ones, and a route looks at it | unclear: a person decides, also when a later route or `default` would match |
| leads to a connection that is disabled, has no exports or does not exist, or several connections export and no route chooses | unclear |

After a change of routes or connections, `azoho:issuer:refresh` has aFina look at the waiting orders again. The scheduler runs it every
minute; it sends nothing to Zoho.

An order stays with Zoho while it has an invoice there that is neither void nor deleted, and while an invoice or a payment is on its way
without an answer. **To give an invoiced order to another service, void the invoice in Zoho, do not delete it.** aFina keeps the
document of a deleted invoice, so it lets no other service take the order.

## Routing orders to connections

`azoho.route` does not choose the service, only the Zoho connection. Each order goes to exactly one active connection of its environment with exports enabled (`export_enabled`), in
this order:

1. the connection recorded when the order was first exported, or the one whose first export got no answer yet. Changing routes later
   never moves an order;
2. the `azoho.route` mappings of the global scope, first match wins: `order:{id}`, `domain:{domain}`,
   `country:{billing ISO-2}`, `currency:{ISO}`, then `default`. The value is a connection key;
3. with no `azoho.route` mapping at all, the only active connection with exports enabled.

If no connection or more than one could take the order, or the route names a connection that is paused, disabled,
not connected or not export-enabled, the export waits (`AZOHO_ROUTING_NO_CONNECTION`, retried every 15 minutes)
until you add a route or enable the connection. aFina counts no attempts for these waits up to its wait limit
(`delivery.wait_limit`, by default 50 waits or 24 hours per delivery, so about 12 hours here); after that each
wait uses an attempt and the delivery can end as dead. Fix routing within a few hours, or redeliver it later. Orders are read only through the aFina
order provider (`OrderProviderInterface`).
