# aZoho

Zoho Books accounting for Evolution CMS shops, built on the aFina integration
kernel: invoices, customer payments and credit notes exported from your orders, with Zoho status read back.

> **Status: early development.** Connecting a Zoho Books organization works (OAuth, organization choice,
> metadata snapshot), and so do routing, contacts, items and mappings. Exporting documents follows in later steps.
> Nothing here is ready for production use yet.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.9+
- the aFina kernel (`elcreator/afina`) with connection status transitions and the connection throttle (aFina card K33)

Optional, never required: sCommerce (the order source, through the aFina sCommerce adapter, needs PHP 8.4), sTask
(task UI only) and eMCP (read-only tools for AI agents).

## Installation

aZoho is a Composer package that you install into an Evolution CMS core next to aFina. Its service provider
registers itself through Laravel package discovery. Public defaults live in `config/aZoho.php` and are merged under
`cms.settings.aZoho`. Override them in `core/custom/config/cms/settings/aZoho.php`.

Secrets never go into configuration files. OAuth client credentials come from the manager UI, the encrypted
connection store or the environment variables `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`.

The migrations add four tables of their own (`azoho_documents`, `azoho_oauth_states`, `azoho_rate_windows` and
`azoho_organization_claims`, which keeps one connection per Zoho organization), all derivable or short-lived. They also add the manager permissions `azoho_view` and `azoho_manage`, granted to the
Administrator role.

## Connecting Zoho Books

A connection is one Zoho Books organization. It lives in the aFina kernel's connection store: settings in plain
JSON, the OAuth client and tokens encrypted. Everything below needs the `azoho_manage` permission (Administrator
role by default). Until the manager screens arrive, the steps are JSON endpoints of the aZoho manager module
(`/manager/modules/{md5("aZoho")}/…`, manager session and CSRF token required) or console commands.

### 1. Create the connection

`POST connections` with `key` (lower-case letters, digits, `-`, `_`), `label`, `data_centre` (`us`, `eu`, `in`,
`au`, `jp`, `ca`, `sa`, `uk`, `ae`, `cn`) and `client_type` (`server` or `self`). Add `client_id` and
`client_secret` here, or leave them out and set `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET` in the environment for
all connections. A value stored on the connection wins.

Add `environment` (`live`, the default, or `test`) for a connection that takes test orders only.

aZoho also declares the Zoho kind to the aFina kernel, so a Zoho connection can be created and edited from aFina's
connection screen, CLI and MCP tools as well: label, data centre and the OAuth client. Connecting the account (step 2)
and choosing the organization (step 3) always happen in aZoho. aFina's "test" button reports `pending_auth` until
the account is connected, and `active` only after a successful read from Zoho (before step 3 it adds "Choose the
Zoho organization"). It never lifts `needs_reauth`, and it leaves a paused or disabled connection alone. Saving the form in aFina
keeps the tokens and the organization; changing the data centre afterwards asks for a new grant. aFina refuses to
delete a connection that has Zoho documents or a stored grant: disconnect it in aZoho first.

Connections can also be declared in `core/custom/config/cms/settings/aZoho.php` under `connections` (key, label,
data centre, environment, optional organization id, per-connection settings and `mappings_file`, never secrets)
and created with `php artisan azoho:connections:sync`. This is the only config path for Zoho connections. Do not
declare them in aFina's `cms.settings.aFina.connections`: aFina's config sync rewrites the settings OAuth records
and cannot hold per-connection settings, so aZoho reports such a connection as an error. The connections the
command creates are ordinary connections of the aFina store, editable in aFina's screen too. The command never
deletes a connection, skips keys of connections created by hand, and never overwrites a setting changed in the
UI, unless you pass `--force`.

### 2a. Server-based client (normal case)

1. In the Zoho API Console, add a **Server-based Applications** client. Set the redirect URI to
   `https://your-site/azoho/oauth/callback` (the site URL plus `azoho/oauth/callback`). Enable multi-DC if the
   console offers it.
2. Store the client id and secret on the connection (step 1) or in the environment.
3. `POST connections/{id}/oauth/start` (optionally with `data_centre`) answers with `authorize_url`. Open it, sign
   in to Zoho and accept. aZoho asks for offline access, so Zoho issues a refresh token.
4. Zoho sends the browser back to `azoho/oauth/callback`. aZoho checks the one-time state (bound to you, the
   connection and 10 minutes), checks that `accounts-server` is a Zoho accounts host, exchanges the code and
   stores the tokens encrypted. The browser lands on the aZoho module page with `?oauth=ok` or
   `?oauth=error&code=azoho.oauth.…`. For now that page answers JSON: the connections and the outcome.

If Zoho answers from another data centre than the one you picked, aZoho uses and records that one. The callback
is public (Zoho calls it from your browser without a manager session); the state is its authorization. With
aCloudflare installed, aZoho announces the path through `aCloudflare.CollectBypass` so the edge never caches or
challenges it. A refused state or accounts host fires the string event `azoho.WebhookRejected`
`{route, reason, ip, at}` for aAnalytics or an edge rule.

### 2b. Self client (intranet, staging, quick test)

Use this when your browser cannot reach the site's callback URL.

1. In the Zoho API Console, open **Self Client** and copy its client id and secret into the connection (step 1).
2. `GET oauth/scopes` gives the scope string. In the console choose **Generate Code**, paste the scopes, pick a
   duration and copy the code. It is valid for 2 minutes.
3. `POST connections/{id}/oauth/self-client` with `data_centre` (the one of your Zoho account) and `code`.

### 3. Choose the organization

1. `GET connections/{id}/organizations` lists the organizations of the Zoho login (id, name, country, currency,
   time zone, edition). You always choose, also when there is only one.
2. `POST connections/{id}/organization` with `organization_id`. aZoho refuses an organization that another active
   Zoho connection already uses, and refuses to switch to another organization once the connection holds Zoho
   documents (create a new connection instead).
3. aZoho then stores a snapshot of the organization's taxes, currencies, chart of accounts (bank, cash, income,
   customer advances), invoice templates, tax exemptions (US edition only) and the standard payment modes, with
   the time it was taken. The organization's time zone sets when the daily request budget resets.

