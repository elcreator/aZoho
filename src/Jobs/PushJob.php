<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Jobs;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Routing\ConnectionRouter;

/** The `azoho.push` job: exports one order because a person asked, the way an event does, then wakes what waits for the order. */
final class PushJob implements JobHandlerInterface
{
    public const TYPE = 'azoho.push';

    public function __construct(private readonly InvoiceDelivery $delivery, private readonly Parking $parking)
    {
    }

    public static function request(OrderSnapshot $order, Connection $connection): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'source' => $order->source, 'order' => $order->localId],
            new ExecutionContext('azoho', $connection->id(), $connection->environment()), hash('sha256', ConnectionRouter::orderType($order) . '-' . $order->localId),
            principal: PrincipalReference::system('azoho'));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        ['connection_id' => $connection, 'source' => $source, 'order' => $order] = $request->payload + ['connection_id' => '', 'source' => '', 'order' => ''];
        $outcome = $this->delivery->push((string) $connection, (string) $source, (string) $order);

        if ($outcome->kind === DeliveryOutcome::RETRY) {
            return JobOutcome::retry($outcome->error, $outcome->retryAfterSeconds);
        }

        if ($outcome->kind !== DeliveryOutcome::SUCCEEDED) {
            return JobOutcome::permanent(trim($outcome->code . ': ' . $outcome->error, ': '), $outcome->remedy);
        }

        if (isset($outcome->receipt['invoice_id'])) {
            $this->parking->wake(['source' => (string) $source, 'entity_type' => 'order', 'entity_id' => (string) $order]);
        }

        return JobOutcome::succeeded($outcome->receipt);
    }
}
