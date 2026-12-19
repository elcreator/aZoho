# Connecting Zoho Books

## Connecting Zoho Books

All options are listed in the [Configuration reference](configuration.md).

A connection is one Zoho Books organization. It lives in the aFina kernel's connection store: settings in plain
JSON, the OAuth client and tokens encrypted. Everything below needs the `azoho_manage` permission (Administrator
role by default). Connections are made and managed on aFina's Connections tab. For scripts the steps are also JSON
endpoints of the aZoho manager module (`/manager/modules/{md5("aZoho")}/…`, manager session and CSRF token required).
Opening the aZoho module in the manager takes you to [the Zoho tab](manager.md) of aFina's module, or to its
Connections tab on an aFina without package tabs; with aFina's manager module turned off
(`cms.settings.aFina.manager.enabled`), it lists the connections instead.

### 1. Create the connection

`POST connections` with `key` (lower-case letters, digits, `-`, `_`), `label`, `data_centre` (`us`, `eu`, `in`,
`au`, `jp`, `ca`, `sa`, `uk`, `ae`, `cn`) and `client_type` (`server` or `self`). Add `client_id` and
`client_secret` here, or leave them out and set `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET` in the environment for
all connections. A value stored on the connection wins.

Add `environment` (`live`, the default, or `test`) for a connection that takes test orders only.

aZoho also declares the Zoho kind to the aFina kernel, so a Zoho connection can be created and edited from aFina's
connection screen, CLI and MCP tools as well: account (the connection key, in the same form as `key` above; aFina
refuses any other), label, data centre and the OAuth client. With an aFina that has its own Connect (step 2a),
the account is connected from aFina's connection card; the organization (step 3) is chosen on the same form, where this aFina offers it.
aFina's "test" button reports `pending_auth` until the account is connected, and `active` only after a successful
read from Zoho (before step 3 it adds "Choose the Zoho organization"). It lifts `needs_reauth` only for a grant
stored after it, and it leaves a paused or disabled connection alone. Every new grant, from either path, is
checked at once, so the card shows the new state without a manual test. Saving the form in aFina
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

### 2a. Server-based client through aFina's Connect (normal case)

Needs an aFina with Connect that picks the token endpoint from the redirect back (aFina's public OAuth callback,
token endpoint choice and grant check).

1. In the Zoho API Console, add a **Server-based Applications** client. Set the redirect URI to aFina's callback
   that the connection card shows (`https://your-site/afina/oauth/callback` unless aFina's `oauth.callback_url`
   says otherwise). Enable multi-DC if the console offers it.
2. Store the client id and secret on the connection (step 1). A client from the environment
   (`AZOHO_CLIENT_ID`) is aZoho's only: such a connection shows no Connect in aFina and connects as in the next
   section.
3. Press **Connect** on the connection card, sign in to Zoho and accept. aZoho's profile asks for the Books scopes,
   offline access and consent, so Zoho issues a refresh token.
4. Zoho sends the browser back with `accounts-server`, the accounts host of your Zoho login. aFina accepts it only
   when it is one of Zoho's accounts hosts (`https://`, no port or path), exchanges the code there and keeps that
   token endpoint for every refresh and the revoke. aZoho records that data centre and Zoho's `api_domain` in the
   settings, and refuses a login of another data centre once an organization is chosen (connect with a login of
   that data centre, or disconnect first), and a login that Zoho does not let use that organization; a refused
   login is revoked and the stored one keeps working. The connection is then checked and becomes active.

**Upgrade note (from aZoho 0.1.7):** add aFina's callback URL as a redirect URI of your client in the Zoho API
Console; keep the old `azoho/oauth/callback` URI for this release. A connection connected with 0.1.7 keeps working
without a reconnect: its grant moves to aFina's OAuth keys on the first token refresh or check. Until then aFina's
card offers Connect for it; press Test on the card once after upgrading instead.

### 2a (deprecated). Server-based client through aZoho

Kept for one release, and for a connection whose OAuth client comes from the environment.

1. In the Zoho API Console, add a **Server-based Applications** client. Set the redirect URI to
   `https://your-site/azoho/oauth/callback` (the site URL plus `azoho/oauth/callback`). Enable multi-DC if the
   console offers it.
2. Store the client id and secret on the connection (step 1) or in the environment.
3. `POST connections/{id}/oauth/start` (optionally with `data_centre`) answers with `authorize_url`. Open it, sign
   in to Zoho and accept. aZoho asks for offline access, so Zoho issues a refresh token.
