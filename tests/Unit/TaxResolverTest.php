<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\TaxMappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Tax\CustomerKind;
use Elcreator\aZoho\Tax\DocumentTaxDecision;
use Elcreator\aZoho\Tax\DocumentType;
use Elcreator\aZoho\Tax\LineKind;
use Elcreator\aZoho\Tax\MappedTaxResolver;
use Elcreator\aZoho\Tax\OrderTaxes;
use Elcreator\aZoho\Tax\TaxContext;
use Elcreator\aZoho\Tax\TaxContextFactory;
use Elcreator\aZoho\Tax\TaxDecision;
use Elcreator\aZoho\Tax\TaxDecisionValidator;
use Elcreator\aZoho\Tax\TaxResolverInterface;
use Illuminate\Container\Container;

const TAX_SNAPSHOT = [
    'taxes' => [
        ['tax_id' => 't-23', 'tax_percentage' => 23.0, 'country_code' => 'SK'],
        ['tax_id' => 't-10', 'tax_percentage' => 10.0, 'country_code' => 'SK'],
        ['tax_id' => 't-0', 'tax_percentage' => 0.0, 'country_code' => 'SK'],
        ['tax_id' => 't-cz21', 'tax_percentage' => 21.0, 'country_code' => 'CZ'],
    ],
    'unavailable' => [],
    'fetched_at' => '2026-12-07T10:00:00+00:00',
];

/** The package config with overrides merged as the provider merges them: lists replace whole. */
function taxPackage(array $override = []): array
{
    return aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $override);
}

beforeEach(function () {
    azohoBoot();
    $this->mappings = new Mappings(new \Elcreator\aFina\Mappings\MappingRepository());
    $this->clock = new Clock(fn () => new DateTimeImmutable('2026-12-07T12:00:00Z'));
    $this->connection = azohoConnection('shop-tax', ['organization' => ['country_code' => 'SK'], 'org_snapshot' => TAX_SNAPSHOT]);
    $this->resolver = fn (array $package = []) => new MappedTaxResolver(new ZohoConnections(azohoConnections()), $this->mappings, taxPackage($package));
    $this->taxes = fn (array $package = [], $resolver = null) => new OrderTaxes(
        $resolver ?? ($this->resolver)($package),
        new TaxContextFactory($this->mappings, taxPackage($package)),
        new TaxDecisionValidator(taxPackage($package), $this->clock),
    );
    $this->contexts = fn (array $package = []) => new TaxContextFactory($this->mappings, taxPackage($package));
    $this->tax = fn (string $key, array $target, ?string $connectionId = null) => azohoMapping(MappingDomains::TAX, $key, $target, $connectionId ?? $this->connection->id());
    $this->context = fn (array $o = []) => new TaxContext(...$o + [
        'connectionKey' => 'shop-tax',
        'orgCountry' => 'SK',
        'documentType' => DocumentType::INVOICE,
        'customerKind' => CustomerKind::B2C,
        'customerCountry' => 'SK',
        'shipToCountry' => null,
        'customerTaxId' => null,
        'customerTaxIdValidated' => false,
        'lineKind' => LineKind::PRODUCT,
        'taxClass' => 'standard',
        'sku' => 'WF-RO-500',
        'productId' => '7',
        'currency' => 'EUR',
        'amount' => '100.00',
        'taxPointDate' => new DateTimeImmutable('2026-12-07'),
        'localType' => 'commerce.order_line',
        'localId' => '813/l1',
        'extra' => ['connection_id' => $this->connection->id(), 'environment' => 'live'],
    ]);
});

it('walks the seven lookup levels in order', function (int $level) {
    $keys = MappedTaxResolver::lineKeys('SK', 'standard', CustomerKind::B2C, 'product');

    foreach (array_slice($keys, $level) as $i => $key) {
        ($this->tax)($key, ['tax_id' => 't-' . ($level + $i)]);
    }

    $decision = ($this->resolver)()->resolveLine(($this->context)());

    expect($keys)->toBe(['SK|standard|b2c|product', 'SK|standard|b2c|*', 'SK|*|b2c|product', 'SK|*|b2c|*', '*|standard|b2c|*', '*|*|b2c|*', '*|*|*|*'])
        ->and($decision->taxId)->toBe('t-' . $level)
        ->and($decision->mappingKey)->toBe('azoho.tax[' . $keys[$level] . ']')
        ->and($decision->decidedBy)->toBe(MappedTaxResolver::class);
})->with([0, 1, 2, 3, 4, 5, 6]);

it('uses * for a line without a tax class', function () {
    ($this->tax)('SK|*|b2c|shipping', ['tax_id' => 't-10']);

    expect(($this->resolver)()->resolveLine(($this->context)(['taxClass' => null, 'lineKind' => LineKind::SHIPPING]))->mappingKey)->toBe('azoho.tax[SK|*|b2c|shipping]')
        ->and(MappedTaxResolver::lineKeys('SK', null, CustomerKind::B2C, 'shipping'))->toBe(['SK|*|b2c|shipping', 'SK|*|b2c|*', '*|*|b2c|*', '*|*|*|*']);
});

it('prefers the connection scope, falls back to the default scope and never reads another environment', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-10'], '');
    $shared = ($this->resolver)()->resolveLine(($this->context)());
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    // The connection's broadest row beats an exact shared one.
    ($this->tax)('SK|standard|b2c|product', ['tax_id' => 't-0'], '');
    $own = ($this->resolver)()->resolveLine(($this->context)());

    expect($shared->taxId)->toBe('t-10')
        ->and($own->taxId)->toBe('t-23');
});

