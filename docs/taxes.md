# Taxes

## Taxes

aZoho never decides how an order is taxed. For the document and for every line it collects the facts (organization
country, customer kind and countries, VAT number, tax class, line kind, the shop's line tax data) and asks the bound
`TaxResolverInterface`. The default `MappedTaxResolver` only looks the answer up in the `azoho.tax` mappings, which
your accountant must approve. aZoho ships no tax rows: an order with no matching row stops with
`AZOHO_TAX_UNMAPPED`, and the error names the most specific mapping key it tried.

**Key.** `{tax country}|{tax class}|{customer kind}|{line kind}`, where:

- customer kind is `b2c`, `b2b_domestic`, `b2b_eu` or `b2b_non_eu`;
- line kind is `product`, `service`, `shipping`, `advance`, `refund` or `adjustment`. A line is a `service` when it
  is not shipped, or when its product type is `service` or `digital_service` (`items.product_type_by_tax_class`,
  then `items.product_type_default`);
- the tax class comes from `azoho.tax_class` (`sku:{SKU}`, then `product:{id}`, then `default`). A line without a
  class, and shipping, use `*`.

The first hit wins, in this order:

1. `SK|standard|b2c|product`
2. `SK|standard|b2c|*`
3. `SK|*|b2c|product`
4. `SK|*|b2c|*`
5. `*|standard|b2c|*`
6. `*|*|b2c|*`
7. `*|*|*|*`

All seven levels are tried in the connection's own rows first, then in the global rows. The customer kind is never
a wildcard except in `*|*|*|*`, so a row such as `SK|*|*|shipping` never matches: write `SK|*|b2c|shipping` and
so on for each customer kind. The mappings import warns about such keys.

The document fields come from `{country}|*|{kind}|document`, then `*|*|{kind}|document`, then `*|*|*|document`.
Without such a row, aZoho uses the `document` part of `{country}|*|{kind}|*`, `*|*|{kind}|*` or `*|*|*|*`.

**Value**, for example a reverse-charge row `*|*|b2b_eu|*`:

```json
{
  "tax_id": "<0% reverse charge tax>",
  "tax_exemption_id": null,
  "exemption_reason": "<wording from your accountant>",
  "tax_treatment_code": null,
  "document": {
    "vat_treatment": "<edition value>",
    "tax_treatment": null,
    "place_of_supply": null,
    "notes_append": "Reverse charge: {customer_tax_id}",
    "contact_fields": {"vat_reg_no": "{customer_tax_id}", "country_code": "{customer_country}"}
  },
  "prices_include_tax": true
}
```

`{tax_country}`, `{customer_tax_id}` and `{customer_country}` are replaced in `notes_append` and `contact_fields`.
Without `prices_include_tax`, the package setting `prices_include_tax` applies.

**Settings** (`tax.*`, also per connection):

- `b2b_detection`:
  - `never` (default): every customer is `b2c`;
  - `vat_present`: a VAT number makes the customer B2B;
  - `vat_validated`: the customer is B2B only when the order's validated flag is `true`; otherwise it is taxed as a
    consumer.

  A B2B customer is domestic in the organization's country, `b2b_eu` in another `eu_countries` member state, and
  `b2b_non_eu` anywhere else.
- `vat_validated_path`: the default `user_info.vat_validated` reads aFina's `customer.vat_validated`. Trust it only
  if your site sets it on the server. Another path is read from the order snapshot, where `user_info.` stands for
  the contact fields. aZoho validates no VAT number itself.
- `country_strategy` picks the tax country:
  - `org_country` (default);
  - `billing`;
  - `ship_to_then_billing`;
  - `per_tax_class`, with `country_strategy_by_class` such as `{"service": "org_country", "default": "billing"}`.
    A class missing from the map uses its `default` entry. The document and shipping have no class of their own,
    so they use the class of the `azoho.tax_class` `default` row.
- `line_data_mode` sets what the shop's line tax data does:
  - `prefer` (default): the line's tax code selects `azoho.tax_code[{code}]`, else its rate selects
    `azoho.tax_rate[{country}|{rate with 2 decimals}]` (for example `SK|23.00`), else `azoho.tax` applies;
  - `verify`: `azoho.tax` decides, and a line whose rate differs from the Zoho tax rate in the organization
    snapshot stops with `AZOHO_TAX_RATE_MISMATCH`. A tax missing from the snapshot also stops it;
  - `ignore`: the line data is not used.

  The shop's rate only selects a configured mapping; aZoho never creates a tax.
- `require_reason_for_zero` (default on): a 0 % tax needs an `exemption_reason`.
- `trust_source_inclusive` (default off): lets the shop's `prices_include_tax` override the mapping. When it is off,
  a difference is logged as drift.

Every decision, including one from your own resolver, must name a tax or an exemption. When the organization
snapshot is less than 24 hours old, its tax must exist in Zoho. Otherwise the order stops with
`AZOHO_TAX_INCOMPLETE_DECISION` or `AZOHO_TAX_UNKNOWN_TAX_ID`. These checks only test consistency; they never
judge the tax.

**Your own resolver.** To use a tax engine instead of mappings, bind it in a ServiceProvider:
`$this->app->singleton(TaxResolverInterface::class, MyTaxEngine::class);`. aZoho asks it through `OrderTaxes`, the
tax step of the invoice export, and still runs the checks above.
