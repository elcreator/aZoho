<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Http\RetryTimes;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Testing\FakeAccessTokens;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Client\Factory;

/** §22.3, row by row: the condition is produced through the client, then mapped. */
beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:30Z');
    $this->http = azohoHttp($this->fake);
    $this->tokens = FakeAccessTokens::fromFake($this->http, $this->fake);
    $this->fake->clearJournal();
    $this->min = fn ($min, $max) => $min;
    $this->max = fn ($min, $max) => $max;
    $this->clientWith = fn (callable $random, array $connection = []) => azohoClient($this->fake, $this->http, azohoClientConfig($connection), $this->tokens, $random);
    $this->mapper = fn (callable $random) => new OutcomeMapper(new RetryTimes(new Clock(fn () => $this->fake->now()), $random));
    // Runs a failing call and maps what it threw.
    $this->outcome = function (callable $random, callable $call, ?int $attempt = null): array {
        $error = azohoCatch($call);

        return [($this->mapper)($random)->map($error, $attempt), $error];
    };
});

it('row 1: code 44 waits until the next minute plus 0–10 s of jitter', function () {
    foreach (['min' => 30, 'max' => 40] as $bound => $seconds) {
        azohoBoot();
        $this->fake->inject(Fault::rateLimited(null, 44), 'GET', 'contacts');
        [$outcome, $error] = ($this->outcome)($this->{$bound}, fn () => ($this->clientWith)($this->{$bound})->get('/contacts'));

        expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
            ->and($outcome->waits)->toBeTrue()
            ->and($outcome->code)->toBe(DeliveryOutcome::DEFERRED)
            ->and($outcome->retryAfterSeconds)->toBe($seconds)
            ->and($error->source)->toBe('zoho')
            ->and(ErrorCode::of($outcome->error))->toBe('AZOHO_RATE_MINUTE');
    }
});

it('row 1: after a 44 no process sends to the organization for the rest of the minute', function () {
    $this->fake->inject(Fault::rateLimited(null, 44), 'GET', 'contacts');
    azohoCatch(fn () => ($this->clientWith)($this->min)->get('/contacts'));

    $other = ($this->clientWith)($this->min);
    [$outcome, $error] = ($this->outcome)($this->min, fn () => $other->get('/contacts'));

    expect($error->source)->toBe('local')
        ->and($outcome->retryAfterSeconds)->toBe(30)
        ->and($this->fake->calls())->toHaveCount(1);
});

it('row 1: a 44 with a Retry-After past the minute holds every process until then', function () {
    $this->fake->inject(Fault::rateLimited(150, 44), 'GET', 'contacts');
    $first = azohoCatch(fn () => ($this->clientWith)($this->min)->get('/contacts'));
    $other = ($this->clientWith)($this->min);

    $this->fake->advance(60);
    [$outcome, $error] = ($this->outcome)($this->min, fn () => $other->get('/contacts'));
    $health = azohoCatch(fn () => $other->health());
    $this->fake->advance(91);
    $after = $other->get('/contacts');

    expect($first->retryAt->format(DATE_ATOM))->toBe('2026-12-07T10:03:00+00:00')
        ->and($error)->toBeInstanceOf(RateLimitException::class)
        ->and($error->scope)->toBe(RateLimitException::SCOPE_MINUTE)
        ->and($error->retryAt->format(DATE_ATOM))->toBe('2026-12-07T10:03:00+00:00')
        ->and([$outcome->code, $outcome->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, 90])
        ->and($health)->toBeInstanceOf(RateLimitException::class)
        ->and($after->status)->toBe(200)
        ->and($this->fake->calls())->toHaveCount(2);
});

it('row 1: an empty local minute bucket waits the same way', function () {
    $client = ($this->clientWith)($this->max, ['azoho' => ['rate.per_minute' => 1]]);
    $client->get('/contacts');

    [$outcome] = ($this->outcome)($this->max, fn () => $client->get('/contacts'));

    expect([$outcome->code, $outcome->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, 40]);
});