Refresh the snapshot with `POST connections/{id}/metadata/refresh` or `php artisan azoho:metadata [key]`
(every connection with an organization when no key is given). A part Zoho refuses is listed as unavailable; the
rest is kept.

### Tokens, reconnect and disconnect

Access tokens last an hour. aZoho renews one 2 minutes before it expires, under the kernel's connection lock, so
many workers renew it once between them. If Zoho refuses the refresh token (revoked in Zoho, or the client was
deleted), the connection moves to **needs reauth** and exports wait without using attempts. Run step 2a or 2b
again on the same connection: it becomes active and the waiting exports continue.

`POST connections/{id}/disconnect` with `confirm=1` disables the connection, revokes the refresh token at Zoho and
wipes the tokens. If Zoho cannot be reached, the connection is still disconnected locally and the failed revoke is
logged; revoke the app in Zoho's connected apps yourself. Add `forget_client=1` to wipe the client id and secret
too. Mappings and Zoho references stay, so connecting the same organization again restores the history.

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

## Contacts

A Zoho contact is found or created for each customer and remembered as an aFina external reference
(`zoho.books.contact`), per connection and environment:

- **Registered customers** are keyed by the web user id (`evo.web_user`), **guests** by a SHA-256 hash of their
  lower-cased, trimmed email (`evo.guest_email`). The hash is not reversible, but it is still personal data: to
  erase a guest, pass `evo.guest_email` with that hash to aFina's subject erasure. A guest order without an email
  stops with `AZOHO_CONTACT_IDENTITY_MISSING`.
- **B2B or B2C**: a contact is `business` when the order's customer is a company, has a company name or a VAT
  number, otherwise `individual`. The VAT number goes to `vat_reg_no`. `vat_validated` is not used for contacts:
  as aFina's README says, trust it only when the site sets it on the server, and the tax rules decide with it.
- **Billing address**: name, company, street, city, region, postcode and the ISO-2 country. When the shop only has
  a country name (`countryText`), map it with `azoho.country` (key: the lower-cased name, value: ISO-2), or set
  `country.fallback_strategy` to `domain` or `lang` and map `domain:{domain}` or `lang:{code}`. With the default
  `fail`, an unknown country stops with `AZOHO_COUNTRY_UNMAPPED`.
- **One contact per currency** (`contacts.per_currency`, default on): Zoho fixes a contact's currency once it has
  transactions, so a customer who pays in EUR and CZK gets two contacts. With `contacts.currency_suffix` their
  names end in ` (EUR)` and ` (CZK)`. The currency needs an `azoho.currency` mapping (ISO code to the Zoho
  `currency_id`); without one the export stops with `AZOHO_CURRENCY_UNMAPPED`.