it('keeps the live rows away from a test connection with the same key', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23'], '');
    $other = azohoConnection('shop-tax', ['organization' => ['country_code' => 'SK']], environment: 'test');

    $e = azohoCatch(fn () => ($this->resolver)()->resolveLine(($this->context)(['extra' => ['connection_id' => $other->id()]])));
    $byKey = azohoCatch(fn () => ($this->resolver)()->resolveLine(($this->context)(['extra' => ['environment' => 'test']])));

    expect($e)->toBeInstanceOf(TaxMappingException::class)
        ->and($e->errorCode)->toBe(TaxMappingException::UNMAPPED)
        ->and($byKey->errorCode)->toBe(TaxMappingException::UNMAPPED)
        ->and(($this->resolver)()->resolveLine(($this->context)(['extra' => ['environment' => 'live']]))->taxId)->toBe('t-23');
});

it('names the most specific mapping key when nothing fits', function () {
    $e = azohoCatch(fn () => ($this->resolver)()->resolveLine(($this->context)(['customerTaxId' => 'SK2020000000'])));

    expect($e)->toBeInstanceOf(TaxMappingException::class)
        ->and($e)->toBeInstanceOf(MappingException::class)
        ->and($e->errorCode)->toBe('azoho.tax.unmapped')
        ->and($e->retryable)->toBeFalse()
        ->and($e->context['mapping_key'])->toBe('azoho.tax[SK|standard|b2c|product]')
        ->and($e->context['tried'])->toHaveCount(7)
        ->and(json_encode($e->context))->not->toContain('SK2020000000')
        ->and($e->deliveryReason())->toContain('SK|standard|b2c|product')
        ->and($e->userMessage())->toContain('azoho.tax');
});