it('row 2: code 45 and an empty local day budget wait until midnight', function () {
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');
    [$remote, $error] = ($this->outcome)($this->min, fn () => ($this->clientWith)($this->min)->get('/contacts'));

    azohoBoot();
    $client = ($this->clientWith)($this->min, ['azoho' => ['rate.per_day' => 1]]);
    $client->get('/contacts');
    [$local] = ($this->outcome)($this->min, fn () => $client->get('/contacts'));

    $untilMidnight = 14 * 3600 - 30;

    expect([$remote->code, $remote->waits, $remote->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, true, $untilMidnight])
        ->and($error->scope)->toBe(RateLimitException::SCOPE_DAY)
        ->and([$local->code, $local->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, $untilMidnight])
        ->and(ErrorCode::of($local->error))->toBe('AZOHO_RATE_DAILY');
});

it('row 3: code 1070 waits 5–15 s', function () {
    foreach (['min' => 5, 'max' => 15] as $bound => $seconds) {
        $this->fake->inject(Fault::rateLimited(null, 1070), 'GET', 'contacts');
        [$outcome, $error] = ($this->outcome)($this->{$bound}, fn () => ($this->clientWith)($this->{$bound})->get('/contacts'));

        expect([$outcome->code, $outcome->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, $seconds])
            ->and($error->scope)->toBe(RateLimitException::SCOPE_CONCURRENCY);
    }
});

it('row 4: 5xx, network and timeout retry with min(2^n × 30 s, 6 h) ± 20 %, spending attempts', function (callable $fail) {
    foreach ([1 => [48, 72], 3 => [192, 288], 9 => [12288, 18432], 10 => [17280, 25920], 30 => [17280, 25920]] as $attempt => [$low, $high]) {
        [$min] = ($this->outcome)($this->min, fn () => $fail($this), $attempt);
        [$max] = ($this->outcome)($this->max, fn () => $fail($this), $attempt);

        expect([$min->kind, $min->waits, $min->retryAfterSeconds])->toBe([DeliveryOutcome::RETRY, false, $low])
            ->and($max->retryAfterSeconds)->toBe($high);
    }

    [$kernel] = ($this->outcome)($this->min, fn () => $fail($this));

    expect($kernel->retryAfterSeconds)->toBeNull();
})->with([
    '5xx' => [function ($t) {
        $t->fake->inject(Fault::serverError(500), 'GET', 'contacts');
        ($t->clientWith)($t->min)->get('/contacts');
    }],
    'network' => [function ($t) {
        $http = new Factory();
        $http->fake(fn () => Factory::failedConnection('cURL error 7: Failed to connect'));
        azohoClient($t->fake, $http, tokens: new FakeAccessTokens('t'))->get('/contacts');
    }],
    'timeout' => [function ($t) {
        $t->fake->inject(Fault::timeout(), 'GET', 'contacts');
        ($t->clientWith)($t->min)->get('/contacts');
    }],
]);

it('row 4: a write in doubt is retried through the kernel, never buried', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'contacts');
    [$outcome, $error] = ($this->outcome)($this->max, fn () => ($this->clientWith)($this->max)->post('/contacts', ['contact_name' => 'Jana']), 2);

    expect($error)->toBeInstanceOf(InDoubtException::class)
        ->and([$outcome->kind, $outcome->waits, $outcome->retryAfterSeconds])->toBe([DeliveryOutcome::RETRY, false, 144])
        ->and(ErrorCode::of($outcome->error))->toBe('AZOHO_HTTP_IN_DOUBT');
});

it('row 5: an auth failure waits an hour as inactive, spending no attempt', function () {
    $client = azohoClient($this->fake, $this->http, tokens: new FakeAccessTokens('wrong', fn () => 'still-wrong'));
    [$outcome, $error] = ($this->outcome)($this->min, fn () => $client->get('/contacts'));

    expect($error)->toBeInstanceOf(ZohoAuthException::class)
        ->and([$outcome->kind, $outcome->waits, $outcome->code, $outcome->retryAfterSeconds])
        ->toBe([DeliveryOutcome::RETRY, true, DeliveryOutcome::INACTIVE, OutcomeMapper::AUTH_WAIT_SECONDS]);
});

it('row 6: validation, policy and configuration errors are permanent', function (Throwable $error) {
    $outcome = ($this->mapper)($this->min)->map($error, 3);

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->code)->toBe($error->errorCode)
        ->and($outcome->remedy)->toBe($error->userMessage())
        ->and($outcome->remedy)->not->toStartWith('aZoho::')
        ->and(ErrorCode::of($outcome->error))->toBe(strtoupper(str_replace('.', '_', $error->errorCode)));
})->with([
    'validation' => [new ValidationException(ValidationException::ZOHO, 'Zoho refused the data.')],
    'policy' => [new PolicyException(PolicyException::ZOHO, 'Locked period.')],
    'configuration' => [new ConfigurationException(ConfigurationException::ORGANIZATION, 'No organization.')],
]);

