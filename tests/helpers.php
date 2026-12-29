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

/** The Zoho item of paid delivery in a connected organization of the fake. */
const AZOHO_SHIPPING_ITEM = '4600000000001';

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

    // aFina 0.1.87 counts days at the website, else in the zone of the machine.
    AzohoTestCore::$config = ['site_timezone' => 'UTC'];
    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    $container->singleton(\Elcreator\aFina\Reconciliation\Reconciliation::class, azohoReconciliation(...));
    Carbon::setTestNow();
    $GLOBALS['azohoConnectionId'] = null;

    if ($migrate) {
        // Each require of a migration declares a new anonymous class that is never freed: load each once.
        static $migrations = [];

        foreach ([...azohoMigrations('aFina'), ...azohoMigrations()] as $file) {
            ($migrations[$file] ??= require $file)->up();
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
function azohoConnection(string $key = 'shop-eu', array $settings = [], string $status = 'active', ?array $credentials = null, string $environment = 'live'): Connection
{
    $settings += [
        'key' => $key,
        'label' => 'Test shop',
        'services' => ['books'],
        'data_centre' => 'eu',
        'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
    ];

    // A chosen organization has its record, as a finished choice leaves it (see ZohoConnections::organizationPending()).
    if (($settings['organization_id'] ?? null) !== null && !array_key_exists('organization', $settings)) {
        $settings['organization'] = ['organization_id' => $settings['organization_id'], 'name' => 'Test organization'];
    }

    $connection = azohoConnections()->upsert(new ConnectionChange('zoho', 'accounting', $environment, $key, $status, $settings));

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
 * @return array{clients: \Elcreator\aZoho\Http\ZohoClientFactory, oauth: \Elcreator\aZoho\OAuth\OAuthService, organizations: \Elcreator\aZoho\Organization\OrganizationService, connections: \Elcreator\aZoho\Connections\ZohoConnections, logger: \Psr\Log\AbstractLogger, manager: \Elcreator\aFina\Connections\ConnectionManager}
 */
function azohoServices(FakeZohoBooks $fake, Factory $http, array $package = []): array
{
    $app = Container::getInstance();
    $clock = new \Elcreator\aZoho\Support\Clock(fn () => $fake->now());
    $logger = azohoLogger();
    $throttle = new \Elcreator\aZoho\Http\KernelThrottleStore(azohoConnections(), $clock);
    $clients = new \Elcreator\aZoho\Http\ZohoClientFactory(azohoConnections(), $http, $throttle, azohoPackage($package), $clock, $logger);
    $sources = new \Elcreator\aFina\Connections\ConnectionSources();
    $sources->add(\Elcreator\aZoho\Connections\ZohoConnectionSource::make(azohoConnections(), fn () => $clients));
    $manager = new \Elcreator\aFina\Connections\ConnectionManager(azohoConnections(), $sources);
    $connections = new \Elcreator\aZoho\Connections\ZohoConnections(azohoConnections(), $manager);
    $app->instance(\Elcreator\aFina\Connections\ConnectionSources::class, $sources);
    $app->instance(\Elcreator\aFina\Connections\ConnectionManager::class, $manager);
    $urls = new \Elcreator\aZoho\Support\SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/');
    $oauth = new \Elcreator\aZoho\OAuth\OAuthService($connections, $clients, new \Elcreator\aZoho\OAuth\OAuthStates($clock), $urls, $logger);
    $organizations = new \Elcreator\aZoho\Organization\OrganizationService($connections, $clients);

    $app->instance(\Elcreator\aZoho\Connections\ZohoConnections::class, $connections);
    $app->instance(\Elcreator\aZoho\Http\ThrottleStore::class, $throttle);
    $app->instance(\Elcreator\aZoho\Http\ZohoClientFactory::class, $clients);
    $app->instance(\Elcreator\aZoho\Support\SiteUrls::class, $urls);
    $app->instance(\Elcreator\aZoho\OAuth\OAuthService::class, $oauth);
    $app->instance(\Elcreator\aZoho\Organization\OrganizationService::class, $organizations);
    $app->instance(\Elcreator\aZoho\Readiness\ReadinessChecker::class, azohoReadiness($connections, $clock, $package));

    return ['clients' => $clients, 'oauth' => $oauth, 'organizations' => $organizations, 'connections' => $connections, 'logger' => $logger, 'manager' => $manager];
}

/** The readiness check wired as the provider wires it; `$taxes` stands in for a project's own resolver. */
function azohoReadiness(\Elcreator\aZoho\Connections\ZohoConnections $connections, \Elcreator\aZoho\Support\Clock $clock, array $package = [], ?\Elcreator\aZoho\Tax\TaxResolverInterface $taxes = null, bool $mailsDecided = false): \Elcreator\aZoho\Readiness\ReadinessChecker
{
    $mappings = new \Elcreator\aZoho\Mappings\Mappings(new \Elcreator\aFina\Mappings\MappingRepository());
    $package = \Elcreator\aZoho\aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $package);

    return new \Elcreator\aZoho\Readiness\ReadinessChecker($connections, $mappings, $taxes ?? new \Elcreator\aZoho\Tax\MappedTaxResolver($connections, $mappings, $package),
        new \Elcreator\aZoho\Payments\PaymentMethodCodes(Container::getInstance()), new \Elcreator\aZoho\Readiness\DeliveryCharges(), $package, $clock,
        static fn (): bool => $mailsDecided);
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

/**
 * An order snapshot of the kernel (aFina K40 fields). `$o` overrides constructor arguments by
 * name; `customer` and `billing` take arrays of OrderCustomer / PostalAddress arguments, or null.
 */
function azohoOrder(array $o = []): \Elcreator\aFina\Commerce\OrderSnapshot
{
    $currency = $o['currency'] ?? 'EUR';
    $customer = array_key_exists('customer', $o) ? $o['customer'] : ['type' => 'person', 'name' => 'Jana Nováková', 'email' => 'jana@example.test', 'phone' => '+421900000000'];
    $billing = array_key_exists('billing', $o) ? $o['billing'] : ['name' => 'Jana Nováková', 'line1' => 'Hlavná 1', 'city' => 'Bratislava', 'postcode' => '81101', 'country' => 'SK', 'countryText' => 'SK'];
    unset($o['customer'], $o['billing']);

    return new \Elcreator\aFina\Commerce\OrderSnapshot(...($o + [
        'source' => 'scommerce',
        'localId' => '813',
        'publicUuid' => null,
        'revision' => 1,
        'environment' => 'live',
        'customerId' => '15',
        'guestIdentity' => null,
        'contact' => [],
        'shipping' => [],
        'status' => 1,
        'paymentStatus' => 0,
        'createdAt' => '2026-12-07T10:00:00Z',
        'updatedAt' => '2026-12-07T10:00:00Z',
        'currency' => $currency,
        'total' => new \Elcreator\aFina\Events\Money(12100, $currency),
        'lines' => [],
        'deleted' => false,
        'reference' => 'DEMO-813',
        'customer' => $customer === null ? null : new \Elcreator\aFina\Commerce\OrderCustomer(...$customer),
        'billingAddress' => $billing === null ? null : new \Elcreator\aFina\Commerce\PostalAddress(...$billing),
        'lang' => 'sk',
        'domain' => 'shop',
    ]));
}

/** An order line of the kernel; `$o` overrides constructor arguments by name. */
function azohoLine(array $o = []): \Elcreator\aFina\Commerce\OrderLine
{
    return new \Elcreator\aFina\Commerce\OrderLine(...($o + [
        'lineKey' => 'l1',
        'productId' => 7,
        'optionId' => 0,
        'sku' => 'WF-RO-500',
        'productSku' => 'WF-RO-500',
        'name' => 'Water filter RO 500',
        'quantity' => '1',
        'unitPrice' => new \Elcreator\aFina\Events\Money(10000, 'EUR'),
        'lineTotal' => new \Elcreator\aFina\Events\Money(10000, 'EUR'),
        'requiresShipping' => true,
        'tracksInventory' => true,
    ]));
}

/** Stores a kernel mapping; `$connectionId` '' is the default scope. */
function azohoMapping(string $domain, string $key, mixed $value, string $connectionId = '', string $environment = 'live'): void
{
    (new \Elcreator\aFina\Mappings\MappingRepository())->put(new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $connectionId, $environment));
}

/**
 * A connection that went through OAuth and the organization choice on the fake, active with
 * export enabled. The suite's default connection is disabled first: it holds the same organization.
 */
function azohoConnected(array $services, FakeZohoBooks $fake, string $key = 'shop-new', string $organizationId = FakeZohoBooks::ORGANIZATION_ID): Connection
{
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $id = $services['oauth']->selfClient(azohoPendingConnection($key)->id(), 'eu', $fake->issueSelfClientCode(\Elcreator\aZoho\OAuth\Scopes::required()))->id();
    $services['organizations']->select($id, $organizationId);
    $connection = $services['connections']->updateSettings($services['connections']->get($id), static fn (array $s) => ['export_enabled' => true] + $s);
    // The item azohoInvoiceMappings() maps for shipping.
    $fake->state()->organizations[$organizationId]['items'][AZOHO_SHIPPING_ITEM] = ['item_id' => AZOHO_SHIPPING_ITEM, 'name' => 'Delivery', 'sku' => '', 'rate' => 0.0,
        'product_type' => 'service', 'item_type' => 'sales', 'tax_id' => '', 'tax_name' => '', 'tax_percentage' => 0.0, 'status' => 'active'];
    $fake->clearJournal();

    return $connection;
}

/**
 * Contact and item resolvers, the router and the mapping services on the suite's database.
 *
 * @return array{mappings: \Elcreator\aZoho\Mappings\Mappings, contacts: \Elcreator\aZoho\Contacts\ContactResolver, items: \Elcreator\aZoho\Items\ItemResolver, router: \Elcreator\aZoho\Routing\ConnectionRouter, importer: \Elcreator\aZoho\Mappings\MappingImporter, exporter: \Elcreator\aZoho\Mappings\MappingExporter}
 */
function azohoResolvers(array $services, array $package = []): array
{
    $mappings = new \Elcreator\aZoho\Mappings\Mappings(new \Elcreator\aFina\Mappings\MappingRepository());
    $references = new \Elcreator\aFina\References\ExternalReferenceRepository();
    $operations = new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $package = azohoPackage($package);

    return [
        'mappings' => $mappings,
        'contacts' => new \Elcreator\aZoho\Contacts\ContactResolver($services['clients'], $references, $mappings, $operations, $package),
        'items' => new \Elcreator\aZoho\Items\ItemResolver($services['clients'], $references, $mappings, $operations, $package),
        'router' => azohoRouter($services['connections'], $mappings),
        'importer' => new \Elcreator\aZoho\Mappings\MappingImporter($mappings, $services['connections']),
        'exporter' => new \Elcreator\aZoho\Mappings\MappingExporter($mappings, $services['connections']),
    ];
}

function azohoRouter(\Elcreator\aZoho\Connections\ZohoConnections $connections, ?\Elcreator\aZoho\Mappings\Mappings $mappings = null, ?\Elcreator\aZoho\Orders\OrderSource $orders = null): \Elcreator\aZoho\Routing\ConnectionRouter
{
    $references = new \Elcreator\aFina\References\ExternalReferenceRepository();

    return new \Elcreator\aZoho\Routing\ConnectionRouter($connections, $mappings ?? new \Elcreator\aZoho\Mappings\Mappings(new \Elcreator\aFina\Mappings\MappingRepository()), $references,
        new \Elcreator\aZoho\Issuer\OrderInvoices($references, new \Elcreator\aFina\Operations\OperationQueries()), $orders);
}

/** aFina's real choice of the invoicing service, with Zoho in it; `rules` are the `document_issuers.rules` of the site. Kept in the container, so a test and its exports share one. */
function azohoIssuers(array $services): object
{
    $app = Container::getInstance();

    if (!$app->bound('azoho.test.issuers')) {
        $set = new class () {
            public array $rules = [];
            public \Elcreator\aFina\Documents\Issuers\IssuerRegistry $registry;
            public \Elcreator\aFina\Documents\Issuers\DocumentIssuers $issuers;
            public \Elcreator\aZoho\Issuer\ZohoIssuer $zoho;
            public \Elcreator\aZoho\Issuer\OrderClaims $claims;
        };
        $set->registry = new \Elcreator\aFina\Documents\Issuers\IssuerRegistry();
        $set->issuers = new \Elcreator\aFina\Documents\Issuers\DocumentIssuers($set->registry, static fn () => $set->rules, new \Elcreator\aFina\Documents\DocumentQueries(),
            new \Elcreator\aFina\Delivery\DeliveryOperations(), new \Elcreator\aFina\Checkpoints\CheckpointRepository());
        $set->zoho = new \Elcreator\aZoho\Issuer\ZohoIssuer($services['connections'], azohoRouter($services['connections']),
            new \Elcreator\aZoho\Issuer\OrderInvoices(new \Elcreator\aFina\References\ExternalReferenceRepository(), new \Elcreator\aFina\Operations\OperationQueries()));
        $set->registry->register($set->zoho);
        $set->claims = new \Elcreator\aZoho\Issuer\OrderClaims($set->zoho, static fn () => $set->issuers, static fn () => $set->registry);
        $app->instance('azoho.test.issuers', $set);
    }

    return $app->make('azoho.test.issuers');
}

/** Whether this aFina lists choices after connect, so aZoho's form carries the organization field. */
function azohoOrganizationField(): bool
{
    return property_exists(\Elcreator\aFina\Connections\ConnectionField::class, 'choicesAfterConnect')
        && interface_exists(\Elcreator\aFina\Connections\ChoicesProvidingConnectionSource::class);
}

/** The mappings an order in EUR and CZK needs in the fake's seeded organization. */
function azohoInvoiceMappings(Connection $connection): void
{
    foreach (['EUR' => '9000000000101', 'CZK' => '9000000000102'] as $currency => $id) {
        azohoMapping(\Elcreator\aZoho\Mappings\MappingDomains::CURRENCY, $currency, $id, $connection->id());
    }

    azohoMapping(\Elcreator\aZoho\Mappings\MappingDomains::TAX, '*|*|*|*', ['tax_id' => '9000000000111'], $connection->id());
    azohoMapping(\Elcreator\aZoho\Mappings\MappingDomains::PAYMENT_MODE, '*', 'others', $connection->id());
    azohoMapping(\Elcreator\aZoho\Mappings\MappingDomains::DEPOSIT_ACCOUNT, '*', '9000000000901', $connection->id());
    azohoMapping(\Elcreator\aZoho\Mappings\MappingDomains::ACCOUNT, 'shipping', AZOHO_SHIPPING_ITEM, $connection->id());
}

/** Everything the readiness check asks of the mappings of a freshly connected connection. */
function azohoReadyMappings(Connection $connection): void
{
    azohoInvoiceMappings($connection);
}

/** Removes a mapping a helper made. */
function azohoUnmap(string $domain, string $key, string $connectionId): void
{
    \Illuminate\Support\Facades\DB::table('afina_mappings')->where(['domain' => $domain, 'source_key' => $key, 'connection_id' => $connectionId])->delete();
}

/**
 * sCommerce's table of delivery methods with these rows, active unless they say otherwise.
 *
 * @param list<array<string, mixed>> $rows `class` is the short name of an sCommerce class, or a full one
 */
function azohoDeliveryMethods(array $rows): void
{
    $schema = Container::getInstance()->make('db.schema');
    $schema->dropIfExists('s_delivery_methods');
    $schema->create('s_delivery_methods', function (\Illuminate\Database\Schema\Blueprint $table) {
        $table->id();
        $table->string('class');
        $table->boolean('active')->default(false);
        $table->decimal('cost', 9, 2)->default(0);
        $table->decimal('minimum', 9, 2)->nullable();
        $table->text('formula')->nullable();
        $table->text('settings')->default('[]');
    });

    foreach ($rows as $row) {
        $class = $row['class'] ?? 'CourierDelivery';
        \Illuminate\Support\Facades\DB::table('s_delivery_methods')->insert(['class' => str_contains($class, '\\') ? $class : 'Seiger\\sCommerce\\Delivery\\' . $class] + $row + ['active' => true]);
    }
}

/** An order of one 100.00 line with 23.00 shipping, gross, that adds up. */
function azohoSimpleOrder(array $o = []): \Elcreator\aFina\Commerce\OrderSnapshot
{
    return azohoOrder($o + ['lines' => [azohoLine()], 'total' => new \Elcreator\aFina\Events\Money(12300, 'EUR'), 'shipping' => ['cost' => '23.00']]);
}

/** The tax step with the default resolver; `$package` is the whole config. */
function azohoOrderTaxes(array $services, \Elcreator\aZoho\Mappings\Mappings $mappings, array $package): \Elcreator\aZoho\Tax\OrderTaxes
{
    return new \Elcreator\aZoho\Tax\OrderTaxes(
        new \Elcreator\aZoho\Tax\MappedTaxResolver($services['connections'], $mappings, $package),
        new \Elcreator\aZoho\Tax\TaxContextFactory($mappings, $package),
        new \Elcreator\aZoho\Tax\TaxDecisionValidator($package, $services['clients']->clock()),
    );
}

/** The invoice builder on the suite's database, wired as the provider wires it. */
function azohoInvoiceBuilder(array $services, array $package = [], ?\Illuminate\Contracts\Events\Dispatcher $events = null): \Elcreator\aZoho\Invoices\InvoiceBuilder
{
    $resolvers = azohoResolvers($services, $package);
    $package = \Elcreator\aZoho\aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $package);
    $taxes = azohoOrderTaxes($services, $resolvers['mappings'], $package);

    return new \Elcreator\aZoho\Invoices\InvoiceBuilder($taxes, $resolvers['contacts'], $resolvers['items'], $resolvers['mappings'], $package, static fn () => $events);
}

/** An order source holding the snapshots of `$orders`, which a test may replace between calls. */
function azohoShop(array $orders): \Elcreator\aFina\Commerce\OrderProviderInterface
{
    $shop = new class () implements \Elcreator\aFina\Commerce\OrderProviderInterface {
        /** @var array<string, \Elcreator\aFina\Commerce\OrderSnapshot> */
        public array $orders = [];

        public int $reads = 0;

        /** Runs before a read, e.g. to change an order meanwhile. @var (callable(self, string): void)|null */
        public $onRead = null;

        public function get(string $localId): \Elcreator\aFina\Commerce\OrderSnapshot
        {
            $this->reads++;

            if ($this->onRead !== null) {
                ($this->onRead)($this, $localId);
            }

            return $this->orders[$localId] ?? throw new \Elcreator\aFina\Commerce\NotFoundException('No order ' . $localId);
        }
    };

    foreach ($orders as $order) {
        $shop->orders[$order->localId] = $order;
    }

    return $shop;
}

function azohoReconciliation(): \Elcreator\aFina\Reconciliation\Reconciliation
{
    return new \Elcreator\aFina\Reconciliation\Reconciliation(new \Elcreator\aFina\Reconciliation\Values(static fn () => Container::getInstance()->make(Crypt::class)));
}

/**
 * The invoice export on the suite's database, wired as the provider wires it.
 *
 * @return array{exporter: \Elcreator\aZoho\Invoices\InvoiceExporter, documents: \Elcreator\aZoho\Invoices\InvoiceDocuments, orders: \Elcreator\aZoho\Orders\OrderSource, ledger: \Elcreator\aZoho\Differences\InvoiceLedger}
 */
function azohoInvoices(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = [], ?\Illuminate\Contracts\Events\Dispatcher $events = null, ?\Closure $onCreated = null): array
{
    $config = \Elcreator\aZoho\aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $package);
    $publisher = new \Elcreator\aFina\Outbox\OutboxPublisher(new \Elcreator\aFina\Events\SubscriptionRegistry(), 'eu');
    $orders = new \Elcreator\aZoho\Orders\OrderSource($shop);
    $documents = new \Elcreator\aZoho\Invoices\InvoiceDocuments($publisher, new \Elcreator\aFina\Documents\DocumentRegistry($publisher), $services['clients']->clock(), $services['logger']);
    $builder = azohoInvoiceBuilder($services, $package, $events);
    $ledger = new \Elcreator\aZoho\Differences\InvoiceLedger(azohoReconciliation(), new \Elcreator\aFina\Reconciliation\ReconciliationQueries(), $builder, $documents, $orders,
        new \Elcreator\aFina\References\ExternalReferenceRepository(), $services['logger']);
    $exporter = new \Elcreator\aZoho\Invoices\InvoiceExporter($builder, $documents, $services['clients'],
        new \Elcreator\aFina\References\ExternalReferenceRepository(), new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner()), $orders, $config, azohoIssuers($services)->claims, $ledger, $onCreated,
        $mails = azohoMails($services, $documents, $orders, $config));

    return ['exporter' => $exporter, 'documents' => $documents, 'orders' => $orders, 'ledger' => $ledger, 'mails' => $mails];
}

