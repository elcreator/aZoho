<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aZoho\Jobs\InvoicePdfJob;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Support\Settings;
use Psr\Log\LoggerInterface;

/**
 * Tells aFina's ledger of e-mails to buyers (aFina 0.1.91+) that an invoice was issued and whether it is paid. aFina then
 * decides who e-mails the buyer, and `invoice.send_email` has no effect, also while aFina's migrations have not run.
 *
 * It never sends and never fails its caller: what could not be told is told by the next status check.
 */
final class InvoiceMails
{
    /** Invoices looked at in one status check. */
    private const BATCH = 100;

    /**
     * @param (\Closure(): ?BuyerMails)|null $mails null, or answering null, on an aFina without the ledger
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @param (\Closure(): ?TaskQueue)|null $jobs
     */
    public function __construct(
        private readonly ?\Closure $mails,
        private readonly InvoiceDocuments $documents,
        private readonly ZohoOperations $operations,
        private readonly OrderSource $orders,
        private readonly array $package,
        private readonly ?\Closure $jobs = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function active(): bool
    {
        return $this->ledger() !== null;
    }

    public function ledger(): ?BuyerMails
    {
        return $this->mails === null ? null : ($this->mails)();
    }

    /** The operation with which aZoho itself had Zoho e-mail the invoice of an order, before aFina decided about it. */
    public static function oldKey(Connection $connection, string $source, string $order): string
    {
        return ZohoOperations::key($connection->id(), 'invoice.email', $source . '.order-' . $order);
    }

    /** When the event that made this run issue the invoice happened. */
    public static function causedAt(?IntegrationEvent $cause): ?\DateTimeImmutable
    {
        return $cause === null ? null : Timestamp::parse((string) ($cause->payload['captured_at'] ?? $cause->occurred_at)) ?? Timestamp::parse($cause->occurred_at);
    }

    /**
     * Call it outside database transactions, after the invoice was registered in aFina's documents. Repeating it is harmless.
     *
     * @param object $row the invoice as stored
     * @param bool $paymentFollows whether a payment is about to be recorded on it, whatever its trigger is
     */
    public function tell(Connection $connection, OrderSnapshot $order, object $row, ?\DateTimeInterface $causedAt = null, bool $paymentFollows = false): void
    {
        $status = (string) $row->status;

        // An order that is cancelled by now gets no invoice by e-mail; it is asked again should it be taken back.
        if (!InvoiceDocuments::issued($status) || !InvoiceExporter::exportable($order)) {
            return;
        }

        try {
            $ledger = $this->ledger();
            $document = $ledger === null ? null : $this->documents->document($connection, $row);

            if ($document === null || $document->status() !== DocumentStatus::ISSUED) {
                return;
            }

            $paid = $status === 'paid';
            $zone = (string) ($connection->config()['organization']['time_zone'] ?? '');
            $mail = $ledger->documentIssued($document->id, $order,
                // aZoho had it e-mailed itself before aFina decided, or may have: that is history, and never repeated by itself.
                backfill: $this->operations->unsettled([self::oldKey($connection, $order->source, $order->localId)]),
                causedAt: $causedAt,
                awaitsPayment: !$paid && ($paymentFollows || ($row->trigger_name === InvoiceTrigger::ON_PAYMENT && (bool) Settings::get($connection, $this->package, 'payments.export', true))),
                zone: EventTime::isZone($zone) ? $zone : null,
                paid: $paid);

            if ($mail->status === BuyerMail::WAITING && $mail->sender === BuyerMail::AFINA && !InvoicePdfJob::held($document)) {
                $this->fetchPdf(InvoicePdfJob::request($connection, $mail, $document, (string) $row->zoho_id));
            }

            // Not one that Zoho cannot send yet, nor while aFina's migrations have not run: both are asked again.
            if ($mail->id === '' ? $mail->reason === BuyerMail::DOCUMENT_GONE : $mail->reason !== BuyerMail::SERVICE_CANNOT) {
                $this->documents->mailTold($row, $status);
            }
        } catch (\Throwable $e) {
            // The class only: a message may hold what the order or the buyer is.
            $this->logger?->warning('aZoho: aFina could not be told of an issued invoice; the next status check tells it',
                ['connection_id' => $connection->id(), 'invoice_id' => (string) $row->zoho_id, 'exception' => $e::class]);
        }
    }

    /** Tells of the invoices whose status aFina was not told yet: one a person finalized in Zoho, or whose run ended before it told. */
    public function sweep(Connection $connection): void
    {
        try {
            foreach ($this->active() ? $this->documents->untold($connection, self::BATCH) : [] as $row) {
                try {
                    $order = $this->orders->get((string) $row->local_id);
                } catch (NotFoundException) {
                    $this->documents->mailTold($row, (string) $row->status);

                    continue;
                }

                $this->tell($connection, $order, $row);
            }
        } catch (\Throwable $e) {
            $this->logger?->warning('aZoho: the issued invoices could not be looked at for e-mails', ['connection_id' => $connection->id(), 'exception' => $e::class]);
        }
    }

    /** One job per invoice. One that gave up is not begun again by the next run. */
    private function fetchPdf(JobRequest $request): void
    {
        if (!in_array(MetadataJob::lastRow(InvoicePdfJob::TYPE, $request->deduplicationKey)?->status, [JobStatus::DEAD, JobStatus::CANCELLED], true)) {
            $this->jobs === null || ($this->jobs)()?->enqueue($request);
        }
    }
}
