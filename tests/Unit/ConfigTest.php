<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** The §28.1 defaults, key by key. */

function azohoConfig(): array
{
    return require azohoPath('config/aZoho.php');
}

it('ships the documented default for :dataset', function (string $key, mixed $expected) {
    expect(data_get(azohoConfig(), $key))->toBe($expected);
})->with([
    ['enabled', true],
    ['services', ['books']],
    ['client.id_env', 'AZOHO_CLIENT_ID'],
    ['client.secret_env', 'AZOHO_CLIENT_SECRET'],
    ['oauth.state_ttl_seconds', 600],
    ['oauth.use_pkce', 'auto'],
    ['http.timeout', 30],
    ['http.connect_timeout', 10],
    ['rate.per_minute', 80],
    ['rate.per_day', 1800],
    ['invoice.trigger', 'on_payment'],
    ['invoice.shipment_statuses', [6]],
    ['invoice.completion_statuses', [8]],
    ['invoice.mark_sent', true],
    ['invoice.send_email', false],
    ['invoice.create_as_draft_only', false],
    ['invoice.numbering', 'zoho_auto'],
    ['invoice.number_template', '{reference}'],
    ['invoice.reference_template', '{reference}'],
    ['invoice.date_source', 'order_date'],
    ['invoice.payment_terms_days', 14],
    ['invoice.notes', []],
    ['invoice.terms', []],
    ['invoice.default_lang', 'en'],
    ['invoice.line_description_template', ''],
    ['invoice.custom_fields', []],
    ['shipping.mode', 'line'],
    ['shipping.line_name', []],
    ['rounding.tolerance_per_line', 0.01],
    ['rounding.tolerance_max', 0.05],
    ['rounding.label', []],
    ['cost_mismatch.policy', 'fail'],
    ['prices_include_tax', true],
    ['fx.source', 'zoho'],
    ['fx.fixed_rates', []],
    ['fx.payment_rate_source', 'invoice'],
    ['contacts.dedupe_by_email', true],
    ['contacts.on_ambiguous', 'park'],
    ['contacts.per_currency', true],
    ['contacts.currency_suffix', true],
    ['contacts.company_path', 'user_info.company'],
    ['contacts.shipping_address_path', null],
    ['contacts.custom_field_evo_key', null],
    ['contacts.create_on_customer_event', false],
    ['contacts.update_on_customer_event', true],
    ['contacts.update_tax_fields', false],
    ['contacts.refresh_address_before_invoice', true],
    ['contacts.tax_field_allowlist', ['vat_reg_no', 'country_code', 'vat_treatment', 'tax_treatment', 'tax_id', 'tax_exemption_id', 'place_of_contact']],
    ['country.fallback_strategy', 'fail'],
    ['items.mode', 'match_or_create'],
    ['items.missing_sku', 'adhoc'],
    ['items.product_type_default', 'goods'],
    ['items.product_type_by_tax_class', []],
    ['items.income_account_id', null],
    ['tax.b2b_detection', 'never'],
    ['tax.vat_validated_path', 'user_info.vat_validated'],
    ['tax.country_strategy', 'org_country'],
    ['tax.country_strategy_by_class', []],
    ['tax.require_reason_for_zero', true],
    ['tax.line_data_mode', 'prefer'],
    ['tax.trust_source_inclusive', false],
    ['tax.vies.enabled', false],
    ['tax.vies.on_unavailable', 'defer'],
    ['deposit.mode', 'partial_payment'],
    ['deposit.line_name', []],
    ['deposit.retainer_on_order', false],
    ['payments.description_template', '{provider} {provider_ref} / order {reference}'],
    ['payments.allow_default_account', false],
    ['payments.default_account_id', null],
    ['payments.on_overpayment', 'record_excess'],
    ['payments.defer_max_days', 60],
    ['payments.finalize_draft_on_payment', true],
    ['payments.import', null],
    ['fees.mode', 'none'],
    ['refund.partial_mode', 'manual'],
    ['cancel.draft', 'void'],
    ['cancel.unpaid', 'void'],
    ['cancel.fallback_credit_note', false],
    ['policy.update_draft', true],
    ['poll.enabled', true],
    ['poll.interval_minutes', 15],
    ['poll.overlap_seconds', 300],
    ['poll.max_pages', 25],
    ['poll.adopt_by_reference', false],
    ['reconcile.stale_days', 7],
    ['backfill.batch', 200],
    ['webhooks.enabled', false],
    ['dedupe.custom_field_api_name', null],
    ['readiness.currencies', 'auto'],
    ['readiness.countries', 'auto'],
    ['log.reads', false],
    ['log.payloads', false],
    ['log.payload_ttl_days', 7],
    ['mcp.enabled', true],
    ['connections', []],
]);

it('lists the 27 EU members for the VAT classifier', function () {
    $eu = azohoConfig()['tax']['eu_countries'];

    expect($eu)->toHaveCount(27)
        ->and(array_unique($eu))->toHaveCount(27)
        ->and($eu)->toContain('SK', 'CZ', 'PL', 'DE', 'IE')
        ->not->toContain('GB', 'CH', 'NO');
});

it('holds only environment variable names and the one enabled switch, never secrets', function () {
    $source = (string) file_get_contents(azohoPath('config/aZoho.php'));

    expect(substr_count($source, 'env('))->toBe(1)
        ->and($source)->toContain("env('AZOHO_ENABLED', true)")
        ->and($source)->not->toContain('getenv(')
        ->and(azohoConfig()['client'])->toBe(['id_env' => 'AZOHO_CLIENT_ID', 'secret_env' => 'AZOHO_CLIENT_SECRET']);
});