/** What tells aFina's ledger of e-mails; without {@see azohoMailLedger()} it is as on an aFina that has none. */
function azohoMails(array $services, \Elcreator\aZoho\Invoices\InvoiceDocuments $documents, \Elcreator\aZoho\Orders\OrderSource $orders, array $config): \Elcreator\aZoho\Invoices\InvoiceMails
{
    $app = Container::getInstance();

    return new \Elcreator\aZoho\Invoices\InvoiceMails(static fn () => $app->bound('azoho.test.mails') ? $app->make('azoho.test.mails')->ledger : null, $documents,
        new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner()), $orders, $config,
        static function (): \Elcreator\aFina\Jobs\DatabaseTaskQueue {
            $jobs = new \Elcreator\aFina\Jobs\JobHandlerRegistry();
            $jobs->register(\Elcreator\aZoho\Jobs\InvoicePdfJob::TYPE, \Elcreator\aZoho\Jobs\InvoicePdfJob::class);

            return new \Elcreator\aFina\Jobs\DatabaseTaskQueue($jobs);
        }, $services['logger']);
}

/**
 * aFina's real ledger of e-mails to buyers with these senders (`['invoice' => 'service']`), in the container from then on.
 *
 * @param array<string, mixed> $services with `disk`, a folder for the document files
 * @param array<string, string> $senders purpose to `service` or `afina`; a purpose left out is off
 * @return object{ledger: \Elcreator\aFina\BuyerMail\BuyerMails, senders: \Elcreator\aFina\BuyerMail\BuyerMailSenders, run: \Closure}
 */
