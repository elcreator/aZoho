# aZoho

Zoho Books accounting for Evolution CMS shops, built on the aFina integration
kernel: invoices, customer payments and credit notes exported from your orders, with Zoho status read back.

> **Status: early development.** This is the package skeleton: configuration, database tables, permissions and a
> fake Zoho Books server for tests. Connecting to Zoho and exporting documents follow in later steps. Nothing here
> is ready for production use yet.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.9+
- the aFina kernel (`elcreator/afina`)

Optional, never required: sCommerce (the order source, through the aFina sCommerce adapter, needs PHP 8.4), sTask
(task UI only) and eMCP (read-only tools for AI agents).

## Installation

aZoho is a Composer package that you install into an Evolution CMS core next to aFina. Its service provider
registers itself through Laravel package discovery. Public defaults live in `config/aZoho.php` and are merged under
`cms.settings.aZoho`. Override them in `core/custom/config/cms/settings/aZoho.php`.

Secrets never go into configuration files. OAuth client credentials come from the manager UI, the encrypted
connection store or the environment variables `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`.

The migrations add three tables of their own (`azoho_documents`, `azoho_oauth_states` and `azoho_rate_windows`), all
derivable or short-lived. They also add the manager permissions `azoho_view` and `azoho_manage`, granted to the
Administrator role.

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

> **Interim storage of the throttle.** The kernel does not yet offer an API for a connection's
> `throttled_until` (aFina card K33). Until it does, aZoho keeps the throttle in its own `azoho_rate_windows`
> table, so the kernel's connection screen does not show it yet. This will move to the kernel without a
> configuration change.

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
