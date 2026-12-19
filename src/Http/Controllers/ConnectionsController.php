<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http\Controllers;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ModulePage;
use Elcreator\aZoho\Manager\ZohoTab;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Organization\OrganizationService;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\SiteUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The manager JSON endpoints of connecting (§25.1): the module page, create, OAuth start,
 * self-client code, organization list and choice, metadata refresh, disconnect. Thin: every rule
 * lives in the services. The page needs `azoho_view`, every action `azoho_manage`, both read
 * from the stored role. Answers are
 * `{ok: true, …}` or `{ok: false, error, message}` with 403, 404, 409, 422 or 502; secrets are
 * never part of an answer.
 */
final class ConnectionsController
{
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly OAuthService $oauth,
        private readonly OrganizationService $organizations,
        private readonly ManagerAccess $access,
        private readonly ?SiteUrls $urls = null,
    ) {
    }

    /**
     * The module page (also where the legacy OAuth callback lands). A script asking for JSON gets
     * the connections and, after a callback, its outcome and where aFina's connections screen is
     * (`connections_screen`), which is where a connection is made and its organization chosen.
     * A person opening the module is sent to aZoho's tab in aFina's module, or to that screen on an
     * aFina without package tabs; when aFina's manager module is off, or the callback brought an error, a plain page
     * lists the connections instead. Needs `azoho_view`.
     */
    public function index(Request $request): HttpResponse
    {
        $oauth = $request->query('oauth');
        $oauth = in_array($oauth, ['ok', 'error'], true) ? $oauth : null;
        $code = $request->query('code');
        $code = $oauth === 'error' && is_string($code) && preg_match('~^azoho\.[a-z_.]{1,60}$~', $code) === 1 ? $code : null;

        if (!$request->expectsJson()) {
            return $this->page($oauth, $code);
        }

        return $this->act(fn () => [
            'oauth' => $oauth,
            'code' => $code,
            'connections' => array_map(self::view(...), $this->connections->all()),
            'may_manage' => $this->access->allows($this->access->currentUserId(), Permissions::MANAGE),
            'connections_screen' => ($this->urls ?? new SiteUrls())->afinaModule(),
            'data_centres' => array_map(static fn (DataCentre $dc) => $dc->value, DataCentre::cases()),
        ], Permissions::VIEW);
    }

    private function page(?string $oauth, ?string $code): HttpResponse
    {
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private'];

        if (!$this->access->allows($this->access->currentUserId(), Permissions::VIEW)) {
            return new Response(ModulePage::render([], null, null, true), 403, $headers);
        }

        $urls = $this->urls ?? new SiteUrls();
        $afina = $urls->afinaManagerEnabled() ? $urls->afinaModule() : null;

        if ($afina !== null && $oauth === null && ZohoTab::registered()) {
            return new RedirectResponse($urls->zohoTab(), 302, ['Cache-Control' => 'no-store, private']);
        }

        if ($afina !== null && $oauth !== 'error') {
            // aFina's tab names its own outcomes; a legacy aZoho sign-in that succeeded is its "connected".
            return new RedirectResponse($afina . ($oauth === 'ok' ? '&oauth=connected' : ''), 302, ['Cache-Control' => 'no-store, private']);
        }

        $notice = null;

        if ($oauth === 'error') {
            $key = 'error_' . str_replace('.', '_', (string) $code);
            $notice = $code !== null && Lang::get($key) !== Lang::PREFIX . $key ? Lang::get($key) : Lang::get('module_oauth_failed');
        }

        return new Response(ModulePage::render(array_map(self::view(...), $this->connections->all()), $notice, $afina), 200, $headers);
    }

    public function create(Request $request): JsonResponse
    {
        return $this->act(fn (int $user) => ['connection' => self::view($this->connections->create(
            self::input($request, ['key', 'label', 'data_centre', 'environment', 'client_type', 'client_id', 'client_secret']),
            (string) $user,
        ))]);
    }

    public function scopes(): JsonResponse
    {
        return $this->act(fn () => ['scopes' => Scopes::scopeString()]);
    }

    public function oauthStart(Request $request, string $id): JsonResponse
    {
        return $this->act(fn (int $user) => ['authorize_url' => $this->oauth->start($id, $user, self::input($request, ['data_centre'])['data_centre'] ?? null)]);
    }

    public function selfClient(Request $request, string $id): JsonResponse
    {
        $in = self::input($request, ['data_centre', 'code']);

        return $this->act(fn () => ['connection' => self::view($this->oauth->selfClient($id, $in['data_centre'] ?? '', $in['code'] ?? ''))]);
    }

    /** @deprecated The organization is chosen on aFina's connection form; kept for one release over the same code. */
    public function organizations(string $id): JsonResponse
    {
        return $this->act(fn () => $this->organizations->organizations($id));
    }

    /** @deprecated The organization is chosen on aFina's connection form; kept for one release over the same code. */
    public function selectOrganization(Request $request, string $id): JsonResponse
    {
        return $this->act(function () use ($request, $id) {
            $result = $this->organizations->select($id, self::input($request, ['organization_id'])['organization_id'] ?? '');

            return ['connection' => self::view($result['connection']), 'metadata_error' => $result['metadata_error']];
        });
    }

    public function refreshMetadata(string $id): JsonResponse
    {
        return $this->act(fn () => ['connection' => self::view($this->organizations->refreshMetadata($id))]);
    }

    public function disconnect(Request $request, string $id): JsonResponse
    {
        $in = self::input($request, ['confirm', 'forget_client']);

        return $this->act(function () use ($id, $in) {
            if (!filter_var($in['confirm'] ?? false, FILTER_VALIDATE_BOOL)) {
                throw new ConnectionStateException(ConnectionStateException::INVALID, 'Confirm the disconnect.', ['field' => 'confirm']);
            }

            $result = $this->oauth->disconnect($id, filter_var($in['forget_client'] ?? false, FILTER_VALIDATE_BOOL));

            return ['connection' => self::view($result['connection']), 'revoked' => $result['revoked']];
        });
    }

    /** The connection as the UI may see it: settings without secrets, kernel state, no credentials. */
    public static function view(Connection $connection): array
    {
        $settings = $connection->config();
        $snapshot = is_array($settings['org_snapshot'] ?? null) ? $settings['org_snapshot'] : null;

        return [
            'id' => $connection->id(),
            'key' => $connection->accountKey(),
            'environment' => $connection->environment(),
            'label' => $settings['label'] ?? $connection->accountKey(),
            'status' => $connection->status(),
            'status_reason' => $connection->statusReason(),
            'managed_by' => $connection->managedBy(),
            'data_centre' => $settings['data_centre'] ?? null,
            'organization_id' => $settings['organization_id'] ?? null,
            'organization' => $settings['organization'] ?? null,
            'snapshot_fetched_at' => $snapshot['fetched_at'] ?? null,
            'snapshot_unavailable' => array_keys(is_array($snapshot['unavailable'] ?? null) ? $snapshot['unavailable'] : []),
            'export_enabled' => (bool) ($settings['export_enabled'] ?? false),
            'has_credentials' => $connection->hasCredentials(),
            'throttled_until' => $connection->throttledUntil()?->format(DATE_ATOM),
            'config_revision' => $connection->configRevision(),
        ];
    }

    /** @param callable(int): array<string, mixed> $action gets the manager's user id */
    private function act(callable $action, string $permission = Permissions::MANAGE): JsonResponse
    {
        try {
            return new JsonResponse(['ok' => true] + $action($this->access->require($permission)));
        } catch (AZohoException $e) {
            return new JsonResponse(['ok' => false, 'error' => $e->errorCode, 'message' => $e->userMessage()] + array_filter(['field' => $e->context['field'] ?? null]), self::status($e));
        } catch (ConnectionException) {
            // A concurrent settings write: the kernel refused ours on the revision.
            $e = new ConnectionStateException(ConnectionStateException::CONFLICT, 'The connection changed meanwhile.');

            return new JsonResponse(['ok' => false, 'error' => $e->errorCode, 'message' => $e->userMessage()], 409);
        }
    }

    private static function status(AZohoException $e): int
    {
        return match (true) {
            $e->errorCode === ConnectionStateException::NOT_FOUND => 404,
            $e->errorCode === ConnectionStateException::FORBIDDEN => 403,
            in_array($e->errorCode, [ConnectionStateException::DUPLICATE_KEY, ConnectionStateException::DUPLICATE_ORG, ConnectionStateException::ORG_CHANGE_FORBIDDEN, ConnectionStateException::ORG_UNREACHABLE], true) => 409,
            $e instanceof ConnectionStateException, $e instanceof OAuthException, $e instanceof ConfigurationException, $e instanceof ValidationException => 422,
            default => 502,
        };
    }

    /**
     * Scalar request fields by name, as strings; anything else is dropped.
     *
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function input(Request $request, array $names): array
    {
        $out = [];

        foreach ($names as $name) {
            $value = $request->input($name);

            if (is_scalar($value)) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }
}
