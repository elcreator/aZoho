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
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\ZohoGrant;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Readiness\ReadinessItem;
use Elcreator\aZoho\Support\Lang;
use Illuminate\Container\Container;

/**
 * Declares the Zoho connection kind to the aFina kernel (K36), so a Zoho connection can be
 * created, changed, tested and deleted from aFina's manager screen, its `afina:connection:*`
 * commands and its agent tools, next to aZoho's own screen.
 *
 * Declared fields are what an owner sets: label, data centre, whether orders are exported and the
 * optional OAuth client (secret, encrypted). Everything OAuth and the organization choice record (tokens,
 * organization, snapshot, `api_domain`) stays undeclared, so the kernel keeps it on every save.
 * OAuth runs in aZoho, and also through aFina's Connect where {@see ZohoOAuthConnectionSource} is used.
 *
 * `check()` never reports a connection active without a real read of its organization, and
 * never lifts `needs_reauth`: only a new grant in aZoho does.
 */
class ZohoConnectionSource implements ConnectionSource
{
    /** Setting: the needs_reauth (its status change time) a grant from aFina's Connect was stored in. */
    public const REAUTH_ANSWERED = 'reauth_answered';

    /** @var \Closure(): ZohoClientFactory */
    protected \Closure $clients;

    /** @param callable(): ZohoClientFactory $clients resolved when a check needs Zoho */
    public function __construct(protected readonly ConnectionRepository $connections, callable $clients)
    {
        $this->clients = \Closure::fromCallable($clients);
    }

    /**
     * The source this aFina takes: with aFina's Connect where it picks Zoho's data centre from the redirect back and
     * lets a package check the new grant with the service (K75), and where it lists choices after connect also takes the
     * organization from the connection form, and where it shows links also gives those into Zoho Books; else this
     * one, with OAuth in aZoho only.
     */
    public static function make(ConnectionRepository $connections, callable $clients): self
    {
        if (!interface_exists(\Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource::class)) {
            return new self($connections, $clients);
        }

        return match (true) {
            !self::offersOrganization() => new ZohoOAuthConnectionSource($connections, $clients),
            interface_exists(\Elcreator\aFina\Connections\LinkingConnectionSource::class) => new ZohoLinkingConnectionSource($connections, $clients),
            default => new ZohoOrganizationConnectionSource($connections, $clients),
        };
    }

    /** Whether this aFina's form takes the organization: it needs both the field's flag and the interface that lists its choices. */
    public static function offersOrganization(): bool
    {
        return interface_exists(\Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource::class)
            && property_exists(ConnectionField::class, 'choicesAfterConnect')
            && interface_exists(\Elcreator\aFina\Connections\ChoicesProvidingConnectionSource::class);
    }

