<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Connections\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Hears aFina's event that a person decided on a payment entered in Zoho, so its row need not wait for the next reading.
 *
 * The event only names the payment: what was decided is read from aFina's ledger ({@see PaymentImporter::takeUp()}), so a
 * repeated or late one changes nothing, and without one the readings of the invoices take over the same. It runs in the
 * request of the person: Zoho is not asked here, and no money is recorded or withdrawn.
 */
final class MoneyDecisions
{
    /**
     * SoftEvents::EXTERNAL_MONEY_DECIDED of aFina 0.1.86 with the source of aZoho's payments; an older one never fires it
     * and has no such constant.
     */
    public const EVENT = 'afina.ExternalMoneyDecided.' . PaymentImporter::SOURCE;

    /**
     * @param \Closure(string): Connection $connection by id
     * @param \Closure(string, string): mixed $wake what waits for an order, by its source and local id
     * @param \Closure(Connection): void $read queues a status check
     */
    public function __construct(
        private readonly PaymentRows $rows,
        private readonly PaymentImporter $importer,
        private readonly \Closure $connection,
        private readonly \Closure $wake,
        private readonly \Closure $read,
    ) {
    }

    /** @param array<string, mixed> $decided */
    public function handle(array $decided): void
    {
        $text = static fn (string $key): string => is_scalar($decided[$key] ?? null) ? (string) $decided[$key] : '';
        $find = fn (): ?object => $this->rows->entered($text('connection_id'), $text('environment'), $text('organization'), $text('remote_id'), $text('allocation_id'));

        if ($text('kind') !== 'payment' || $find() === null) {
            return;
        }

        $connection = ($this->connection)($text('connection_id'));

        // The ledger is asked for the organization the connection has now.
        if ($connection->environment() !== $text('environment') || PaymentRows::organization($connection) !== $text('organization')) {
            return;
        }

        $orders = DB::connection()->transaction(function () use ($connection, $text, $find): array {
            // The order of the locks in the status check: first the invoice, then its payment.
            $this->rows->lock($connection->id(), $text('allocation_id'));
            $row = $find();
            $taken = $row === null ? null : $this->importer->takeUp($connection, $row);

            if ($taken === null) {
                return [];
            }

            $orders = [[substr((string) $row->local_type, 0, -strlen('.order')), (string) $row->local_id]];

            // A person may count the payment for another order than the one of its invoice.
            if ($taken['order'] !== null && $taken['order'] !== $orders[0]) {
                $orders[] = $taken['order'];
            }

            // With the row, as nothing wakes them later. Not counted, the payment changes nothing they look at.
            foreach ($taken['status'] === PaymentRows::DISMISSED ? [] : $orders as [$source, $id]) {
                ($this->wake)($source, $id);
            }

            return $orders;
        });

        // After the transaction, as it locks other invoices. The other open payments are weighed against what counts now.
        if ($orders !== [] && $this->rows->againOpen($connection, $text('remote_id'), $orders) > 0) {
            ($this->read)($connection);
        }
    }
}
