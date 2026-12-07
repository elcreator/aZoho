<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Http\ZohoClientConfig;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\Testing\FakeZohoBooks;

it('derives the accounts and Books API URLs of every data centre', function (string $dc, string $accounts, string $api) {
    $config = azohoClientConfig(['data_centre' => $dc]);

    expect(DataCentre::fromConfig($dc)->accountsUrl())->toBe($accounts)
        ->and($config->dataCentre->value)->toBe($dc)
        ->and($config->apiDomain)->toBe($api)
        ->and($config->booksBase())->toBe($api . '/books/v3');
})->with([
    'us' => ['us', 'https://accounts.zoho.com', 'https://www.zohoapis.com'],
    'eu' => ['eu', 'https://accounts.zoho.eu', 'https://www.zohoapis.eu'],
    'in' => ['in', 'https://accounts.zoho.in', 'https://www.zohoapis.in'],
    'au' => ['au', 'https://accounts.zoho.com.au', 'https://www.zohoapis.com.au'],
    'jp' => ['jp', 'https://accounts.zoho.jp', 'https://www.zohoapis.jp'],
    'ca' => ['ca', 'https://accounts.zohocloud.ca', 'https://www.zohoapis.ca'],
    'sa' => ['sa', 'https://accounts.zoho.sa', 'https://www.zohoapis.sa'],
    'uk' => ['uk', 'https://accounts.zoho.uk', 'https://www.zohoapis.uk'],
    'ae' => ['ae', 'https://accounts.zoho.ae', 'https://www.zohoapis.ae'],
    'cn' => ['cn', 'https://accounts.zoho.com.cn', 'https://www.zohoapis.com.cn'],
]);

it('agrees with the fake on every data centre host', function () {
    $hosts = [];

    foreach (DataCentre::cases() as $dc) {
        $hosts[$dc->value] = ['accounts' => $dc->accountsHost(), 'api' => $dc->apiHost()];
    }

    expect($hosts)->toBe(FakeZohoBooks::DATA_CENTRES)
        ->and(DataCentre::allowedAccountsHosts())->toContain('accounts.zohocloud.ca');
});

it('refuses an unknown data centre when the config is built, not when a request is sent', function (mixed $dc) {
    $e = azohoCatch(fn () => azohoClientConfig(['data_centre' => $dc]));

    expect($e)->toBeInstanceOf(ConfigurationException::class)
        ->and($e->errorCode)->toBe(ConfigurationException::DATA_CENTRE)
        ->and($e->retryable)->toBeFalse();
})->with(['xx', '', null, 'zoho.eu']);

it('accepts the api_domain of a token response and refuses foreign hosts', function () {
    expect(azohoClientConfig(['api_domain' => 'https://www.zohoapis.eu/'])->booksBase())->toBe('https://www.zohoapis.eu/books/v3')
        ->and(azohoClientConfig(['data_centre' => 'us', 'api_domain' => 'https://zohoapis.com'])->apiDomain)->toBe('https://zohoapis.com');

    foreach (['http://www.zohoapis.eu', 'https://evil.example/zohoapis.eu', 'https://www.zohoapis.eu.evil.test:8443', 'https://www.zohoapis.eu/path', 'https://www.zohoapis.evil.com', 'https://api.zohoapis.eu'] as $domain) {
        expect(azohoCatch(fn () => azohoClientConfig(['api_domain' => $domain])))
            ->toBeInstanceOf(ConfigurationException::class)
            ->errorCode->toBe(ConfigurationException::API_DOMAIN);
    }
});

it('needs a selected organization', function () {
    expect(azohoCatch(fn () => azohoClientConfig(['organization_id' => ''])))
        ->errorCode->toBe(ConfigurationException::ORGANIZATION);
});

it('resolves settings connection over package config over defaults', function () {
    $defaults = azohoClientConfig();
    $package = ['http' => ['timeout' => 20, 'connect_timeout' => 5], 'rate' => ['per_minute' => 60, 'per_day' => 1000]];
    $fromPackage = azohoClientConfig([], $package);
    $fromConnection = azohoClientConfig(['azoho' => ['rate.per_day' => 4800, 'http' => ['timeout' => 45]], 'organization' => ['time_zone' => 'Europe/Bratislava']], $package);

    expect([$defaults->timeout, $defaults->connectTimeout, $defaults->perMinute, $defaults->perDay, $defaults->timeZone->getName()])->toBe([30.0, 10.0, 80, 1800, 'UTC'])
        ->and([$fromPackage->timeout, $fromPackage->connectTimeout, $fromPackage->perMinute, $fromPackage->perDay])->toBe([20.0, 5.0, 60, 1000])
        ->and([$fromConnection->timeout, $fromConnection->perMinute, $fromConnection->perDay, $fromConnection->timeZone->getName()])->toBe([45.0, 60, 4800, 'Europe/Bratislava'])
        ->and(azohoClientConfig(['organization' => ['time_zone' => 'Not/AZone']])->timeZone->getName())->toBe('UTC');
});

it('builds from a kernel connection read model', function () {
    $connection = new \Elcreator\aFina\Connections\Connection('c-1', 'zoho', 'accounting', '', 'idodomu-sk', 'active',
        ['data_centre' => 'eu', 'organization_id' => '20000000002'], 1, 1, null, true);

    $config = ZohoClientConfig::fromConnection($connection, ['rate' => ['per_day' => 2000]]);

    expect([$config->connectionId, $config->organizationId, $config->perDay])->toBe(['c-1', '20000000002', 2000]);
});
