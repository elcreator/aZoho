# aZoho

aZoho helps Evolution CMS shop owners keep their Zoho Books accounting in step with their orders by connecting a Zoho Books organization to the [aFina](https://github.com/elcreator/aFina) integration kernel, which exports invoices, customer payments and credit notes from the orders and reads the Zoho status back.

> **Status: early development.** Connecting a Zoho Books organization works (OAuth, organization choice,
> metadata snapshot), and so do routing, contacts, items, mappings and the export of invoices and payments. Invoices in
> euro and their full payments are checked against a real EU organization, the rest only against a fake of Zoho Books.
> Credit notes for refunds are built but off by default until they are checked there too. Reading statuses back follows.
> Nothing here is ready for production use yet.

## What it does

aZoho is a Composer package for an Evolution CMS core next to aFina. Each connection is one Zoho Books organization
in the aFina connection store. Orders are read through the aFina order provider, routed to a connection, matched to
Zoho contacts and items, and taxed only by rules your accountant approves.

- **Connect**: OAuth with a server-based or self client, organization choice, metadata snapshot, reconnect and disconnect. See [Connecting Zoho Books](docs/connecting.md).
- **Route**: one order, one connection, per environment (`live` or `test`). See [Environments and routing](docs/routing.md).
- **Contacts and items**: found or adopted in Zoho, never merged or deleted. See [Contacts and items](docs/contacts-and-items.md).
- **Taxes**: mapped rows or your own resolver; aZoho never decides a tax. See [Taxes](docs/taxes.md).
- **Invoices**: one invoice per order, on payment, on order or by hand; never a second one after a lost answer; links to it, its contact and the organization in aFina. See [Invoices](docs/invoices.md).
- **Cancellations**: a cancelled order voids its unpaid invoice; one with payments or credits waits for you. See [When the order is cancelled](docs/invoices.md#when-the-order-is-cancelled).
- **Payments**: a captured payment is recorded on the invoice of its order with your payment mode and account, so the invoice closes by itself. See [Payments](docs/payments.md).
- **Refunds** (off by default): a refund becomes a credit note of the invoice, applied and refunded in Zoho once. See [Refunds and credit notes](docs/refunds.md).
- **Mappings**: currencies, countries, items, accounts, routes and tax rows, with JSON import and export. See [Mappings](docs/mappings.md).
- **API limits**: a shared request budget below Zoho's limits; waits cost no delivery attempts. See [Zoho API limits](docs/rate-limits.md).
- **Testing**: `FakeZohoBooks`, an in-process and HTTP fake of Zoho Books. See [Development and testing](docs/development.md).

## Requirements

- PHP 8.3+ with the `bcmath` extension
- Evolution CMS 3.5.9+
- the aFina kernel (`elcreator/afina`) with connection status transitions and the connection throttle (aFina card K33)

Optional, never required: sCommerce (the order source, through the aFina sCommerce adapter, needs PHP 8.4), sTask
(task UI only) and eMCP (read-only tools for AI agents).

## Installation

Install the Composer package into the Evolution CMS core next to aFina. The service provider registers itself through
Laravel package discovery. Public defaults live in `config/aZoho.php`, merged under `cms.settings.aZoho`; override
them in `core/custom/config/cms/settings/aZoho.php`. Every option is listed in the [Configuration reference](docs/configuration.md).

Secrets never go into configuration files. OAuth client credentials come from the manager UI, the encrypted
connection store or the environment variables `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`.

The migrations add four tables (`azoho_documents`, `azoho_oauth_states`, `azoho_rate_windows`,
`azoho_organization_claims`) and the manager permissions `azoho_view` and `azoho_manage`, granted to the
Administrator role.

## Quick start

1. In the Zoho API Console add a **Server-based Applications** client with the redirect URI
   `https://your-site/azoho/oauth/callback`.
2. `POST connections` with `key`, `label`, `data_centre`, `client_type` (`server`) and the client credentials (or set
   `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`).
3. `POST connections/{id}/oauth/start`, open the returned `authorize_url` and accept.
4. `GET connections/{id}/organizations`, then `POST connections/{id}/organization` with the `organization_id`.

Until the manager screens arrive these are JSON endpoints of the aZoho manager module; every step is described in
[Connecting Zoho Books](docs/connecting.md).

## Turning the package off

Set `AZOHO_ENABLED=false` (config key `enabled`). The package then registers nothing in the core: no routes,
manager module, OAuth callback, Zoho connection kind or console commands. Migrations, config and lang stay.
The package keeps no data-subject listeners, because it stores no personal data of its own.

Events published while the package is off are not queued for it and do not arrive after it is turned on again.
To pause temporarily, pause the package consumer in Manager (Deliveries): the queue keeps filling. For a staging copy of a site, use `AZOHO_ENABLED=false`.

## Documentation

- [Configuration reference](docs/configuration.md)
- [Connecting Zoho Books](docs/connecting.md)
- [Environments and routing](docs/routing.md)
- [Contacts and items](docs/contacts-and-items.md)
- [Taxes](docs/taxes.md)
- [Invoices](docs/invoices.md)
- [Mappings](docs/mappings.md)
- [Zoho API limits](docs/rate-limits.md)
- [Development and testing](docs/development.md)
- [Zoho API notes](docs/zoho-api-notes.md)

## Support

See [CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
