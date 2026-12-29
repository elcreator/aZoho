<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * aZoho configuration, merged under `cms.settings.aZoho`.
 *
 * Override any key from `core/custom/config/cms/settings/aZoho.php`. A connection may override
 * most keys in its `settings.azoho` (precedence: connection > this file > default).
 * Secrets never belong here: OAuth client credentials come from the UI, the encrypted connection
 * store or the environment variables named under `client`.
 */
return [
    // false registers nothing in the core; AZOHO_ENABLED=false turns the package off.
    'enabled' => (bool) env('AZOHO_ENABLED', true),

    // Default Zoho services for a new connection.
    'services' => ['books'],

    // Names of the environment variables holding the shared OAuth client, read at use time only.
    'client' => [
        'id_env' => 'AZOHO_CLIENT_ID',
        'secret_env' => 'AZOHO_CLIENT_SECRET',
    ],

    'oauth' => [
        'state_ttl_seconds' => 600,
        // auto | on | off; auto uses PKCE once Zoho support for it is verified.
        'use_pkce' => 'auto',
    ],

    'http' => [
        'timeout' => 30,
        'connect_timeout' => 10,
    ],

    // Per Zoho organization; set per_day to the organization's plan.
    'rate' => [
        'per_minute' => 80,
        'per_day' => 1800,
    ],

    'invoice' => [
        // on_order | on_payment | manual
        'trigger' => 'on_payment',
        // sCommerce order status ids.
        'shipment_statuses' => [6],
        'completion_statuses' => [8],
        'mark_sent' => true,
        // No effect with aFina 0.1.91 or newer: its E-mail tab decides who e-mails buyers.
        'send_email' => false,
        'create_as_draft_only' => false,
        // zoho_auto | evo
        'numbering' => 'zoho_auto',
        'number_template' => '{reference}',
        'reference_template' => '{reference}',
        'date_source' => 'order_date',
        'payment_terms_days' => 14,
        // Per-language strings: ['en' => '...'].
        'notes' => [],
        'terms' => [],
        'default_lang' => 'en',
        'line_description_template' => '',
        // Zoho custom field API name => placeholder.
        'custom_fields' => [],
    ],

    'shipping' => [
        // line | shipping_charge
        'mode' => 'line',
        'line_name' => [],
    ],

    'rounding' => [
        'tolerance_per_line' => 0.01,
        'tolerance_max' => 0.05,
        'label' => [],
    ],

    'cost_mismatch' => [
        // fail | adjustment_line
        'policy' => 'fail',
    ],

    // Used when the tax mapping does not say.
    'prices_include_tax' => true,

    'fx' => [
        // zoho | fixed
        'source' => 'zoho',
        'fixed_rates' => [],
        'payment_rate_source' => 'invoice',
    ],

    'contacts' => [
        'dedupe_by_email' => true,
        'on_ambiguous' => 'park',
        'per_currency' => true,
        'currency_suffix' => true,
        'company_path' => 'user_info.company',
        'shipping_address_path' => null,
        'custom_field_evo_key' => null,
        'create_on_customer_event' => false,
        'update_on_customer_event' => true,
        'update_tax_fields' => false,
        'refresh_address_before_invoice' => true,
        'tax_field_allowlist' => ['vat_reg_no', 'country_code', 'vat_treatment', 'tax_treatment', 'tax_id', 'tax_exemption_id', 'place_of_contact'],
    ],

    'country' => [
        // fail | domain | lang
        'fallback_strategy' => 'fail',
    ],

    'items' => [
        // match_or_create | match_only | adhoc
        'mode' => 'match_or_create',
        'missing_sku' => 'adhoc',
        'product_type_default' => 'goods',
        'product_type_by_tax_class' => [],
        'income_account_id' => null,
    ],

    'tax' => [
        // never | vat_present | vat_validated
        'b2b_detection' => 'never',
        'vat_validated_path' => 'user_info.vat_validated',
        'country_strategy' => 'org_country',
        'country_strategy_by_class' => [],
        'require_reason_for_zero' => true,
        'eu_countries' => ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'],
        // prefer | verify | ignore
        'line_data_mode' => 'prefer',
        'trust_source_inclusive' => false,
        'vies' => [
            'enabled' => false,
            'on_unavailable' => 'defer',
        ],
    ],

    'deposit' => [
        'mode' => 'partial_payment',
        'line_name' => [],
        'retainer_on_order' => false,
    ],

    'payments' => [
        // Records captured payments on the invoices; false when the accountant enters them, e.g. from bank feeds.
        'export' => true,
        'description_template' => '{provider} {provider_ref} / order {reference}',
        'allow_default_account' => false,
        'default_account_id' => null,
        // record_excess | park
        'on_overpayment' => 'record_excess',
        'defer_max_days' => 60,
        'finalize_draft_on_payment' => true,
        // auto | review | off: payments entered in Zoho on exported invoices are recorded in aFina, so the order is paid in the shop.
        // null: auto while `export` is on, off while it is off.
        'import' => null,
        // With aFina's ledger of external money: a payment that pays part of what the order owes counts by itself; false asks a person in aFina.
        'import_parts' => true,
        // Payment mode of Zoho => payment method code of the shop. A payment of any other mode waits for a person.
        'import_methods' => [
            'banktransfer' => 'bank_transfer',
            'bankremittance' => 'bank_transfer',
        ],
    ],

    'fees' => [
        // none | bank_charges
        'mode' => 'none',
    ],

    'refund' => [
        // off | accountant: each refund is a task for the accountant, who makes the credit note in Zoho; aZoho compares it |
        // auto: aZoho makes it. Off: how Zoho answers on credit notes is not checked against a real organization yet.
        'export' => 'off',
        // manual | single_line: a refund of a part of an invoice that names no order lines.
        'partial_mode' => 'manual',
    ],

    'cancel' => [
        // void | manual: the invoice of a cancelled order. One with payments or credits is never voided.
        // `unpaid` = manual also makes no credit note for the part of an invoice nobody paid.
        'draft' => 'void',
        'unpaid' => 'void',
        // Not built yet.
        'fallback_credit_note' => false,
    ],

    'policy' => [
        'update_draft' => true,
    ],

    // The check in Zoho of what became of exported invoices. It only reads Zoho.
    'poll' => [
        'enabled' => true,
        // 1 to 60; 0 leaves it out of the scheduler, `azoho:poll` still runs it.
        'interval_minutes' => 15,
        'overlap_seconds' => 300,
        'max_pages' => 25,
        'adopt_by_reference' => false,
    ],

    'reconcile' => [
        // An open invoice not seen for so long is read by id, which finds a deleted one; 0 is off.
        'stale_days' => 7,
    ],

    'backfill' => [
        'batch' => 200,
    ],

    'webhooks' => [
        'enabled' => false,
    ],

    'dedupe' => [
        'custom_field_api_name' => null,
    ],

    'readiness' => [
        'currencies' => 'auto',
        'countries' => 'auto',
    ],

    'log' => [
        'reads' => false,
        'payloads' => false,
        'payload_ttl_days' => 7,
    ],

    'mcp' => [
        'enabled' => true,
    ],

    // Config-declared connections keyed by their stable key; never secrets.
    'connections' => [],
];