- **Existing Zoho contacts** (`contacts.dedupe_by_email`, default on): before creating, aZoho looks for an active
  customer contact with the same email and currency and adopts it. When several match, `contacts.on_ambiguous`
  decides: `park` (stop with `AZOHO_CONTACT_AMBIGUOUS` for a manual choice), `create_new` or `oldest`.
- If Zoho refuses a duplicate display name, the contact is created again with the customer tag in its name
  (`EVO #15` or `EVO guest 1a2b3c4d`).
- When the billing address changed since aZoho last wrote it, the contact is updated before the next invoice
  (`contacts.refresh_address_before_invoice`). Adopted contacts are never overwritten.
- aZoho never deletes or merges Zoho contacts. Erasing a customer in EVO does not reach Zoho: accounting records
  are kept there under the retention duty, so remove or anonymize them in Zoho yourself where the law allows.
- `contacts.custom_field_evo_key` writes the local identity into that Zoho custom field. Looking contacts up by
  it is not implemented yet (the Zoho filter is unverified).

A create whose answer was lost is never sent twice: aZoho looks the contact up in Zoho by its exact name and
currency first.

An export that stops on a missing mapping or an ambiguous match does not retry by itself. Fix the mapping (or
the duplicate in Zoho), then redeliver it from aFina's deliveries list.

## Items

Each order line with a SKU (the variant SKU first, then the product SKU) is matched to a Zoho item and remembered as
an aFina external reference keyed by the SKU, per connection and environment. `items.mode` decides:

- `match_or_create` (default): use the `azoho.item` override if one exists (`sku:{SKU}` or `product:{id}`), else
  search Zoho by SKU, else create the item (name, SKU, net price, `product_type`, income account);
- `match_only`: never create; a SKU missing in Zoho stops with `AZOHO_ITEM_UNMAPPED`. Map it with `azoho.item`;
- `adhoc`: never use items; lines go to the invoice by name, with the `azoho.account` `adhoc` item when one is
  mapped.

Several Zoho items with the same SKU stop with `AZOHO_ITEM_AMBIGUOUS`. A line without a SKU uses a `product:{id}`
override if one exists, otherwise `items.missing_sku` decides: `adhoc` (default) or `park`. Lines that need no
shipping become `service` items; others take `items.product_type_by_tax_class` or `items.product_type_default`.

## Taxes

