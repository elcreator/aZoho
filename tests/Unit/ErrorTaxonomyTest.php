<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Support\Lang;

/** Every error code the package can raise has its English text; keys are built dynamically. */
it('has an English message for every azoho.* error code', function () {
    $codes = [];

    foreach (glob(azohoPath('src/Exceptions/*.php')) as $file) {
        $class = 'Elcreator\\aZoho\\Exceptions\\' . basename($file, '.php');

        foreach ((new ReflectionClass($class))->getConstants() as $value) {
            if (is_string($value) && str_starts_with($value, 'azoho.')) {
                $codes[] = $value;
            }
        }
    }

    $english = require azohoPath('lang/en/global.php');
    $missing = array_values(array_filter($codes, fn (string $code) => !isset($english['error_' . str_replace('.', '_', $code)])));

    expect(count($codes))->toBeGreaterThanOrEqual(15)
        ->and($missing)->toBe([]);
});

it('carries a stable code, retryability and an operator message', function () {
    $e = new RateLimitException(RateLimitException::SCOPE_MINUTE, new DateTimeImmutable('2026-12-07T10:01:05Z'), 'local', 'Budget used up.');

    expect($e)->toBeInstanceOf(AZohoException::class)
        ->and($e->errorCode)->toBe('azoho.rate.minute')
        ->and($e->retryable)->toBeTrue()
        ->and($e->messageKey())->toBe('aZoho::global.error_azoho_rate_minute')
        ->and($e->userMessage())->toBe(Lang::get('error_azoho_rate_minute'))
        ->and($e->context)->toMatchArray(['scope' => 'minute', 'source' => 'local', 'retry_at' => '2026-12-07T10:01:05+00:00'])
        ->and($e->deliveryReason())->toBe('AZOHO_RATE_MINUTE: Budget used up.')
        ->and(new InDoubtException('lost'))->not->toBeInstanceOf(TransientException::class);
});

it('refuses an unknown rate limit scope', function () {
    expect(fn () => new RateLimitException('hour', new DateTimeImmutable(), 'local', 'x'))->toThrow(InvalidArgumentException::class);
});

it('keeps its own auth message readable through the kernel redaction', function () {
    $fake = Elcreator\aZoho\Testing\FakeZohoBooks::seeded();
    azohoBoot();
    $http = azohoHttp($fake);
    $client = azohoClient($fake, $http, tokens: new Elcreator\aZoho\Testing\FakeAccessTokens('wrong', fn () => 'still-wrong'));

    expect(azohoCatch(fn () => $client->get('/contacts'))->getMessage())->toStartWith('Zoho refused the access token. HTTP 401');
});
