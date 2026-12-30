# Contacts and items

## Contacts

A Zoho contact is found or created for each customer and remembered as an aFina external reference
(`zoho.books.contact`), per connection and environment:

- **Registered customers** are keyed by the web user id (`evo.web_user`), **guests** by a SHA-256 hash of their
  lower-cased, trimmed email (`evo.guest_email`). The hash is not reversible, but it is still personal data: to
  erase a guest, pass `evo.guest_email` with that hash to aFina's subject erasure. A guest order without an email
  stops with `AZOHO_CONTACT_IDENTITY_MISSING`.
- **B2B or B2C**: a contact is `business` when the order's customer is a company, has a company name or a VAT
  number, otherwise `individual`. The VAT number goes to `vat_reg_no`. `vat_validated` is not used for contacts:
  as aFina's README says, trust it only when the site sets it on the server, and the tax rules decide with it.
- **Billing address**: name, company, street, city, region, postcode and the ISO-2 country. When the shop only has
  a country name (`countryText`), map it with `azoho.country` (key: the lower-cased name, value: ISO-2), or set
  `country.fallback_strategy` to `domain` or `lang` and map `domain:{domain}` or `lang:{code}`. With the default
  `fail`, an unknown country stops with `AZOHO_COUNTRY_UNMAPPED`.
- **One contact per currency** (`contacts.per_currency`, default on): Zoho fixes a contact's currency once it has
  transactions, so a customer who pays in EUR and CZK gets two contacts. With `contacts.currency_suffix` their
  names end in ` (EUR)` and ` (CZK)`. The currency needs an `azoho.currency` mapping (ISO code to the Zoho
  `currency_id`); without one the export stops with `AZOHO_CURRENCY_UNMAPPED`.
- **Existing Zoho contacts** (`contacts.dedupe_by_email`, default on): before creating, aZoho looks for an active
  customer contact with the same email and currency and adopts it. When several match, `contacts.on_ambiguous`
  decides: `park` (stop with `AZOHO_CONTACT_AMBIGUOUS` for a manual choice), `create_new` or `oldest`.
- If Zoho refuses a duplicate display name, the contact is created again with the customer tag in its name
  (`EVO #15` or `EVO guest 1a2b3c4d`).
- When the billing address changed since aZoho last wrote it, the contact is updated before the next invoice
  (`contacts.refresh_address_before_invoice`). Adopted contacts are never overwritten.
- aZoho never deletes or merges Zoho contacts. Erasing a customer in EVO does not reach Zoho: accounting records
  are kept there under the retention duty, so remove or anonymize them in Zoho yourself where the law allows.
- `contacts.custom_field_evo_key` writes the local identity into that Zoho custom field. Looking contacts up by
  it is not implemented yet (the Zoho filter is unverified).

### A customer moved to another contact

When Zoho shows the invoice of an order under another contact than the one aZoho keeps for its customer, for example after you
merged two contacts in Zoho, aZoho sends and pays nothing on it and asks in aFina's **Reviews**, once for each pair of contacts:

- **Same customer: link to the contact the invoice has now.** aZoho reads the invoice and the contact in Zoho again. The invoice must
  still have that contact, and the contact must be an active customer, with `contacts.per_currency` in the currency of the order.
  Then all further invoices of this customer in this currency go to it, and what waited for the customer looks again at once. Nothing
  is changed in Zoho, and aZoho never overwrites the address of that contact. aFina keeps the earlier link as history.
- **Another customer: keep the link.** Give the invoice back to the right customer in Zoho. The question does not come back for this invoice.

A person with `afina_manage` decides; an AI agent sees the question, and its answer is refused. The question closes by itself once
aZoho reads that the invoice belongs to the contact of its customer again. When two customers of the shop had the merged contacts, each is asked about
and both may have the same contact then.

aZoho notices a merge only by such an invoice. A customer without one keeps the old contact, and Zoho refuses the next invoice when that contact is gone. An invoice made for the
old contact is still compared with it when its order is cancelled, so aZoho leaves it to you under `AZOHO_POLICY_CANCEL_INVOICE_CHANGED`.

A create whose answer was lost is never sent twice: aZoho looks the contact up in Zoho by its exact name and
currency first.

An export that stops on a missing mapping or an ambiguous match does not retry by itself. Fix the mapping (or
the duplicate in Zoho), then redeliver it from aFina's deliveries list.

## When aFina refuses a link

aFina can refuse to link a shop record (customer, item, order, payment or refund) to its Zoho record. With aFina 0.1.86 or newer aZoho tells why:

| Code | Why | What happens |
| --- | --- | --- |
| `AZOHO_REFERENCE_BUSY` | other workers kept changing the link | the export runs again by itself. A record Zoho made before is linked then; no second one is made |
| `AZOHO_REFERENCE_ERASED` | the customer, or the record itself, was erased in aFina | it stops for good and links nothing. The erasure of a customer is checked before a contact is made or its address is sent; a record Zoho made in the moment of the erasure stays in Zoho without a link |
| `AZOHO_REFERENCE_CONFLICT` | another Zoho record is linked | it stops for a person |
| `AZOHO_REFERENCE_INVALID` | aFina takes no such link, for example one without an id | it stops; this is a fault of aZoho |

An older aFina does not tell why, so there every refusal is `AZOHO_REFERENCE_CONFLICT`.

## Items

Each order line with a SKU (the variant SKU first, then the product SKU) is matched to a Zoho item and remembered as
an aFina external reference keyed by the SKU, per connection and environment. `items.mode` decides:

- `match_or_create` (default): use the `azoho.item` override if one exists (`sku:{SKU}` or `product:{id}`), else
  search Zoho by SKU, else create the item (name, SKU, net price, `product_type`, income account);
- `match_only`: never create; a SKU missing in Zoho stops with `AZOHO_ITEM_UNMAPPED`. Map it with `azoho.item`;
- `adhoc`: never use items; lines go to the invoice by name, with the `azoho.account` `adhoc` item when one is
  mapped.

Several Zoho items with the same SKU stop with `AZOHO_ITEM_AMBIGUOUS`. A line without a SKU uses a `product:{id}`
override if one exists, otherwise `items.missing_sku` decides: `adhoc` (default) or `park`. Lines that need no
shipping become `service` items; others take `items.product_type_by_tax_class` or `items.product_type_default`.
