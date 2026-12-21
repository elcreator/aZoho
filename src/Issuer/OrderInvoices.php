<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Issuer;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What one connection has of an order by the records of this site: the invoice, and writes that may have reached Zoho. Asks Zoho nothing. */
final class OrderInvoices
{
    private bool $installed = false;

    public function __construct(private readonly ExternalReferenceRepository $references, private readonly OperationQueries $operations)
    {
    }

    /** Whether the order has an invoice in Zoho that is neither void nor deleted, as last seen. */
    public function live(Connection $connection, string $source, string $localId): bool
    {
        $invoice = $this->invoice($connection, $source, $localId);

        if ($invoice === null) {
            // Created, but the run ended before it could keep that.
            return $this->creation($connection, $source, $localId) === OperationState::SUCCEEDED;
        }

        $status = $this->installed() ? DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoice])->value('status') : null;

        return !in_array($status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true);
    }

    /** Whether the invoice, or a payment on it, may be on its way to Zoho: being sent, or sent without an answer. */
    public function unfinished(Connection $connection, string $source, string $localId): bool
    {
        $invoice = $this->invoice($connection, $source, $localId);

        return $invoice === null ? $this->creating($connection, $source, $localId) : $this->paying($connection, $invoice);
    }

    /** Whether a create of the invoice may have reached Zoho, and no invoice is known of it yet. */
    public function creating(Connection $connection, string $source, string $localId): bool
    {
        if ($this->invoice($connection, $source, $localId) !== null) {
            return false;
        }

        $state = $this->creation($connection, $source, $localId);

        // What was sent is kept before the request; without its operation nothing tells how that ended.
        return self::open($state) || ($state === null && $this->reference($connection, InvoiceExporter::ATTEMPT, $source, $localId) !== null);
    }

    /** Whether the invoice was created or may have been, also when no invoice is linked yet: a retry has to go to this connection. */
    public function begun(Connection $connection, string $source, string $localId): bool
    {
        return $this->live($connection, $source, $localId) || $this->creating($connection, $source, $localId);
    }

    /** A payment that got its answer but is not linked yet is in Zoho, too. */
    private function paying(Connection $connection, string $invoice): bool
    {
        if (!$this->installed()) {
            return false;
        }

        $facts = DB::table(PaymentRows::TABLE)->where(['connection_id' => $connection->id(), 'invoice_id' => $invoice, 'origin' => PaymentRows::SHOP, 'status' => PaymentRows::SENDING])->pluck('fact_id')->all();
        $states = $this->operations->states(array_map(static fn (mixed $fact) => PaymentExporter::operation($connection, (string) $fact), $facts));

        return array_filter($states, static fn (OperationState $state) => self::open($state) || $state === OperationState::SUCCEEDED) !== [];
    }

    private function creation(Connection $connection, string $source, string $localId): ?OperationState
    {
        $key = InvoiceExporter::operation($connection, $source, $localId);

        return $this->operations->states([$key])[$key] ?? null;
    }

    private static function open(?OperationState $state): bool
    {
        return in_array($state, [OperationState::RUNNING, OperationState::UNKNOWN], true);
    }

    private function invoice(Connection $connection, string $source, string $localId): ?string
    {
        return $this->reference($connection, ConnectionRouter::INVOICE_ENTITY, $source, $localId);
    }

    private function reference(Connection $connection, string $entity, string $source, string $localId): ?string
    {
        return $this->references->find(new ReferenceQuery(ZohoConnections::PROVIDER, $entity, $source . '.order', $localId, $connection->id(), $connection->environment()))?->externalId;
    }

    /** Before the migrations of the package have run there is nothing of its own to read, and an error would hold back the orders of every other service. */
    private function installed(): bool
    {
        return $this->installed = $this->installed || (Schema::hasTable(InvoiceDocuments::TABLE) && Schema::hasTable(PaymentRows::TABLE));
    }
}
