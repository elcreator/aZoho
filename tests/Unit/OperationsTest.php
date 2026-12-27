<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aZoho\Contacts\Countries;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Operations\ZohoOperations;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->zone = date_default_timezone_get();
    azohoBoot();
    $this->connection = azohoConnections()->get($GLOBALS['azohoConnectionId']);
    $this->operations = new ZohoOperations(new DatabaseOperationRunner());
    $this->absent = fn () => Recovery::absent();
});

it('builds section 21.1 keys and hashes a subject that would make them too long', function () {
    $long = ZohoOperations::key('c-1', 'item.create', 'sku-' . str_repeat('X', 300));

    expect(ZohoOperations::key('C-1', 'contact.create', 'user-15', 'EUR'))->toBe('azoho/c-1/contact.create/user-15/eur')
        ->and(ZohoOperations::key('c-1', 'item.create', 'sku-wf-ro-500'))->toBe('azoho/c-1/item.create/sku-wf-ro-500')
        ->and(ZohoOperations::key('c-1', 'item.create', 'sku-WF RO/500'))->toBe('azoho/c-1/item.create/sku-wf-ro-500-' . substr(hash('sha256', 'sku-WF RO/500'), 0, 8))
        ->and(ZohoOperations::key('c-1', 'contact.update', 'user-15', 'eur/ABCDEF'))->toBe('azoho/c-1/contact.update/user-15/eur/abcdef')
        ->and($long)->toBe('azoho/c-1/item.create/h-' . substr(hash('sha256', 'sku-' . str_repeat('X', 300)), 0, 32))
        ->and(strlen($long))->toBeLessThanOrEqual(191);
});

it('leaves a write Zoho refused pending and rethrows the refusal', function () {
    $calls = 0;
    $refuse = function () use (&$calls) {
        $calls++;

        throw new ValidationException(ValidationException::ZOHO, 'Zoho refused the data.');
    };

    $first = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-a', ['sku' => 'A'], $refuse, $this->absent));
    $second = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-a', ['sku' => 'A'], $refuse, $this->absent));

    expect($first)->toBeInstanceOf(ValidationException::class)
        ->and($second)->toBeInstanceOf(ValidationException::class)
        ->and($calls)->toBe(2)
        ->and(DB::table('afina_operations')->value('state'))->toBe('pending');
});

it('refuses another request under the same key', function () {
    $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B'], fn () => ['zoho_id' => '1'], $this->absent);
    $replay = $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B'], fn () => ['zoho_id' => '2'], $this->absent);

    $e = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B', 'name' => 'changed'], fn () => [], $this->absent));

    expect($replay)->toBe(['zoho_id' => '1'])
        ->and($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->errorCode)->toBe(ConflictException::REQUEST_CHANGED);
});

it('normalizes countries: ISO first, then azoho.country, then the fallback strategy', function () {
    $mappings = new Mappings(new \Elcreator\aFina\Mappings\MappingRepository());
    azohoMapping(MappingDomains::COUNTRY, 'česko', 'CZ');
    azohoMapping(MappingDomains::COUNTRY, 'domain:cz-shop', 'CZ');
    azohoMapping(MappingDomains::COUNTRY, 'lang:pl', 'PL', $this->connection->id());
    $fail = new Countries($mappings);

    expect(Countries::isIso2('SK'))->toBeTrue()
        ->and(Countries::isIso2('XX'))->toBeFalse()
        ->and($fail->resolve(null, ' sk ', $this->connection))->toBe('SK')
        ->and($fail->resolve(null, 'Česko', $this->connection))->toBe('CZ')
        ->and($fail->resolve(null, null, $this->connection))->toBeNull()
        ->and((new Countries($mappings, 'domain'))->resolve(null, 'Bohemia', $this->connection, 'cz-shop'))->toBe('CZ')
        ->and((new Countries($mappings, 'lang'))->resolve(null, '', $this->connection, null, 'pl'))->toBe('PL')
        ->and(azohoCatch(fn () => $fail->resolve(null, 'Bohemia', $this->connection))->errorCode)->toBe(MappingException::COUNTRY);
});

/** The website's clocks at a moment (UTC); EVO keeps the zone of PHP at site_timezone. */
function azohoClocks(string $zone, string $utc): void
{
    AzohoTestCore::$config['site_timezone'] = $zone;
    date_default_timezone_set($zone);
    Carbon::setTestNow(Carbon::parse($utc, 'UTC')->setTimezone($zone));
}

