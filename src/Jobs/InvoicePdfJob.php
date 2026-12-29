<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceMails;
use Elcreator\aZoho\Orders\OrderSource;
use Illuminate\Support\Facades\DB;

/**
 * The `azoho.invoice_pdf` job: fetches the PDF of an invoice that aFina itself is to e-mail, once, and attaches it to the
 * document in aFina. Only queued with an aFina that has the ledger of e-mails. It ends by itself when aFina gives the e-mail up.
 */
final class InvoicePdfJob implements JobHandlerInterface
{
    public const TYPE = 'azoho.invoice_pdf';

    /** The default limit of aFina's document files, which also bounds the attachment. */
    public const MAX_BYTES = DocumentFiles::DEFAULT_MAX_BYTES;

    /** Until it is asked again whether the connection is active, which asks Zoho nothing. */
    private const WAIT_SECONDS = 300;

    /** How long one that gave up is not begun again for the same e-mail, which aFina asks for every 15 minutes: the longest pause between two tries. */
    private const AGAIN_SECONDS = 21600;

    public function __construct(
        private readonly InvoiceMails $mails,
        private readonly ZohoConnections $connections,
        private readonly InvoiceExporter $invoices,
        private readonly OrderSource $orders,
        private readonly ZohoClientFactory $clients,
        private readonly DocumentQueries $documents,
        private readonly DocumentRegistry $registry,
        private readonly DocumentFiles $files,
    ) {
    }

    /**
     * The PDF shows what is still to be paid, so it is fetched after the payment, or once aFina stops waiting for that.
     * The next request brings a job that did not begin yet forward.
     */
    public static function request(Connection $connection, BuyerMail $mail, LegalDocument $document, string $invoiceId): JobRequest
    {
        // 5 minutes doubling to 6 hours, over more than the 3 days aFina waits.
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'invoice_id' => $invoiceId, 'mail_id' => $mail->id],
            new ExecutionContext('azoho', $connection->id(), $connection->environment()), $connection->id() . ':' . $invoiceId,
            $mail->reason !== BuyerMail::AWAITS_PAYMENT ? '' : gmdate(DATE_ATOM, strtotime($document->issuedAt ?? $document->createdAt) + BuyerMails::PAID_WAIT_SECONDS),
            retryPolicy: new RetryPolicy(24, 300, self::AGAIN_SECONDS), principal: PrincipalReference::system('azoho'));
    }

    /** Whether the document has a PDF, also one whose content an erasure removed: that one does not come back. */
    public static function held(LegalDocument $document): bool
    {
        return array_filter([...$document->filesOf(DocumentFile::ORIGINAL), ...$document->filesOf(DocumentFile::VISUAL)],
            static fn (DocumentFile $file) => $file->mime === 'application/pdf') !== [];
    }

    /** Whether the last job of the invoice is about the same e-mail and still goes on, or gave up a short while ago. */
    public static function recent(JobRequest $request): bool
    {
        $last = MetadataJob::lastRow(self::TYPE, $request->deduplicationKey);

        if ($last === null) {
            return false;
        }

        $payload = JobTable::decode(DB::table(JobTable::TABLE)->where('id', $last->id)->value('payload'));

        return ($payload['mail_id'] ?? null) === $request->payload['mail_id'] && (in_array($last->status, JobStatus::ACTIVE, true)
            || (in_array($last->status, [JobStatus::DEAD, JobStatus::CANCELLED], true) && Carbon::parse($last->updated_at)->addSeconds(self::AGAIN_SECONDS)->isFuture()));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $invoiceId = (string) ($request->payload['invoice_id'] ?? '');
        $mail = $this->mails->ledger()?->find((string) ($request->payload['mail_id'] ?? ''));
        $document = $mail === null ? null : $this->documents->find($mail->occasion);

        if ($document === null || $mail->status !== BuyerMail::WAITING || $mail->sender !== BuyerMail::AFINA || $document->status() !== DocumentStatus::ISSUED || $document->restrictedAt !== null) {
            return JobOutcome::succeeded(['skipped' => 'not_wanted']);
        }

        if (self::held($document)) {
            return JobOutcome::succeeded(['skipped' => 'held']);
        }

        try {
            $connection = $this->connections->get($mail->connectionId);

            if ($connection->status() !== 'active') {
                return JobOutcome::deferred('The connection is not active.', self::WAIT_SECONDS);
            }

            $invoice = $this->invoices->raw($connection, $invoiceId);

            if ($invoice === null || ($invoice['status'] ?? null) === InvoiceDocuments::VOID) {
                return JobOutcome::permanent('The invoice is void or deleted in Zoho.');
            }

            if (!InvoiceDocuments::issued((string) ($invoice['status'] ?? ''))) {
                return JobOutcome::retry('The invoice is not final in Zoho.');
            }

            // aFina sends what is attached to the buyer of the order, so it must not be the invoice of somebody else.
            $this->invoices->assertCustomer($this->orders->get($mail->order->localId), $connection, InvoiceExporter::described($invoice));

            if ($this->mails->seen($connection, $mail->order->localId, $invoice, $mail)) {
                return $this->mails->ledger()?->find($mail->id)?->status === BuyerMail::WAITING
                    ? JobOutcome::retry('The invoice was e-mailed in Zoho, and aFina could not be told yet.') : JobOutcome::succeeded(['skipped' => 'sent_elsewhere']);
            }

            $pdf = $this->clients->forConnection($connection)->pdf('/invoices/' . rawurlencode($invoiceId), self::MAX_BYTES);

            if ($pdf === null) {
                return JobOutcome::permanent('The PDF of the invoice is larger than ' . self::MAX_BYTES . ' bytes.');
            }

            $number = (string) preg_replace('/[^\p{L}\p{N}._-]+/u', '-', (string) $document->number);
            // A rendering, not the original: it holds personal data, and an erasure removes only renderings.
            $file = $this->files->put($pdf, DocumentFile::VISUAL, 'application/pdf', ($number === '' ? $invoiceId : $number) . '.pdf');
            $this->registry->attach($document->id, $file);

            return JobOutcome::succeeded(['stored' => $file->size]);
        } catch (RateLimitException $e) {
            return JobOutcome::deferred($e->deliveryReason(), max(1, $e->retryAt->getTimestamp() - $this->clients->clock()->now()->getTimestamp()));
        } catch (TransientException|InDoubtException|ZohoAuthException $e) {
            return JobOutcome::retry($e->deliveryReason());
        } catch (PolicyException $e) {
            // The code only: the message names contacts. Somebody may correct the customer in Zoho.
            return $e->errorCode === PolicyException::INVOICE_CUSTOMER ? JobOutcome::retry($e->errorCode) : JobOutcome::permanent($e->errorCode);
        } catch (NotFoundException|ConnectionException) {
            return JobOutcome::permanent('The order or the connection is gone.');
        } catch (AZohoException $e) {
            return JobOutcome::permanent($e->deliveryReason());
        } catch (\Throwable $e) {
            return JobOutcome::retry('The PDF could not be stored: ' . $e::class);
        }
    }
}