aZoho never decides how an order is taxed. For the document and for every line it collects the facts (organization
country, customer kind and countries, VAT number, tax class, line kind, the shop's line tax data) and asks the bound
`TaxResolverInterface`. The default `MappedTaxResolver` only looks the answer up in the `azoho.tax` mappings, which
your accountant must approve. aZoho ships no tax rows: an order with no matching row stops with
`AZOHO_TAX_UNMAPPED`, and the error names the most specific mapping key it tried.

**Key.** `{tax country}|{tax class}|{customer kind}|{line kind}`, where:

- customer kind is `b2c`, `b2b_domestic`, `b2b_eu` or `b2b_non_eu`;
- line kind is `product`, `service`, `shipping`, `advance`, `refund` or `adjustment`. A line is a `service` when it
  is not shipped, or when its product type is `service` or `digital_service` (`items.product_type_by_tax_class`,
  then `items.product_type_default`);
- the tax class comes from `azoho.tax_class` (`sku:{SKU}`, then `product:{id}`, then `default`). A line without a
  class, and shipping, use `*`.

The first hit wins, in this order:

1. `SK|standard|b2c|product`
2. `SK|standard|b2c|*`
3. `SK|*|b2c|product`
4. `SK|*|b2c|*`
5. `*|standard|b2c|*`
6. `*|*|b2c|*`
7. `*|*|*|*`

All seven levels are tried in the connection's own rows first, then in the global rows. The customer kind is never
a wildcard except in `*|*|*|*`, so a row such as `SK|*|*|shipping` never matches: write `SK|*|b2c|shipping` and
so on for each customer kind. The mappings import warns about such keys.

The document fields come from `{country}|*|{kind}|document`, then `*|*|{kind}|document`, then `*|*|*|document`.
Without such a row, aZoho uses the `document` part of `{country}|*|{kind}|*`, `*|*|{kind}|*` or `*|*|*|*`.

**Value**, for example a reverse-charge row `*|*|b2b_eu|*`:

```json
{
  "tax_id": "<0% reverse charge tax>",
  "tax_exemption_id": null,
  "exemption_reason": "<wording from your accountant>",
  "tax_treatment_code": null,
  "document": {
    "vat_treatment": "<edition value>",
    "tax_treatment": null,
    "place_of_supply": null,
    "notes_append": "Reverse charge: {customer_tax_id}",
    "contact_fields": {"vat_reg_no": "{customer_tax_id}", "country_code": "{customer_country}"}
  },
  "prices_include_tax": true
}
```

`{tax_country}`, `{customer_tax_id}` and `{customer_country}` are replaced in `notes_append` and `contact_fields`.
Without `prices_include_tax`, the package setting `prices_include_tax` applies.

**Settings** (`tax.*`, also per connection):

- `b2b_detection`:
  - `never` (default): every customer is `b2c`;
  - `vat_present`: a VAT number makes the customer B2B;
  - `vat_validated`: the customer is B2B only when the order's validated flag is `true`; otherwise it is taxed as a
    consumer.

  A B2B customer is domestic in the organization's country, `b2b_eu` in another `eu_countries` member state, and
  `b2b_non_eu` anywhere else.
- `vat_validated_path`: the default `user_info.vat_validated` reads aFina's `customer.vat_validated`. Trust it only
  if your site sets it on the server. Another path is read from the order snapshot, where `user_info.` stands for
  the contact fields. aZoho validates no VAT number itself.
- `country_strategy` picks the tax country:
  - `org_country` (default);
  - `billing`;
  - `ship_to_then_billing`;
  - `per_tax_class`, with `country_strategy_by_class` such as `{"service": "org_country", "default": "billing"}`.
    A class missing from the map uses its `default` entry. The document and shipping have no class of their own,
    so they use the class of the `azoho.tax_class` `default` row.
- `line_data_mode` sets what the shop's line tax data does:
  - `prefer` (default): the line's tax code selects `azoho.tax_code[{code}]`, else its rate selects
    `azoho.tax_rate[{country}|{rate with 2 decimals}]` (for example `SK|23.00`), else `azoho.tax` applies;
  - `verify`: `azoho.tax` decides, and a line whose rate differs from the Zoho tax rate in the organization
    snapshot stops with `AZOHO_TAX_RATE_MISMATCH`. A tax missing from the snapshot also stops it;
  - `ignore`: the line data is not used.

  The shop's rate only selects a configured mapping; aZoho never creates a tax.
- `require_reason_for_zero` (default on): a 0 % tax needs an `exemption_reason`.
- `trust_source_inclusive` (default off): lets the shop's `prices_include_tax` override the mapping. When it is off,
  a difference is logged as drift.

Every decision, including one from your own resolver, must name a tax or an exemption. When the organization
snapshot is less than 24 hours old, its tax must exist in Zoho. Otherwise the order stops with
`AZOHO_TAX_INCOMPLETE_DECISION` or `AZOHO_TAX_UNKNOWN_TAX_ID`. These checks only test consistency; they never
judge the tax.

**Your own resolver.** To use a tax engine instead of mappings, bind it in a ServiceProvider:
`$this->app->singleton(TaxResolverInterface::class, MyTaxEngine::class);`. aZoho asks it through `OrderTaxes`, the
tax step of the invoice export, and still runs the checks above.

## Mappings

Mappings live in the aFina kernel's mapping store. Each row belongs to a connection or to the global (default)
scope of an environment; lookups go exact key, then `*`, then the global scope of the same environment, never
another environment.

| Domain | Key | Value |
|---|---|---|
| `azoho.currency` | ISO code (`EUR`) | Zoho `currency_id` |
| `azoho.country` | lower-cased country name, `domain:{domain}`, `lang:{code}` | ISO-2 |
| `azoho.language` | shop language | Zoho `language_code` |
| `azoho.item` | `sku:{SKU}`, `product:{id}` | Zoho `item_id` |
| `azoho.route` | `order:{id}`, `domain:{domain}`, `country:{ISO-2}`, `currency:{ISO}`, `default` | connection key |
| `azoho.account` | `shipping`, `adhoc`, `rounding`, `refund_line`, `advance` | Zoho item or account id |
| `azoho.tax`, `azoho.tax_code`, `azoho.tax_rate` | tax rule key | object, for example `{"tax_id": "…"}` |
| `azoho.tax_class` | `sku:{SKU}`, `product:{id}`, `category:{id}`, `default` | tax class |
| `payment_mode`, `azoho.deposit_account`, `azoho.fee_account` | payment method | Zoho payment mode, account id |
| `azoho.template` | language or domain | Zoho `template_id` |
| `azoho.trigger` | `default` or a payment method | `on_order`, `on_payment`, `on_shipment`, `on_completion`, `manual` |
| `azoho.proforma` | `default` or a payment method | `none`, `retainer`, `estimate` |

The tax domains are read by the tax step (see Taxes); the trigger and proforma domains by later export steps.

### Import and export

```
php artisan azoho:mappings:export shop-eu --environment=live --output=shop-eu.mappings.json
php artisan azoho:mappings:import shop-eu.mappings.json --connection=shop-cz --dry-run
php artisan azoho:mappings:import shop-eu.mappings.json --connection=shop-cz
```

The file is JSON: `{"version": 1, "connection": "shop-eu", "mappings": {"azoho.currency": {"EUR": "…"}}}`. Leave
out the connection (or the `connection` argument of the export) for the global scope. A file contains mappings
only: never tokens, client secrets or other connection settings, and never mappings of other packages.

The import checks every row first and writes nothing if one is wrong: unknown domains, malformed keys or values,
routes to unknown connections. Zoho ids missing from the organization snapshot are warnings; `--strict` makes them
errors. `--dry-run` reports what would change. Rows another manager owns (for example `managed_by=config`) are
skipped and listed. Importing the same file twice changes nothing. Without `--connection` the file goes to the
connection it names; with it, the named target wins, so an export of one connection can be copied to another (the
command says so).

A connection declared in the config can name a `mappings_file` (relative to the site root). `azoho:connections:sync`
imports it whenever its content changes.

One scope can hold up to 5,000 aZoho mappings for import and export, because the kernel lists mappings without a
domain filter or paging; a larger scope is refused with `AZOHO_MAPPINGS_TOO_MANY`. A mapping screen follows with
the manager screens; until then use the commands. They need console access, the manager JSON endpoints need
`azoho_manage`.

## Zoho API limits

Zoho Books allows 100 requests per minute per organization and a daily number of requests that depends on the
plan (1,000 on Free up to 10,000 on the top plans). aZoho keeps its own budget below those limits, shared by every
PHP process of the site:

- `rate.per_minute` (default 80) per organization;
- `rate.per_day` (default 1,800). Set it to your plan, in the package config or on the connection;
- the day is counted from midnight in the organization's time zone (UTC until the organization details are
  fetched). Which time zone Zoho itself resets the daily limit in is still to be verified.

