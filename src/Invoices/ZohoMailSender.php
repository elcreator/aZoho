<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\SendsBuyerMail;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Operations\ZohoOperations;

/**
 * Makes Zoho e-mail an issued invoice that aFina handed over (`POST /invoices/{id}/email`), to the address of the order.
 * aFina claimed the e-mail before and records the end. Only loaded on an aFina with the ledger of e-mails.
 *
 * Emailing finalizes a draft in Zoho, so the invoice is read right before and a draft is never emailed. The address goes
 * into the request only.
 */
final class ZohoMailSender implements SendsBuyerMail
{
    public const NOT_SUPPORTED = 'NOT_SUPPORTED';
    public const NO_CONNECTION = 'EMAIL_NO_CONNECTION';
    public const NO_ORGANIZATION = 'EMAIL_NO_ORGANIZATION';
    /** The connection is paused or needs a new sign-in. */
    public const INACTIVE = 'EMAIL_CONNECTION_INACTIVE';
    public const NOT_FINAL = 'EMAIL_INVOICE_NOT_FINAL';
    public const GONE = 'EMAIL_INVOICE_VOID_OR_DELETED';
    public const ORDER_CANCELLED = 'EMAIL_ORDER_CANCELLED';
    /** The invoice belongs to another contact in Zoho than the customer of the order. */
    public const OTHER_CUSTOMER = 'EMAIL_OTHER_CUSTOMER';
    /** Zoho shows the invoice as emailed by somebody else than aZoho. Only with an aFina that has no BuyerMail::SENT_ELSEWHERE. */
    public const SENT_IN_ZOHO = 'EMAIL_SENT_IN_ZOHO';
    public const NO_ANSWER = 'EMAIL_NO_ANSWER';
    public const NOT_SENT = 'EMAIL_NOT_SENT';
    /** Followed by Zoho's code, when it gave one. */
    public const REFUSED = 'EMAIL_ZOHO_REFUSED';

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly InvoiceExporter $invoices,
        private readonly ZohoClientFactory $clients,
        private readonly DocumentQueries $documents,
        private readonly ZohoOperations $operations,
    ) {
    }

    public function provider(): string
    {
        return ZohoConnections::PROVIDER;
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        if ($purpose !== BuyerMail::INVOICE) {
            return self::NOT_SUPPORTED;
        }

        try {
            $connection = $this->connections->get($connectionId);
        } catch (AZohoException|ConnectionException) {
            return self::NO_CONNECTION;
        }

        return match (true) {
            $connection->environment() !== $environment => self::NO_CONNECTION,
            (string) ($connection->config()['organization_id'] ?? '') === '', ZohoConnections::organizationPending($connection) => self::NO_ORGANIZATION,
            default => null,
        };
    }

    public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
    {
        $mail = $claim->mail;
        $posting = false;

        try {
            if (($problem = $this->problem($mail->order->environment, $mail->connectionId, $mail->purpose)) !== null) {
                return MailOutcome::refused($problem);
            }

            $connection = $this->connections->get($mail->connectionId);
            $id = (string) $this->documents->find($mail->occasion)?->externalId;

            return match (true) {
                $id === '' => MailOutcome::refused(self::GONE),
                $connection->status() !== 'active' => MailOutcome::refused(self::INACTIVE, retry: true),
                // Its invoice is about to be voided, or is left to a person.
                !InvoiceExporter::exportable($order) => MailOutcome::refused(self::ORDER_CANCELLED, retry: true),
                default => $this->hindrance($connection, $order, $id, $mail) ?? $this->post($connection, $order, $id, $claim, $posting),
            };
        } catch (AZohoException $e) {
            return self::outcome($e, $posting);
        } catch (\Throwable) {
            return $posting ? MailOutcome::unknown(self::NO_ANSWER) : MailOutcome::refused(self::NOT_SENT, retry: true);
        }
    }

    /** Why the invoice, as Zoho has it now, is not emailed. */
    private function hindrance(Connection $connection, OrderSnapshot $order, string $id, BuyerMail $mail): ?MailOutcome
    {
        $invoice = $this->invoices->raw($connection, $id);
        $status = $invoice === null ? InvoiceDocuments::DELETED : (string) ($invoice['status'] ?? '');

        if (in_array($status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            return MailOutcome::refused(self::GONE);
        }

        if (!InvoiceDocuments::issued($status)) {
            return MailOutcome::refused(self::NOT_FINAL, retry: true);
        }

        try {
            $this->invoices->assertCustomer($order, $connection, InvoiceExporter::described($invoice));
        } catch (PolicyException) {
            // Until somebody corrects it in Zoho: another buyer's invoice goes to nobody.
            return MailOutcome::refused(self::OTHER_CUSTOMER, retry: true);
        }

        return match (true) {
            !InvoiceMails::emailedElsewhere($this->operations, $connection, $order, $invoice, $mail) => null,
            InvoiceMails::knowsSentElsewhere() => MailOutcome::notWanted(BuyerMail::SENT_ELSEWHERE),
            default => MailOutcome::refused(self::SENT_IN_ZOHO),
        };
    }

    private function post(Connection $connection, OrderSnapshot $order, string $id, MailClaim $claim, bool &$posting): MailOutcome
    {
        $client = $this->clients->forConnection($connection);
        // Of this e-mail, not of the order: one sent again by a person is a request of its own.
        $key = ZohoOperations::key($connection->id(), 'invoice.email', $order->source . '.order-' . $order->localId, $claim->id);
        $this->operations->write($connection, 'invoice.email', $key, ['invoice_id' => $id, 'mail' => $claim->id],
            static function () use ($client, $id, $claim, &$posting): array {
                $posting = true;
                $client->post('/invoices/' . rawurlencode($id) . '/email', ['to_mail_ids' => [$claim->recipient]]);

                return ['zoho_id' => $id];
            },
            // Nothing Zoho documents proves that this request was emailed, and the status does not.
            static fn (): Recovery => Recovery::inconclusive('Whether Zoho emailed the invoice cannot be looked up.'),
            OperationClass::FINANCIAL_WRITE);

        return MailOutcome::sent();
    }

    private static function outcome(AZohoException $e, bool $posting): MailOutcome
    {
        $status = $e->context['http_status'] ?? null;

        return match (true) {
            // Also a write of this e-mail that another process has or had: it may have been sent.
            $posting && $e instanceof InDoubtException, isset($e->context['key']) => MailOutcome::unknown(self::NO_ANSWER),
            $e instanceof RateLimitException, $e instanceof ZohoAuthException => MailOutcome::refused($e->errorCode, retry: true),
            // An answer Zoho does not document is a refusal for the operator, not a passing failure.
            $posting && $status !== null => MailOutcome::refused(self::REFUSED . (isset($e->context['zoho_code']) ? '_' . (int) $e->context['zoho_code'] : '')),
            $e instanceof TransientException, $e instanceof InDoubtException => MailOutcome::refused($e->errorCode, retry: true),
            default => MailOutcome::refused($posting ? self::REFUSED : $e->errorCode),
        };
    }
}