it('picks the tax country by every country strategy', function (array $tax, array $context, string|array $expected) {
    $resolver = ($this->resolver)(['tax' => $tax]);
    $result = azohoCatch(fn () => throw new LogicException($resolver->taxCountry(($this->context)($context), $this->connection)));

    expect(is_array($expected) ? [$result::class, $result->errorCode] : $result->getMessage())->toBe($expected);
})->with([
    'org country' => [['country_strategy' => 'org_country'], ['customerCountry' => 'CZ', 'shipToCountry' => 'PL'], 'SK'],
    'billing' => [['country_strategy' => 'billing'], ['customerCountry' => 'CZ', 'shipToCountry' => 'PL'], 'CZ'],
    'ship to' => [['country_strategy' => 'ship_to_then_billing'], ['customerCountry' => 'CZ', 'shipToCountry' => 'PL'], 'PL'],
    'ship to, else billing' => [['country_strategy' => 'ship_to_then_billing'], ['customerCountry' => 'CZ'], 'CZ'],
    'per class' => [['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['service' => 'org_country', 'electronic_service' => 'billing']],
        ['customerCountry' => 'CZ', 'taxClass' => 'electronic_service'], 'CZ'],
    'per class default' => [['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['default' => 'ship_to_then_billing']],
        ['customerCountry' => 'CZ', 'shipToCountry' => 'PL', 'taxClass' => null], 'PL'],
    'per class missing' => [['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['service' => 'org_country']], [],
        [TaxMappingException::class, TaxMappingException::UNMAPPED]],
    'unknown strategy' => [['country_strategy' => 'guess'], [], [TaxMappingException::class, TaxMappingException::UNMAPPED]],
    'billing without a country' => [['country_strategy' => 'billing'], ['customerCountry' => ''], [MappingException::class, MappingException::COUNTRY]],
]);

it('selects the mapping through the shop line data in prefer mode', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    azohoMapping(MappingDomains::TAX_CODE, 'SK-REDUCED', ['tax_id' => 't-10'], $this->connection->id());
    azohoMapping(MappingDomains::TAX_RATE, 'SK|10.00', ['tax_id' => 't-10', 'tax_treatment_code' => 'x'], $this->connection->id());
    $resolver = ($this->resolver)();
    $line = fn (?array $data) => $resolver->resolveLine(($this->context)(['lineTaxData' => $data]));

    expect($line(['tax_code' => 'SK-REDUCED', 'tax_rate' => 23.0])->mappingKey)->toBe('azoho.tax_code[SK-REDUCED]')
        ->and($line(['tax_code' => 'UNKNOWN', 'tax_rate' => 10.0])->mappingKey)->toBe('azoho.tax_rate[SK|10.00]')
        ->and($line(['tax_rate' => 10.0])->taxTreatmentCode)->toBe('x')
        ->and($line(['tax_rate' => 5.0])->mappingKey)->toBe('azoho.tax[*|*|*|*]')
        ->and($line(null)->mappingKey)->toBe('azoho.tax[*|*|*|*]')
        ->and(MappedTaxResolver::rateKey('CZ', 8.5))->toBe('CZ|8.50');
});

it('uses the tax country in the rate key', function () {
    azohoMapping(MappingDomains::TAX_RATE, 'CZ|21.00', ['tax_id' => 't-cz21'], $this->connection->id());

    $decision = ($this->resolver)(['tax' => ['country_strategy' => 'ship_to_then_billing']])
        ->resolveLine(($this->context)(['shipToCountry' => 'CZ', 'lineTaxData' => ['tax_rate' => 21.0]]));

    expect($decision->taxId)->toBe('t-cz21');
});

it('ignores the shop line data in ignore mode', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    azohoMapping(MappingDomains::TAX_CODE, 'SK-REDUCED', ['tax_id' => 't-10'], $this->connection->id());

    $decision = ($this->resolver)(['tax' => ['line_data_mode' => 'ignore']])->resolveLine(($this->context)(['lineTaxData' => ['tax_code' => 'SK-REDUCED', 'tax_rate' => 99.0]]));

    expect($decision->mappingKey)->toBe('azoho.tax[*|*|*|*]');
});

it('checks the line rate against the Zoho tax in verify mode', function () {
    ($this->tax)('SK|standard|b2c|*', ['tax_id' => 't-23']);
    ($this->tax)('SK|*|b2c|*', ['tax_id' => 't-gone']);
    ($this->tax)('*|*|*|*', ['tax_exemption_id' => 'ex-1', 'exemption_reason' => 'Not a VAT payer']);
    azohoMapping(MappingDomains::TAX_CODE, 'SK-REDUCED', ['tax_id' => 't-10'], $this->connection->id());
    $resolver = ($this->resolver)(['tax' => ['line_data_mode' => 'verify']]);
    $line = fn (array $o) => $resolver->resolveLine(($this->context)($o));

    $ok = $line(['lineTaxData' => ['tax_rate' => 23.0, 'tax_code' => 'SK-REDUCED']]);
    $close = $line(['lineTaxData' => ['tax_rate' => 23.0004]]);
    $without = $line(['lineTaxData' => null]);
    $mismatch = azohoCatch(fn () => $line(['lineTaxData' => ['tax_rate' => 20.0]]));
    $unlisted = azohoCatch(fn () => $line(['taxClass' => 'reduced', 'lineTaxData' => ['tax_rate' => 10.0]]));
    $exempt = $line(['customerKind' => CustomerKind::B2B_EU, 'lineTaxData' => ['tax_rate' => 0.0]]);
    $exemptMismatch = azohoCatch(fn () => $line(['customerKind' => CustomerKind::B2B_EU, 'lineTaxData' => ['tax_rate' => 23.0]]));

    expect([$ok->mappingKey, $close->taxId, $without->taxId, $exempt->taxExemptionId])->toBe(['azoho.tax[SK|standard|b2c|*]', 't-23', 't-23', 'ex-1'])
        ->and($mismatch)->toBeInstanceOf(ValidationException::class)
        ->and($mismatch->errorCode)->toBe('azoho.tax.rate_mismatch')
        ->and($mismatch->context)->toMatchArray(['mapping_key' => 'azoho.tax[SK|standard|b2c|*]', 'tax_id' => 't-23', 'line_rate' => 20.0, 'zoho_rate' => 23.0])
        ->and($unlisted->errorCode)->toBe('azoho.tax.rate_mismatch')
        ->and($unlisted->context)->toMatchArray(['mapping_key' => 'azoho.tax[SK|*|b2c|*]', 'zoho_rate' => null])
        ->and($exemptMismatch->context['zoho_rate'])->toBe(0.0);
});

it('classifies customers by b2b_detection', function (array $tax, array $customer, string $billing, CustomerKind $expected) {
    $order = azohoOrder(['customer' => ['type' => 'company'] + $customer, 'billing' => ['country' => $billing]]);

    expect(($this->contexts)(['tax' => $tax])->forOrder($order, $this->connection)['document']->customerKind)->toBe($expected);
})->with([
    'never, with a VAT id' => [['b2b_detection' => 'never'], ['vatId' => 'CZ12345678', 'vatValidated' => true], 'CZ', CustomerKind::B2C],
    'vat_present, domestic' => [['b2b_detection' => 'vat_present'], ['vatId' => 'SK2020000000'], 'SK', CustomerKind::B2B_DOMESTIC],
    'vat_present, EU' => [['b2b_detection' => 'vat_present'], ['vatId' => 'CZ12345678'], 'CZ', CustomerKind::B2B_EU],
    'vat_present, non-EU' => [['b2b_detection' => 'vat_present'], ['vatId' => 'GB123456789'], 'GB', CustomerKind::B2B_NON_EU],
    'vat_present, no VAT id' => [['b2b_detection' => 'vat_present'], ['company' => 'Firma s.r.o.'], 'CZ', CustomerKind::B2C],
    'vat_present, own EU list' => [['b2b_detection' => 'vat_present', 'eu_countries' => ['SK']], ['vatId' => 'CZ12345678'], 'CZ', CustomerKind::B2B_NON_EU],
    'vat_validated, validated' => [['b2b_detection' => 'vat_validated'], ['vatId' => 'CZ12345678', 'vatValidated' => true], 'CZ', CustomerKind::B2B_EU],
    'vat_validated, not validated' => [['b2b_detection' => 'vat_validated'], ['vatId' => 'CZ12345678', 'vatValidated' => false], 'CZ', CustomerKind::B2C],
    'vat_validated, no flag' => [['b2b_detection' => 'vat_validated'], ['vatId' => 'CZ12345678'], 'CZ', CustomerKind::B2C],
    'vat_validated, flag without VAT id' => [['b2b_detection' => 'vat_validated'], ['vatValidated' => true], 'CZ', CustomerKind::B2C],
]);

it('reads the validated flag from a configured path, strictly true', function () {
    $contexts = ($this->contexts)(['tax' => ['b2b_detection' => 'vat_validated', 'vat_validated_path' => 'meta.vies_valid']]);
    $order = fn (mixed $flag) => azohoOrder(['customer' => ['type' => 'company', 'vatId' => ' cz 1234 5678 ', 'vatValidated' => true], 'billing' => ['country' => 'CZ'], 'meta' => ['vies_valid' => $flag]]);
    $context = $contexts->forOrder($order(true), $this->connection)['document'];

    expect([$context->customerKind, $context->customerTaxId, $context->customerTaxIdValidated])->toBe([CustomerKind::B2B_EU, 'CZ12345678', true])
        ->and($contexts->forOrder($order('1'), $this->connection)['document']->customerKind)->toBe(CustomerKind::B2C)
        ->and(($this->contexts)(['tax' => ['b2b_detection' => 'vat_validated', 'vat_validated_path' => 'user_info.vies']])
            ->forOrder(azohoOrder(['customer' => ['type' => 'company', 'vatId' => 'CZ1'], 'billing' => ['country' => 'CZ'], 'contact' => ['vies' => true]]), $this->connection)['document']->customerKind)
        ->toBe(CustomerKind::B2B_EU);
});

it('refuses a B2B customer without a billing country and an unknown detection mode', function () {
    $order = azohoOrder(['customer' => ['type' => 'company', 'vatId' => 'CZ12345678'], 'billing' => null]);

    expect(azohoCatch(fn () => ($this->contexts)(['tax' => ['b2b_detection' => 'vat_present']])->forOrder($order, $this->connection))->errorCode)->toBe(MappingException::COUNTRY)
        ->and(azohoCatch(fn () => ($this->contexts)(['tax' => ['b2b_detection' => 'always']])->forOrder($order, $this->connection))->errorCode)->toBe(TaxMappingException::UNMAPPED)
        ->and(($this->contexts)()->forOrder($order, $this->connection)['document']->customerCountry)->toBe('');
});

it('needs the organization country', function () {
    $bare = azohoConnection('shop-bare');

    expect(azohoCatch(fn () => ($this->contexts)()->forOrder(azohoOrder(), $bare))->errorCode)->toBe(ConfigurationException::ORGANIZATION);
});

it('checks every decision for consistency', function () {
    $validator = fn (array $package = []) => new TaxDecisionValidator(taxPackage($package), $this->clock);
    $decision = fn (?string $taxId, ?string $exemption = null, ?string $reason = null) => new TaxDecision($taxId, $exemption, $reason, null, 'azoho.tax[*|*|*|*]', 'test');
    $stale = azohoConnection('shop-stale', ['org_snapshot' => ['fetched_at' => '2026-12-06T11:00:00+00:00'] + TAX_SNAPSHOT]);
    $noSnapshot = azohoConnection('shop-nosnap');

    $incomplete = azohoCatch(fn () => $validator()->check($decision(null), $this->connection, ['line' => 'l1']));
    $unknown = azohoCatch(fn () => $validator()->check($decision('t-99'), $this->connection));
    $zero = azohoCatch(fn () => $validator()->check($decision('t-0'), $this->connection));

    expect($incomplete->errorCode)->toBe(TaxMappingException::INCOMPLETE)
        ->and($incomplete->context)->toMatchArray(['mapping_key' => 'azoho.tax[*|*|*|*]', 'decided_by' => 'test', 'line' => 'l1'])
        ->and($unknown->errorCode)->toBe(TaxMappingException::UNKNOWN_TAX_ID)
        ->and($unknown)->toBeInstanceOf(MappingException::class)
        ->and($zero->errorCode)->toBe(TaxMappingException::INCOMPLETE)
        ->and($validator()->check($decision('t-0', null, 'Reverse charge'), $this->connection)->taxId)->toBe('t-0')
        ->and($validator(['tax' => ['require_reason_for_zero' => false]])->check($decision('t-0'), $this->connection)->taxId)->toBe('t-0')
        ->and($validator()->check($decision(null, 'ex-1'), $this->connection)->taxExemptionId)->toBe('ex-1')
        ->and($validator()->check($decision(null, null, 'Not a VAT payer'), $this->connection)->exemptionReason)->toBe('Not a VAT payer')
        ->and($validator()->check($decision('t-99'), $stale)->taxId)->toBe('t-99')
        ->and($validator()->check($decision('t-99'), $noSnapshot)->taxId)->toBe('t-99');
});

it('resolves the document from a document row or from the regime row, with placeholders', function () {
    ($this->tax)('*|*|b2b_eu|*', ['tax_id' => 't-0', 'exemption_reason' => 'Reverse charge', 'prices_include_tax' => false, 'document' => [
        'vat_treatment' => 'eu_vat_registered',
        'notes_append' => 'Reverse charge: {customer_tax_id} ({customer_country}), supplier in {tax_country}.',
        'contact_fields' => ['vat_reg_no' => '{customer_tax_id}', 'country_code' => '{customer_country}', 'empty' => '{customer_tax_id}', 'nested' => ['x']],
    ]]);
    ($this->tax)('SK|*|b2c|document', ['document' => ['place_of_supply' => 'SK', 'tax_treatment' => 'domestic', 'tax_exemption_id' => 'ex-doc']]);
    $resolver = ($this->resolver)();

    $eu = $resolver->resolveDocument(($this->context)(['customerKind' => CustomerKind::B2B_EU, 'customerCountry' => 'CZ', 'customerTaxId' => 'CZ12345678']));
    $noId = $resolver->resolveDocument(($this->context)(['customerKind' => CustomerKind::B2B_EU, 'customerCountry' => 'CZ']));
    $b2c = $resolver->resolveDocument(($this->context)());
    $missing = azohoCatch(fn () => $resolver->resolveDocument(($this->context)(['customerKind' => CustomerKind::B2B_NON_EU])));

    expect([$eu->mappingKey, $eu->pricesIncludeTax, $eu->vatTreatment])->toBe(['azoho.tax[*|*|b2b_eu|*]', false, 'eu_vat_registered'])
        ->and($eu->notesAppend)->toBe('Reverse charge: CZ12345678 (CZ), supplier in SK.')
        ->and($eu->contactFields)->toBe(['vat_reg_no' => 'CZ12345678', 'country_code' => 'CZ', 'empty' => 'CZ12345678'])
        ->and($noId->contactFields)->toBe(['country_code' => 'CZ'])
        ->and([$b2c->mappingKey, $b2c->pricesIncludeTax, $b2c->placeOfSupply, $b2c->taxTreatment, $b2c->taxExemptionId, $b2c->contactFields])
        ->toBe(['azoho.tax[SK|*|b2c|document]', true, 'SK', 'domestic', 'ex-doc', []])
        ->and($missing->errorCode)->toBe(TaxMappingException::UNMAPPED)
        ->and($missing->context['tried'])->toBe(['SK|*|b2b_non_eu|document', '*|*|b2b_non_eu|document', '*|*|*|document', 'SK|*|b2b_non_eu|*', '*|*|b2b_non_eu|*', '*|*|*|*']);
});

it('lets the shop decide inclusive prices only with trust_source_inclusive, else logs the drift', function () {
    ($this->tax)('*|*|*|document', ['prices_include_tax' => true]);
    $logger = azohoLogger();
    $context = ($this->context)(['lineTaxData' => ['prices_include_tax' => false]]);

    $kept = (new MappedTaxResolver(new ZohoConnections(azohoConnections()), $this->mappings, taxPackage(), $logger))->resolveDocument($context);
    $trusted = ($this->resolver)(['tax' => ['trust_source_inclusive' => true]])->resolveDocument($context);
    $default = ($this->resolver)(['prices_include_tax' => false])->resolveDocument(($this->context)());

    expect($kept->pricesIncludeTax)->toBeTrue()
        ->and($trusted->pricesIncludeTax)->toBeFalse()
        ->and($default->pricesIncludeTax)->toBeTrue()
        ->and($logger->records[0]['message'])->toContain('drift')
        ->and($logger->records[0]['context'])->toMatchArray(['mapping_key' => 'azoho.tax[*|*|*|document]', 'shop' => false, 'mapping' => true]);
});

it('takes prices_include_tax from the package when the mapping omits it', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);

    expect(($this->resolver)(['prices_include_tax' => false])->resolveDocument(($this->context)())->pricesIncludeTax)->toBeFalse()
        ->and(($this->resolver)()->resolveDocument(($this->context)())->pricesIncludeTax)->toBeTrue();
});

