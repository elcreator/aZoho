# aZoho

aZoho helps Evolution CMS shop owners keep their Zoho Books accounting in step with their orders by connecting a Zoho Books organization to the [aFina](https://github.com/elcreator/aFina) integration kernel, which exports invoices, customer payments and credit notes from the orders and reads the Zoho status back.

> **Status: early development.** Connecting a Zoho Books organization works (OAuth, organization choice,
> metadata snapshot), and so do routing, contacts, items, mappings and the export of invoices and payments. Invoices in
> euro and their full payments are checked against a real EU organization, the rest only against a fake of Zoho Books.
> Credit notes for refunds are built but off by default until they are checked there too. Reading the status of invoices back is tested against the fake only; that of payments and credit notes follows.
> Nothing here is ready for production use yet.

## What it does

aZoho is a Composer package for an Evolution CMS core next to aFina. Each connection is one Zoho Books organization
in the aFina connection store. Orders are read through the aFina order provider, routed to a connection, matched to
Zoho contacts and items, and taxed only by rules your accountant approves.

- **Connect**: OAuth with a server-based or self client, organization choice, metadata snapshot, reconnect and disconnect. See [Connecting Zoho Books](docs/connecting.md).
- **Check before you start**: the Zoho tab in aFina's manager module shows what a connection still lacks; the export cannot be switched on before. See [The Zoho tab](docs/manager.md).
- **Several invoicing services**: aFina chooses one for each order, and aZoho leaves the others' orders alone. See [Zoho or another invoicing service](docs/routing.md#zoho-or-another-invoicing-service).
- **Route**: one order, one connection, per environment (`live` or `test`). See [Environments and routing](docs/routing.md).
- **Contacts and items**: found or adopted in Zoho, never merged or deleted. See [Contacts and items](docs/contacts-and-items.md).
- **Taxes**: mapped rows or your own resolver; aZoho never decides a tax. See [Taxes](docs/taxes.md).
- **Invoices**: one invoice per order, on payment, on order or by hand; never a second one after a lost answer; links to it, its contact and the organization in aFina. See [Invoices](docs/invoices.md).
- **Cancellations**: a cancelled order voids its unpaid invoice; one with payments or credits waits for you. See [When the order is cancelled](docs/invoices.md#when-the-order-is-cancelled).
- **Status**: aZoho reads back when an invoice was sent, paid, voided or deleted in Zoho; aFina's document follows a sent and a void one. See [Status of exported invoices](docs/status.md).
- **Payments**: a captured payment is recorded on the invoice of its order with your payment mode and account, so the invoice closes by itself; gift cards are booked by their treatment. See [Payments](docs/payments.md).
- **Refunds** (off by default): a refund becomes a credit note of the invoice, applied and refunded in Zoho once. See [Refunds and credit notes](docs/refunds.md).
- **Mappings**: currencies, countries, items, accounts, routes and tax rows, with JSON import and export. See [Mappings](docs/mappings.md).
- **API limits**: a shared request budget below Zoho's limits; waits cost no delivery attempts. See [Zoho API limits](docs/rate-limits.md).
- **Testing**: `FakeZohoBooks`, an in-process and HTTP fake of Zoho Books. See [Development and testing](docs/development.md).

## Requirements

- PHP 8.3+ with the `bcmath` extension
- Evolution CMS 3.5.9+
- the aFina kernel (`elcreator/afina`) 0.1.87+

Optional, never required: sCommerce (the order source, through the aFina sCommerce adapter, needs PHP 8.4), sTask
(task UI only) and eMCP (read-only tools for AI agents).

## Installation

Install the Composer package into the Evolution CMS core next to aFina. The service provider registers itself through
Laravel package discovery. Public defaults live in `config/aZoho.php`, merged under `cms.settings.aZoho`; override
them in `core/custom/config/cms/settings/aZoho.php`. Every option is listed in the [Configuration reference](docs/configuration.md).

```sh
cd core
php artisan package:installrequire elcreator/azoho "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

Secrets never go into configuration files. OAuth client credentials come from the manager UI, the encrypted
connection store or the environment variables `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`.

The migrations add five tables (`azoho_documents`, `azoho_accepted_differences`, `azoho_oauth_states`, `azoho_rate_windows`,
`azoho_organization_claims`) and the manager permissions `azoho_view` and `azoho_manage`, granted to the
Administrator role.

## Quick start

1. In the manager open **Modules → aFina → Connections** and add a **Zoho Books** connection: a key, your Zoho data
   centre and the client id and secret of a **Server-based Applications** client from the Zoho API Console. As the
   client's redirect URI enter the one the connection card shows (`https://your-site/afina/oauth/callback`).
2. Press **Connect** on the card, sign in to Zoho and accept.
3. Open the connection's form, choose the **Organization** and save.
4. Open the **Zoho** tab. Its readiness check lists what is missing before orders can be exported, such as currencies,
   payment methods and the taxes your accountant approved, with links to where you set it.
5. When every point is met, switch on **Export orders as invoices** on the connection's form.

Every step, the self client and the console commands are described in [Connecting Zoho Books](docs/connecting.md), the
tab in [The Zoho tab](docs/manager.md).

## Turning the package off

Set `AZOHO_ENABLED=false` (config key `enabled`). The package then registers nothing in the core: no routes,
manager module, OAuth callback, Zoho connection kind or console commands. Migrations, config and lang stay.
The package keeps no data-subject listeners, because it stores no personal data of its own.

Events published while the package is off are not queued for it and do not arrive after it is turned on again.
To pause temporarily, pause the package consumer in Manager (Deliveries): the queue keeps filling. For a staging copy of a site, use `AZOHO_ENABLED=false`.

## Documentation

- [Configuration reference](docs/configuration.md)
- [Connecting Zoho Books](docs/connecting.md)
- [The Zoho tab](docs/manager.md)
- [Environments and routing](docs/routing.md)
- [Contacts and items](docs/contacts-and-items.md)
- [Taxes](docs/taxes.md)
- [Legal basis](docs/legal-basis.md)
- [Invoices](docs/invoices.md)
- [Status of exported invoices](docs/status.md)
- [Mappings](docs/mappings.md)
- [Zoho API limits](docs/rate-limits.md)
- [Development and testing](docs/development.md)
- [Zoho API notes](docs/zoho-api-notes.md)

## Support

See [CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
