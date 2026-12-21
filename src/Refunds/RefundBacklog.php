<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Exceptions\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Refunds that were skipped while `refund.export` was off become tasks for the accountant, only when a person asks for it. Each is run
 * through the delivery of refunds again, as the consumer saw it, so a refund already a task or credited by aZoho is not taken twice.
 */
final class RefundBacklog
{
    /** The refund deliveries read in one page, the latest first; all pages are looked through. */
    public const READ = 500;

    /**
     * @param \Closure(): InvoiceDelivery $delivery
     * @param (\Closure(DeliveryFilter, int, int): list<DeliveryRecord>)|null $deliveries a page by limit and offset; aFina's list of deliveries by default
     */
    public function __construct(
        private readonly RefundExporter $refunds,
        private readonly AccountantRefunds $accountant,
        private readonly \Closure $delivery,
        private readonly ?\Closure $deliveries = null,
    ) {
    }

    /**
     * @return array{queued: int, refunds: int, failed: int} tasks made, skipped refunds found, and those that could not be made now
     * @throws ValidationException NOT_ACCOUNTANT while refunds are not left to the accountant
     */
    public function queue(Connection $connection): array
    {
        if ($this->refunds->mode($connection) !== RefundExporter::ACCOUNTANT) {
            throw new ValidationException(ValidationException::NOT_ACCOUNTANT, 'refund.export is not accountant for this connection.');
        }

        $list = $this->deliveries ?? static fn (DeliveryFilter $filter, int $limit, int $offset): array => (new DeliveryQueries())->list($filter, $limit, $offset);
        $filter = new DeliveryFilter(PaymentsSubscriber::consumer($connection->id()), [DeliveryStatus::SUCCEEDED], 'PaymentRefunded', withPayload: true);
        $result = ['queued' => 0, 'refunds' => 0, 'failed' => 0];
        $seen = [];

        // Deliveries that come meanwhile shift the pages: a delivery read again is skipped, and a page of nothing new ends the reading.
        for ($offset = 0; ; $offset += self::READ) {
            $page = $list($filter, self::READ, $offset);
            $new = array_values(array_filter($page, static fn (DeliveryRecord $delivery): bool => !isset($seen[$delivery->id])));

            foreach ($new as $delivery) {
                $seen[$delivery->id] = true;
            }

            $this->queuePage($connection, $new, $result);

            if ($new === [] || count($page) < self::READ) {
                return $result;
            }
        }
    }

    /**
     * @param list<DeliveryRecord> $deliveries
     * @param array{queued: int, refunds: int, failed: int} $result
     */
    private function queuePage(Connection $connection, array $deliveries, array &$result): void
    {
        $count = static fn (): int => DB::table(AccountantRefunds::TABLE)->where('connection_id', $connection->id())->count();

        foreach ($deliveries as $delivery) {
            if (($delivery->receipt['skipped'] ?? null) !== 'refund_export_off' || $delivery->payload === null) {
                continue;
            }

            $result['refunds']++;
            $at = ($delivery->createdAt ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            $event = new IntegrationEvent($delivery->eventId, $delivery->eventType, 1, $delivery->source, $delivery->entityType, $delivery->entityId, null, $at, $at,
                IntegrationEvent::newId(), null, $delivery->payload);
            $before = $count();
            $outcome = $this->accountant->from(AccountantRefunds::FROM_BACKLOG, fn () => ($this->delivery)()->refund($connection->id(), $event));
            $outcome->kind === DeliveryOutcome::SUCCEEDED ? $result['queued'] += $count() - $before : $result['failed']++;
        }
    }
}