it('refuses a mapping that is not a tax target object', function () {
    ($this->tax)('*|*|*|*', ['t-23']);

    $e = azohoCatch(fn () => ($this->resolver)()->resolveLine(($this->context)()));

    expect([$e->errorCode, $e->context['mapping_key']])->toBe([TaxMappingException::INCOMPLETE, 'azoho.tax[*|*|*|*]']);
});

it('resolves an order: lines with their class and kind, shipping and the document', function () {
    azohoMapping(MappingDomains::TAX_CLASS, 'sku:BOOK-1', 'reduced', $this->connection->id());
    azohoMapping(MappingDomains::TAX_CLASS, 'default', 'standard');
    ($this->tax)('SK|reduced|b2c|*', ['tax_id' => 't-10']);
    ($this->tax)('SK|standard|b2c|*', ['tax_id' => 't-23']);
    ($this->tax)('SK|*|b2c|shipping', ['tax_id' => 't-23', 'tax_treatment_code' => 'ship']);
    ($this->tax)('SK|standard|b2c|service', ['tax_id' => 't-0', 'exemption_reason' => 'Exempt service']);
    ($this->tax)('*|*|*|document', ['prices_include_tax' => true]);
    $order = azohoOrder([
        'lines' => [
            azohoLine(['taxRate' => '23', 'taxCode' => 'STD', 'taxNet' => new Money(8130, 'EUR'), 'taxGross' => new Money(10000, 'EUR'), 'taxAmount' => new Money(1870, 'EUR'), 'pricesIncludeTax' => true]),
            azohoLine(['lineKey' => 'l2', 'sku' => 'BOOK-1', 'productSku' => 'BOOK-1', 'productId' => 9, 'lineTotal' => new Money(1100, 'EUR'), 'taxRate' => '10']),
            azohoLine(['lineKey' => '3', 'sku' => 'INSTALL', 'productSku' => 'INSTALL', 'productId' => 11, 'requiresShipping' => false]),
        ],
        'totals' => new \Elcreator\aFina\Commerce\OrderTotals(shippingNet: new Money(400, 'EUR'), shippingGross: new Money(492, 'EUR'), shippingTaxRate: '23', pricesIncludeTax: true),
        'shipping' => ['country' => 'Slovensko'],
    ]);

    $result = ($this->taxes)()->resolve($order, $this->connection);
    $l1 = $result->lineContexts['l1'];

    expect(array_map(fn (TaxDecision $d) => $d->taxId, $result->lines))->toBe(['l1' => 't-23', 'l2' => 't-10', 3 => 't-0'])
        ->and([$result->taxClass('l1'), $result->taxClass('l2'), $result->taxClass('3')])->toBe(['standard', 'reduced', 'standard'])
        ->and([$l1->lineKind, $result->lineContexts['3']->lineKind])->toBe([LineKind::PRODUCT, LineKind::SERVICE])
        ->and($l1->lineTaxData)->toBe(['tax_rate' => 23.0, 'tax_code' => 'STD', 'net' => '81.30', 'gross' => '100.00', 'tax_amount' => '18.70', 'prices_include_tax' => true])
        ->and([$l1->amount, $l1->sku, $l1->productId, $l1->localType, $l1->localId, $l1->connectionKey])->toBe(['100.00', 'WF-RO-500', '7', 'commerce.order_line', '813/l1', 'shop-tax'])
        ->and($l1->taxPointDate->format('Y-m-d'))->toBe('2026-12-07')
        ->and($result->lineContexts['l2']->amount)->toBe('11.00')
        ->and([$result->shipping?->taxTreatmentCode, $result->shippingContext?->amount, $result->shippingContext?->lineTaxData])
        ->toBe(['ship', '4.92', ['tax_rate' => 23.0, 'net' => '4.00', 'gross' => '4.92', 'prices_include_tax' => true]])
        ->and($result->shippingContext?->shipToCountry)->toBeNull()
        ->and([$result->document->mappingKey, $result->customerKind(), $result->documentContext->amount])->toBe(['azoho.tax[*|*|*|document]', CustomerKind::B2C, '121.00']);
});

