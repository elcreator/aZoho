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
