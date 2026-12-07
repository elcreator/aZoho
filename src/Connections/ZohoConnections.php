<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\OAuth\DataCentre;
use Illuminate\Support\Facades\DB;

/**
 * Zoho connections in the kernel's `afina_connections` (§6), through ConnectionRepository only.
 * The binding is (`zoho`, key, default environment); settings (§6.3) are the connection's plain
 * config, secrets (§6.2) its encrypted credentials. Status moves go through
 * `transitionStatus()`, never through a settings write.
 */
final class ZohoConnections
{
    public const PROVIDER = 'zoho';
    public const TYPE = 'accounting';
    public const ENVIRONMENT = '';
    public const CLIENT_TYPES = ['server', 'self'];

    private const KEY = '~^[a-z0-9][a-z0-9_-]{0,63}$~';

    /** Settings a config declaration may set (§28.2); never secrets. */
    private const DECLARED = ['label', 'data_centre', 'services', 'organization_id', 'azoho'];

    /** Recorded by OAuth and the organization choice; a forced sync leaves them alone once connected. */
    private const BOUND = ['data_centre', 'organization_id'];

    public function __construct(private readonly ConnectionRepository $connections)
    {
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
     * Creates a connection in the UI (§25.1 `POST /connections`): pending until OAuth.
     *
     * @param array{key?: mixed, label?: mixed, data_centre?: mixed, client_type?: mixed, client_id?: mixed, client_secret?: mixed} $input
     * @throws AZohoException ConnectionStateException INVALID or DUPLICATE_KEY, ConfigurationException for the data centre
     */
    public function create(array $input): Connection
    {
        $key = is_string($input['key'] ?? null) ? trim($input['key']) : '';
        $label = is_string($input['label'] ?? null) ? trim($input['label']) : '';
        $clientType = is_string($input['client_type'] ?? null) && $input['client_type'] !== '' ? $input['client_type'] : 'server';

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

        $connection = $this->connections->upsert(new ConnectionChange(self::PROVIDER, self::TYPE, self::ENVIRONMENT, $key, 'pending_auth', [
            'key' => $key,
            'label' => $label !== '' ? $label : $key,
            'services' => ['books'],
            'data_centre' => $dc->value,
            'export_enabled' => false,
        ]));

        $secrets = array_filter([
            'client_type' => $clientType,
            'client_id' => is_string($input['client_id'] ?? null) ? trim($input['client_id']) : '',
            'client_secret' => is_string($input['client_secret'] ?? null) ? $input['client_secret'] : '',
        ], static fn (string $v) => $v !== '');

        return $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), $secrets);
    }

    /** Whether the connection holds kernel references to Zoho documents (read-only). */
    public function hasDocuments(string $connectionId): bool
    {
        return DB::table('afina_external_refs')->where('connection_id', $connectionId)->exists();
    }

    public function findByKey(string $key): ?Connection
    {
        foreach ($this->all() as $connection) {
            if ($connection->accountKey() === $key && $connection->environment() === self::ENVIRONMENT) {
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
     * Mirrors config-declared connections (§28.2) into the kernel: new ones are created pending
     * OAuth, existing ones only get settings they lack, unless `$force`. Never deletes, never
     * stores secrets. A key held by a UI-managed connection is reported, not taken over.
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
                $report[$key] = $this->syncOne($key, $settings, $force);
            } catch (AZohoException|ConnectionException $e) {
                $report[$key] = 'skipped: ' . $e->getMessage();
            }
        }

        return $report;
    }

    /** @param array<string, mixed> $declared */
    private function syncOne(string $key, array $declared, bool $force): string
    {
        $existing = $this->findByKey($key);

        if ($existing === null) {
            $this->connections->upsert(new ConnectionChange(self::PROVIDER, self::TYPE, self::ENVIRONMENT, $key, 'pending_auth',
                $declared + ['label' => $key, 'services' => ['books'], 'export_enabled' => false], null, $key));

            return 'created';
        }

        if ($existing->configKey() !== $key) {
            return 'skipped: the key belongs to a connection managed in the UI';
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
