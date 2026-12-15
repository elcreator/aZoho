<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\Organization\OrganizationService;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Zoho connections in the kernel's `afina_connections` (§6), through the kernel's
 * ConnectionManager (create) and ConnectionRepository (aZoho's own settings and tokens).
 * The binding is (`zoho`, key, environment): `live` by default, `test` for a test organization
 * that takes the shop's test orders. Settings (§6.3) are the connection's plain config,
 * secrets (§6.2) its encrypted credentials. Status moves go through `transitionStatus()`,
 * never through a settings write.
 *
 * Every Zoho connection is managed in the UI as far as the kernel is concerned (`managed_by =
 * ui`), also one declared in `cms.settings.aZoho.connections`: aFina's screen, commands and
 * agent tools may change it, and `afina:connections:sync` never disables it. The settings key
 * `config_declared` marks the ones `azoho:connections:sync` keeps up to date.
 */
final class ZohoConnections
{
    public const PROVIDER = 'zoho';
    public const TYPE = 'accounting';
    public const ENVIRONMENT = 'live';
    public const ENVIRONMENTS = ['live', 'test'];
    public const CLIENT_TYPES = ['server', 'self'];

    /** The connection key, as aFina's account pattern (ConnectionField::pattern(): also read by the browser, so `-` is escaped). */
    public const ACCOUNT_PATTERN = '[a-z0-9][a-z0-9_\-]{0,63}';

    public const KEY = '~^' . self::ACCOUNT_PATTERN . '$~D';

    /** Settings a config declaration may set (§28.2); never secrets. */
    private const DECLARED = ['label', 'data_centre', 'services', 'organization_id', 'azoho'];

    /** The `organization_id` the sync stored from config, see declaredUnrecorded(). */
    public const ORGANIZATION_DECLARED = 'organization_declared';

    /** Recorded by OAuth and the organization choice; a forced sync leaves them alone once connected. */
    private const BOUND = ['data_centre', 'organization_id'];

    public function __construct(private readonly ConnectionRepository $connections, private ?ConnectionManager $manager = null)
    {
    }

    /** The kernel's ConnectionManager, which knows the Zoho kind through ZohoConnectionSource. */
    public function manager(): ConnectionManager
    {
        return $this->manager ??= Container::getInstance()->make(ConnectionManager::class);
    }

    public function repository(): ConnectionRepository
    {
        return $this->connections;
    }

    /** @throws ConnectionStateException NOT_FOUND, also for a connection of another provider */
    public function get(string $id): Connection
    {
        try {
            $connection = $this->connections->get($id);
        } catch (ConnectionException) {
            $connection = null;
        }

        if ($connection === null || $connection->provider() !== self::PROVIDER) {
            throw new ConnectionStateException(ConnectionStateException::NOT_FOUND, 'No Zoho connection with this id.');
        }

        return $connection;
    }

    /** @return list<Connection> */
    public function all(): array
    {
        $all = $this->connections->list(self::PROVIDER);
        // The kernel orders by created_at, then by random uuid: same-second rows would shuffle.
        usort($all, static fn (Connection $a, Connection $b) => strcmp($a->accountKey(), $b->accountKey()));

        return $all;
    }

    /**
     * Creates a connection in the UI (§25.1 `POST /connections`) through the kernel's
     * ConnectionManager: pending until OAuth.
     *
     * @param array{key?: mixed, label?: mixed, data_centre?: mixed, environment?: mixed, client_type?: mixed, client_id?: mixed, client_secret?: mixed} $input
     * @throws AZohoException ConnectionStateException INVALID or DUPLICATE_KEY, ConfigurationException for the data centre
     */
    public function create(array $input, ?string $actorId = null): Connection
    {
        $key = is_string($input['key'] ?? null) ? trim($input['key']) : '';
        $label = is_string($input['label'] ?? null) ? trim($input['label']) : '';
        $clientType = is_string($input['client_type'] ?? null) && $input['client_type'] !== '' ? $input['client_type'] : 'server';
        $environment = self::environment($input['environment'] ?? null);

        if (preg_match(self::KEY, $key) !== 1) {
            throw self::invalid('key', 'The key is 1 to 64 lower-case letters, digits, dashes or underscores.');
        }

        if (mb_strlen($label) > 191) {
            throw self::invalid('label', 'The label is at most 191 characters.');
        }

        if (!in_array($clientType, self::CLIENT_TYPES, true)) {
            throw self::invalid('client_type', 'The client type is server or self.');
        }

        $dc = DataCentre::fromConfig($input['data_centre'] ?? null);

        if ($this->findByKey($key) !== null) {
            throw new ConnectionStateException(ConnectionStateException::DUPLICATE_KEY, "A Zoho connection with the key {$key} exists already.", ['key' => $key]);
        }

        $client = array_filter([
            'client_id' => is_string($input['client_id'] ?? null) ? trim($input['client_id']) : '',
            'client_secret' => is_string($input['client_secret'] ?? null) ? $input['client_secret'] : '',
        ], static fn (string $v) => $v !== '');
        $connection = $this->createInKernel($key, $environment, $label !== '' ? $label : $key, $dc, $client, [], $actorId);

        // The client type picks the OAuth flow in aZoho; the kernel form does not offer it.
        return $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['client_type' => $clientType]);
    }

    /**
     * @param array<string, string> $client declared secrets (`client_id`, `client_secret`)
     * @param array<string, mixed> $settings further aZoho settings, outside the kernel form
     */
    private function createInKernel(string $key, string $environment, string $label, DataCentre $dc, array $client, array $settings, ?string $actorId): Connection
    {
        try {
            $connection = $this->manager()->create(self::PROVIDER, self::TYPE, $environment, $key, ['label' => $label, 'data_centre' => $dc->value], $client, $actorId)->connection;
        } catch (ConnectionRefused $e) {
            throw $e->reason === ConnectionRefused::EXISTS
                ? new ConnectionStateException(ConnectionStateException::DUPLICATE_KEY, "A Zoho connection with the key {$key} exists already.", ['key' => $key])
                : self::invalid($e->field !== '' ? $e->field : 'connection', $e->getMessage());
        }

        return $this->updateSettings($connection, static fn (array $s) => $s + ['key' => $key, 'services' => ['books'], 'export_enabled' => false] + $settings);
    }

    private static function environment(mixed $value): string
    {
        $environment = is_string($value) && trim($value) !== '' ? trim($value) : self::ENVIRONMENT;

        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw self::invalid('environment', 'The environment is live or test.');
        }

        return $environment;
    }

    /**
     * Whether the connection names an organization no choice finished for: aFina stores the bare `organization_id` of its
     * form, and aZoho records the claim and the `organization` of it in the check that follows. Until then nothing may
     * use the organization. The organization the config declares for the connection is used before a check records it:
     * not pending. One chosen on the form of such a connection is. An aFina without the form field stores no such choice.
     */
    public static function organizationPending(Connection $connection): bool
    {
        $id = (string) ($connection->config()['organization_id'] ?? '');

        return $id !== '' && ZohoConnectionSource::offersOrganization() && OrganizationService::recordedId($connection) !== $id && !self::declaredUnrecorded($connection);
    }

    /**
     * Whether the connection uses an organization that came from its entry in `cms.settings.aZoho.connections`, with
     * none recorded yet. The sync notes the id it stored (ORGANIZATION_DECLARED), so the connection keeps working when
     * the entry changes or goes; the entry itself answers for one synced before the sync noted it.
     */
    public static function declaredUnrecorded(Connection $connection): bool
    {
        $settings = $connection->config();

        if (($settings['config_declared'] ?? false) !== true || OrganizationService::recordedId($connection) !== '') {
            return false;
        }

        $id = (string) ($settings['organization_id'] ?? '');

        if ($id !== '' && (string) ($settings[self::ORGANIZATION_DECLARED] ?? '') === $id) {
            return true;
        }

        $entries = Container::getInstance()->make('config')->get('cms.settings.aZoho.connections', []);
        $declared = is_array($entries) ? ($entries[$connection->accountKey()]['organization_id'] ?? null) : null;

        return $id !== '' && is_scalar($declared) && (string) $declared === $id;
    }

    /** Whether the connection holds kernel references to Zoho documents (read-only). */
    public function hasDocuments(string $connectionId): bool
    {
        return DB::table('afina_external_refs')->where('connection_id', $connectionId)->exists();
    }

    /** Keys are unique per provider (§6.3); `$environment` narrows the search to one environment. */
    public function findByKey(string $key, ?string $environment = null): ?Connection
    {
        foreach ($this->all() as $connection) {
            if ($connection->accountKey() === $key && ($environment === null || $connection->environment() === $environment)) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Rewrites the settings with `$change(settings): settings`, keeping status and config key.
     * Bumps `config_revision`; a concurrent settings write fails with a kernel revision conflict.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function updateSettings(Connection $connection, callable $change): Connection
    {
        return $this->connections->upsert(new ConnectionChange(
            $connection->provider(),
            $connection->type(),
            $connection->environment(),
            $connection->accountKey(),
            $connection->status(),
            $change($connection->config()),
            $connection->configRevision(),
            $connection->configKey(),
        ));
    }

    /**
     * Mirrors config-declared connections (§28.2) into the kernel: new ones are created through
     * the kernel's ConnectionManager, pending OAuth; existing ones only get settings they lack,
     * unless `$force`. Never deletes, never stores secrets. A key held by a connection created
     * by hand, or one managed by `afina:connections:sync`, is reported, not taken over.
     *
     * @param array<string, mixed> $declared `cms.settings.aZoho.connections`
     * @return array<string, string> key => created|updated|unchanged|skipped: reason
     */
    public function syncFromConfig(array $declared, bool $force = false): array
    {
        $report = [];

        foreach ($declared as $key => $declaration) {
            $key = (string) $key;

            if (preg_match(self::KEY, $key) !== 1 || !is_array($declaration)) {
                $report[$key] = 'skipped: invalid key or declaration';

                continue;
            }

            try {
                $settings = ['key' => $key];

                foreach (self::DECLARED as $field) {
                    $value = $field === 'azoho' ? ($declaration['settings'] ?? null) : ($declaration[$field] ?? null);

                    if ($value !== null && $value !== '' && $value !== []) {
                        $settings[$field] = $value;
                    }
                }

                $settings['data_centre'] = DataCentre::fromConfig($settings['data_centre'] ?? null)->value;
                $report[$key] = $this->syncOne($key, self::environment($declaration['environment'] ?? null), $settings, $force);
            } catch (AZohoException|ConnectionException $e) {
                $report[$key] = 'skipped: ' . $e->getMessage();
            }
        }

        return $report;
    }

    /** @param array<string, mixed> $declared */
    private function syncOne(string $key, string $environment, array $declared, bool $force): string
    {
        $existing = $this->findByKey($key);

        if ($existing === null) {
            $dc = DataCentre::fromConfig($declared['data_centre']);
            $label = is_string($declared['label'] ?? null) && trim($declared['label']) !== '' ? trim($declared['label']) : $key;
            $this->createInKernel($key, $environment, $label, $dc, [], array_diff_key($declared, ['label' => 1, 'data_centre' => 1]) + ['config_declared' => true]
                + (isset($declared['organization_id']) ? [self::ORGANIZATION_DECLARED => (string) $declared['organization_id']] : []), 'config');

            return 'created';
        }

        if ($existing->managedBy() === 'config') {
            return 'skipped: the key belongs to a connection of cms.settings.aFina.connections';
        }

        if (($existing->config()['config_declared'] ?? false) !== true) {
            return 'skipped: the key belongs to a connection managed in the UI';
        }

        if ($existing->environment() !== $environment) {
            return 'skipped: the environment of a connection never changes';
        }

        $current = $existing->config();
        $kept = [];

        if ($force && $existing->hasCredentials()) {
            foreach (self::BOUND as $field) {
                if (array_key_exists($field, $declared) && ($current[$field] ?? null) !== null && $current[$field] !== $declared[$field]) {
                    $kept[] = $field;
                    unset($declared[$field]);
                }
            }
        }

        $merged = $force ? array_replace($current, $declared) : $current + $declared;

        if (isset($declared['organization_id']) && (string) ($merged['organization_id'] ?? '') === (string) $declared['organization_id']) {
            $merged[self::ORGANIZATION_DECLARED] = (string) $declared['organization_id'];
        }

        $note = $kept === [] ? '' : ' (kept ' . implode(', ', $kept) . ': set by connecting)';

        if ($merged == $current) {
            return 'unchanged' . $note;
        }

        $this->updateSettings($existing, static fn () => $merged);

        return 'updated' . $note;
    }

    private static function invalid(string $field, string $message): ConnectionStateException
    {
        return new ConnectionStateException(ConnectionStateException::INVALID, $message, ['field' => $field]);
    }
}
