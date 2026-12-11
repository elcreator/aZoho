# Environments and routing

## Environments

Every connection, mapping, Zoho reference and operation belongs to one environment, `live` or `test`, the same as
the order's (`OrderSnapshot::environment`). A test order never reaches a live connection, a default mapping of
`test` never applies to `live`, and a contact created in a test organization is never reused for a live order.

## Routing orders to connections

Each order goes to exactly one active connection of its environment with exports enabled (`export_enabled`), in
this order:

1. the connection recorded when the order was first exported. Changing routes later never moves an order;
2. the `azoho.route` mappings of the global scope, first match wins: `order:{id}`, `domain:{domain}`,
   `country:{billing ISO-2}`, `currency:{ISO}`, then `default`. The value is a connection key;
3. with no `azoho.route` mapping at all, the only active connection with exports enabled.

If no connection or more than one could take the order, or the route names a connection that is paused, disabled,
not connected or not export-enabled, the export waits (`AZOHO_ROUTING_NO_CONNECTION`, retried every 15 minutes)
until you add a route or enable the connection. aFina counts no attempts for these waits up to its wait limit
(`delivery.wait_limit`, by default 50 waits or 24 hours per delivery, so about 12 hours here); after that each
wait uses an attempt and the delivery can end as dead. Fix routing within a few hours, or redeliver it later. Orders are read only through the aFina
order provider (`OrderProviderInterface`).
