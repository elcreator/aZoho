<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Commerce\ShippingMethod;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\TaxMappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->build = fn ($order, array $package = [], ?Dispatcher $events = null, ...$more) => azohoInvoiceBuilder($this->services, $package, $events)
        ->build($order, $this->connection, new DateTimeImmutable('2026-12-10T23:30:00Z'), ...$more);
    $this->eur = fn (int $minor) => new Money($minor, 'EUR');
});

it('builds the invoice of an order with gross prices and shipping as a line', function () {
    $order = azohoSimpleOrder(['shippingMethod' => new ShippingMethod('courier', 'DPD courier')]);
    $draft = ($this->build)($order);

    expect($draft->payload)->toMatchArray([
        'currency_id' => '9000000000101',
        'reference_number' => 'DEMO-813',
        'date' => '2026-12-07',
        'due_date' => '2026-12-21',
        'is_inclusive_tax' => true,
    ])
        ->and($draft->payload)->not->toHaveKeys(['invoice_number', 'exchange_rate', 'adjustment', 'notes', 'template_id'])
        ->and($draft->query)->toBe([])
        ->and($this->fake->record('contacts', $draft->customerId())['email'])->toBe('jana@example.test')
        ->and($draft->payload['line_items'])->toHaveCount(2)
        ->and($draft->payload['line_items'][0])->toMatchArray(['name' => 'Water filter RO 500', 'quantity' => 1.0, 'rate' => 100.0, 'tax_id' => '9000000000111', 'item_order' => 1])
        ->and($this->fake->record('items', $draft->payload['line_items'][0]['item_id'])['sku'])->toBe('WF-RO-500')
        ->and($draft->payload['line_items'][1])->toBe(['item_id' => AZOHO_SHIPPING_ITEM, 'name' => 'DPD courier', 'quantity' => 1.0, 'rate' => 23.0, 'tax_id' => '9000000000111', 'item_order' => 2])
        ->and($draft->orderTotal)->toBe('123.00');
});

it('names shipping and rounding in the order language and takes their service item', function () {
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->connection->id());
    azohoMapping(MappingDomains::ACCOUNT, 'shipping', '777', $this->connection->id());
    $package = ['shipping' => ['line_name' => ['sk' => 'Doprava', 'en' => 'Delivery']], 'rounding' => ['label' => ['en' => 'Rounding']]];
    $draft = ($this->build)(azohoSimpleOrder(['total' => ($this->eur)(12302)]), $package);

    expect($draft->payload['line_items'][1])->toMatchArray(['item_id' => '777', 'name' => 'Doprava'])
        ->and($draft->payload['adjustment'])->toBe(0.02)
        ->and($draft->payload['adjustment_description'])->toBe('Rounding');
});

it('sends shipping as the document charge in that mode and none when nothing is delivered', function () {
    $charge = ($this->build)(azohoSimpleOrder(), ['shipping' => ['mode' => 'shipping_charge']])->payload;
    $service = ($this->build)(azohoSimpleOrder(['deliveryRequired' => false, 'total' => ($this->eur)(10000)]))->payload;

    expect($charge['line_items'])->toHaveCount(1)
        ->and($charge['shipping_charge'])->toBe(23.0)
        ->and($charge['shipping_charge_tax_id'])->toBe('9000000000111')
        ->and($service['line_items'])->toHaveCount(1)
        ->and($service)->not->toHaveKey('shipping_charge');
});

it('stops an order with paid delivery that has no shipping item, before anything is created in Zoho', function () {
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->connection->id());
    $e = azohoCatch(fn () => ($this->build)(azohoSimpleOrder()));

    expect($e)->toBeInstanceOf(MappingException::class)
        ->and($e->errorCode)->toBe(MappingException::SHIPPING)
        ->and($this->fake->writes())->toBe([])
        // The charge field of the document needs no item, unless the tax of shipping forces a line.
        ->and(($this->build)(azohoSimpleOrder(), ['shipping' => ['mode' => 'shipping_charge']])->payload['shipping_charge'])->toBe(23.0);

    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_exemption_id' => '555', 'exemption_reason' => 'Exempt'], $this->connection->id());
    expect(azohoCatch(fn () => ($this->build)(azohoSimpleOrder(), ['shipping' => ['mode' => 'shipping_charge']]))->errorCode)->toBe(MappingException::SHIPPING);
});

