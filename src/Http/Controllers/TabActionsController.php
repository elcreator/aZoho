<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http\Controllers;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\WaitingDeliveries;
use Elcreator\aZoho\Differences\DifferenceAcceptor;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ModulePage;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\RefundBacklog;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Lang;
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
 * `azoho_manage` from the stored role, those of refunds `azoho_credit_notes`, answers a person with a redirect back to the tab (or a page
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
        return $this->act($request, $this->urls->zohoTab($id), function () use ($id) {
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
    public function pushOrder(Request $request, string $type, string $order, OrderSource $orders, ConnectionRouter $router, OrderClaims $claims): HttpResponse
    {
        return $this->act($request, $this->urls->zohoOrder($order), function (int $user) use ($type, $order, $orders, $router, $claims) {
            $found = self::order($orders, $type, $order);
            $connection = $claims->route($found, $router);
            $actor = 'manager:' . $user;

            // The job claims again before it writes; this tells the person at once why nothing would come of it.
            if (InvoiceExporter::exportable($found) && !$claims->held($found)) {
                $claims->claim($found, $connection, $actor);
            }

            return ['job' => (string) $this->jobs->enqueue(PushJob::request($found, $connection, $actor))];
        });
    }

    /**
     * Makes the waiting cancellation of an order due now. Its delivery runs as it always does, with its own event, checks,
     * refund hold and operation key, so this voids nothing that a cancellation would not.
     */
    public function voidOrder(Request $request, string $type, string $order, OrderSource $orders, ConnectionRouter $router, WaitingDeliveries $waiting): HttpResponse
    {
        return $this->act($request, $this->urls->zohoOrder($order), function (int $user) use ($request, $type, $order, $orders, $router, $waiting) {
            $reason = self::reason($request);
            $found = self::order($orders, $type, $order);
            $delivery = $found->status === InvoiceCanceller::CANCELLED && !$found->deleted ? $waiting->cancellation($router->forOrder($found), $found->source, $order) : null;

            try {
                $delivery === null || (new DeliveryOperations())->retryNow($delivery->id, 'manager:' . $user, $reason);
            } catch (DeliveryException) {
                $delivery = null; // it ran or was ignored meanwhile
            }

            return $delivery !== null ? ['delivery' => $delivery->id]
                : throw new ValidationException(ValidationException::VOID_NOT_WAITING, "No cancellation of order {$order} waits.");
        });
    }

    /**
     * Accepts the difference between an order and its invoice as they are now, when they have the totals the form showed (`order_total`,
     * `invoice_total`). Reads the invoice in Zoho, so it answers only after Zoho did; it changes nothing there and sends nothing.
     */
    public function acceptDifference(Request $request, string $type, string $order, OrderSource $orders, ConnectionRouter $router, DifferenceAcceptor $differences): HttpResponse
    {
        return $this->act($request, $this->urls->zohoOrder($order), function (int $user) use ($request, $type, $order, $orders, $router, $differences) {
            $reason = self::reason($request);
            $found = self::order($orders, $type, $order);
            $total = static fn (string $name): string => is_scalar($value = $request->input($name)) ? trim((string) $value) : '';

            return ['accepted' => $differences->accept($found, $router->forOrder($found), $total('order_total'), $total('invoice_total'), $user, $this->access->name($user), $reason)];
        });
    }

    /** Approves the reconciliation of a refund with the credit note the accountant made in Zoho; needs `azoho_credit_notes`. */
    public function approveRefund(Request $request, string $task, AccountantRefunds $tasks): HttpResponse
    {
        $back = $this->urls->zohoRefund($task);

        return $this->act($request, $back, function (int $user) use ($request, $task, $tasks) {
            $found = $tasks->find((int) $task);

            if ($found === null) {
                throw new ConnectionStateException(ConnectionStateException::NOT_FOUND, "There is no refund task {$task}.");
            }

            return ['status' => $tasks->approve((int) $task, $user, $this->access->name($user), self::reason($request))->status];
        }, Permissions::CREDIT_NOTES);
    }

    /** Ends the task of a refund that is to get no credit note, with a reason; needs `azoho_credit_notes`. */
    public function dismissRefund(Request $request, string $task, AccountantRefunds $tasks): HttpResponse
    {
        return $this->act($request, $this->urls->zohoRefund($task), function (int $user) use ($request, $task, $tasks) {
            if ($tasks->find((int) $task) === null) {
                throw new ConnectionStateException(ConnectionStateException::NOT_FOUND, "There is no refund task {$task}.");
            }

            return ['status' => $tasks->dismiss((int) $task, 'manager:' . $user, $this->access->name($user), self::reason($request))->status];
        }, Permissions::CREDIT_NOTES);
    }

    /** Makes tasks of the refunds that were skipped while refund.export was off; needs `azoho_credit_notes`. */
    public function queueRefunds(Request $request, string $id, RefundBacklog $backlog): HttpResponse
    {
        $back = $this->urls->zohoRefund(null);
        $result = null;
        $response = $this->act($request, $back, function () use ($backlog, $id, &$result): array {
            return $result = $backlog->queue($this->connections->get($id));
        }, Permissions::CREDIT_NOTES);

        // The page has no place for the counts, but a reading that may have missed a refund is said, with the way back.
        return $result !== null && !$result['complete'] && !$request->expectsJson()
            ? new Response(ModulePage::refused(Lang::get('refunds_backlog_incomplete', ['queued' => $result['queued'], 'refunds' => $result['refunds']]), $back), 200,
                ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private'])
            : $response;
    }

    private static function reason(Request $request): string
    {
        $reason = $request->input('reason');
        $reason = is_string($reason) ? trim(mb_substr($reason, 0, 500)) : '';

        return $reason !== '' ? $reason : throw new ValidationException(ValidationException::REASON_MISSING, 'A reason is required.');
    }

    private static function order(OrderSource $orders, string $type, string $order): OrderSnapshot
    {
        try {
            $found = $orders->get($order);
        } catch (NotFoundException) {
            $found = null;
        }

        return $found !== null && ConnectionRouter::orderType($found) === $type ? $found
            : throw new ValidationException(ValidationException::ORDER_NOT_FOUND, "There is no order {$order} of {$type}.");
    }

    /** Whether Zoho can be asked for the snapshot now: an organization in use and a connection aZoho may call. */
    public static function refreshable(Connection $connection): bool
    {
        return in_array($connection->status(), ['active', 'degraded'], true)
            && (string) ($connection->config()['organization_id'] ?? '') !== '' && !ZohoConnections::organizationPending($connection);
    }

    /**
     * @param string $back where a person is sent afterwards
     * @param callable(int): array<string, mixed> $action gets the manager's user id
     */
    private function act(Request $request, string $back, callable $action, string $permission = Permissions::MANAGE): HttpResponse
    {
        try {
            $result = $action($this->access->require($permission));
        } catch (AZohoException $e) {
            $status = match ($e->errorCode) {
                ConnectionStateException::FORBIDDEN, ValidationException::TASK_PEOPLE_ONLY => 403,
                ConnectionStateException::NOT_FOUND, ValidationException::ORDER_NOT_FOUND => 404,
                ValidationException::TASK_NOT_APPROVABLE, ValidationException::NOT_ACCOUNTANT => 409,
                ValidationException::REASON_MISSING => 422,
                default => 409,
            };

            // Nothing tries an action again, so a text that promises it is replaced by the one that does not.
            $final = Lang::get($key = 'stopped_' . str_replace('.', '_', $e->errorCode));
            $message = str_ends_with($final, $key) ? $e->userMessage() : $final;

            return $request->expectsJson()
                ? new JsonResponse(['ok' => false, 'error' => $e->errorCode, 'message' => $message], $status)
                : new Response(ModulePage::refused($message, $back), $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private']);
        }

        return $request->expectsJson()
            ? new JsonResponse(['ok' => true] + $result)
            : new RedirectResponse($back, 303, ['Cache-Control' => 'no-store, private']);
    }
}
