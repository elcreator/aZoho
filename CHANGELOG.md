# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Fixed

- Back from Zoho's consent screen, the manager answered "Request blocked: the browser did not confirm it came from
  this site" instead of the aZoho page with the outcome: the redirect kept Zoho's Referer, and a `Referrer-Policy`
  header on it loses to one the web server adds. A callback reached from another site now answers with a page that
  carries no referrer and navigates on to the same URL.

### Changed

- aFina's connection screen, CLI and MCP tools refuse a Zoho account key out of form (1 to 64 lower-case letters,
  digits, `-` or `_`, starting with a letter or digit) before saving, and the form says so: aZoho declares the form as
  the schema's account pattern. It needs an aFina with account patterns; with an older one the connection is saved
  and its check reports the key as an error, as before.

- The manager menu icon is the Tabler `file-invoice` when the installed blade-tabler-icons has it (then `receipt`,
  then Font Awesome): Evolution 3.6 no longer loads Font Awesome, so the old icon showed blank there.
- `enabled` reads `AZOHO_ENABLED`; when off, the package registers nothing in the core (also the Zoho connection kind and console commands).
- README shortened; the manuals moved to `docs/` pages.
- New `docs/configuration.md`: every option of the package, where it is set and its default.

### Added

- Package skeleton: service provider, `config/aZoho.php` merged under `cms.settings.aZoho`, English messages.
- Migrations for the aZoho tables (`azoho_documents`, `azoho_oauth_states`, `azoho_rate_windows`) and the
  `azoho_view` / `azoho_manage` manager permissions.
- `FakeZohoBooks`: an in-process and HTTP fake of Zoho Books and Zoho Accounts with a call journal and fault
  injection, for tests and the demo.
- `ZohoHttpClient`: every Zoho data centre, `organization_id` and token handling with one refresh on 401, a rate
  limiter shared across processes (per minute and per day per organization), a daily throttle, typed errors
  (`RateLimitException`, `ZohoAuthException`, `TransientException`, `InDoubtException`, `ValidationException`,
  `PolicyException`, `ConfigurationException`), their mapping to kernel delivery outcomes, and redaction of
  tokens and OAuth secrets in logs, errors and the fake journal.
- Connecting Zoho Books: connections in the aFina connection store (created in the UI or mirrored from config with
  `azoho:connections:sync`), OAuth for server-based and self clients in every data centre with a one-time state,
  an accounts-host allowlist and a public callback announced to aCloudflare (`azoho.WebhookRejected` on refusals),
  access-token renewal once per connection under the kernel lock, `needs_reauth` when Zoho refuses the grant, and
  disconnect with revoke. A reconnect keeps the organization only if the new login reaches it; otherwise it is
  cleared, or the grant is refused when the connection has Zoho documents.
- Organization choice and a metadata snapshot (taxes, currencies, accounts, templates, tax exemptions, payment
  modes) with `azoho:metadata` to refresh it; the organization's time zone drives the daily budget.
- Manager JSON endpoints for these steps, each checked against `azoho_manage` from the stored role.
- Routing of orders to connections (`azoho.route`, recorded connection, single active connection), with a free
  wait while no connection or several take an order.
- Zoho contacts per customer, guest (hashed email) and currency, with B2B/B2C, VAT number, billing address and
  country mapping, email dedupe and an address refresh; Zoho items by SKU in `match_or_create`, `match_only` and
  `adhoc` modes. Both kept as aFina external references and created through the kernel operation runner.
- Mapping domains over the aFina mapping store, `azoho:mappings:export` and `azoho:mappings:import` (validation,
  dry run, strict mode, no secrets) and a declared `mappings_file` imported by `azoho:connections:sync`.
- The Zoho connection kind for aFina's connection screen, CLI and MCP (`ZohoConnectionSource`).
- Tax decisions (§13):
  - the port `TaxResolverInterface` with its contexts and decisions;
  - the default `MappedTaxResolver`: the seven-level `azoho.tax` lookup, document rows, `tax.country_strategy`,
    `tax.line_data_mode` (`prefer`, `verify` or `ignore`) over the shop's line tax data, and placeholders;
  - the customer kind classifier (`tax.b2b_detection`: `never`, `vat_present` or `vat_validated`);
  - consistency checks on every decision;
  - `OrderTaxes`, the tax step the invoice export uses.

  Errors: `azoho.tax.unmapped`, `azoho.tax.incomplete_decision`, `azoho.tax.unknown_tax_id` and
  `azoho.tax.rate_mismatch`. A project can bind its own resolver.
- The mappings import checks the keys of `azoho.tax` (country, customer kind, line kind) and of `azoho.tax_rate`
  (`{country}|{rate with 2 decimals}`). It warns about `azoho.tax` keys that no lookup reaches, such as
  `SK|*|*|shipping`.

### Changed

- New `docs/configuration.md`: every option of the package, where it is set and its default.

- The daily throttle is kept on the kernel connection (`throttled_until`, aFina K33) instead of `azoho_rate_windows`.
- `azoho_oauth_states.connection_id` holds the kernel connection uuid.
- Connections have the environment `live` or `test` instead of an empty one; existing connections must be
  recreated (nothing was released with the empty environment).
- `azoho:connections:sync` creates connections through the kernel `ConnectionManager` as ordinary UI-managed
  connections (marked `config_declared`) instead of `managed_by=config` rows, so aFina's config sync never disables
  them and aFina's screen can edit them.
- `azoho_organization_claims` keeps one connection per data centre and organization, so two concurrent choices of
  the same organization cannot both succeed.
