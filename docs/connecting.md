# Connecting Zoho Books

## Connecting Zoho Books

All options are listed in the [Configuration reference](configuration.md).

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
connection screen, CLI and MCP tools as well: account (the connection key, in the same form as `key` above; aFina
refuses any other), label, data centre and the OAuth client. Connecting the account (step 2)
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
