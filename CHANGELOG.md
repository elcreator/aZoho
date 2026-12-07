# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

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

### Changed

- The daily throttle is kept on the kernel connection (`throttled_until`, aFina K33) instead of `azoho_rate_windows`.
- `azoho_oauth_states.connection_id` holds the kernel connection uuid.
- `azoho_organization_claims` keeps one connection per data centre and organization, so two concurrent choices of
  the same organization cannot both succeed.
