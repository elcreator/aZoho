<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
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
    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    Carbon::setTestNow();
    $GLOBALS['azohoConnectionId'] = null;

    if ($migrate) {
        foreach ([...azohoMigrations('aFina'), ...azohoMigrations()] as $file) {
            (require $file)->up();
        }

        $GLOBALS['azohoConnectionId'] = azohoConnection()->id();
    }

    return $container;
}

function azohoConnections(): ConnectionRepository
{
    return Container::getInstance()->make(ConnectionRepository::class);
}

/**
 * A kernel connection with provider zoho, for the seeded EU organization unless `$settings`
 * says otherwise. `$credentials` are stored encrypted when given.
 */
function azohoConnection(string $key = 'shop-eu', array $settings = [], string $status = 'active', ?array $credentials = null): Connection
{
    $connection = azohoConnections()->upsert(new ConnectionChange('zoho', 'accounting', '', $key, $status, $settings + [
        'key' => $key,
        'label' => 'Test shop',
        'services' => ['books'],
        'data_centre' => 'eu',
        'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
    ]));

    if ($credentials !== null) {
        $connection = azohoConnections()->replaceCredentials($connection->id(), $connection->credentialsRevision(), $credentials);
    }

    return $connection;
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
    return \Elcreator\aZoho\Http\ZohoClientConfig::fromArray($GLOBALS['azohoConnectionId'] ?? '00000000-0000-4000-8000-000000000001', $connection + [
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
        'throttle' => new \Elcreator\aZoho\Http\KernelThrottleStore(azohoConnections(), $clock),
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

/** The package defaults, as merged under `cms.settings.aZoho`. */
function azohoPackage(array $override = []): array
{
    return array_replace_recursive(require azohoPath('config/aZoho.php'), $override);
}

/**
 * The OAuth and organization services on the fake, its clock and the suite's database, bound
 * in the container as the provider would bind them.
 *
 * @return array{clients: \Elcreator\aZoho\Http\ZohoClientFactory, oauth: \Elcreator\aZoho\OAuth\OAuthService, organizations: \Elcreator\aZoho\Organization\OrganizationService, connections: \Elcreator\aZoho\Connections\ZohoConnections, logger: \Psr\Log\AbstractLogger}
 */
function azohoServices(FakeZohoBooks $fake, Factory $http, array $package = []): array
{
    $app = Container::getInstance();
    $clock = new \Elcreator\aZoho\Support\Clock(fn () => $fake->now());
    $logger = azohoLogger();
    $connections = new \Elcreator\aZoho\Connections\ZohoConnections(azohoConnections());
    $throttle = new \Elcreator\aZoho\Http\KernelThrottleStore(azohoConnections(), $clock);
    $clients = new \Elcreator\aZoho\Http\ZohoClientFactory(azohoConnections(), $http, $throttle, azohoPackage($package), $clock, $logger);
    $urls = new \Elcreator\aZoho\Support\SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/');
    $oauth = new \Elcreator\aZoho\OAuth\OAuthService($connections, $clients, new \Elcreator\aZoho\OAuth\OAuthStates($clock), $urls, $logger);
    $organizations = new \Elcreator\aZoho\Organization\OrganizationService($connections, $clients);

    $app->instance(\Elcreator\aZoho\Connections\ZohoConnections::class, $connections);
    $app->instance(\Elcreator\aZoho\Http\ThrottleStore::class, $throttle);
    $app->instance(\Elcreator\aZoho\Http\ZohoClientFactory::class, $clients);
    $app->instance(\Elcreator\aZoho\Support\SiteUrls::class, $urls);
    $app->instance(\Elcreator\aZoho\OAuth\OAuthService::class, $oauth);
    $app->instance(\Elcreator\aZoho\Organization\OrganizationService::class, $organizations);

    return ['clients' => $clients, 'oauth' => $oauth, 'organizations' => $organizations, 'connections' => $connections, 'logger' => $logger];
}

/** A pending connection holding the fake's OAuth client, without organization. */
function azohoPendingConnection(string $key = 'shop-new', string $dc = 'eu', array $credentials = []): Connection
{
    return azohoConnection($key, ['data_centre' => $dc, 'organization_id' => null], 'pending_auth', $credentials + [
        'client_type' => 'server',
        'client_id' => FakeZohoBooks::CLIENT_ID,
        'client_secret' => FakeZohoBooks::CLIENT_SECRET,
    ]);
}

/** Follows the fake's consent screen for an authorize URL and returns the callback query. */
function azohoConsent(Factory $http, string $authorizeUrl): array
{
    $location = (string) $http->withoutRedirecting()->get($authorizeUrl)->header('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

/** Records string events fired on a fresh dispatcher; returns the list it fills. */
function &azohoEvents(string $event): array
{
    $fired = [];
    $events = new Dispatcher(Container::getInstance());
    $events->listen($event, function (array $payload) use (&$fired) {
        $fired[] = $payload;
    });
    Container::getInstance()->instance('events', $events);

    return $fired;
}