function azohoMailLedger(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $senders, array $package = []): object
{
    $app = Container::getInstance();
    $settings = $app->make(\Elcreator\aFina\BuyerMail\BuyerMailSetting::class);
    $key = \Elcreator\aFina\BuyerMail\BuyerMailSetting::key('live');
    $current = $settings->read($key);
    $value = array_map(static fn (string $sender) => ['on' => true, 'sender' => $sender], $senders);
    \Illuminate\Support\Facades\DB::transaction(static fn () => $settings->write($key, $settings->validate($key, $value, $current, false), $current, new \Elcreator\aFina\Settings\SettingDecision('manager:1')));

    if ($app->bound('azoho.test.mails')) {
        return $app->make('azoho.test.mails');
    }

    $queries = new \Elcreator\aFina\Documents\DocumentQueries();
    $issuers = azohoIssuers($services);
    $registry = new \Elcreator\aFina\BuyerMail\BuyerMailSenders();
    $sender = new \Elcreator\aZoho\Invoices\ZohoMailSender($services['connections'], azohoInvoices($services, $shop, $package)['exporter'], $services['clients'], $queries,
        new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner()));
    $disk = new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter = new \League\Flysystem\Local\LocalFilesystemAdapter($services['disk'])), $adapter);
    $app->instance('filesystem', new class ($disk) {
        public function __construct(private readonly \Illuminate\Contracts\Filesystem\Filesystem $disk)
        {
        }

        public function disk(): \Illuminate\Contracts\Filesystem\Filesystem
        {
            return $this->disk;
        }
    });
    $files = new \Elcreator\aFina\Documents\DocumentFiles();
    $transport = new class () implements \Elcreator\aFina\BuyerMail\BuyerMailTransport {
        /** @var list<\Elcreator\aFina\BuyerMail\BuyerMailMessage> */
        public array $sent = [];

        public function send(\Elcreator\aFina\BuyerMail\BuyerMailMessage $message): \Elcreator\aFina\BuyerMail\MailOutcome
        {
            $this->sent[] = $message;

            return \Elcreator\aFina\BuyerMail\MailOutcome::sent();
        }
    };
    $ledger = new \Elcreator\aFina\BuyerMail\BuyerMails($settings, $registry, $queries, $issuers->issuers, $issuers->registry);
    $wired = azohoInvoices($services, $shop, $package);
    $registry->register(interface_exists(\Elcreator\aFina\BuyerMail\ProvidesDocumentFile::class)
        ? new \Elcreator\aZoho\Invoices\ZohoMailFiles($sender, $services['connections'], $queries, $wired['mails']) : $sender);
    $app->instance(\Elcreator\aZoho\Jobs\InvoicePdfJob::class, new \Elcreator\aZoho\Jobs\InvoicePdfJob($wired['mails'], $services['connections'], $wired['exporter'], $wired['orders'], $services['clients'], $queries,
        new \Elcreator\aFina\Documents\DocumentRegistry(new \Elcreator\aFina\Outbox\OutboxPublisher(new \Elcreator\aFina\Events\SubscriptionRegistry(), 'eu')), $files));
    $app->instance('azoho.test.mails', $set = (object) ['ledger' => $ledger, 'senders' => $registry, 'files' => $files, 'transport' => $transport,
        // aFina's command `afina:buyer-mails:send`.
        'run' => static fn (): array => (new \Elcreator\aFina\BuyerMail\BuyerMailRun($ledger, $registry, $transport, $queries, $files, static fn () => $shop))->run()]);

    return $set;
}