it('lets Retry-After win over every computed time', function (int $code, int $retryAfter) {
    $this->fake->inject(Fault::rateLimited($retryAfter, $code), 'GET', 'contacts');
    [$outcome, $error] = ($this->outcome)($this->max, fn () => ($this->clientWith)($this->max)->get('/contacts'));

    expect($outcome->retryAfterSeconds)->toBe($retryAfter)
        ->and($error->retryAt->getTimestamp() - $this->fake->now()->getTimestamp())->toBe($retryAfter);
})->with([
    '44' => [44, 37],
    '45' => [45, 600],
    '1070' => [1070, 2],
]);

it('lets Retry-After win for a 5xx, in seconds or as an HTTP date', function () {
    $this->fake->inject(Fault::serverError(503, 90), 'GET', 'contacts');
    [$seconds] = ($this->outcome)($this->max, fn () => ($this->clientWith)($this->max)->get('/contacts'), 5);

    $http = new Factory();
    $http->fake(fn () => Factory::response('', 503, ['Retry-After' => 'Mon, 07 Dec 2026 10:05:30 GMT']));
    [$date] = ($this->outcome)($this->max, fn () => azohoClient($this->fake, $http, tokens: new FakeAccessTokens('t'))->get('/contacts'), 5);

    expect($seconds->retryAfterSeconds)->toBe(90)
        ->and($date->retryAfterSeconds)->toBe(300);
});

it('times a write 5xx in doubt by its Retry-After, else by the backoff', function () {
    $this->fake->inject(Fault::serverError(503, 90), 'POST', 'contacts');
    [$withHeader, $error] = ($this->outcome)($this->max, fn () => ($this->clientWith)($this->max)->post('/contacts', ['contact_name' => 'Jana']), 2);

    $this->fake->inject(Fault::serverError(502), 'POST', 'contacts');
    [$backoff] = ($this->outcome)($this->max, fn () => ($this->clientWith)($this->max)->post('/contacts', ['contact_name' => 'Jana']), 2);

    expect($error)->toBeInstanceOf(InDoubtException::class)
        ->and([$withHeader->kind, $withHeader->waits, $withHeader->retryAfterSeconds])->toBe([DeliveryOutcome::RETRY, false, 90])
        ->and(ErrorCode::of($withHeader->error))->toBe('AZOHO_HTTP_IN_DOUBT')
        ->and($backoff->retryAfterSeconds)->toBe(144);
});

it('parses Retry-After defensively', function () {
    $times = new RetryTimes(new Clock(fn () => new DateTimeImmutable('2026-12-07T10:00:00Z')));

    expect($times->retryAfter(null))->toBeNull()
        ->and($times->retryAfter('soon'))->toBeNull()
        ->and($times->retryAfter('0')?->format('H:i:s'))->toBe('10:00:00')
        ->and($times->retryAfter('999999')?->format(DATE_ATOM))->toBe('2026-12-08T10:00:00+00:00')
        ->and($times->retryAfter('Mon, 07 Dec 2026 09:00:00 GMT')?->format('H:i:s'))->toBe('10:00:00');
});

it('maps a foreign throwable to a plain retry with a redacted reason', function () {
    $outcome = ($this->mapper)($this->min)->map(new RuntimeException('failed with token=1000.' . str_repeat('a', 32) . '.' . str_repeat('b', 32)));

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->error)->not->toContain(str_repeat('a', 32));
});

it('uses the next midnight of the organization time zone', function () {
    $times = new RetryTimes(new Clock(fn () => new DateTimeImmutable('2026-12-07T23:30:00Z')));

    expect($times->nextMidnight(new DateTimeZone('UTC'))->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00')
        ->and($times->nextMidnight(new DateTimeZone('Europe/Bratislava'))->format(DATE_ATOM))->toBe('2026-12-08T23:00:00+00:00')
        ->and($times->nextMidnight(new DateTimeZone('America/New_York'))->format(DATE_ATOM))->toBe('2026-12-08T05:00:00+00:00');
});