/** Whether a write that got no answer is still taken for one in flight, asked at another moment and in another zone. */
function azohoStillOpen(object $test, string $sentIn, string $sentAt, string $askedIn, string $askedAt): bool
{
    $key = 'azoho/x/invoice.mark_sent/scommerce.order-813';
    azohoClocks($sentIn, $sentAt);
    azohoCatch(fn () => $test->operations->write($test->connection, 'invoice.mark_sent', $key, ['id' => '1'],
        fn () => throw new InDoubtException('No answer.'), $test->absent));
    expect(DB::table('afina_operations')->value('state'))->toBe('unknown');
    azohoClocks($askedIn, $askedAt);

    return $test->operations->open([$key]);
}

/** aFina 0.1.89 keeps the seconds of a dispatch. */
$noSeconds = fn () => !class_exists(OperationTimes::class);
$restore = function () {
    Carbon::setTestNow();
    date_default_timezone_set($this->zone);
};

it('keeps a write in flight when the website moves east', function (string $from, string $to, string $sent, string $asked, string $late) {
    expect(azohoStillOpen($this, $from, $sent, $to, $asked))->toBeTrue();
    azohoClocks($to, $late);

    expect($this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']))->toBeFalse();
})->with([
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava', '2026-12-11 10:00:00', '2026-12-11 10:09:00', '2026-12-11 10:11:00'],
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland', '2026-12-11 10:00:00', '2026-12-11 10:09:00', '2026-12-11 10:11:00'],
    '1 January 00:30 in Bratislava' => ['America/New_York', 'Europe/Bratislava', '2026-12-31 23:25:00', '2026-12-31 23:30:00', '2026-12-31 23:36:00'],
])->after($restore)->skip($noSeconds, 'This aFina keeps the dispatch in local time only.');

it('keeps a write in flight when the website moves west', function (string $from, string $to) {
    expect(azohoStillOpen($this, $from, '2026-12-11 10:00:00', $to, '2026-12-11 10:09:00'))->toBeTrue();

    // The local time reads as a later moment now. An older worker may have written it, so it counts: held too long, never too short.
    azohoClocks($to, '2026-12-11 10:11:00');
    expect($this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']))->toBeTrue();
    azohoClocks($to, '2026-12-12 10:00:00');
    expect($this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']))->toBeFalse();
})->with([
    'Bratislava to New York' => ['Europe/Bratislava', 'America/New_York'],
    'Auckland to Bratislava' => ['Pacific/Auckland', 'Europe/Bratislava'],
])->after($restore);

it('takes a write for landed after 10 minutes when the zone stays', function () {
    expect(azohoStillOpen($this, 'Europe/Bratislava', '2026-12-11 10:00:00', 'Europe/Bratislava', '2026-12-11 10:09:00'))->toBeTrue();
    azohoClocks('Europe/Bratislava', '2026-12-11 10:11:00');

    expect($this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']))->toBeFalse();
})->after($restore);

it('tells the two hours apart that the clocks repeat in autumn', function () {
    // Carbon's test clock takes the second pass of 02:55 for both, so the row gets the seconds of the first by hand.
    azohoStillOpen($this, 'Europe/Bratislava', '2026-10-25 01:55:00', 'Europe/Bratislava', '2026-10-25 02:05:00');
    $sent = fn (string $utc) => DB::table('afina_operations')->update(['last_dispatched_at' => '2026-10-25 02:55:00',
        'last_dispatched_ts' => Carbon::parse($utc, 'UTC')->getTimestamp()]);
    $open = fn () => $this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']);

    $sent('2026-10-25 01:55:00');
    expect($open())->toBeTrue();
    $sent('2026-10-25 00:55:00');
    expect($open())->toBeFalse();
})->after($restore)->skip($noSeconds, 'This aFina keeps the dispatch in local time only.');

it('reads a write without seconds in the zone of the website, and one an older worker sent again as sent then', function () {
    expect(azohoStillOpen($this, 'Europe/Bratislava', '2026-12-11 10:00:00', 'Europe/Bratislava', '2026-12-11 10:30:00'))->toBeFalse();
    $open = fn () => $this->operations->open(['azoho/x/invoice.mark_sent/scommerce.order-813']);

    DB::table('afina_operations')->update(['last_dispatched_at' => '2026-12-11 11:25:00']);
    expect($open())->toBeTrue();
    DB::table('afina_operations')->update(['last_dispatched_ts' => null]);
    expect($open())->toBeTrue();

    // The migration of aFina has not run yet.
    DB::connection()->getSchemaBuilder()->table('afina_operations', fn ($table) => $table->dropColumn('last_dispatched_ts'));
    expect($open())->toBeTrue();
    DB::table('afina_operations')->update(['last_dispatched_at' => '2026-12-11 11:15:00']);
    expect($open())->toBeFalse();
    DB::table('afina_operations')->update(['last_dispatched_at' => null]);
    expect($open())->toBeFalse();
})->after($restore)->skip($noSeconds, 'This aFina keeps the dispatch in local time only.');
