# Zoho Books API notes

What aZoho and its fake server (`src/Testing/FakeZohoBooks.php`) assume about Zoho Accounts and Zoho Books v3.
"Verified" means verified in the spec's Appendix A against Zoho's public documentation. "To verify" means the
fake makes a choice that has to be checked against a Zoho Books **trial organization** (EU DC) before it can be
relied on. Production code must not branch on a "to verify" detail, such as an error code.

No real Zoho call has been made for this file. The fixtures in `src/Testing/fixtures/books/` are synthetic and
marked `"source": "synthetic"` in their `_meta`. Recorded, redacted fixtures go to `tests/fixtures/zoho/books/`
once a trial organization exists.

## Data centres

| DC | Accounts host | API domain | Status |
|---|---|---|---|
| us | accounts.zoho.com | www.zohoapis.com | verified |
| eu | accounts.zoho.eu | www.zohoapis.eu | verified |
| in | accounts.zoho.in | www.zohoapis.in | verified |
| au | accounts.zoho.com.au | www.zohoapis.com.au | verified |
| jp | accounts.zoho.jp | www.zohoapis.jp | verified |
| ca | accounts.zohocloud.ca | www.zohoapis.ca | verified (note `zohocloud`) |
| sa | accounts.zoho.sa | www.zohoapis.sa | verified |
| uk | accounts.zoho.uk | www.zohoapis.uk | API host to verify |
| ae | accounts.zoho.ae | www.zohoapis.ae | accounts host to verify |
| cn | accounts.zoho.com.cn | www.zohoapis.com.cn | accounts host to verify |

- **Pending:** comparing this table with `https://accounts.zoho.com/oauth/serverinfo`, as §6.4 requires. This
  needs a real call, so it waits for the trial organization. The fake's `/oauth/serverinfo` answer
  (`{"result":"success","locations":{dc: url}}`) has an invented shape.
- The fake binds codes, refresh tokens and access tokens to the DC that issued them. A token used on another
  DC's API host gets 401. Whether Zoho behaves exactly this way is to verify.

## OAuth (Zoho Accounts)

| Fact | Status | Fake behaviour |
|---|---|---|
| `GET /oauth/v2/auth` with `scope, client_id, response_type=code, redirect_uri, access_type=offline, prompt=consent, state` | verified | Approves at once and redirects (302) to `redirect_uri` with `code`, `state`, `location` and `accounts-server` |
| Callback parameters `location`, `accounts-server` | verified | |
| Scopes are comma-separated | to verify | The fake also accepts spaces |
| Grant code valid 2 minutes | verified | `CODE_TTL = 120` |
| A grant code works once | to verify | A second exchange gets `invalid_code` |
| `POST /oauth/v2/token`, `grant_type=authorization_code` | verified | Self-client codes need no `redirect_uri` |
| Token response `access_token, refresh_token, api_domain, token_type, expires_in=3600` | verified | |
| Refresh returns no new refresh token | verified | |
| `POST /oauth/v2/token/revoke?token=` | verified | Revokes the refresh token and every access token minted from it |
| The revoke token accepted in the form body instead of the query string | to verify | The fake reads both. aZoho sends it in the body so no URL carries it |
| Error strings `invalid_code`, `invalid_client`, `invalid_redirect_uri`, `unsupported_grant_type` | to verify | |
| The error for a revoked or unknown refresh token: `invalid_code` or `invalid_grant` | to verify | `invalid_code` by default, `$refusedRefreshError` switches it. aZoho treats both, and `invalid_client`, as "reconnect needed" |
| Token responses list the granted scopes in `scope` | to verify | Only with `$echoScope = true`. aZoho checks the scopes when the field is there and assumes the requested ones otherwise |
| Self-client codes are exchanged without `redirect_uri` | to verify | aZoho sends none for a self-client code |
| Token errors come with HTTP 200 and an `error` field | to verify | |
| Refresh rate limit (believed 10 tokens per refresh token per 10 minutes) and its answer | to verify | 400 `{"error":"Access Denied","error_description":…}`; the limit is `$refreshLimit` |
| Revoke response body | to verify | `{"status":"success"}`, also for an unknown token |
| Revoking a refresh token revokes that grant only, not the other grants of the login | to verify | aZoho revokes a new grant it refuses on reconnect and relies on the stored grant staying valid |
| PKCE support | to verify | Not implemented. aZoho does not send `code_challenge` (`oauth.use_pkce = auto` stays off until verified) |
| `accounts-server` in the callback has no path, port or query | to verify | aZoho refuses anything but `https://{allowlisted host}` |