/** A capture of these orders as the minimised view the consumer gets. */
function azohoCapture(array $orderIds = ['813'], array $payload = []): \Elcreator\aFina\Events\IntegrationEvent
{
    return azohoEvent('PaymentCaptured', 'afina', 'payment', 'a3f0c1d2-0000-4000-8000-000000000001', $payload + [
        'environment' => 'live',
        'method_code' => 'stripe',
        'captured_at' => '2026-12-09T23:30:00.000Z',
        'fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001',
        'provider' => 'stripe',
        'provider_ref' => 'ch_demo_1',
        'amount_minor' => 12300 * max(1, count($orderIds)),
        'currency' => 'EUR',
        'allocations' => array_map(static fn (string $id) => ['commerce_source' => 'scommerce', 'order_local_id' => $id, 'amount_minor' => 12300], $orderIds),
    ]);
}

/** A refund of money captured by {@see azohoCapture()}, as the minimised view the consumer gets. */
function azohoRefund(int $minor = 12300, array $payload = []): \Elcreator\aFina\Events\IntegrationEvent
{
    return azohoEvent('PaymentRefunded', 'afina', 'payment', 'a3f0c1d2-0000-4000-8000-000000000001', $payload + [
        'environment' => 'live',
        'method_code' => 'stripe',
        'refunded_at' => '2026-12-11T23:30:00.000Z',
        'fact_id' => 'f0c1d2e3-0000-4000-8000-000000000002',
        'provider' => 'stripe',
        'provider_ref' => 're_demo_1',
        'amount_minor' => $minor,
        'currency' => 'EUR',
        'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => $minor]],
        'lines' => [],
    ]);
}