it('builds no shipping context for a services-only order or a free delivery', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    $totals = new \Elcreator\aFina\Commerce\OrderTotals(shippingGross: new Money(492, 'EUR'));

    expect(($this->taxes)()->resolve(azohoOrder(['totals' => $totals, 'deliveryRequired' => false]), $this->connection)->shipping)->toBeNull()
        ->and(($this->taxes)()->resolve(azohoOrder(['totals' => new \Elcreator\aFina\Commerce\OrderTotals(shippingGross: new Money(0, 'EUR'))]), $this->connection)->shipping)->toBeNull()
        ->and(($this->taxes)()->resolve(azohoOrder(['shipping' => ['cost' => '3.50']]), $this->connection)->shippingContext?->amount)->toBe('3.50')
        ->and(($this->taxes)()->resolve(azohoOrder(), $this->connection)->shipping)->toBeNull();
});

it('taxes a validated EU business by reverse charge and an OSS consumer at the destination', function () {
    ($this->tax)('*|*|b2b_eu|*', ['tax_id' => 't-0', 'exemption_reason' => 'Reverse charge', 'document' => ['contact_fields' => ['vat_reg_no' => '{customer_tax_id}']]]);
    ($this->tax)('CZ|*|b2c|*', ['tax_id' => 't-cz21']);
    $package = ['tax' => ['b2b_detection' => 'vat_validated', 'country_strategy' => 'ship_to_then_billing']];
    $line = [azohoLine()];
    azohoMapping(MappingDomains::COUNTRY, 'česko', 'CZ', $this->connection->id());

    $b2b = ($this->taxes)($package)->resolve(azohoOrder(['lines' => $line, 'customer' => ['type' => 'company', 'vatId' => 'CZ12345678', 'vatValidated' => true], 'billing' => ['country' => 'CZ']]), $this->connection);
    $oss = ($this->taxes)($package)->resolve(azohoOrder(['lines' => $line, 'customer' => ['type' => 'company', 'vatId' => 'CZ12345678'], 'shipping' => ['country' => 'Česko']]), $this->connection);

    expect([$b2b->lines['l1']->taxId, $b2b->lines['l1']->exemptionReason, $b2b->document->contactFields])->toBe(['t-0', 'Reverse charge', ['vat_reg_no' => 'CZ12345678']])
        ->and([$oss->customerKind(), $oss->documentContext->shipToCountry, $oss->lines['l1']->taxId])->toBe([CustomerKind::B2C, 'CZ', 't-cz21']);
});