it('makes no line of free delivery and needs no shipping item for it', function (?ShippingMethod $method, ?bool $required, array $shipping) {
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->connection->id());
    $order = fn (array $o) => azohoSimpleOrder($o + ['total' => ($this->eur)(10000)]);
    $payload = ($this->build)($order(['shippingMethod' => $method, 'deliveryRequired' => $required, 'shipping' => $shipping]))->payload;
    $plain = ($this->build)($order(['shippingMethod' => null, 'deliveryRequired' => false, 'shipping' => []]))->payload;

    // Nothing but the goods, taxed as without a delivery method.
    expect($payload['line_items'])->toHaveCount(1)->toBe($plain['line_items'])
        ->and($payload)->not->toHaveKeys(['shipping_charge', 'shipping_charge_tax_id', 'adjustment']);
})->with([
    'electronic' => [new ShippingMethod('electronic', 'Electronically'), false, ['cost' => '0']],
    'electronic, an order of an older aFina' => [null, false, ['cost' => '0']],
    'free pickup' => [new ShippingMethod('pickup', 'Pickup'), true, ['cost' => '0.00']],
]);

it('refuses an order that does not add up before anything is created in Zoho', function () {
    $e = azohoCatch(fn () => ($this->build)(azohoSimpleOrder(['total' => ($this->eur)(11000)])));

    expect($e)->toBeInstanceOf(ValidationException::class)
        ->and($e->errorCode)->toBe(ValidationException::COST_MISMATCH)
        ->and($e->context)->toMatchArray(['order_total' => '110.00', 'lines_total' => '123.00', 'difference' => '-13.00'])
        ->and($this->fake->writes())->toBe([]);
});

it('accepts a gap of one cent per line, at most five cents', function (int $lines, int $gap, bool $fits) {
    $order = azohoOrder([
        'lines' => array_map(fn (int $i) => azohoLine(['lineKey' => 'l' . $i, 'sku' => 'S' . $i, 'productSku' => 'S' . $i]), range(1, $lines)),
        'total' => ($this->eur)(10000 * $lines + $gap),
    ]);

    if ($fits) {
        expect(($this->build)($order)->payload['adjustment'])->toBe($gap / 100);
    } else {
        expect(azohoCatch(fn () => ($this->build)($order))->errorCode)->toBe(ValidationException::COST_MISMATCH);
    }
})->with([[1, 1, true], [1, 2, false], [3, -3, true], [8, 5, true], [8, 6, false]]);

it('closes a larger gap with an adjustment line and its own tax when allowed', function () {
    azohoMapping(MappingDomains::ACCOUNT, 'adjustment', '778', $this->connection->id());
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|adjustment', ['tax_id' => '9000000000112'], $this->connection->id());
    $lines = ($this->build)(azohoSimpleOrder(['total' => ($this->eur)(11000)]), ['cost_mismatch' => ['policy' => 'adjustment_line']])->payload['line_items'];

    expect($lines[2])->toBe(['item_id' => '778', 'name' => 'Adjustment', 'quantity' => 1.0, 'rate' => -13.0, 'tax_id' => '9000000000112', 'item_order' => 3]);
});

it('uses the net prices the shop stored on a net document', function () {
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => '9000000000111', 'document' => ['prices_include_tax' => false]], $this->connection->id());
    $package = ['prices_include_tax' => false];
    $line = azohoLine(['quantity' => '2', 'unitPrice' => ($this->eur)(12300), 'unitPriceGross' => ($this->eur)(12300), 'unitPriceNet' => ($this->eur)(10000), 'pricesIncludeTax' => false]);
    $draft = ($this->build)(azohoOrder(['lines' => [$line], 'total' => ($this->eur)(24600)]), $package);

    expect($draft->payload['is_inclusive_tax'])->toBeFalse()
        ->and($draft->payload['line_items'][0]['rate'])->toBe(100.0)
        ->and($draft->payload)->not->toHaveKey('adjustment');
});

