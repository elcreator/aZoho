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
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Illuminate\Support\Facades\DB;

/** The `azoho.push` job: exports one order because a person asked, the way an event does, then wakes what waits for the order. */
final class PushJob implements JobHandlerInterface
{
    public const TYPE = 'azoho.push';

    public function __construct(private readonly InvoiceDelivery $delivery, private readonly Parking $parking)
    {
    }

    /** @param string $actor who asked, such as `manager:5`; not part of what makes two requests the same */
    public static function request(OrderSnapshot $order, Connection $connection, string $actor = ''): JobRequest
    {
        return self::of($connection, $order->source, $order->localId, $actor);
    }

    /**
     * Which of the orders have an export that is not finished.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     * @return list<array{0: string, 1: string}>
     */
    public static function unfinished(Connection $connection, array $orders): array
    {
        $keys = array_map(static fn (array $order) => (string) JobTable::activeKey(self::of($connection, ...$order)), $orders);
        $active = $keys === [] ? [] : DB::table(JobTable::TABLE)->whereIn('active_key', $keys)->pluck('active_key')->all();

        return array_values(array_intersect_key($orders, array_intersect($keys, $active)));
    }

    private static function of(Connection $connection, string $source, string $order, string $actor = ''): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'source' => $source, 'order' => $order, 'actor' => $actor],
            new ExecutionContext('azoho', $connection->id(), $connection->environment()), hash('sha256', "{$source}.order-{$order}"),
            principal: PrincipalReference::system('azoho'));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        ['connection_id' => $connection, 'source' => $source, 'order' => $order, 'actor' => $actor] = $request->payload + ['connection_id' => '', 'source' => '', 'order' => '', 'actor' => ''];
        $outcome = $this->delivery->push((string) $connection, (string) $source, (string) $order, (string) $actor);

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
