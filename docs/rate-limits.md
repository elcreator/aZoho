# Zoho API limits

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

All options are listed in the [Configuration reference](configuration.md).