it('refuses a net price on a gross document instead of invoicing it as gross', function () {
    $line = azohoLine(['pricesIncludeTax' => false]);
    $shipping = azohoSimpleOrder(['shipping' => [], 'totals' => new OrderTotals(shippingNet: ($this->eur)(2300), pricesIncludeTax: false), 'lines' => [azohoLine(['pricesIncludeTax' => true])]]);
    // The shop's own flag would make the document net; the project insists on gross.
    $package = ['tax' => ['trust_source_inclusive' => false], 'prices_include_tax' => true];

    expect(azohoCatch(fn () => ($this->build)(azohoOrder(['lines' => [$line], 'total' => ($this->eur)(10000)]), $package))->errorCode)->toBe(ValidationException::PRICE_MODE)
        ->and(azohoCatch(fn () => ($this->build)($shipping, $package))->errorCode)->toBe(ValidationException::PRICE_MODE);
});

it('passes a line discount on and counts it', function () {
    $line = azohoLine(['quantity' => '2', 'unitPrice' => ($this->eur)(5000), 'lineTotal' => ($this->eur)(10000), 'discountAmount' => ($this->eur)(1500), 'pricesIncludeTax' => true]);
    $payload = ($this->build)(azohoOrder(['lines' => [$line], 'total' => ($this->eur)(8500)]))->payload;

    expect($payload['line_items'][0]['discount'])->toBe(15.0)
        ->and($payload)->toMatchArray(['discount_type' => 'item_level', 'is_discount_before_tax' => true])
        ->and($payload)->not->toHaveKey('adjustment');
});

it('dates the invoice in the time zone of the organization', function (string $source, ?string $paid, string $date) {
    expect(($this->build)(azohoSimpleOrder(), ['invoice' => ['date_source' => $source, 'payment_terms_days' => 0]], null, $paid === null ? null : new DateTimeImmutable($paid))->payload)
        ->toMatchArray(['date' => $date, 'due_date' => $date]);
})->with([
    ['order_date', '2026-12-09T23:30:00Z', '2026-12-07'],
    // 23:30 UTC is the next day in Bratislava.
    ['trigger_date', null, '2026-12-11'],
    ['payment_date', '2026-12-08T23:30:00Z', '2026-12-09'],
    ['payment_date', null, '2026-12-11'],
]);

it('numbers by the shop only when asked', function () {
    $draft = ($this->build)(azohoSimpleOrder(), ['invoice' => ['numbering' => 'evo', 'number_template' => 'W-{order_id}']]);

    expect($draft->payload['invoice_number'])->toBe('W-813')
        ->and($draft->query)->toBe(['ignore_auto_number_generation' => 'true']);
});

it('falls back to the order id without a business number and refuses an empty reference', function () {
    expect(($this->build)(azohoSimpleOrder(['reference' => null]))->reference())->toBe('813')
        ->and(azohoCatch(fn () => ($this->build)(azohoSimpleOrder(['domain' => null]), ['invoice' => ['reference_template' => '{domain}']]))->errorCode)->toBe(ValidationException::REFERENCE_MISSING)
        ->and($this->fake->writes('/books/v3/invoices'))->toBe([]);
});

it('omits the rate of the base currency and of zoho, and needs a fixed one', function () {
    $czk = azohoOrder(['currency' => 'CZK', 'lines' => [azohoLine(['unitPrice' => new Money(250000, 'CZK'), 'lineTotal' => new Money(250000, 'CZK')])], 'total' => new Money(250000, 'CZK')]);
    $fixed = ['fx' => ['source' => 'fixed', 'fixed_rates' => ['CZK' => 0.0405]]];

    expect(($this->build)($czk)->payload)->not->toHaveKey('exchange_rate')
        ->and(($this->build)($czk, $fixed)->payload['exchange_rate'])->toBe(0.0405)
        ->and(($this->build)(azohoSimpleOrder(), $fixed)->payload)->not->toHaveKey('exchange_rate')
        ->and(azohoCatch(fn () => ($this->build)($czk, ['fx' => ['source' => 'fixed']]))->errorCode)->toBe(ConfigurationException::FX_RATE);
});

it('refuses an unmapped currency and an unmapped tax', function () {
    $usd = azohoOrder(['currency' => 'USD', 'lines' => [], 'total' => new Money(0, 'USD')]);
    expect(azohoCatch(fn () => ($this->build)($usd))->errorCode)->toBe(MappingException::CURRENCY);

    Illuminate\Support\Facades\DB::table('afina_mappings')->where('domain', MappingDomains::TAX)->delete();
    expect(azohoCatch(fn () => ($this->build)(azohoSimpleOrder()))->errorCode)->toBe(TaxMappingException::UNMAPPED);
});