4. Zoho sends the browser back to `azoho/oauth/callback`. aZoho checks the one-time state (bound to you, the
   connection and 10 minutes), checks that `accounts-server` is a Zoho accounts host, exchanges the code and
   stores the tokens encrypted. The browser lands on the aZoho module page with `?oauth=ok` or
   `?oauth=error&code=azoho.oauth.…`: a success goes on to aFina's Connections tab, an error is shown on the page
   with a link there. A request asking for JSON (`Accept: application/json` or `X-Requested-With`) gets the
   connections and the outcome as before.

If Zoho answers from another data centre than the one you picked, aZoho uses and records that one. The callback
is public (Zoho calls it from your browser without a manager session); the state is its authorization. With
aCloudflare installed, aZoho announces the path through `aCloudflare.CollectBypass` so the edge never caches or
challenges it. A refused state or accounts host fires the string event `azoho.WebhookRejected`
`{route, reason, ip, at}` for aAnalytics or an edge rule. A state aZoho does not know goes on to aFina's callback
where aFina has one, which finishes an aFina sign-in or names the outcome on its connection card; that fires no
`azoho.WebhookRejected`.

### 2b. Self client (intranet, staging, quick test)

Use this when your browser cannot reach the site's callback URL.

1. In the Zoho API Console, open **Self Client** and copy its client id and secret into the connection (step 1).
2. `GET oauth/scopes` gives the scope string. In the console choose **Generate Code**, paste the scopes, pick a
   duration and copy the code. It is valid for 2 minutes.
3. `POST connections/{id}/oauth/self-client` with `data_centre` (the one of your Zoho account) and `code`.
   The grant is stored the way aFina's Connect stores it, so aFina's card shows the connection as connected.

### 3. Choose the organization

With an aFina that lists choices after connect, you choose on the connection's form in aFina (the connections
screen; aZoho's module page names its address as `connections_screen`):

1. Connect the account first (step 2). The **Organization** field then lists the organizations of the Zoho login
   (name, country, currency). You always choose, also when there is only one.
2. Save the form. aFina refuses a value the login does not list, and aZoho refuses an organization another Zoho
   connection that is not disabled already uses. Once the connection has Zoho documents, the organization can be
   neither changed nor cleared (create a new connection instead); saving the form without the field counts as
   clearing it.
3. aFina stores the id and tests the connection; that check finishes the choice: aZoho claims the organization,
   stores its details and takes the snapshot of its taxes, currencies, chart of accounts (bank, cash, income,
   customer advances), invoice templates, tax exemptions (US edition only) and the standard payment modes, with
   the time it was taken. The organization's time zone sets when the daily request budget resets. If the claim is
   lost to a concurrent choice, the previous organization is put back (or the choice cleared) and the check says
   why. If Zoho cannot be reached meanwhile, the next check finishes it; until then nothing is sent to that
   organization. A snapshot that fails leaves the choice in place: the check says so and
   the next one takes it again. Clearing the field without documents releases the claim and drops the record and snapshot.
   An organization declared in config (`azoho:connections:sync`) works at once; its first check claims and records
   it the same way, and when that is refused the declared organization still stays.

An aFina without choices after connect has no such field; use the deprecated JSON steps below.

**Deprecated JSON steps** (kept for one release, same code underneath):

1. `GET connections/{id}/organizations` lists the organizations of the Zoho login (id, name, country, currency,
   time zone, edition).
2. `POST connections/{id}/organization` with `organization_id` makes the same choice, with the same refusals.

Refresh the snapshot with **Refresh reference data** on [the Zoho tab](manager.md#organization), with
`POST connections/{id}/metadata/refresh` or with `php artisan azoho:metadata [key]`
(every connection with an organization when no key is given). A part Zoho refuses is listed as unavailable; the
rest is kept.

### Tokens, reconnect and disconnect

Access tokens last an hour. aZoho renews one 2 minutes before it expires, under the kernel's connection lock, so
many workers renew it once between them. If Zoho refuses the refresh token (revoked in Zoho, or the client was
deleted), the connection moves to **needs reauth** and exports wait without using attempts. Connect again (step
2a or 2b) on the same connection: it becomes active and the waiting exports continue.

The grant lives in the connection's encrypted credentials under aFina's OAuth keys (`access_token`,
`refresh_token`, `expires_at`, `oauth_issued_at`, `grant_client`, `oauth_scope`, `oauth_claims` with `api_domain`,
and `oauth_token_url` after aFina's Connect), whichever path stored it. aZoho renews the token itself, which also
serves a client from the environment.

`POST connections/{id}/disconnect` with `confirm=1` disables the connection, revokes the refresh token at Zoho and
wipes the tokens. If Zoho cannot be reached, the connection is still disconnected locally and the failed revoke is
logged; revoke the app in Zoho's connected apps yourself. Add `forget_client=1` to wipe the client id and secret
too. Mappings and Zoho references stay, so connecting the same organization again restores the history.