it('stops on an unmappable delivery country only when a strategy reads it', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    $order = azohoOrder(['lines' => [azohoLine()], 'shipping' => ['country' => 'Atlantis']]);

    expect(($this->taxes)()->resolve($order, $this->connection)->documentContext->shipToCountry)->toBeNull()
        ->and(azohoCatch(fn () => ($this->taxes)(['tax' => ['country_strategy' => 'ship_to_then_billing']])->resolve($order, $this->connection))->errorCode)->toBe(MappingException::COUNTRY);
});

it('checks the line decisions of the order before anything is sent', function () {
    ($this->tax)('*|*|*|document', ['prices_include_tax' => true]);
    ($this->tax)('SK|*|b2c|*', ['tax_id' => 't-99']);
    $order = azohoOrder(['lines' => [azohoLine()]]);

    $e = azohoCatch(fn () => ($this->taxes)()->resolve($order, $this->connection));

    expect($e->errorCode)->toBe(TaxMappingException::UNKNOWN_TAX_ID)
        ->and($e->context)->toMatchArray(['mapping_key' => 'azoho.tax[SK|*|b2c|*]', 'line' => 'l1', 'tax_id' => 't-99']);
});

it('enumerates the requirements from the mappings only', function () {
    azohoMapping(MappingDomains::TAX_CLASS, 'default', 'standard', $this->connection->id());
    ($this->tax)('SK|standard|b2c|*', ['tax_id' => 't-23']);
    ($this->tax)('SK|*|b2c|shipping', ['document' => []]);
    ($this->tax)('CZ|*|b2c|*', ['tax_id' => 't-cz21']);
    ($this->tax)('*|*|*|document', ['prices_include_tax' => true], '');

    $rows = ($this->resolver)()->describeRequirements($this->connection);
    $status = [];

    foreach ($rows as $row) {
        $status["{$row['country']}|{$row['tax_class']}|{$row['customer_kind']}|{$row['line_kind']}"] = $row['status'];
    }

    $validated = ($this->resolver)(['tax' => ['b2b_detection' => 'vat_validated'], 'readiness' => ['countries' => ['SK']]])->describeRequirements($this->connection);

    expect($status)->toBe([
        'SK|standard|b2c|product' => 'ok',
        'SK|standard|b2c|service' => 'ok',
        'SK||b2c|shipping' => 'incomplete',
        'SK||b2c|document' => 'ok',
        'CZ|standard|b2c|product' => 'ok',
        'CZ|standard|b2c|service' => 'ok',
        'CZ||b2c|shipping' => 'ok',
        'CZ||b2c|document' => 'ok',
    ])
        ->and($rows[0])->toBe(['country' => 'SK', 'tax_class' => 'standard', 'customer_kind' => 'b2c', 'line_kind' => 'product', 'mapping_key' => 'azoho.tax[SK|standard|b2c|*]', 'status' => 'ok'])
        ->and(count($validated))->toBe(16)
        ->and(array_count_values(array_column($validated, 'status')))->toBe(['ok' => 6, 'incomplete' => 1, 'unmapped' => 9]);
});

