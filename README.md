# aZoho

Zoho Books accounting for Evolution CMS shops, built on the aFina integration
kernel: invoices, customer payments and credit notes exported from your orders, with Zoho status read back.

> **Status: early development.** Connecting a Zoho Books organization works (OAuth, organization choice,
> metadata snapshot). Exporting documents follows in later steps. Nothing here is ready for production use yet.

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

Connections can also be declared in `core/custom/config/cms/settings/aZoho.php` under `connections` (key, label,
data centre, optional organization id, per-connection settings, never secrets) and created with
`php artisan azoho:connections:sync`. The command never deletes a connection and never overwrites a setting
changed in the UI, unless you pass `--force`.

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
