<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Support\Facades\DB;

/**
 * Stores that a person accepts the difference between an order and its invoice: the order as the shop has it and the invoice as Zoho has it
 * right now, and only when those are the amounts the person saw. It reads Zoho once and writes nothing there. The same decision goes to
 * aFina when that has a question about the invoice ({@see InvoiceLedger}).
 */
final class DifferenceAcceptor
{
    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly InvoiceExporter $invoices,
        private readonly InvoiceDocuments $documents,
        private readonly OrderSource $orders,
        private readonly ZohoClientFactory $clients,
        private readonly InvoiceLedger $ledger,
        private readonly array $package,
    ) {
    }

    /**
     * @param string $orderTotal the total of the order the person saw
     * @param string $invoiceTotal the total of the invoice the person saw
     * @return int id of the acceptance; the one there is when the same person sends the same again
     * @throws ValidationException DIFFERENCE_NONE, DIFFERENCE_CHANGED, DIFFERENCE_CURRENCY
     * @throws PolicyException DIFFERENCE_ACCEPTED
     * @throws AZohoException when Zoho does not answer
     */
    public function accept(OrderSnapshot $order, Connection $connection, string $orderTotal, string $invoiceTotal, int $user, ?string $name, string $reason): int
    {
        $reference = $this->invoices->reference($order, $connection);
        $row = $reference === null ? null : $this->documents->find($connection, $reference->externalId);

        if ($row === null) {
            throw self::none($order);
        }

        $readAt = $this->clients->clock()->now();
        $token = $this->ledger->token();
        $invoice = $this->invoices->raw($connection, (string) $row->zoho_id);

        if ($invoice === null) {
            $this->documents->missing($row, $readAt);

            throw self::none($order);
        }

        $hash = Content::invoice($invoice);

        if ($hash === null) {
            throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered without the invoice.');
        }

        if (strcasecmp((string) ($invoice['currency_code'] ?? ''), $order->currency) !== 0) {
            throw new ValidationException(ValidationException::DIFFERENCE_CURRENCY, "The invoice of order {$order->localId} has another currency than the order.", ['order' => $order->localId]);
        }

        // As the status check does, so that the list shows what is refused below.
        $seen = StatusPoller::seen($invoice);
        $this->documents->observe($connection, $row, $seen, $readAt, Decimal::of(Settings::get($connection, $this->package, 'rounding.tolerance_max', 0.05)), $reference);
        $precision = InvoiceBuilder::precision($connection, $order->currency);
        $total = Decimal::round($order->total->toDecimalString(), $precision);
        $shown = static fn (string $amount, string $now): bool => is_numeric($amount) && Decimal::cmp(Decimal::round($amount, $precision), Decimal::round($now, $precision)) === 0;

        $accepted = DB::connection()->transaction(function () use ($order, $row, $seen, $readAt, $hash, $total, $shown, $orderTotal, $invoiceTotal, $user, $name, $reason): int|\Exception {
            $now = DB::table(InvoiceDocuments::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if ($now === null || !(bool) $now->drift_flag || in_array($now->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
                return self::none($order);
            }

            $hashes = ['order_hash' => Content::order($order), 'invoice_hash' => $hash];
            $changed = new ValidationException(ValidationException::DIFFERENCE_CHANGED, "Order {$order->localId} or its invoice is not as it was shown.", ['order' => $order->localId]);

            // The order once more: one changed since it was read may have been handled already, and nothing would end the acceptance then.
            if ($this->orderNow($order) !== $hashes['order_hash']) {
                return $changed;
            }

            if ($now->local_total === null || Decimal::cmp((string) $now->local_total, $total) !== 0) {
                $this->documents->orderTotal($now, $total);

                return $changed;
            }

            if (!$shown($invoiceTotal, (string) $seen['total']) || !$shown($orderTotal, $total) || Decimal::cmp((string) $now->total, (string) $seen['total']) !== 0) {
                return $changed;
            }

            $open = $this->documents->accepted->open((int) $now->id, true);

            if ($open !== null) {
                $ended = match (true) {
                    (int) $open->hash_version !== Content::VERSION => AcceptedDifferences::FORMAT,
                    $open->order_hash !== $hashes['order_hash'] => AcceptedDifferences::ORDER_CHANGED,
                    $open->invoice_hash !== $hash => AcceptedDifferences::INVOICE_CHANGED,
                    default => null,
                };

                if ($ended === null) {
                    return (int) $open->accepted_by === $user && $open->reason === $reason ? (int) $open->id
                        : new PolicyException(PolicyException::DIFFERENCE_ACCEPTED, "The difference of order {$order->localId} was accepted already.", ['order' => $order->localId]);
                }

                $this->documents->accepted->end($open, $ended);
            }

            return $this->documents->accepted->insert($now, $hashes + [
                'order_total' => $total,
                'invoice_total' => (string) $seen['total'],
                'order_revision' => $order->revision,
                'compared_modified_at' => AcceptedDifferences::compared($seen['modified'], $readAt),
                'accepted_by' => $user,
                'accepted_by_name' => $name,
                'reason' => $reason,
            ]);
            // Two first acceptances at once can block each other in MySQL.
        }, 3);

        if ($accepted instanceof \Exception) {
            throw $accepted;
        }

        // aFina gets the decision with it; when another run holds the invoice, at the next status check.
        $this->ledger->observe($order, $connection, $reference, $invoice, $token);

        return $accepted;
    }

    private function orderNow(OrderSnapshot $order): ?string
    {
        try {
            return Content::order($this->orders->get($order->localId));
        } catch (NotFoundException) {
            return null;
        }
    }

    private static function none(OrderSnapshot $order): ValidationException
    {
        return new ValidationException(ValidationException::DIFFERENCE_NONE, "Order {$order->localId} has no open invoice that differs from it.", ['order' => $order->localId]);
    }
}