/** A project resolver standing in for a tax engine: one fixed decision per line. */
function taxEngine(?string $taxId): TaxResolverInterface
{
    return new class ($taxId) implements TaxResolverInterface {
        public array $asked = [];

        public function __construct(private readonly ?string $taxId)
        {
        }

        public function resolveDocument(TaxContext $context): DocumentTaxDecision
        {
            return new DocumentTaxDecision(false, null, null, null, null, null, [], 'engine:document', 'engine');
        }

        public function resolveLine(TaxContext $context): TaxDecision
        {
            $this->asked[] = $context->lineKind->value;

            return new TaxDecision($this->taxId, null, null, null, 'engine:line', 'engine');
        }

        public function describeRequirements(ConnectionInterface $connection): array
        {
            return [];
        }
    };
}

it('binds MappedTaxResolver by default', function () {
    (new aZohoServiceProvider(Container::getInstance()))->register();

    expect(Container::getInstance()->make(TaxResolverInterface::class))->toBeInstanceOf(MappedTaxResolver::class)
        ->and(Container::getInstance()->make(OrderTaxes::class)->resolver())->toBeInstanceOf(MappedTaxResolver::class);
});

it('honours a project resolver bound after or before aZoho, and still checks its decisions', function (bool $before) {
    $app = Container::getInstance();
    $engine = taxEngine('t-23');

    if ($before) {
        $app->singleton(TaxResolverInterface::class, fn () => $engine);
    }

    (new aZohoServiceProvider($app))->register();

    if (!$before) {
        $app->singleton(TaxResolverInterface::class, fn () => $engine);
    }

    $order = azohoOrder(['lines' => [azohoLine()], 'shipping' => ['cost' => '3.50']]);
    $result = $app->make(OrderTaxes::class)->resolve($order, $this->connection);
    $incomplete = azohoCatch(fn () => (new OrderTaxes(taxEngine(null), ($this->contexts)(), new TaxDecisionValidator(taxPackage(), $this->clock)))->resolve($order, $this->connection));
    $unknown = azohoCatch(fn () => (new OrderTaxes(taxEngine('t-404'), ($this->contexts)(), new TaxDecisionValidator(taxPackage(), $this->clock)))->resolve($order, $this->connection));

    expect([$result->lines['l1']->decidedBy, $result->shipping?->mappingKey, $result->document->decidedBy, $result->document->pricesIncludeTax])->toBe(['engine', 'engine:line', 'engine', false])
        ->and($engine->asked)->toBe(['product', 'shipping'])
        ->and([$incomplete->errorCode, $incomplete->context['decided_by'], $incomplete->context['line']])->toBe([TaxMappingException::INCOMPLETE, 'engine', 'l1'])
        ->and($unknown->errorCode)->toBe(TaxMappingException::UNKNOWN_TAX_ID);
})->with(['bound after aZoho' => false, 'bound before aZoho' => true]);

it('resolves a whole order under the services reference config (per_tax_class without a default entry)', function () {
    $package = [
        'items' => ['product_type_default' => 'service'],
        'tax' => ['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['service' => 'org_country', 'electronic_service' => 'billing']],
    ];
    azohoMapping(MappingDomains::TAX_CLASS, 'default', 'service', $this->connection->id());
    azohoMapping(MappingDomains::TAX_CLASS, 'sku:EBOOK', 'electronic_service', $this->connection->id());
    ($this->tax)('SK|service|b2c|*', ['tax_id' => 't-23']);
    ($this->tax)('CZ|electronic_service|b2c|*', ['tax_id' => 't-cz21']);
    ($this->tax)('SK|*|b2c|shipping', ['tax_id' => 't-10']);
    ($this->tax)('SK|*|b2c|document', ['prices_include_tax' => true]);
    $order = azohoOrder([
        'lines' => [azohoLine(), azohoLine(['lineKey' => 'l2', 'sku' => 'EBOOK', 'productSku' => 'EBOOK'])],
        'billing' => ['country' => 'CZ'],
        'shipping' => ['cost' => '2.00'],
    ]);

    $result = ($this->taxes)($package)->resolve($order, $this->connection);

    expect([$result->lines['l1']->taxId, $result->lines['l2']->taxId, $result->shipping?->taxId, $result->document->mappingKey])
        ->toBe(['t-23', 't-cz21', 't-10', 'azoho.tax[SK|*|b2c|document]'])
        ->and([$result->lineContexts['l1']->lineKind, $result->lineContexts['l2']->lineKind])->toBe([LineKind::SERVICE, LineKind::SERVICE]);
});

it('takes the line kind from the item product type as the item resolver does', function () {
    azohoMapping(MappingDomains::TAX_CLASS, 'sku:INSTALL', 'service', $this->connection->id());
    $order = azohoOrder(['lines' => [azohoLine(), azohoLine(['lineKey' => 'l2', 'sku' => 'INSTALL', 'productSku' => 'INSTALL'])]]);

    $lines = ($this->contexts)(['items' => ['product_type_by_tax_class' => ['service' => 'digital_service']]])->forOrder($order, $this->connection)['lines'];

    expect([$lines['l1']->lineKind, $lines['l2']->lineKind])->toBe([LineKind::PRODUCT, LineKind::SERVICE]);
});

it('refuses an unknown line data mode instead of guessing one', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);

    $e = azohoCatch(fn () => ($this->resolver)(['tax' => ['line_data_mode' => 'verfy']])->resolveLine(($this->context)()));

    expect([$e->errorCode, $e->context])->toBe([TaxMappingException::UNMAPPED, ['setting' => 'tax.line_data_mode']]);
});