function azohoEvent(string $type, string $source, string $entity, string $id, array $payload): \Elcreator\aFina\Events\IntegrationEvent
{
    return new \Elcreator\aFina\Events\IntegrationEvent(\Elcreator\aFina\Events\IntegrationEvent::newId(), $type, 1, $source, $entity, $id, null,
        '2026-12-10T10:00:00.000Z', '2026-12-10T10:00:00.000Z', \Elcreator\aFina\Events\IntegrationEvent::newId(), null, $payload);
}

/** An order event as aFina's sCommerce adapter publishes it. */
function azohoOrderEvent(string $type = 'OrderUpdated', string $orderId = '813', array $payload = []): \Elcreator\aFina\Events\IntegrationEvent
{
    return azohoEvent($type, 'scommerce', 'order', $orderId, $payload + ['environment' => 'live']);
}

/** Runs it as if the kernel's clock were that much later, e.g. when a request without an answer can no longer arrive. */
function azohoLater(int $seconds, callable $call): mixed
{
    Carbon::setTestNow(Carbon::now()->addSeconds($seconds));

    try {
        return $call();
    } finally {
        Carbon::setTestNow();
    }
}

/** What an event does to the invoices of a connection, over {@see azohoInvoices()}. */
function azohoDelivery(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = [], ?\Illuminate\Contracts\Events\Dispatcher $events = null, ?\Closure $onSettled = null,
    ?array $wired = null): \Elcreator\aZoho\Delivery\InvoiceDelivery
{
    $resolvers = azohoResolvers($services, $package);
    $config = \Elcreator\aZoho\aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $package);
    ['exporter' => $exporter, 'orders' => $orders, 'documents' => $documents, 'payments' => $payments, 'refunds' => $refunds, 'ledger' => $ledger]
        = $wired ?? azohoRefunds($services, $shop, $package, $events, $onSettled);
    $operations = new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner());

    return new \Elcreator\aZoho\Delivery\InvoiceDelivery($services['connections'], $orders, $resolvers['router'],
        new \Elcreator\aZoho\Invoices\InvoiceTrigger($resolvers['mappings'], $config), $exporter, $payments, $refunds,
        new \Elcreator\aZoho\Invoices\InvoiceCanceller($exporter, $documents, $refunds, $services['clients'], $operations, $ledger, $config), new \Elcreator\aFina\Commerce\JournalOrderStatusHistory(), azohoIssuers($services)->claims,
        reviews: new \Elcreator\aZoho\Review\Reviews($services['clients']->clock()), links: azohoLinks($services, $shop, $package));
}

