# Configuration reference

## Configuration reference

This page lists every option of aZoho in one place, where you set it, and its default. Each topic has its own page
with the detail; the "Details" column links to it. Options of the aFina kernel (queue, retries, connection store,
encryption) are in [aFina's configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).
They are not repeated here.

aZoho has no setting in the EVO system settings table and no snippet or plugin parameters. Options live in four places:

| Where | What |
| --- | --- |
| **Package config** | `config/aZoho.php`, overridden from `core/custom/config/cms/settings/aZoho.php`. |
| **Connection override** | The `azoho` object in one connection's settings. |
| **Environment** | Environment variables of the PHP process. |
| **Manager module** | The aZoho module of the manager: connection fields and the permissions. |

### Precedence and reloading

- For an option that a connection may override: connection `azoho` override, then the package config, then the code
  default. A connection override may be a dotted key (`"rate.per_day": 5000`) or a nested object.
- Your `core/custom/config/cms/settings/aZoho.php` is merged over `config/aZoho.php` key by key at every depth.
  Overriding `rate.per_minute` keeps the default `rate.per_day`. Do not edit `config/aZoho.php` itself.
- Client credentials: a value stored on the connection wins over the environment variables.
- Config files and environment variables are read when PHP starts. Restart queue workers and any other long-running
  PHP process after you change them. If your site caches its configuration, clear that cache too.
- A connection override is read from the connection store on each use. It needs no restart.
- Options marked "not read yet" are declared for features that are not built. Changing them has no effect today.

## Package config

Set these in `core/custom/config/cms/settings/aZoho.php` as a nested array, for example
`['rate' => ['per_day' => 5000]]`. "Override" says whether a connection may set the same key in its `azoho` object.

### General

| Key | Type, default | Override | Meaning |
| --- | --- | --- | --- |
| `enabled` | bool, `true` (`AZOHO_ENABLED`) | no | `false` registers nothing in the core: no routes, manager module, OAuth callback, Zoho connection kind or console commands. Migrations, config and lang stay. |
| `services` | list, `['books']` | no | Zoho services of a new connection. Not read yet: new connections get `books`. |
| `connections` | list, `[]` | no | Connections declared in config; see [Declared connections](#declared-connections). |
| `client.id_env` | string, `AZOHO_CLIENT_ID` | no | Name of the environment variable that holds the shared OAuth client id. |
| `client.secret_env` | string, `AZOHO_CLIENT_SECRET` | no | Name of the environment variable that holds the shared OAuth client secret. |
| `oauth.state_ttl_seconds` | int, `600` | no | How long an OAuth state stays valid. |
| `oauth.use_pkce` | string, `auto` | no | `auto`, `on` or `off`. Not read yet. |

Details: [Connecting Zoho Books](connecting.md).

### HTTP, limits and logs

| Key | Type, default | Override | Meaning |
| --- | --- | --- | --- |
| `http.timeout` | seconds, `30` | yes | Request timeout. The OAuth token calls use the package value only. |
| `http.connect_timeout` | seconds, `10` | yes | Connection timeout. |
| `rate.per_minute` | int, `80` | yes | Own request budget per Zoho organization and minute. |
| `rate.per_day` | int, `1800` | yes | Own request budget per organization and day. Set it to your Zoho plan. |
| `log.reads` | bool, `false` | yes | Log successful read requests. |
| `log.payloads` | bool, `false` | no | Not read yet. |
| `log.payload_ttl_days` | int, `7` | no | Not read yet. |

Details: [Zoho API limits](rate-limits.md).

### Contacts, country and items

| Key | Type, default | Override | Meaning |
| --- | --- | --- | --- |
| `contacts.dedupe_by_email` | bool, `true` | yes | Find an existing Zoho contact by email. |
| `contacts.on_ambiguous` | string, `park` | yes | Several matches: `park`, `create_new` or `oldest`. |
| `contacts.per_currency` | bool, `true` | yes | One contact per customer and currency. |
| `contacts.currency_suffix` | bool, `true` | yes | Add the currency to the contact name. |
| `contacts.custom_field_evo_key` | string or null, `null` | yes | Zoho custom field API name that receives the EVO customer key. |
| `contacts.tax_field_allowlist` | list | yes | Tax fields aZoho may write on a contact. |
| `contacts.refresh_address_before_invoice` | bool, `true` | yes | Update the contact address before an invoice. |
| `contacts.company_path` | string, `user_info.company` | no | Not read yet. |
| `contacts.shipping_address_path` | string or null, `null` | no | Not read yet. |
| `contacts.create_on_customer_event` | bool, `false` | no | Not read yet. |
| `contacts.update_on_customer_event` | bool, `true` | no | Not read yet. |
| `contacts.update_tax_fields` | bool, `false` | no | Not read yet. |
| `country.fallback_strategy` | string, `fail` | yes | Unknown country: `fail`, `domain` or `lang`. |
| `items.mode` | string, `match_or_create` | yes | `match_or_create`, `match_only` or `adhoc`. |
| `items.missing_sku` | string, `adhoc` | yes | What to do with a line without a SKU. |
| `items.product_type_default` | string, `goods` | yes | Type of a created Zoho item. |
| `items.product_type_by_tax_class` | map, `[]` | yes | Item type per tax class. |
| `items.income_account_id` | string or null, `null` | yes | Income account of a created item. |

Details: [Contacts and items](contacts-and-items.md).

### Taxes

| Key | Type, default | Override | Meaning |
| --- | --- | --- | --- |
| `prices_include_tax` | bool, `true` | yes | Used when the tax mapping does not say. |
| `tax.b2b_detection` | string, `never` | yes | `never`, `vat_present` or `vat_validated`. |
| `tax.vat_validated_path` | string, `user_info.vat_validated` | yes | Customer field with the validated flag. |
| `tax.eu_countries` | list of ISO codes | yes | Countries counted as EU. |
| `tax.country_strategy` | string, `org_country` | yes | Which country decides the tax. |
| `tax.country_strategy_by_class` | map, `[]` | yes | Country strategy per tax class. |
| `tax.require_reason_for_zero` | bool, `true` | yes | A zero-tax decision needs a reason. |
| `tax.line_data_mode` | string, `prefer` | yes | `prefer`, `verify` or `ignore` the tax data on order lines. |
| `tax.trust_source_inclusive` | bool, `false` | yes | Trust the order's own tax-inclusive flag. |
| `tax.vies.enabled` | bool, `false` | no | Not read yet. |
| `tax.vies.on_unavailable` | string, `defer` | no | Not read yet. |
| `readiness.countries` | `auto` or list | yes | Countries the readiness check covers. |
| `readiness.currencies` | `auto` or list | yes | Currencies the readiness check covers; `auto` is the organization's own only. |

Details: [Taxes](taxes.md), [Mappings](mappings.md).

### Invoices

| Key | Type, default | Override | Meaning |
| --- | --- | --- | --- |
| `invoice.trigger` | string, `on_payment` | yes | `on_order`, `on_payment` or `manual`, when `azoho.trigger` has no row. |
| `invoice.mark_sent` | bool, `true` | yes | Mark the created invoice as sent. |
| `invoice.send_email` | bool, `false` | yes | Let Zoho email the invoice to the customer instead. No effect with aFina 0.1.91 or newer, which [decides about e-mails](invoices.md#e-mails-to-the-buyer) in its E-mail tab. |
| `invoice.create_as_draft_only` | bool, `false` | yes | Leave every invoice a draft. |
| `invoice.numbering` | string, `zoho_auto` | yes | `zoho_auto`, or `evo` for numbers from the shop. |
| `invoice.number_template` | string, `{reference}` | yes | The number with `evo`. |
| `invoice.reference_template` | string, `{reference}` | yes | The reference; unique per order. |
| `invoice.date_source` | string, `order_date` | yes | `order_date`, `payment_date` or `trigger_date`, in the time zone of the organization. |
| `invoice.payment_terms_days` | int, `14` | yes | Days until the invoice is due. |
| `invoice.notes` | map, `[]` | yes | Notes by language. |
| `invoice.terms` | map, `[]` | yes | Terms by language. |
| `invoice.default_lang` | string, `en` | yes | Language used when the order's has no text. |
| `invoice.line_description_template` | string, empty | yes | Line description, with `{sku}` and `{title}`. |
| `invoice.custom_fields` | map, `[]` | yes | Zoho custom field API name to a template. |
| `shipping.mode` | string, `line` | yes | `line` or `shipping_charge`. |
| `shipping.line_name` | map, `[]` | yes | Name of the shipping line by language; the delivery method without it. |
| `rounding.tolerance_per_line` | decimal, `0.01` | yes | Accepted gap per line between the lines and the order total. |
| `rounding.tolerance_max` | decimal, `0.05` | yes | Accepted gap of the whole invoice. |
| `rounding.label` | map, `[]` | yes | Name of the rounding adjustment by language. |
| `cost_mismatch.policy` | string, `fail` | yes | A larger gap: `fail` or `adjustment_line`. |
| `fx.source` | string, `zoho` | yes | `zoho` or `fixed`. |
| `fx.fixed_rates` | map, `[]` | yes | Rate by currency with `fixed`. |
| `policy.update_draft` | bool, `true` | yes | Rewrite a draft when its order changes. |
| `cancel.draft` | string, `void` | yes | The draft of a cancelled order: `void` voids it in Zoho, `manual` leaves it to you. |
| `cancel.unpaid` | string, `void` | yes | The same for a finalized invoice nothing was paid on. One with payments or credits is never voided, whatever is set here; its credit notes follow `refund.export`, but with `manual` aZoho makes none for the part nobody paid. `delete` is not built and is refused. |
| `dedupe.custom_field_api_name` | string or null, `null` | yes | Zoho custom field that receives aZoho's own key of the invoice. |

Details: [Invoices](invoices.md).

### Payments

| Key | Type, default | Per connection | Meaning |
| --- | --- | --- | --- |
| `payments.export` | bool, `true` | yes | Records captured payments on the invoices. Switch it off when payments get into Zoho another way, such as bank feeds. |
| `payments.description_template` | string, `{provider} {provider_ref} / order {reference}` | yes | Description of the Zoho payment; also knows `{order_id}` and `{payment_method}`. |
| `payments.allow_default_account` | bool, `false` | yes | Allows a payment whose method has no `azoho.deposit_account` mapping. |
| `payments.default_account_id` | string or null, `null` | yes | The account such a payment goes to; null lets Zoho choose. |
| `payments.on_overpayment` | string, `record_excess` | yes | `record_excess` keeps the excess as credit of the customer in Zoho, `park` waits for you. |
| `payments.defer_max_days` | int, `60` | yes | Days a payment waits for the invoice of its order. aFina's `delivery.park.max_days` ends it sooner when it is less. |
| `payments.finalize_draft_on_payment` | bool, `true` | yes | Marks the draft of a paid order as sent, because Zoho takes no payment for a draft. |
| `payments.import` | string or null, `null` | yes | Payments entered in Zoho on exported invoices; `null` is `auto` while `payments.export` is on and `off` while it is off. `auto` records them in aFina, so the order is paid in the shop, `review` asks about each one, `off` leaves them in Zoho. Any other value works as `review`. Needs the [status check](#status-check). |
| `payments.import_parts` | bool, `true` | yes | With an aFina that has the ledger of money recorded in an accounting service: a payment entered in Zoho that pays part of what the order owes counts by itself, so parts are added up. `false` leaves each part to a person in aFina's Reviews. |
| `payments.import_methods.banktransfer` | string, `bank_transfer` | yes | The shop's payment method code for a Zoho payment mode. Add a key for each mode to be recorded by itself, in lower case without spaces, such as `cash`; a payment of any other mode waits for a person. |
| `payments.import_methods.bankremittance` | string, `bank_transfer` | yes | The same for the mode `bankremittance`. |
| `fx.payment_rate_source` | string, `invoice` | yes | `invoice` sends the exchange rate of the invoice with a foreign payment, `zoho` lets Zoho choose. |

Details: [Payments](payments.md).

### Refunds

| Key | Type, default | Per connection | Meaning |
| --- | --- | --- | --- |
| `refund.export` | string, `off` | yes | `off`: refunds are skipped. `accountant`: each refund is a task for the accountant, who makes the credit note in Zoho, and aZoho compares it ([Refunds](refunds.md#your-accountant-makes-the-credit-notes)). `auto`: aZoho makes the credit note. `false` and `true` of earlier versions mean `off` and `auto`; another value means `off`. Off by default, because credit notes were not checked against a real Zoho organization yet. |
| `refund.partial_mode` | string, `manual` | yes | A refund of a part of an invoice that names no order lines: `manual` leaves it to you, `single_line` makes one line from the `refund_line` mapping. `proportional` is not built and is refused. |

Refunds also follow `payments.allow_default_account`, `payments.default_account_id`, `payments.defer_max_days` and
`fx.payment_rate_source`. Details: [Refunds and credit notes](refunds.md).

### Status check

| Key | Type, default | Per connection | Meaning |
| --- | --- | --- | --- |
| `poll.enabled` | bool, `true` | yes | Checks in Zoho what became of the exported invoices. `false` sends no request for it. |
| `poll.interval_minutes` | int, `15` | no | Minutes between two checks, 1 to 60 (more counts as 60). `0` leaves the check out of the scheduler; `azoho:poll` still runs it. |
| `poll.overlap_seconds` | int, `300` | yes | How far before its starting point (the last known change, or an hour before the last check) a check asks. Less than 60 counts as 60. |
| `poll.max_pages` | int, `25` | yes | Pages of 200 invoices one run reads at most. The next run goes on there. |
| `reconcile.stale_days` | int, `7` | yes | An open invoice not seen for so many days is read by id, which finds a deleted one. `0` switches that off. |

Details: [Status of exported invoices](status.md).

### Not read yet

These options belong to features that are not built: shipment triggers, retainers, fees, credit notes for a refused void and webhooks. They have
defaults in `config/aZoho.php` and no effect today.

| Key | Default |
| --- | --- |
| `invoice.shipment_statuses` | `[6]` |
| `invoice.completion_statuses` | `[8]` |
| `deposit.mode` | `partial_payment` |
| `deposit.line_name` | `[]` |
| `deposit.retainer_on_order` | `false` |
| `fees.mode` | `none` |
| `cancel.fallback_credit_note` | `false` |
| `poll.adopt_by_reference` | `false` |
| `backfill.batch` | `200` |
| `webhooks.enabled` | `false` |
| `mcp.enabled` | `true` |

## Environment variables

| Variable | Default | Meaning |
| --- | --- | --- |
| `AZOHO_CLIENT_ID` | none | Shared OAuth client id for all connections. The name can be changed with `client.id_env`. |
| `AZOHO_CLIENT_SECRET` | none | Shared OAuth client secret. The name can be changed with `client.secret_env`. |

aZoho reads them when it needs them and never copies them. A client id and secret stored on the connection win.
Details: [Connecting Zoho Books](connecting.md).

Test and demo only, read by the HTTP fake of Zoho (`FakeHttpServer`); see [Development and testing](development.md):

| Variable | Default | Meaning |
| --- | --- | --- |
| `AZOHO_FAKE_STATE` | none | State file of the fake. |
| `AZOHO_FAKE_DC` | `eu` | Data centre the fake answers for. |
| `AZOHO_FAKE_PUBLIC_URL` | none | Public URL the fake reports. |

## Connection fields

Set in the aZoho manager module (JSON endpoints until the screens arrive) and, for the Zoho kind, also in aFina's
connection screen. Needs the `azoho_manage` permission. Details: [Connecting Zoho Books](connecting.md),
[Environments and routing](routing.md).

| Field | Meaning |
| --- | --- |
| `key` | Stable id: lower-case letters, digits, `-` and `_`, up to 64 characters. |
| `label` | Name shown in the screens. |
| `data_centre` | One of `us`, `eu`, `in`, `au`, `jp`, `ca`, `sa`, `uk`, `ae`, `cn`. |
| `environment` | `live` (default) or `test`. |
| `client_type` | `server` or `self`. |
| `client_id`, `client_secret` | OAuth client, stored encrypted. Without them the environment variables are used. |
| `organization_id` | Chosen after the OAuth grant. |
| `export_enabled` | Whether the connection takes exports; off for a new one. On aFina's connection form: **Export orders as invoices**. Can be switched on only when the [readiness check](manager.md#ready-to-export) is passed. |
| `azoho` | Per-connection overrides of the package options marked "yes" above. |

### Declared connections

Entries of the `connections` key may set `key`, `label`, `data_centre`, `environment`, `organization_id`,
`services`, `azoho` and `mappings_file`, never secrets. `php artisan azoho:connections:sync` creates them. It does
not overwrite settings changed in the UI unless you pass `--force`. Details: [Connecting Zoho Books](connecting.md),
[Mappings](mappings.md).

## Permissions

Granted to the Administrator role by the migration. Assign them to other roles in the manager.

| Permission | Allows |
| --- | --- |
| `azoho_view` | Read screens, order status, log and failures; enqueue a poll. |
| `azoho_manage` | Everything else: connect, disconnect, mappings, exports, retries. |