When a limit is reached, nothing is lost. Exports wait and go again on their own:

- **per minute** (local budget or Zoho code 44): the next minute;
- **concurrency** (Zoho code 1070): a few seconds;
- **daily** (local budget or Zoho code 45): the connection is throttled until the next midnight. Until then aZoho
  sends nothing to that organization except the connection health check;
- Zoho's `Retry-After` header, when it sends one, wins over these times.

These waits do not use up delivery attempts. Server errors and network failures are retried with growing pauses
(up to 6 hours) and do use them up. If Zoho refuses the access token, exports wait without using attempts until
the account is reconnected. A write whose answer was lost (a timeout) is never sent twice: aZoho first checks in
Zoho whether the document exists.

What the manager sees: the waiting or failed export in the aFina deliveries list, with a code such as
`AZOHO_RATE_DAILY` and a short English explanation of what happens next.

The daily throttle is stored on the kernel connection (`throttled_until`), so aFina's connection screen shows it
too.

Request logs carry the method, path, status, duration, organization id and a request id: never the query string,
the body or a token. Successful reads are logged only with `log.reads = true`.

## Fake Zoho Books

`Elcreator\aZoho\Testing\FakeZohoBooks` is a stateful fake of Zoho Accounts and the Zoho Books API. It runs
in-process for tests or over HTTP for the demo, and keeps a call journal and supports fault injection. See
[docs/zoho-api-notes.md](docs/zoho-api-notes.md) for what it implements and which details still need checking
against a real Zoho organization.

## Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS 3.5.x checkout that
has its dev dependencies installed, including Pest 4, and loads aFina from source. Never run Composer inside that CMS
checkout. The suite runs on PHP 8.3 and 8.4.

```sh
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core \
    php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

`AFINA_PATH_TEST` defaults to a sibling `aFina/` checkout. Tests use an in-memory SQLite database built from the real
aFina and aZoho migrations. They never call Zoho.

See [CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
