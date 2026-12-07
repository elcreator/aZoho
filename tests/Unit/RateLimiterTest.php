<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Http\RateLimiter;
use Elcreator\aZoho\Http\RetryTimes;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Testing\FakeAccessTokens;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:30Z');
    $this->http = azohoHttp($this->fake);
    $this->tokens = FakeAccessTokens::fromFake($this->http, $this->fake);
    $this->fake->clearJournal();
    $this->client = fn (array $connection = [], ?callable $random = null) => azohoClient($this->fake, $this->http, azohoClientConfig($connection), $this->tokens, $random);
});

it('refuses the 81st request of a minute without sending it', function () {
    $client = ($this->client)(random: fn ($min, $max) => $max);

    for ($i = 0; $i < 80; $i++) {
        $client->get('/contacts');
    }

    $e = azohoCatch(fn () => $client->get('/contacts'));

    expect($e)->toBeInstanceOf(RateLimitException::class)
        ->and($e->scope)->toBe(RateLimitException::SCOPE_MINUTE)
        ->and($e->source)->toBe('local')
        ->and($e->errorCode)->toBe(RateLimitException::MINUTE)
        ->and($e->retryAt->format(DATE_ATOM))->toBe('2026-12-07T10:01:10+00:00')
        ->and($this->fake->calls())->toHaveCount(80);
});

it('shares the minute window between two clients on one database', function () {
    $first = ($this->client)(['azoho' => ['rate.per_minute' => 5]]);
    $second = ($this->client)(['azoho' => ['rate.per_minute' => 5]]);

    foreach ([$first, $second, $first, $second, $first] as $client) {
        $client->get('/contacts');
    }

    expect(azohoCatch(fn () => $second->get('/contacts')))->toBeInstanceOf(RateLimitException::class)
        ->and(azohoCatch(fn () => $first->get('/contacts')))->toBeInstanceOf(RateLimitException::class)
        ->and($this->fake->calls())->toHaveCount(5);
});

it('takes a slot only while the window has room', function () {
    $limiter = new RateLimiter(new RetryTimes(new Clock(fn () => $this->fake->now())));
    $config = azohoClientConfig(['azoho' => ['rate.per_minute' => 3]]);
    $taken = 0;

    for ($i = 0; $i < 10; $i++) {
        try {
            $limiter->acquire($config);
            $taken++;
        } catch (RateLimitException) {
        }
    }

    expect($taken)->toBe(3)
        ->and($limiter->usage($config))->toMatchArray(['minute' => 3, 'day' => 3]);
});

it('opens a fresh window each minute', function () {
    $client = ($this->client)(['azoho' => ['rate.per_minute' => 2]]);
    $client->get('/contacts');
    $client->get('/contacts');
    $refused = azohoCatch(fn () => $client->get('/contacts'));

    $this->fake->advance(30);
    $client->get('/contacts');

    expect($refused)->toBeInstanceOf(RateLimitException::class)
        ->and($this->fake->calls())->toHaveCount(3);
});

it('enforces the daily budget and throttles until the next midnight', function () {
    $client = ($this->client)(['azoho' => ['rate.per_day' => 3]]);

    for ($i = 0; $i < 3; $i++) {
        $client->get('/contacts');
        $this->fake->advance(60);
    }

    $e = azohoCatch(fn () => $client->get('/contacts'));
    $again = azohoCatch(fn () => $client->get('/contacts'));

    expect($e)->toBeInstanceOf(RateLimitException::class)
        ->and($e->scope)->toBe(RateLimitException::SCOPE_DAY)
        ->and($e->errorCode)->toBe(RateLimitException::DAILY)
        ->and($e->retryAt->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00')
        ->and($again->scope)->toBe(RateLimitException::SCOPE_DAY)
        ->and($this->fake->calls())->toHaveCount(3)
        ->and(azohoConnections()->get($client->config()->connectionId)->throttledUntil()?->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00')
        ->and(DB::table('azoho_rate_windows')->where('window_kind', 't')->count())->toBe(0);
});

it('gives the minute slot back when the day refuses', function () {
    $client = ($this->client)(['azoho' => ['rate.per_day' => 1]]);
    $client->get('/contacts');
    azohoCatch(fn () => $client->get('/contacts'));

    $usage = (new RateLimiter(new RetryTimes(new Clock(fn () => $this->fake->now()))))->usage(azohoClientConfig(['azoho' => ['rate.per_day' => 1]]));

    expect($usage)->toBe(['minute' => 1, 'day' => 1, 'per_minute' => 80, 'per_day' => 1]);
});

it('lets the health check through when the daily budget is spent, and counts it', function () {
    $client = ($this->client)(['azoho' => ['rate.per_day' => 1]]);
    $client->get('/contacts');
    azohoCatch(fn () => $client->get('/contacts'));

    $health = $client->health();
    $limiter = new RateLimiter(new RetryTimes(new Clock(fn () => $this->fake->now())));

    expect($health->status)->toBe(200)
        ->and($this->fake->calls())->toHaveCount(2)
        ->and($limiter->usage(azohoClientConfig())['day'])->toBe(2);
});

it('counts the day in the organization time zone', function () {
    // 23:30 UTC on 7 Dec is 00:30 on 8 Dec in Bratislava: a new local day.
    $this->fake->freeze('2026-12-07T22:45:00Z');
    $this->tokens = FakeAccessTokens::fromFake($this->http, $this->fake);
    $this->fake->clearJournal();
    $client = ($this->client)(['azoho' => ['rate.per_day' => 1], 'organization' => ['time_zone' => 'Europe/Bratislava']]);
    $client->get('/contacts');

    $this->fake->freeze('2026-12-07T23:30:00Z');
    $client->get('/contacts');
    $e = azohoCatch(fn () => $client->get('/contacts'));

    expect($this->fake->calls())->toHaveCount(2)
        ->and($e->retryAt->format(DATE_ATOM))->toBe('2026-12-08T23:00:00+00:00');
});

it('prunes old windows, expired throttles and expired pauses when a window opens', function () {
    DB::table('azoho_rate_windows')->insert([
        ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'window_kind' => 'm', 'window_start' => '2026-12-01 10:00:00', 'used' => 5, 'updated_at' => '2026-12-01 10:00:00'],
        ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'window_kind' => 't', 'window_start' => '2026-12-07 00:00:00', 'used' => 0, 'updated_at' => '2026-12-06 10:00:00'],
        ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'window_kind' => 'p', 'window_start' => '2026-12-07 10:00:10', 'used' => 0, 'updated_at' => '2026-12-07 09:59:00'],
        ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'window_kind' => 'd', 'window_start' => '2026-12-06 00:00:00', 'used' => 9, 'updated_at' => '2026-12-06 10:00:00'],
        ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID, 'window_kind' => 'm', 'window_start' => '2026-12-01 10:00:00', 'used' => 5, 'updated_at' => '2026-12-01 10:00:00'],
    ]);

    ($this->client)()->get('/contacts');

    $rows = DB::table('azoho_rate_windows')->orderBy('organization_id')->orderBy('window_kind')->orderBy('window_start')
        ->get()->map(fn ($r) => "{$r->organization_id}/{$r->window_kind}/{$r->window_start}")->all();

    expect($rows)->toBe([
        '20000000001/d/2026-12-06 00:00:00',
        '20000000001/d/2026-12-07 00:00:00',
        '20000000001/m/2026-12-07 10:00:00',
        '20000000002/m/2026-12-01 10:00:00',
    ]);
});