## Books API: common

| Fact | Status | Fake behaviour |
|---|---|---|
| Base URL `{api_domain}/books/v3` | verified | |
| Header `Authorization: Zoho-oauthtoken {token}` | verified | Any other scheme (e.g. `Bearer`) gets 401 |
| `organization_id` on every request | verified | |
| `GET /organizations` needs no `organization_id` | verified | |
| Scope format `ZohoBooks.<module>.<CREATE\|READ\|UPDATE\|DELETE\|ALL>` | verified | Also `ZohoBooks.fullaccess.all` |
| Items under the `settings` scope module | to verify | |
| Status changes (`…/status/*`) need `UPDATE`; other POSTs need `CREATE` | to verify | |
| Success envelope `{"code":0,"message":…,<resource>:…}` | to verify | |
| HTTP 201 for creates, 200 otherwise | to verify | |
| List paging `page`, `per_page` ≤ 200, `page_context.has_more_page` | verified for invoices; other lists to verify | Same paging on every list; also `sort_column` and `sort_order` (to verify) |
| Default list order `created_time` descending | to verify | |
| `last_modified_time` filter (records changed at or after it) and its format | to verify | Uses any time string `strtotime` accepts |
| JSON body; classic `JSONString` form field | to verify | Both accepted |
| 401 code 57 for a missing, wrong, expired or under-scoped token | to verify | |
| 404 code 5 "Invalid URL Passed" | to verify | |
| 404 code 1002 "… does not exist." | to verify | |
| 400 code 4 "Invalid value passed for …" | to verify | |
| 400 code 6041 for a missing or foreign `organization_id` | to verify | |
| Rate limits 100/min/org, daily by plan, concurrency 5/10, 429 codes 44/45/1070 | verified | Injected faults only, no automatic limiter |
| `Retry-After` on 429 and 5xx, in seconds or as an HTTP date | to verify | Injected with the fault (optional); the client honours both forms |
| The time zone the daily limit resets in (OQ-10) | to verify | The client assumes the organization's time zone, UTC until it is known |
| What the daily limit counts (every call, or failed calls too) | to verify | The local budget counts every request sent, health checks included |
| A request id header in Zoho answers | to verify | The client logs its own request id |

## HTTP client (`src/Http/ZohoHttpClient.php`)

The client maps only the verified error codes (44, 45, 1070, see `src/Http/ZohoErrorMap.php`). Every other answer is
classified by HTTP status: 401 is an auth failure (after one token refresh), 5xx is transient for a read and in doubt
for a write (a gateway may answer 5xx after Zoho applied it), and any other error
code, known or not, is transient until it is verified and added to the map with its kind. The codes the fake answers
with (57, 4, 5, 1002, 1001, 3062, 1015, 6041) are therefore not relied on.

The base URL is `{api_domain}/books/v3`. A stored `api_domain` must be one of the data-centre API hosts, with or
without `www.`. A pattern alone such as `zohoapis.<anything>` is not accepted.

## Books API: resources