/** The question about a customer Zoho shows under another contact. */
function azohoLinks(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = []): \Elcreator\aZoho\Contacts\CustomerLinks
{
    return new \Elcreator\aZoho\Contacts\CustomerLinks(azohoResolvers($services, $package)['contacts'], new \Elcreator\aFina\References\ExternalReferenceRepository(),
        new \Elcreator\aZoho\Orders\OrderSource($shop), $services['clients'], new \Elcreator\aZoho\Review\Reviews($services['clients']->clock()), azohoPackage($package));
}

/**
 * The refunds of a connection as the provider wires them: credit notes of aZoho, and the accountant's tasks.
 *
 * @param \Closure|null $onMatched runs with the source and id of the order when an accountant's credit note fits its refund
 * @return array{exporter: \Elcreator\aZoho\Invoices\InvoiceExporter, orders: \Elcreator\aZoho\Orders\OrderSource, documents: \Elcreator\aZoho\Invoices\InvoiceDocuments, payments: \Elcreator\aZoho\Payments\PaymentExporter, refunds: \Elcreator\aZoho\Refunds\RefundExporter, accountant: \Elcreator\aZoho\Refunds\AccountantRefunds, reviews: \Elcreator\aZoho\Review\Reviews, ledger: \Elcreator\aZoho\Differences\InvoiceLedger}
 */
