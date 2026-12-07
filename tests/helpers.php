<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `azoho`. */

function azohoPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** @return list<string> sorted migration files of aFina (kernel) or aZoho */
function azohoMigrations(string $package = 'aZoho'): array
{
    $dir = $package === 'aFina' ? AZOHO_AFINA_PATH . '/database/migrations' : azohoPath('database/migrations');
    $files = glob($dir . '/*.php') ?: [];
    sort($files);

    return $files;
}

/** A fresh container with in-memory SQLite; `$migrate` runs the kernel's and aZoho's real migrations. */
function azohoBoot(bool $migrate = true): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    AzohoTestCore::$config = [];

    if ($migrate) {
        foreach ([...azohoMigrations('aFina'), ...azohoMigrations()] as $file) {
            (require $file)->up();
        }
    }

    return $container;
}

/** A client factory whose Zoho hosts are served by `$fake`; any other request fails the test. */
function azohoHttp(FakeZohoBooks $fake): Factory
{
    $http = new Factory();
    $fake->install($http);
    $http->preventStrayRequests();

    return $http;
}

/** Runs the OAuth code flow against the fake and returns the token response. */
function azohoTokens(Factory $http, FakeZohoBooks $fake, array $scopes = ['ZohoBooks.fullaccess.all'], string $dc = 'eu'): array
{
    $code = $fake->issueSelfClientCode($scopes, $dc);
    $accounts = 'https://' . FakeZohoBooks::DATA_CENTRES[$dc]['accounts'];

    return $http->asForm()->post($accounts . '/oauth/v2/token', [
        'grant_type' => 'authorization_code',
        'client_id' => FakeZohoBooks::CLIENT_ID,
        'client_secret' => FakeZohoBooks::CLIENT_SECRET,
        'code' => $code,
    ])->json();
}

/** A Books API request with a token, scoped to an organization. */
function azohoBooks(Factory $http, string $token, string $dc = 'eu'): \Illuminate\Http\Client\PendingRequest
{
    return $http->baseUrl('https://' . FakeZohoBooks::DATA_CENTRES[$dc]['api'] . FakeZohoBooks::API_PREFIX)
        ->withHeaders(['Authorization' => 'Zoho-oauthtoken ' . $token])
        ->acceptJson();
}

function azohoOrg(string $id = FakeZohoBooks::ORGANIZATION_ID): array
{
    return ['organization_id' => $id];
}

/** @return list<string> package files with one of the extensions, relative, outside vendor/tmp/.git */
function azohoFiles(array $extensions): array
{
    $root = str_replace('\\', '/', azohoPath());
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);

        if (in_array($file->getExtension(), $extensions, true) && !preg_match('~^(vendor|tmp|\.git|\.phpunit\.cache)/~', $relative)) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
}

function azohoRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** Client config for the seeded EU organization; `$connection` overrides the connection settings. */
function azohoClientConfig(array $connection = [], array $package = []): \Elcreator\aZoho\Http\ZohoClientConfig
{
    return \Elcreator\aZoho\Http\ZohoClientConfig::fromArray('00000000-0000-4000-8000-000000000001', $connection + [
        'data_centre' => 'eu',
        'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
    ], $package);
}

/**
 * A ZohoHttpClient on the fake's clock and the suite's database. `$random` stubs the jitter
 * (e.g. `fn ($min, $max) => $max`); `$options` are further constructor arguments by name.
 */
function azohoClient(
    FakeZohoBooks $fake,
    Factory $http,
    ?\Elcreator\aZoho\Http\ZohoClientConfig $config = null,
    ?\Elcreator\aZoho\Http\AccessTokenProvider $tokens = null,
    ?callable $random = null,
    array $options = [],
): \Elcreator\aZoho\Http\ZohoHttpClient {
    $clock = new \Elcreator\aZoho\Support\Clock(fn () => $fake->now());
    $times = new \Elcreator\aZoho\Http\RetryTimes($clock, $random);

    return new \Elcreator\aZoho\Http\ZohoHttpClient(...($options + [
        'config' => $config ?? azohoClientConfig(),
        'tokens' => $tokens ?? \Elcreator\aZoho\Testing\FakeAccessTokens::fromFake($http, $fake),
        'http' => $http,
        'throttle' => new \Elcreator\aZoho\Http\RateWindowThrottleStore($clock),
        'clock' => $clock,
        'times' => $times,
        'limiter' => new \Elcreator\aZoho\Http\RateLimiter($times),
    ]));
}

/** A PSR-3 logger that keeps its records for assertions. */
function azohoLogger(): \Psr\Log\AbstractLogger
{
    return new class () extends \Psr\Log\AbstractLogger {
        /** @var list<array{level: string, message: string, context: array}> */
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };
}

/** Runs `$call` and returns what it threw (failing the test if it threw nothing). */
function azohoCatch(callable $call): \Throwable
{
    try {
        $call();
    } catch (\Throwable $e) {
        return $e;
    }

    throw new \RuntimeException('Expected an exception, none was thrown.');
}