| Resource | Status | Fake behaviour (choices to verify in brackets) |
|---|---|---|
| `GET /organizations` | verified | Lists the organizations of the token's DC |
| `GET /organizations/{id}` | verified | |
| `GET /settings/taxes` | verified | Seeded per organization |
| `GET /settings/taxes/{id}` | to verify | |
| `GET /settings/currencies[/{id}]` | to verify (endpoint) | Seeded per organization |
| `GET /chartofaccounts` under scope `ZohoBooks.accountants.READ`; `account_type` values `bank`, `cash`, `income`, `other_current_liability` | to verify | Synthetic accounts for every organization, one `expense` account to prove the filter |
| `GET /invoices/templates` with `templates[template_id, template_name, template_type, is_default]` | to verify | Two synthetic templates |
| `GET /settings/taxexemptions` exists in the US edition only | verified | Other editions get 400 code 1004 (shape to verify); aZoho records the section as unavailable on any refusal |
| An endpoint for custom payment modes | to verify | None. The snapshot lists the verified standard modes only |
| `GET /organizations/{id}` returns `organization` with `time_zone` and `version` (the edition) | verified | No `country_code` and no `country`, only `address.country` with the name; the list has both. aZoho takes the code from the list |
| Contacts create, read, update, list | to verify (Appendix A verifies only the `language_code` and `customer_sub_type` values) | [`email` is the primary contact person's email; filter by `email` (case-insensitive) and `contact_name`; duplicate display names refused with code 3062] |
| `customer_sub_type` individual/business | verified | [Default `business`] |
| Items `POST /items` with `name` ≤ 100, `rate`, `sku`, `product_type` goods/service/digital_service, `tax_id` | verified | |
| Items read, update, list | to verify | [Filter by `sku`; duplicate SKU refused] |
| Invoices CRUD, `status/sent`, `status/void`, `status/draft` | verified | New invoices are `draft`. [`status/draft` only from `void`; void is refused once payments or credits are applied (code 1015); paid and void invoices cannot be edited] |
| `ignore_auto_number_generation` | verified | [The caller's `invoice_number` is used only with the flag, otherwise the auto number `INV-000001`; a duplicate is refused with code 1001, also an auto number a manual invoice already took, and the series then does not advance] |
| Invoice body fields of Appendix A | verified | Stored as sent; totals are recomputed |
| Ad-hoc lines without `item_id` | verified | Accepted with a `name` |
| Totals: line `item_total = rate × quantity`, tax per line, inclusive tax extracted from gross | to verify (rounding) | Rounded to 2 decimals per line |
| Tax on `shipping_charge` | to verify | Not taxed |
| Invoice list filters `status`, `reference_number`, `customer_id` | verified | |
| Invoice list filter `invoice_number`; `status=unpaid` matching sent, partially paid, overdue and viewed | to verify | |
| Customer payments `POST /customerpayments` with `invoices[invoice_id, amount_applied]` | verified | |
| Customer payment read and list, with the filters `customer_id` and `reference_number` | verified | Both filters together narrow the list. Zoho's rows have `description` too |
| Payment refused for draft and void invoices; excess as `unused_amount` | to verify | [Filters `customer_id` and `reference_number`; several rows for one invoice together may not exceed its balance, for payments and credits alike] |
| Custom payment modes | to verify | Any non-empty string |
| `DELETE /customerpayments/{id}` | to verify | Restores the invoice balances |
| Credit notes CRUD, `status/open`, `status/draft`, `status/void` | verified | |
| New credit notes are `open`; at balance 0 they become `closed`; `GET /creditnotes/{id}/refunds` | to verify | |
| Apply `POST /creditnotes/{id}/invoices` | verified (endpoint); body and answer to verify | Body `{"invoices":[{invoice_id, amount_applied}]}`; answer `apply_to_invoices.invoices` |
| Refund `POST /creditnotes/{id}/refunds` | verified (endpoint); body fields to verify | `date, amount, refund_mode, reference_number, from_account_id, description` |
| Invoice statuses `overdue`, `viewed` | verified | Never produced by the fake |
| Retainer invoices, webhooks, `customerpayments/{id}/refunds` | — | Not in the Gate A fake |

## Payments (`src/Payments`)

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `reference_number` of a customer payment takes 50 characters | to verify | Uses aFina's payment id for a longer one |
| The list filters `reference_number` and `customer_id`; rows have `date`, `amount`, `customer_id` | verified | Compares all of them itself |
| `GET /invoices/{id}` has `currency_code`, `customer_id`, `balance` | verified | Reads them before every payment. An answer without `invoice_id` or `customer_id` holds the payment |
| The list of customer payments has `description` | to verify | After a lost answer it reads the payments with the reference one by one where the list does not tell, at most 10. If that does not settle it, the payment waits for a person, and is not sent again |
| `GET /customerpayments/{id}` lists `invoices` with `invoice_id` and `amount_applied` | to verify | Compares them with what was sent after a lost answer. Without them the payment waits for a person, and is not sent again |
| A payment for a customer is refused when an invoice belongs to another one | to verify | Reads the invoices again after a refusal and reports the changed customer |

### Payments entered in Zoho

Where an answer does not fit this, nothing is recorded: a person is asked, or the next check tries again.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `GET /invoices/{id}/payments` lists `payment_id`, `invoice_payment_id`, `date`, `amount`, `description` | verified (docs); whether it is complete without a `page_context` to verify | Takes the ids only. With `has_more_page` or a row without an id it records nothing |
| `GET /customerpayments/{id}` has `amount`, `amount_refunded`, `currency_code`, `customer_id`, `date`, `payment_mode`, `status`, `description` and `invoices[].amount_applied` | verified (docs) | Takes every amount from here. A missing or inexact one is unknown, never 0 |
| `amount_applied` is in the currency of the payment, and `tax_amount_withheld` comes on top of it | to verify | Records only a payment in the currency of the invoice and the order, and asks when tax was withheld |
| `status` is `success` for a payment that counts | to verify (docs have `success` and `failure`) | Asks about any other |
| `payment_made` of an invoice is the sum of its payments, without credits | to verify | Asks when the payments are more than that or it is missing |
| `created_time` of a payment | not documented for the answer | Compares it with the day of the update; without it the `date` decides |
| The `description` keeps the mark aZoho put at its end | to verify | Knows its payments by their ids; the mark only holds back one it does not know |
| Entering, changing or deleting a payment, or applying it to other invoices, moves `last_modified_time` of the invoice | to verify | What it misses is read at the next change of the invoice |
| `GET /invoices/{id}/payments` answers 404 for a deleted invoice only | to verify | Takes it so only when `GET /invoices/{id}` answers 404, too |
| `invoice_payment_id` stays the same when the payment is edited | not documented | With aFina's ledger, the invoice id is the allocation of a payment, not this id |
| A payment that is no longer listed for an invoice answers 404 when it was deleted, and lists other invoices only when it was taken off this one | to verify | Reports it to aFina's ledger as reversed or deallocated; a payment that still names the invoice is left alone until the list shows it again |

## Refunds (`src/Refunds`)

Nothing here was sent to a real organization; only the fake confirms it. That is why `refund.export` is `off` by default.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `POST /creditnotes` takes `customer_id, currency_id, date, reference_number, exchange_rate, notes, line_items, is_inclusive_tax, discount_type, is_discount_before_tax, vat_treatment, tax_treatment, place_of_supply, tax_exemption_id` | to verify | Sends them as the invoice has them; compares total, currency and customer of the result before it settles |
| `GET /invoices/{id}` returns `line_items` with `item_order, name, quantity, rate, discount, tax_id, tax_percentage, account_id`, and `is_inclusive_tax` | to verify | Copies a fixed list of fields, never `line_item_id` |
| `reference_number` of a credit note takes 50 characters | to verify | Sends 47 or 43 |
| `GET /creditnotes?reference_number=…` filters by the reference, soon after the create | to verify | Compares the reference itself; more than one page or no list is no answer |
| A new credit note is `open` and its `balance` is its `total`; Zoho applies it to no invoice by itself | to verify | Parks a draft and one that was used before aZoho applied it |
| The `invoice_id` of a create links or applies the credit note | to verify | Never sends it; the invoice is named in `notes` |
| The answer of `POST /creditnotes/{id}/invoices` | to verify | Not read; the balances of both documents tell what happened |
| `POST /creditnotes/{id}/refunds` takes `date, refund_mode, amount, reference_number, from_account_id, exchange_rate` and answers `creditnote_refund.creditnote_refund_id`; the list is `creditnote_refunds` | to verify | Without an id in the answer it looks in the list, and parks when that does not tell |
| `credits_applied` of an invoice holds the credit notes applied to it | to verify | Counts what aZoho did not apply itself against the invoice; parks when it is missing or less than what aZoho applied |
| `total` less `balance` of a credit note is what was applied and refunded from it | to verify | Parks the next refund of the invoice when that is less than aZoho recorded |
| A credit note refunded in part stays `open`, and its balance can be applied to the invoice it corrects | to verify | Refunds first; parks when Zoho refuses the application, without a second refund |
| `payment_made` of an invoice is what customer payments put on it; a refund of a credit note does not lower it | to verify | Gives back no more than that less its own earlier refunds; parks when it is missing |
| `GET /creditnotes/{id}` returns `line_items` with `item_id, name, quantity, rate, discount, tax_id` as they were sent | to verify | Takes them off the invoice lines for the rest of a cancelled order; parks or makes one line when they do not match |
| `#/creditnotes/{id}` in the web app | to verify | Link in aFina |

### Credit notes made in Zoho

Read for the accountant's credit notes (`refund.export` = `accountant`); nothing is written.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `GET /creditnotes?last_modified_time=…` lists the credit notes changed since then, with `customer_id`, `reference_number`, `status`, `total`, `balance`, `last_modified_time` | to verify | Keeps only those of known customers or with a reference `REFUND-…`; a filter Zoho ignores costs requests, not correctness |
| `GET /creditnotes?sort_column=created_time&sort_order=A` lists all credit notes, the oldest first, with `created_time` | to verify | `azoho:creditnotes:scan`; in another order it still sees every page, but a credit note made during the scan may shift them, so some are looked at twice |
| `GET /creditnotes?customer_id=…&page=…` lists only that customer's credit notes, with `creditnote_id`, `reference_number`, `status`, `total` and `currency_code` | to verify | Before it makes a credit note itself, holds the refund for a person when one made by hand has its amount or its reference; filters again by customer, and holds it when the list has more than three pages |
| `GET /creditnotes/{id}` has `invoices_credited[].invoice_id` and `amount_applied`, and `invoice_id` of the invoice it was made from | to verify | Without them the credit note fits a refund by its reference, or by customer and amount when only one refund fits |
| `GET /creditnotes/{id}/refunds` lists `amount`, `date`, `refund_mode` and `from_account_id` | to verify | A missing mode or account is not compared, never taken as equal |
| `taxes[]` of a credit note and an invoice have `tax_id` or `tax_name` and `tax_amount`, and `line_items[].tax_percentage` tells the rate | to verify | A rate it cannot tell is keyed by the tax name |
| An invoice's `line_items[].item_total` includes the tax when `is_inclusive_tax` is true, and its line totals and `taxes[].tax_amount` add up to `total` | to verify | An accountant's task reserves its credit note from them only when they add up exactly; otherwise it reserves nothing |
| A change of a credit note, its refunds or applications moves its `last_modified_time` | to verify | What it misses is compared at the next change |

## Invoices (`src/Invoices`)

Checked with one real draft (EU, global edition, December 2026): three lines with inclusive 23 % VAT, shipping as a line
without an item, the total and the tax to the cent, the automatic number, the reference, and a repeated export that
created nothing. Marking an invoice as sent and closing it with a full payment are checked too, also when the answer to
the payment was lost. Updating and emailing an invoice, and the points below, are still to check.

- Whether `discount` on a line is an amount with `discount_type=item_level` and `is_discount_before_tax=true`, and how
  Zoho rounds it. Until then the total check after the create keeps a wrong invoice a draft.
- `shipping_charge_tax_id`, sent with `shipping.mode=shipping_charge`: whether the field exists in every edition. An
  untaxed charge shows as a difference of the totals, so the invoice stays a draft.
- `adjustment` and `adjustment_description` with inclusive taxes, and `item_order` starting at 1.
- The code of a duplicate `invoice_number` (the fake: 1001). aZoho does not read it: after a 400, 409 or 422 it asks
  for an invoice with the number.
- Custom fields by `api_name` in the create body, and `custom_fields` with `api_name` in `GET /invoices/{id}`.
- Whether `PUT /invoices/{id}` without `invoice_number` keeps the number of a draft.
- How soon a new invoice appears in `GET /invoices?reference_number=…`. aZoho looks only after a lost answer, not
  before the retry pause of the delivery.
- Web app addresses `https://books.zoho.{dc}/app/{organization}#/invoices/{id}` and `#/contacts/{id}`: from use, not from
  Zoho's documentation. Verified in the EU data centre (a real organization, December 2026); the other
  data centres are to verify (Canada: `books.zohocloud.ca`).

### E-mails and the PDF

Read in [Zoho's documentation of invoices](https://www.zoho.com/books/api/v3/invoices/) on 2026-12-29. Nothing here was sent to a real organization.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `POST /invoices/{id}/email` takes `to_mail_ids` (required) and answers `Your invoice has been sent.` | verified (docs) | Names the address of the order only, and leaves subject and text to Zoho |
| It takes an invoice that is sent, overdue or paid already | to verify (not documented) | Sends it; a refusal is shown with Zoho's code and not repeated |
| It finalizes a draft | to verify (not documented; the fake does) | Never sends it for a draft |
| Zoho adds no other recipient, such as other contact persons, and attaches the PDF by itself | to verify (`cc_mail_ids` and `send_attachment` are optional) | Sends neither |
| Which code a refused address gets | to verify | Shows the code; Zoho's message is neither stored nor logged, as it may hold the address |
| `is_emailed` of an invoice: "Boolean check to see if the mail has been sent" | verified (docs); whether marking as sent sets it too: to verify | Before the first e-mail, `true` stops it, whoever sends, but only for an invoice that aZoho neither marked as sent nor had e-mailed, also when it is not known whether that arrived. It names no request and no recipient, so it proves nothing after a lost answer |
| `GET /invoices/{id}/comments` shows an e-mail | to verify (the documentation has no example of one) | Not read |
| `GET /invoices/{id}?accept=pdf` answers with the PDF | verified (docs: "formats such as json/ pdf/ html"); its headers and errors to verify | Takes what begins with `%PDF-`, at most 10 MB; anything else is tried again |

### Cancellations

Zoho's documentation confirms `POST /invoices/{id}/status/void`. The rest is confirmed by the fake only.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| Zoho voids a draft | to verify | Reads the invoice after the void and parks when it is not `void` |
| Zoho refuses to void an invoice with payments or credits, and one in a locked period | to verify (codes too) | Never sends the void when the invoice read just before shows any; parks every refusal |
| `GET /invoices/{id}` has `payment_made`, `credits_applied`, `write_off_amount` | to verify | Treats a `balance` that is missing or not the `total` as money, whatever these fields say |
| The invoice statuses are `draft`, `sent`, `viewed`, `overdue`, `unpaid`, `partially_paid`, `paid`, `void` | to verify | Parks any other |
| A void whose answer was lost is applied within 10 minutes or not at all | to verify | Sends no credit note for the invoice in that time, then reads it again |
| A create or a send (`status/sent`, `email`) whose answer was lost is applied within 10 minutes or not at all | to verify | Creates no second invoice in that time, and retries the cancellation of the order unless Zoho shows the invoice, or shows it as sent |
| An invoice fully paid and refunded by a credit note stays `paid` | to verify | Reads the credit notes themselves to see that they cover it |
| A void invoice can become a draft again (`status/draft`) | verified (endpoint) | Never sends it; the docs tell the accountant to do it |

### Status check (`src/Sync`)

Only the fake confirms this.

| Assumption | State | What aZoho does |
| --- | --- | --- |
| `GET /invoices?last_modified_time=…` lists the invoices changed at or after that time, given as `2026-12-10T10:00:00+0000` | to verify | Stops after one page and says so when a row is more than a day older |
| The rows have `invoice_id, invoice_number, status, total, balance, last_modified_time` | to verify | A missing field leaves what is stored |
| A payment, credit, void or edit moves `last_modified_time` of its invoice; whether `overdue` does | to verify | An open invoice it misses is read by id after `reconcile.stale_days` |
| The order of the list | not relied on | The start of the window stays until its last page is read |
| `GET /invoices/{id}` tells the content in `currency_code, customer_id, customer_name, vat_reg_no, total, sub_total, tax_total, discount, shipping_charge, shipping_charge_tax_id, adjustment, is_inclusive_tax, vat_treatment, tax_treatment, place_of_supply, tax_exemption_id, taxes[].tax_amount, billing_address` and, for each of `line_items`, `item_id, name, description, quantity, rate, discount, tax_id, tax_percentage, tax_exemption_id, tax_treatment_code, item_total` | to verify | An accepted difference holds while these stay the same. A field Zoho names otherwise is not watched |
| A payment, a credit or sending changes none of them | to verify | Else the difference is asked about again, never accepted by mistake |
| An edit of the lines moves `last_modified_time`; whether a renamed contact does | to verify | Compares the content only after the time moved |
| A deleted invoice is in no list, and `GET /invoices/{id}` answers 404 | to verify | Reads by id only after a list was answered in the same run |

## Comparing the content (`src/Differences`)

To verify on a real organization:

- The answers to `POST /invoices` and `PUT /invoices/{id}` hold the whole invoice with its `line_items`, as `GET /invoices/{id}` does. The content both sides agreed on is taken from them. If one
  leaves out the lines, nothing is agreed on and the next reading asks when it differs from the order.
- Read fields: `customer_id`, `currency_code`, `reference_number`, `date`, `due_date`, `exchange_rate`, `is_inclusive_tax`, `vat_treatment`, `tax_treatment`, `place_of_supply`, `tax_exemption_id`,
  `vat_reg_no`, `discount`, `shipping_charge`, `shipping_charge_tax_id`, `adjustment`, `total`, `status`, `invoice_number` and `balance`; of a line `item_id`, `name`, `description`, `quantity`, `rate`,
  `discount`, `tax_id`, `tax_exemption_id`, `tax_percentage`, `tax_treatment_code` and `account_id`. Which edition gives which is unknown; a missing optional one is never a difference.
- Zoho changes `last_modified_time` with every edit of the content. One it does not change is found only before the next write.
- Zoho takes the name and price of a line as they were sent, also when the item has others. What it writes in another way right at the create is agreed on as it is, as long as the customer, date, amounts and taxes are the sent ones.
- `GET /invoices/{id}` answers 404 for a deleted invoice. It counts as deleted only after the list of invoices answered too.

## Connecting (`src/OAuth`, `src/Organization`)

- Callback rules (§7.2): one-time hashed state (10 minutes, bound to manager, connection and data centre), the
  `accounts-server` host checked against `DataCentre::allowedAccountsHosts()`, the token URL always built from the
  enum, the `api_domain` of the answer checked like the client's. The data centre named by `accounts-server` is
  recorded on the connection.
- Refresh: single flight under the kernel connection lock with a 120 s margin. Zoho's refresh limit (believed 10
  tokens per refresh token per 10 minutes) and its answer are to verify; aZoho treats that answer as transient.
- Listing organizations uses no organization id and no slot of the per-organization budget (it happens once, while
  connecting). Whether Zoho counts it against an organization's daily limit is to verify.
- Snapshot sections (§8.3): organization and taxes must load. Currencies, chart of accounts, templates and tax
  exemptions are kept as unavailable when Zoho refuses them. Exports never decide from the snapshot.
- Not in Z03: "add another organization from the same Zoho login" (copying a grant into a new connection, §6.6),
  the `azoho.metadata` background task and its daily schedule, and the manager screens.

## Contacts, items and routing (`src/Contacts`, `src/Items`, `src/Routing`)

Choices made without a trial organization. Each is the conservative option; all are to verify.

- `GET /contacts?email=…&contact_type=customer` filters by the primary contact person's email, case-insensitive.
  aZoho filters the answer again (active, customer, same email, same `currency_id`), so a broader answer is safe.
- `GET /items?sku=…` filters by exact SKU. aZoho filters the answer again; several matches stop the export.
- A duplicate contact display name is refused with code 3062. aZoho retries once with the customer tag in the name.
  Unknown codes stay transient, so a wrong guess only delays the export.
- `contact_name` is capped at 200 characters, item `name` at 100 (verified).
- `billing_address.country` takes the ISO-2 code: the API accepts it and shows the code where its own screens have the name.
- The VAT number is sent as `vat_reg_no` (EU editions); the field name per edition is to verify. Other tax fields
  pass only through `contacts.tax_field_allowlist`.
- With `contacts.per_currency`, every contact name gets the currency suffix, even the first one, so names never
  change when a second currency appears.
- Adopted contacts (found by email, not created by aZoho) never get an address update.
- A guest order without an email stops; aZoho never creates a contact without an identity.
- Dedupe is by email only, as §11.2 says; a VAT number is not a lookup key. Lookup by
  `contacts.custom_field_evo_key` (§11.3 "used for dedupe if configured") is not implemented: the custom-field
  filter of `GET /contacts` is to verify. The field is written on create.
- Ad-hoc lines with no `azoho.account` `adhoc` item go without `item_id` (see the invoice notes above).
- A line with a negative `rate` (gift cards, `cost_mismatch.policy` = `adjustment_line`), an invoice whose total becomes 0 by one, and a
  liability account as `account_id` of a customer payment are to verify. The fake accepts all of them.
- Whether Zoho copies the contact's address into an invoice at creation, or reads it live, decides whether the
  address refresh before an invoice is needed. aZoho refreshes it (conservative).
- Item and contact creates use the kernel operation runner with query recovery: after a lost answer aZoho
  searches by SKU, or by exact name and currency, before sending again.

## Taxes (`src/Tax`)

aZoho decides nothing about tax from the Zoho answers. Check these on a real organization, per edition, before
approving mappings:

- **Taxes and groups.** Find out whether `/settings/taxes` lists tax groups next to taxes, and with what
  `tax_percentage`. `verify` mode and the 0 % reason rule read `tax_percentage` from the snapshot. A group missing
  from the list would stop `verify` and skip the unknown-id check.
- **Line fields.** Find out which editions accept `tax_exemption_id` and `tax_treatment_code` on invoice lines. Tax
  exemptions are verified for the US edition only.
- **Document fields.** Check the values of `vat_treatment`, `tax_treatment` and `place_of_supply` in the EU and UK
  editions. aZoho sends what the mapping holds; the reverse-charge value is to verify.
- **Contact fields.** Check the field names `vat_reg_no` and `country_code` and whether the API takes the ISO-2
  country.
- **EU VAT.**
  - Check reverse charge for a validated EU business: a 0 % tax with an exemption reason, plus the document VAT
    treatment.
  - Check OSS destination taxes: a Zoho tax with another `country_code`, used when the tax country is the delivery
    country.
  - Check that Zoho prints `exemption_reason` and `notes_append` on the PDF.
- **Inclusive prices.** Check the rounding of tax extracted from gross line amounts (`is_inclusive_tax`) against
  the shop's stored tax amounts.
- **Shipping.** Find out whether `shipping_charge` can carry a tax. aZoho resolves a `shipping` line decision;
  sending it as a line or as a charge is the invoice step's choice.

## Fake server

- **In-process:** `FakeZohoBooks::seeded()->install($factory)` answers Zoho hosts on a Laravel HTTP client
  factory. Use it with `preventStrayRequests()`.
- **HTTP:** `php -S 127.0.0.1:8099 src/Testing/fake-zoho-router.php`. The environment variables are
  `AZOHO_FAKE_STATE` (state file), `AZOHO_FAKE_DC` (default `eu`) and `AZOHO_FAKE_PUBLIC_URL` (returned as
  `api_domain` and `accounts-server`). The `/__fake/` endpoints control the fake: `health`, `journal` (GET and
  DELETE), `reset`, `faults` (POST and DELETE), `clock`, `expire-tokens`, `self-client-code` and
  `records/{collection}`. They have no authentication, so use them on local and demo networks only.
- **Journal:** every request with its method, host, path, query, decoded body, headers, status, fake-clock time,
  fault and DC. `writes()` lists the Books writes Zoho applied, including those whose answer was lost. Secrets are
  masked: the Authorization header shows `FakeZohoBooks::fingerprint($token)`, and `client_secret`,
  `refresh_token`, `access_token`, `token`, `code_verifier`, `webhook_secret` (plus `code` and `state` on the accounts host)
  show `********`, as does any value shaped like a Zoho token.
- **Faults:** `rateLimited(retryAfter, code)`, `serverError(status, retryAfter)`, `timeout()` (nothing applied),
  `timeoutAfterWrite()` (applied, answer lost) and `invalidJson(status)` (a body that is not JSON; applied first
  only with a 2xx status). Each fault matches a method and a path glob and applies a given number of times.
- **Seed:** the OAuth client `FakeZohoBooks::CLIENT_ID` / `CLIENT_SECRET` (invented) and two EU organizations:
  `20000000001` (SK, EUR) and `20000000002` (CZ, CZK).
  `addOrganization($org, $dc)` adds one in any data centre (a token sees only its own DC's organizations).
- **Books switches:** `$listDescriptions` (false leaves `description` out of the list of customer payments), `$markingSetsEmailed`
  (true: `status/sent` sets `is_emailed` too).
- **OAuth switches:** `revokeRefreshTokens()` (the user revoked the app), `$refusedRefreshError` (`invalid_code` or
  `invalid_grant`), `$refreshLimit` (0 refuses every refresh with the rate answer), `$echoScope`. Faults also
  apply to the accounts host, e.g. `inject(Fault::serverError(), 'POST', '/oauth/v2/token/revoke')` for a failing
  revoke.
