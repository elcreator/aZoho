# Mappings

## Mappings

Mappings live in the aFina kernel's mapping store. Each row belongs to a connection or to the global (default)
scope of an environment; lookups go exact key, then `*`, then the global scope of the same environment, never
another environment.

| Domain | Key | Value |
|---|---|---|
| `azoho.currency` | ISO code (`EUR`) | Zoho `currency_id` |
| `azoho.country` | lower-cased country name, `domain:{domain}`, `lang:{code}` | ISO-2 |
| `azoho.language` | shop language | Zoho `language_code` |
| `azoho.item` | `sku:{SKU}`, `product:{id}` | Zoho `item_id` |
| `azoho.route` | `order:{id}`, `domain:{domain}`, `country:{ISO-2}`, `currency:{ISO}`, `default` | connection key |
| `azoho.account` | `shipping`, `adjustment`, `adhoc`, `rounding`, `refund_line`, `advance`, `promotional_use`, `single_purpose_use` | Zoho item or account id |
| `azoho.tax`, `azoho.tax_code`, `azoho.tax_rate` | tax rule key | object, for example `{"tax_id": "…"}` |
| `azoho.tax_class` | `sku:{SKU}`, `product:{id}`, `category:{id}`, `default` | tax class |
| `payment_mode`, `azoho.deposit_account`, `azoho.fee_account` | payment method | Zoho payment mode, account id; the first two are also used for refunds |
| `azoho.voucher_account` | `multi_purpose`, `single_purpose`, `customer_credit` or `*` | Zoho account id of [gift card](payments.md#gift-cards-used-to-pay) money |
| `azoho.voucher_treatment` | aFina's payment id | `multi_purpose`, `single_purpose`, `promotional`, `customer_credit`: decided by a person in aFina's [Reviews](payments.md#a-card-of-unknown-treatment) |
| `azoho.template` | `{language}\|invoice`, language or `*` | Zoho `template_id` |
| `azoho.trigger` | `default` or a payment method | `on_order`, `on_payment`, `on_shipment`, `on_completion`, `manual` |
| `azoho.proforma` | `default` or a payment method | `none`, `retainer`, `estimate` |

The tax domains are read by the tax step (see [Taxes](taxes.md)), `azoho.trigger` and `azoho.template` by the invoice
export (see [Invoices](invoices.md)), the `refund_line` item by partial refunds (see [Refunds](refunds.md)), the
proforma domain by a later step. The `rounding` account is not read yet.

### Import and export

```
php artisan azoho:mappings:export shop-eu --environment=live --output=shop-eu.mappings.json
php artisan azoho:mappings:import shop-eu.mappings.json --connection=shop-cz --dry-run
php artisan azoho:mappings:import shop-eu.mappings.json --connection=shop-cz
```

The file is JSON: `{"version": 1, "connection": "shop-eu", "mappings": {"azoho.currency": {"EUR": "…"}}}`. Leave
out the connection (or the `connection` argument of the export) for the global scope. A file contains mappings
only: never tokens, client secrets or other connection settings, and never mappings of other packages.

The import checks every row first and writes nothing if one is wrong: unknown domains, malformed keys or values,
routes to unknown connections. Zoho ids missing from the organization snapshot are warnings; `--strict` makes them
errors. `--dry-run` reports what would change. Rows another manager owns (for example `managed_by=config`) are
skipped and listed. Importing the same file twice changes nothing. Without `--connection` the file goes to the
connection it names; with it, the named target wins, so an export of one connection can be copied to another (the
command says so).

A [gift card treatment](payments.md#a-card-of-unknown-treatment) (`azoho.voucher_treatment`) is never set or changed by a file, because
a file names no person. The import skips each row that is new or differs from the stored one, lists its key and says that a person decides
it in aFina's Reviews; the other rows are imported. A row equal to the stored one counts as unchanged. So an export copied to another
connection or site does not carry these decisions.

A connection declared in the config can name a `mappings_file` (relative to the site root). `azoho:connections:sync`
imports it whenever its content changes. Skipped rows are listed by the run that imports the file.

One scope can hold up to 5,000 aZoho mappings for import and export, because the kernel lists mappings without a
domain filter or paging; a larger scope is refused with `AZOHO_MAPPINGS_TOO_MANY`. A mapping screen follows with
the manager screens; until then use the commands. They need console access, the manager JSON endpoints need
`azoho_manage`.
