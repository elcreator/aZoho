<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSource;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\OAuth\DataCentre;

/**
 * Declares the Zoho connection kind to the aFina kernel (K36), so a Zoho connection can be
 * created, changed, tested and deleted from aFina's manager screen, its `afina:connection:*`
 * commands and its agent tools, next to aZoho's own screen.
 *
 * Declared fields are what an owner types: label, data centre and the optional OAuth client
 * (secret, encrypted). Everything OAuth and the organization choice record (tokens,
 * organization, snapshot, `api_domain`) stays undeclared, so the kernel keeps it on every save.
 * OAuth itself always runs in aZoho.
 *
 * `check()` never reports a connection active without a real read of its organization, and
 * never lifts `needs_reauth`: only a new grant in aZoho does.
 */
final class ZohoConnectionSource implements ConnectionSource
{
    /** @var \Closure(): ZohoClientFactory */
    private \Closure $clients;

    /** @param callable(): ZohoClientFactory $clients resolved when a check needs Zoho */
    public function __construct(private readonly ConnectionRepository $connections, callable $clients)
    {
        $this->clients = \Closure::fromCallable($clients);
    }

    public function schemas(): array
    {
        return [new ConnectionSchema(ZohoConnections::PROVIDER, ZohoConnections::TYPE, ZohoConnections::ENVIRONMENTS, [
            new ConnectionField('label', label: 'aZoho::global.field_label', help: 'aZoho::global.field_label_help'),
            new ConnectionField('data_centre', 'enum', true, options: array_map(static fn (DataCentre $dc) => $dc->value, DataCentre::cases()),
                label: 'aZoho::global.field_data_centre', help: 'aZoho::global.field_data_centre_help'),
            new ConnectionField('client_id', secret: true, label: 'aZoho::global.field_client_id', help: 'aZoho::global.field_client_help'),
            new ConnectionField('client_secret', secret: true, label: 'aZoho::global.field_client_secret', help: 'aZoho::global.field_client_help'),
        ], 'aZoho::global.connection_zoho', ...self::accountForm())];
    }

    /**
     * The key form for aFina to check on every create; an aFina without account patterns takes none, and check()
     * still reports a key out of form there.
     *
     * @return array<string, string>
     */
    private static function accountForm(): array
    {
        return property_exists(ConnectionSchema::class, 'accountPattern')
            ? ['accountPattern' => ZohoConnections::ACCOUNT_PATTERN, 'accountHelp' => 'aZoho::global.field_account_help']
            : [];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $settings = $connection->config();

        if ($connection->managedBy() === 'config') {
            // afina:connections:sync rewrites the settings whole and would drop what OAuth recorded.
            return ConnectionCheck::failed('Declare Zoho connections in cms.settings.aZoho.connections and run azoho:connections:sync, not in cms.settings.aFina.connections.');
        }

        if (preg_match(ZohoConnections::KEY, $connection->accountKey()) !== 1) {
            return ConnectionCheck::failed('The account key of a Zoho connection is 1 to 64 lower-case letters, digits, dashes or underscores.');
        }

        try {
            $dc = DataCentre::fromConfig($settings['data_centre'] ?? null);
        } catch (ConfigurationException $e) {
            return ConnectionCheck::failed($e->getMessage());
        }

        $credentials = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];

        if (($credentials['refresh_token'] ?? '') === '') {
            return new ConnectionCheck('pending_auth', 'Connect the Zoho account in aZoho (OAuth) to use this connection.', ['connected' => false]);
        }

        $recorded = $settings['accounts_server'] ?? null;

        if (is_string($recorded) && $recorded !== '' && $recorded !== $dc->accountsUrl()) {
            return new ConnectionCheck('needs_reauth', 'The data centre differs from the one the Zoho account was connected in. Connect again in aZoho.', ['connected' => true]);
        }

        if ($connection->status() === 'needs_reauth') {
            return new ConnectionCheck('needs_reauth', 'Zoho needs a new authorization. Connect again in aZoho.', ['connected' => true]);
        }

        if (in_array($connection->status(), ['paused', 'disabled'], true)) {
            // The kernel keeps a paused or disabled status whatever the check says; aZoho sends nothing for it.
            return new ConnectionCheck('degraded', "The connection is {$connection->status()}; aZoho does not call Zoho for it. Resume it, then test.", ['connected' => true], false);
        }

        if (in_array($connection->status(), ['error', 'pending_auth'], true)) {
            // The token manager uses active or degraded connections only; a test retries one an earlier check failed.
            $connection = $this->connections->transitionStatus($connection->id(), 'degraded', 'Testing the Zoho connection again.', ['error', 'pending_auth']);
        }

        $selected = (string) ($settings['organization_id'] ?? '') !== '';

        try {
            if (!$selected) {
                // Connected, organization not chosen yet: the grant works if Zoho lists the login's organizations.
                ($this->clients)()->forAccount($connection)->get('/organizations');

                return new ConnectionCheck('active', 'Connected. Choose the Zoho organization in aZoho.', ['connected' => true, 'organization' => false]);
            }

            $organization = ($this->clients)()->forConnection($connection)->health()->json('organization', []);
        } catch (ZohoAuthException $e) {
            return new ConnectionCheck('needs_reauth', $e->getMessage(), ['connected' => true]);
        } catch (RateLimitException|TransientException $e) {
            // Usable once Zoho answers again; `error` would stop the token manager from trying.
            return new ConnectionCheck('degraded', $e->getMessage(), ['connected' => true, 'organization' => $selected]);
        } catch (AZohoException $e) {
            return ConnectionCheck::failed($e->getMessage(), ['connected' => true]);
        }

        $name = is_array($organization) ? (string) ($organization['name'] ?? '') : '';

        return new ConnectionCheck('active', $name !== '' ? "Connected to the Zoho organization {$name}." : 'Connected to Zoho.', ['connected' => true, 'organization' => true]);
    }

    public function deleteBlockers(Connection $connection): array
    {
        if ($connection->provider() !== ZohoConnections::PROVIDER) {
            return [];
        }

        // The kernel already refuses while external references, operations or deliveries remain.
        if ($connection->hasCredentials() && ($this->connections->credentials($connection->id())['refresh_token'] ?? '') !== '') {
            return ['It holds a Zoho authorization: disconnect it in aZoho first, which revokes the token at Zoho.'];
        }

        return [];
    }
}