it('tells the import which tax keys a lookup can reach', function (string $key, bool $reachable) {
    expect(MappingDomains::taxKeyReachable($key))->toBe($reachable);
})->with([
    ['SK|standard|b2c|product', true],
    ['*|standard|b2b_eu|*', true],
    ['*|*|*|*', true],
    ['SK|*|b2c|document', true],
    ['*|*|*|document', true],
    ['SK|*|*|shipping', false],
    ['*|*|*|advance', false],
    ['*|*|b2c|shipping', false],
    ['*|standard|b2c|product', false],
    ['SK|standard|b2c|document', false],
]);

it('picks line and shipping amounts by the resolved document decision, not by the shop flag (review)', function () {
    ($this->tax)('*|*|*|document', ['prices_include_tax' => false]);
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    $order = azohoOrder([
        'lines' => [azohoLine(['taxNet' => new Money(8130, 'EUR'), 'taxGross' => new Money(10000, 'EUR'), 'pricesIncludeTax' => true])],
        'totals' => new \Elcreator\aFina\Commerce\OrderTotals(shippingNet: new Money(400, 'EUR'), shippingGross: new Money(492, 'EUR'), pricesIncludeTax: true),
    ]);

    $mapped = ($this->taxes)()->resolve($order, $this->connection);
    $engine = (new OrderTaxes(taxEngine('t-23'), ($this->contexts)(), new TaxDecisionValidator(taxPackage(), $this->clock)))->resolve($order, $this->connection);

    expect([$mapped->document->pricesIncludeTax, $mapped->lineContexts['l1']->amount, $mapped->shippingContext?->amount])->toBe([false, '81.30', '4.00'])
        ->and([$engine->lineContexts['l1']->amount, $engine->shippingContext?->amount])->toBe(['81.30', '4.00'])
        ->and($mapped->lineContexts['l1']->lineTaxData['prices_include_tax'])->toBeTrue();
});

it('stops on an unmappable delivery country only when a context of this order reads it (review)', function (array $tax, ?string $defaultClass, bool $stops) {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    azohoMapping(MappingDomains::TAX_CLASS, 'sku:EBOOK', 'electronic_service', $this->connection->id());

    if ($defaultClass !== null) {
        azohoMapping(MappingDomains::TAX_CLASS, 'default', $defaultClass, $this->connection->id());
    }

    $order = azohoOrder(['lines' => [azohoLine()], 'shipping' => ['country' => 'Atlantis']]);
    $ebook = azohoOrder(['lines' => [azohoLine(['sku' => 'EBOOK', 'productSku' => 'EBOOK'])], 'shipping' => ['country' => 'Atlantis']]);
    $run = fn ($o) => ($this->taxes)(['tax' => $tax])->resolve($o, $this->connection);

    if ($stops) {
        expect(azohoCatch(fn () => $run($ebook))->errorCode)->toBe(MappingException::COUNTRY);
    } else {
        expect($run($ebook)->documentContext->shipToCountry)->toBeNull();
    }

    expect($run($order)->documentContext->shipToCountry)->toBeNull();
})->with([
    'flat strategy ignores the class map' => [['country_strategy' => 'org_country', 'country_strategy_by_class' => ['electronic_service' => 'ship_to_then_billing']], null, false],
    'no class of the order uses it' => [['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['default' => 'org_country', 'gift' => 'ship_to_then_billing']], null, false],
    'a line class uses it' => [['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['default' => 'org_country', 'electronic_service' => 'ship_to_then_billing']], null, true],
]);

it('stops on an unmappable delivery country when the document class reads it (review)', function () {
    ($this->tax)('*|*|*|*', ['tax_id' => 't-23']);
    azohoMapping(MappingDomains::TAX_CLASS, 'default', 'gift', $this->connection->id());
    azohoMapping(MappingDomains::TAX_CLASS, 'sku:WF-RO-500', 'standard', $this->connection->id());
    $order = azohoOrder(['lines' => [azohoLine()], 'shipping' => ['country' => 'Atlantis']]);

    $e = azohoCatch(fn () => ($this->taxes)(['tax' => ['country_strategy' => 'per_tax_class', 'country_strategy_by_class' => ['standard' => 'org_country', 'gift' => 'ship_to_then_billing']]])->resolve($order, $this->connection));

    expect($e->errorCode)->toBe(MappingException::COUNTRY);
});