function azohoRefunds(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = [], ?\Illuminate\Contracts\Events\Dispatcher $events = null, ?\Closure $onSettled = null, ?\Closure $onMatched = null,
    ?\Elcreator\aZoho\Refunds\LedgerCorrections $corrections = null): array
{
    $resolvers = azohoResolvers($services, $package);
    $config = \Elcreator\aZoho\aZohoServiceProvider::mergeConfig(require azohoPath('config/aZoho.php'), $package);
    ['exporter' => $exporter, 'orders' => $orders, 'documents' => $documents, 'ledger' => $ledger] = azohoInvoices($services, $shop, $package, $events);
    $clock = $services['clients']->clock();

    $references = new \Elcreator\aFina\References\ExternalReferenceRepository();
    $operations = new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner());
    $payments = new \Elcreator\aZoho\Payments\PaymentExporter($exporter, $services['clients'], $references, $operations, $resolvers['mappings'], $config,
        new \Elcreator\aZoho\Payments\PaymentRows($clock));
    $publisher = new \Elcreator\aFina\Outbox\OutboxPublisher(new \Elcreator\aFina\Events\SubscriptionRegistry(), 'eu');
    $reviews = new \Elcreator\aZoho\Review\Reviews($clock);
    $corrections ??= \Elcreator\aZoho\Refunds\LedgerCorrections::make();
    $accountant = new \Elcreator\aZoho\Refunds\AccountantRefunds($exporter, $payments, $documents, $references, $reviews, $clock,
        new \Elcreator\aFina\Documents\DocumentRegistry($publisher), $onMatched, $services['logger'], azohoConnections(), $corrections);
    $refunds = new \Elcreator\aZoho\Refunds\RefundExporter($exporter, $payments,
        new \Elcreator\aZoho\Refunds\CreditNoteBuilder(azohoOrderTaxes($services, $resolvers['mappings'], $config), $resolvers['mappings'], $config),
        new \Elcreator\aZoho\Refunds\CreditNoteDocuments(new \Elcreator\aFina\Documents\DocumentRegistry($publisher), $clock, $services['logger']),
        $services['clients'], $references, $operations, $config, $onSettled, $accountant, $corrections);

    return ['exporter' => $exporter, 'orders' => $orders, 'documents' => $documents, 'payments' => $payments, 'refunds' => $refunds, 'accountant' => $accountant, 'reviews' => $reviews,
        'ledger' => $ledger];
}