it('adds notes, terms, template, descriptions and custom fields', function () {
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => '9000000000114', 'exemption_reason' => 'Not a VAT payer'], $this->connection->id());
    azohoMapping(MappingDomains::TEMPLATE, 'sk', 'tpl-sk', $this->connection->id());
    azohoMapping(MappingDomains::TEMPLATE, 'sk|invoice', 'tpl-sk-invoice', $this->connection->id());
    $payload = ($this->build)(azohoSimpleOrder(['paymentMethod' => new PaymentMethod('stripe')]), [
        'invoice' => [
            'notes' => ['en' => 'Thank you'],
            'terms' => ['sk' => 'Splatnosť 14 dní'],
            'line_description_template' => '{sku}: {title} {options}',
            'custom_fields' => ['cf_order' => '{order_id}', 'cf_method' => '{payment_method}'],
        ],
        'dedupe' => ['custom_field_api_name' => 'cf_key'],
    ], null, null, null, 'azoho/x/invoice.create/y')->payload;

    expect($payload['notes'])->toBe("Thank you\nNot a VAT payer")
        ->and($payload['terms'])->toBe('Splatnosť 14 dní')
        ->and($payload['template_id'])->toBe('tpl-sk-invoice')
        ->and($payload['line_items'][0]['description'])->toBe('WF-RO-500: Water filter RO 500')
        ->and($payload['custom_fields'])->toBe([
            ['api_name' => 'cf_order', 'value' => '813'],
            ['api_name' => 'cf_method', 'value' => 'stripe'],
            ['api_name' => 'cf_key', 'value' => 'azoho/x/invoice.create/y'],
        ]);
});

it('lets a listener change the payload by reference, but not who is invoiced', function () {
    $events = new Dispatcher(new Container());
    $events->listen(InvoiceBuilder::PAYLOAD_EVENT, function (array &$payload, $order, $connection) {
        $payload['salesperson_name'] = $order->localId . '@' . $connection->accountKey();
    });
    $changed = ($this->build)(azohoSimpleOrder(), [], $events)->payload;

    $events->listen(InvoiceBuilder::PAYLOAD_EVENT, function (array &$payload) {
        $payload['customer_id'] = '1';
    });
    $refused = azohoCatch(fn () => ($this->build)(azohoSimpleOrder(), [], $events));
    $failing = new Dispatcher(new Container());
    $failing->listen(InvoiceBuilder::PAYLOAD_EVENT, fn () => throw new RuntimeException('jana@example.test'));
    $failed = azohoCatch(fn () => ($this->build)(azohoSimpleOrder(), [], $failing));

    expect($changed['salesperson_name'])->toBe('813@shop-new')
        ->and($refused->errorCode)->toBe(ValidationException::PAYLOAD_HOOK)
        ->and($failed->errorCode)->toBe(ValidationException::PAYLOAD_HOOK)
        ->and($failed->getMessage())->not->toContain('jana');
});

it('refuses shipping the shop stored only in the other form, whatever its flag says', function (?bool $flag) {
    $order = azohoSimpleOrder(['shipping' => [], 'totals' => new OrderTotals(shippingNet: ($this->eur)(2300), pricesIncludeTax: $flag)]);

    expect(azohoCatch(fn () => ($this->build)($order, ['prices_include_tax' => true]))->errorCode)->toBe(ValidationException::PRICE_MODE);
})->with([[null], [true]]);

it('keeps shipping a line when its tax is an exemption the charge field cannot hold', function () {
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_exemption_id' => '555', 'exemption_reason' => 'Exempt'], $this->connection->id());
    $payload = ($this->build)(azohoSimpleOrder(), ['shipping' => ['mode' => 'shipping_charge']])->payload;

    expect($payload)->not->toHaveKey('shipping_charge')
        ->and($payload['line_items'][1])->toMatchArray(['rate' => 23.0, 'tax_exemption_id' => '555']);
});

it('notes why an adjustment line is exempt', function () {
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|adjustment', ['tax_exemption_id' => '555', 'exemption_reason' => 'Outside the scope of VAT'], $this->connection->id());
    $payload = ($this->build)(azohoSimpleOrder(['total' => ($this->eur)(11000)]), ['cost_mismatch' => ['policy' => 'adjustment_line']])->payload;

    expect($payload['line_items'][2]['tax_exemption_id'])->toBe('555')
        ->and($payload['notes'])->toContain('Outside the scope of VAT');
});
