<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http\Controllers;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ModulePage;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The forms of the Zoho tab in aFina's module ({@see \Elcreator\aZoho\Manager\ZohoTab}). Each needs
 * `azoho_manage` from the stored role, answers a person with a redirect back to the tab (or a page
 * that says what was refused) and a script with JSON.
 */
final class TabActionsController
{
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ManagerAccess $access,
        private readonly SiteUrls $urls,
        private readonly TaskQueue $jobs,
    ) {
    }

    /** Queues the refresh of the organization and its snapshot; a refresh that waits already is not doubled. */
    public function refreshMetadata(Request $request, string $id): HttpResponse
    {
        return $this->act($request, $id, function () use ($id) {
            $connection = $this->connections->get($id);

            if (!self::refreshable($connection)) {
                throw in_array($connection->status(), ['active', 'degraded'], true)
                    ? new ConfigurationException(ConfigurationException::ORGANIZATION, 'The connection uses no Zoho organization yet.')
                    : new ZohoAuthException(ZohoAuthException::NOT_CONNECTED, "The connection is {$connection->status()}.");
            }

            return ['job' => (string) $this->jobs->enqueue(MetadataJob::request($connection))];
        });
    }

    /** Queues the export of one order on the connection that takes it; one that waits already is not doubled. */
    public function pushOrder(Request $request, string $type, string $order, OrderSource $orders, ConnectionRouter $router): HttpResponse
    {
        return $this->act($request, null, function () use ($type, $order, $orders, $router) {
            try {
                $found = $orders->get($order);
            } catch (NotFoundException) {
                $found = null;
            }

            if ($found === null || ConnectionRouter::orderType($found) !== $type) {
                throw new ValidationException(ValidationException::ORDER_NOT_FOUND, "There is no order {$order} of {$type}.");
            }

            return ['job' => (string) $this->jobs->enqueue(PushJob::request($found, $router->forOrder($found)))];
        });
    }

    /** Whether Zoho can be asked for the snapshot now: an organization in use and a connection aZoho may call. */
    public static function refreshable(Connection $connection): bool
    {
        return in_array($connection->status(), ['active', 'degraded'], true)
            && (string) ($connection->config()['organization_id'] ?? '') !== '' && !ZohoConnections::organizationPending($connection);
    }

    /** @param callable(): array<string, mixed> $action */
    private function act(Request $request, ?string $id, callable $action): HttpResponse
    {
        try {
            $this->access->require(Permissions::MANAGE);
            $result = $action();
        } catch (AZohoException $e) {
            $status = match ($e->errorCode) {
                ConnectionStateException::FORBIDDEN => 403,
                ConnectionStateException::NOT_FOUND, ValidationException::ORDER_NOT_FOUND => 404,
                default => 409,
            };

            return $request->expectsJson()
                ? new JsonResponse(['ok' => false, 'error' => $e->errorCode, 'message' => $e->userMessage()], $status)
                : new Response(ModulePage::refused($e->userMessage(), $this->urls->zohoTab()), $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private']);
        }

        return $request->expectsJson()
            ? new JsonResponse(['ok' => true] + $result)
            : new RedirectResponse($this->urls->zohoTab($id), 303, ['Cache-Control' => 'no-store, private']);
    }
}
