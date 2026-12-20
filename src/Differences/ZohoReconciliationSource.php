<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ReconciliationSource;
use Elcreator\aFina\Reconciliation\ScanPage;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Illuminate\Support\Facades\DB;

/** Lets aFina's Reviews tab show the differences of invoices and read both sides again when a person asks. It only reads. */
final class ZohoReconciliationSource implements ReconciliationSource
{
    /** @param \Closure(): InvoiceLedger $ledger resolved when the side of the shop is read */
    public function __construct(private readonly \Closure $ledger, private readonly ZohoClientFactory $clients, private readonly ConnectionRepository $connections)
    {
    }

    public function provider(): string
    {
        return ZohoConnections::PROVIDER;
    }

    public function schema(string $entityType): EntitySchema
    {
        return $entityType === InvoiceFields::ENTITY ? InvoiceFields::schema() : throw new \InvalidArgumentException("aZoho compares no {$entityType}.");
    }

    /** Nothing: the status check of aZoho goes through the changed invoices itself, with its own limits. */
    public function scan(ScanRequest $request): ScanPage
    {
        return new ScanPage([], $request->cursor, false);
    }

    public function links(array $identities): array
    {
        $links = [];

        foreach ($identities as $identity) {
            $row = $this->row($identity);

            if ($row !== null) {
                $links[$identity->stableId] = InvoiceLedger::subject((string) $row->local_type, (string) $row->local_id);
            }
        }

        return $links;
    }

    public function readExternal(EntityIdentity $identity): Observation
    {
        $connection = $this->connection($identity);

        if ($connection === null) {
            return Observation::unavailable(Unavailable::FORBIDDEN);
        }

        $client = $this->clients->forConnection($connection);

        try {
            return InvoiceFields::external((array) $client->get('/invoices/' . rawurlencode($identity->stableId))->json('invoice', []));
        } catch (AZohoException $e) {
            if (($e->context['http_status'] ?? null) !== 404) {
                return self::failed($e);
            }
        }

        try {
            // "Not found" counts only from an organization that answers.
            $listed = $client->get('/invoices', ['page' => 1, 'per_page' => 1])->json('invoices');
        } catch (AZohoException $e) {
            return self::failed($e);
        }

        return is_array($listed) ? Observation::deleted(DeletionEvidence::notFoundById('GET /invoices')) : Observation::unavailable(Unavailable::NOT_FOUND);
    }

    public function readLocal(Subject $local, EntityIdentity $identity): Observation
    {
        $connection = $this->connection($identity);

        return $connection === null ? Observation::unavailable(Unavailable::FORBIDDEN)
            : ($this->ledger)()->readOrder($connection, $local->source . '.order', $local->entityId, $identity->stableId, $this->row($identity));
    }

    /** The connection, while it is still the one of the organization the invoice is in. */
    private function connection(EntityIdentity $identity): ?Connection
    {
        try {
            $connection = $this->connections->get($identity->connectionId);
        } catch (ConnectionException) {
            return null;
        }

        return InvoiceLedger::identity($connection, $identity->stableId)->hash() === $identity->hash() ? $connection : null;
    }

    private function row(EntityIdentity $identity): ?object
    {
        return DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $identity->connectionId, 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $identity->stableId])->first();
    }

    private static function failed(AZohoException $e): Observation
    {
        $status = (int) ($e->context['http_status'] ?? 0);

        return Observation::unavailable(match (true) {
            $e->errorCode === TransientException::TIMEOUT => Unavailable::TIMEOUT,
            in_array($status, [401, 403], true) => Unavailable::FORBIDDEN,
            $status === 429 => Unavailable::RATE_LIMITED,
            $status >= 500 => Unavailable::OUTAGE,
            default => Unavailable::ERROR,
        });
    }
}