/** An item in the fake's books for the line of partial credit notes. */
function azohoRefundItem(array $services, Connection $connection): string
{
    return (string) $services['clients']->forConnection($connection)->post('/items', ['name' => 'Refund', 'rate' => 0])->json('item.item_id');
}

/**
 * The status check of exported invoices, wired as the provider wires it; it takes payments over only with `$finance`, through aFina's
 * ledger of external money unless `$ledger` is false (an aFina without it) or a ledger of the test's own.
 */
function azohoPoller(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = [], ?\Elcreator\aFina\Finance\Internal\InternalPayments $finance = null,
    bool|\Elcreator\aFina\Finance\External\ExternalMoneyLedger $ledger = true, ?\Elcreator\aZoho\Refunds\LedgerCorrections $corrections = null): \Elcreator\aZoho\Sync\StatusPoller
{
    $money = $ledger === false || $finance === null ? null : \Elcreator\aZoho\Payments\ExternalMoney::make(static fn () => $ledger === true ? azohoMoneyLedger($finance) : $ledger,
        new \Elcreator\aFina\References\ExternalReferenceRepository());
    ['exporter' => $exporter, 'documents' => $documents, 'orders' => $orders, 'ledger' => $ledger, 'mails' => $mails] = azohoInvoices($services, $shop, $package);
    $clock = $services['clients']->clock();
    $importer = new \Elcreator\aZoho\Payments\PaymentImporter(new \Elcreator\aZoho\Payments\PaymentRows($clock), new \Elcreator\aZoho\Review\Reviews($clock), $exporter, $orders,
        $services['clients'], new \Elcreator\aFina\References\ExternalReferenceRepository(), new \Elcreator\aZoho\Operations\ZohoOperations(new \Elcreator\aFina\Operations\DatabaseOperationRunner()),
        static fn () => $finance, static fn ($order): array => (new \Elcreator\aFina\Finance\Payments\PaymentQueries())->forOrder($order->localId, $order->environment, $order->source, 'order', 500),
        azohoPackage($package), $services['logger'], $money, azohoLinks($services, $shop, $package));

    ['refunds' => $refunds, 'accountant' => $accountant] = azohoRefunds($services, $shop, $package, corrections: $corrections);
    $discovery = new \Elcreator\aZoho\Refunds\CreditNoteDiscovery($refunds, $accountant, $exporter, $services['clients'], new \Elcreator\aFina\References\ExternalReferenceRepository(),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository(), new \Elcreator\aZoho\Review\Reviews($clock), $services['logger']);

    return new \Elcreator\aZoho\Sync\StatusPoller($documents, $exporter, $services['clients'], new \Elcreator\aFina\References\ExternalReferenceRepository(),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository(), $ledger, azohoPackage($package), $services['logger'], $importer, $discovery, $mails);
}

/** aFina's ledger of money recorded in an accounting service over the test's Finance, one per Finance as the container keeps it. */
function azohoMoneyLedger(\Elcreator\aFina\Finance\Internal\InternalPayments $finance): \Elcreator\aFina\Finance\External\ExternalMoneyLedger
{
    static $ledgers;
    $ledgers ??= new \WeakMap();
    $registry = new \Elcreator\aFina\Finance\ProviderRegistry();
    $registry->registerInternalSource(\Elcreator\aZoho\Payments\PaymentImporter::SOURCE);

    return $ledgers[$finance] ??= new \Elcreator\aFina\Finance\External\ExternalMoneyLedger($finance, $registry, new \Elcreator\aFina\Finance\External\ExternalOrigins(),
        new \Elcreator\aFina\References\ExternalReferenceRepository(), new \Elcreator\aFina\Finance\Payments\PaymentQueries());
}

/** The acceptance of differences, wired as the provider wires it. */
function azohoAcceptor(array $services, \Elcreator\aFina\Commerce\OrderProviderInterface $shop, array $package = []): \Elcreator\aZoho\Differences\DifferenceAcceptor
{
    ['exporter' => $exporter, 'documents' => $documents, 'orders' => $orders, 'ledger' => $ledger] = azohoInvoices($services, $shop, $package);

    return new \Elcreator\aZoho\Differences\DifferenceAcceptor($exporter, $documents, $orders, $services['clients'], $ledger, azohoPackage($package));
}

/** A payment of order 813, or of a record of another type with that id, in aFina's ledger. */
function azohoShopPayment(int $captured, int $refunded, string $type = 'order'): void
{
    $id = \Elcreator\aFina\Events\IntegrationEvent::newId();
    \Illuminate\Support\Facades\DB::table('afina_payments')->insert(['uuid' => $id, 'connection_id' => '', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce',
        'order_local_type' => $type, 'order_local_id' => '813', 'context' => '{}', 'amount_minor' => $captured, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured',
        'captured_minor' => $captured, 'refunded_minor' => $refunded, 'create_operation_key' => $id]);
}