    public function schemas(): array
    {
        return [new ConnectionSchema(ZohoConnections::PROVIDER, ZohoConnections::TYPE, ZohoConnections::ENVIRONMENTS, [
            new ConnectionField('label', label: 'aZoho::global.field_label', help: 'aZoho::global.field_label_help'),
            new ConnectionField('data_centre', 'enum', true, options: array_map(static fn (DataCentre $dc) => $dc->value, DataCentre::cases()),
                label: 'aZoho::global.field_data_centre', help: 'aZoho::global.field_data_centre_help'),
            ...$this->organizationFields(),
            new ConnectionField('export_enabled', 'bool', label: 'aZoho::global.field_export_enabled', help: 'aZoho::global.field_export_enabled_help'),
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

    /**
     * The organization field of aFina's form; none here, as this aFina cannot list choices after connect.
     *
     * @return list<ConnectionField>
     */
    protected function organizationFields(): array
    {
        return [];
    }

    /** Where the owner chooses the organization. */
    protected function organizationHint(): string
    {
        return 'Choose the Zoho organization in aZoho.';
    }

    /**
     * Finishes the organization choice aFina stored, or reports why it cannot stand. The base source never meets one:
     * only a form with the organization field stores it.
     *
     * @return Connection|ConnectionCheck the connection to go on with, or the check that ends here
     */
    protected function finishOrganization(Connection $connection): Connection|ConnectionCheck
    {
        return $connection;
    }

    /**
     * Refuses to switch the export on before the connection is ready for it ({@see ReadinessChecker}). An
     * export that runs already is never questioned, so any other setting of it saves as before. For the
     * sources aFina asks before a save.
     *
     * @param array<string, mixed> $fields the settings about to be stored
     * @return array<string, string> a message by field key
     */
    protected function exportErrors(array $fields, ?Connection $current): array
    {
        if (($fields['export_enabled'] ?? false) !== true || ($current?->config()['export_enabled'] ?? false) === true) {
            return [];
        }

        if ($current === null) {
            return ['export_enabled' => Lang::get('export_refused_new')];
        }

        $missing = Container::getInstance()->make(ReadinessChecker::class)->check($current, $fields)->missing();

        return $missing === [] ? [] : ['export_enabled' => Lang::get('export_refused', [
            'list' => implode(', ', array_map(static fn (ReadinessItem $item) => Lang::get('readiness_' . $item->key), $missing)),
        ])];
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

        $credentials = $connection->hasCredentials() ? $this->connections->withLock($connection->id(), fn (Connection $locked) => ZohoGrant::adopt(
            $this->connections, $locked, $this->connections->credentials($locked->id()), ($this->clients)()->package(),
        )) : [];

        if (($credentials[ZohoGrant::REFRESH_TOKEN] ?? '') === '') {
            return new ConnectionCheck('pending_auth', $this->connectHint(), ['connected' => false]);
        }

        $missing = Scopes::missing(ZohoGrant::scopes($credentials) ?? Scopes::required());

        if ($missing !== []) {
            return new ConnectionCheck('needs_reauth', 'Zoho granted fewer scopes than aZoho needs (' . implode(', ', $missing) . '). Connect again and approve all of them.', ['connected' => true]);
        }

        $recorded = $settings['accounts_server'] ?? null;

        if (is_string($recorded) && $recorded !== '' && $recorded !== $dc->accountsUrl()) {
            return new ConnectionCheck('needs_reauth', 'The data centre differs from the one the Zoho account was connected in. Connect again in aZoho.', ['connected' => true]);
        }

        if ($connection->status() === 'needs_reauth' && !self::grantedSince($credentials, $connection->statusChangedAt())
            && !self::answersReauth($settings, $connection)) {
            return new ConnectionCheck('needs_reauth', 'Zoho needs a new authorization. Connect again.', ['connected' => true]);
        }

        if (in_array($connection->status(), ['paused', 'disabled'], true)) {
            // The kernel keeps a paused or disabled status whatever the check says; aZoho sends nothing for it.
            return new ConnectionCheck('degraded', "The connection is {$connection->status()}; aZoho does not call Zoho for it. Resume it, then test.", ['connected' => true], false);
        }

        if (in_array($connection->status(), ['error', 'pending_auth', 'needs_reauth'], true)) {
            // The token manager uses active or degraded connections only; a test retries one an earlier check failed,
            // or one aFina's Connect stored a new grant for.
            $connection = $this->connections->transitionStatus($connection->id(), 'degraded', 'Testing the Zoho connection again.', ['error', 'pending_auth', 'needs_reauth']);
        }

        if (($settings[self::REAUTH_ANSWERED] ?? null) !== null) {
            // Used up: a later needs_reauth waits for another grant.
            $connection = (new ZohoConnections($this->connections))->updateSettings($connection, static function (array $s) {
                unset($s[self::REAUTH_ANSWERED]);

                return $s;
            });
        }

        $selected = (string) ($connection->config()['organization_id'] ?? '') !== '' && !ZohoConnections::organizationPending($connection);

        try {
            // Completing a choice aFina stored may ask Zoho, so a Zoho failure is mapped below like the health read.
            $finished = $this->finishOrganization($connection);

            if ($finished instanceof ConnectionCheck) {
                return $finished;
            }

            $connection = $finished;
            $selected = (string) ($connection->config()['organization_id'] ?? '') !== '';

            if (!$selected) {
                // Connected, organization not chosen yet: the grant works if Zoho lists the login's organizations.
                ($this->clients)()->forAccount($connection)->get('/organizations');

                return new ConnectionCheck('active', 'Connected. ' . $this->organizationHint(), ['connected' => true, 'organization' => false]);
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

    /** What the owner does to connect; aFina's Connect button where this aFina has one for Zoho. */
    protected function connectHint(): string
    {
        return 'Connect the Zoho account in aZoho (OAuth) to use this connection.';
    }

    /**
     * Whether aFina's Connect stored a grant while the connection was in its current needs_reauth, as
     * {@see ZohoOAuthConnectionSource::acceptGrantFrom()} records it.
     *
     * @param array<string, mixed> $settings
     */
    private static function answersReauth(array $settings, Connection $connection): bool
    {
        $answered = $settings[self::REAUTH_ANSWERED] ?? null;

        return is_string($answered) && $answered !== '' && $answered === self::reauthStamp($connection);
    }

    protected static function reauthStamp(Connection $connection): ?string
    {
        return $connection->statusChangedAt()?->format('U.u');
    }

    /**
     * Whether the stored grant came after the connection needed a new authorization: aFina's Connect stores it
     * and then asks for this check, which alone moves the connection on.
     *
     * @param array<string, string> $credentials
     */
    private static function grantedSince(array $credentials, ?\DateTimeImmutable $since): bool
    {
        $issued = (string) ($credentials[ZohoGrant::ISSUED_AT] ?? '');

        return $since !== null && $issued !== '' && ctype_digit($issued) && (int) $issued > $since->getTimestamp();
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
