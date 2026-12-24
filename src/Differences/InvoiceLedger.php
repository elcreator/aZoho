<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Reconciliation\Classification;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\FieldComparison;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationRecord;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Reconciliation\WriteTicket;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceDraft;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The content of exported invoices in aFina's reconciliation, which keeps what both sides agreed on, the open differences and the
 * decisions about them. It asks Zoho nothing: who read an invoice passes it here.
 */
final class InvoiceLedger
{
    /** The fields {@see Content} compares too, so that an acceptance kept by its hashes says something about them. */
    private const ACCEPTED_CONTENT = ['customer', 'currency', 'tax_inclusive', 'vat_treatment', 'tax_treatment', 'place_of_supply', 'tax_exemption', 'vat_number', 'discount', 'shipping',
        'shipping_tax', 'adjustment', 'total', 'lines', 'line_details'];

    public function __construct(
        private readonly Reconciliation $reconciliation,
        private readonly ReconciliationQueries $queries,
        private readonly InvoiceBuilder $builder,
        private readonly InvoiceDocuments $documents,
        private readonly OrderSource $orders,
        private readonly ExternalReferenceRepository $references,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function identity(Connection $connection, string $invoiceId): EntityIdentity
    {
        return new EntityIdentity(ZohoConnections::PROVIDER, $connection->environment(), InvoiceFields::ENTITY, $invoiceId, $connection->id(), (string) ($connection->config()['organization_id'] ?? ''));
    }

    /** @param string $type such as `scommerce.order` */
    public static function subject(string $type, string $localId): Subject
    {
        return Subject::of(['source' => preg_replace('/\.order$/D', '', $type), 'entity_type' => 'order', 'entity_id' => $localId]);
    }

    /** Ask it before the invoice is read. */
    public function token(): int
    {
        return $this->reconciliation->token();
    }

    /**
     * Compares the invoice as it was just read with its order.
     *
     * @param array<string, mixed> $invoice as Zoho gave it by id
     * @return InvoiceComparison|null null when aFina keeps no record of it; nothing may be written then
     */
    public function observe(OrderSnapshot $order, Connection $connection, ExternalReference $reference, array $invoice, int $token): ?InvoiceComparison
    {
        $external = InvoiceFields::external($invoice);
        [$fields, $refused] = $this->local($order, $connection, $reference, self::total($external), self::isVoid($external));

        return $this->compare($order, $connection, $reference, Observation::present($fields), $external, $invoice, $token, $refused);
    }

    /**
     * Compares an invoice the status check read.
     *
     * @param object $row its `azoho_documents` row
     * @param array<string, mixed>|null $invoice null when Zoho answered that it does not exist, right after it answered a list
     * @return bool whether that is done; otherwise it has to be read again
     */
    public function check(Connection $connection, object $row, ?array $invoice, int $token): bool
    {
        $reference = $this->reference($connection, (string) $row->local_type, (string) $row->local_id);

        // The order has another invoice by now, or none.
        if ($reference === null || $reference->externalId !== (string) $row->zoho_id) {
            return true;
        }

        $external = $invoice === null ? Observation::deleted(DeletionEvidence::notFoundById('GET /invoices')) : InvoiceFields::external($invoice);

        try {
            $order = $this->order((string) $row->local_id);
            $result = $order === null
                ? $this->record($connection, self::subject((string) $row->local_type, (string) $row->local_id), $reference->externalId, self::orderGone((string) $row->local_id), $external, $token)
                : $this->compare($order, $connection, $reference, Observation::present($this->local($order, $connection, $reference, self::total($external), self::isVoid($external))[0]), $external,
                    $invoice ?? [], $token)?->result;
        } catch (\Exception $e) {
            // One that cannot be compared does not stop the check of the others.
            $this->logger?->warning('aZoho: an invoice could not be compared with its order', ['invoice_id' => $row->zoho_id, 'order' => $row->local_id, 'error' => $e::class]);

            return false;
        }

        // Without a record there is nothing to read it again for.
        return $result === null || in_array($result->outcome, [ObserveResult::COMPARED, ObserveResult::SAME], true);
    }

    /**
     * The side of the shop for a reading aFina does itself.
     *
     * @param object|null $row the invoice as last stored
     */
    public function readOrder(Connection $connection, string $type, string $localId, string $invoiceId, ?object $row): Observation
    {
        $order = $this->order($localId);
        $reference = $this->reference($connection, $type, $localId);

        return match (true) {
            $order === null => self::orderGone($localId),
            $reference === null || $reference->externalId !== $invoiceId => Observation::unavailable(Unavailable::ERROR),
            default => Observation::present($this->local($order, $connection, $reference, $row === null ? null : (string) $row->total, $row?->status === InvoiceDocuments::VOID)[0]),
        };
    }

    /**
     * Announces a write of the invoice as it was compared.
     *
     * @throws TransientException when another run wrote or compared it since
     */
    public function begin(InvoiceComparison $seen, string $operation): WriteTicket
    {
        $record = $seen->result->record;

        try {
            return $this->reconciliation->beginWrite($record->identity, $record->revision, hash('sha256', $operation));
        } catch (ReconciliationException) {
            throw self::busy($record->identity->stableId);
        }
    }

    public static function busy(string $invoiceId): TransientException
    {
        return new TransientException(TransientException::UNKNOWN, "Zoho invoice {$invoiceId} is being written or compared by another run; try again later.", context: ['invoice_id' => $invoiceId]);
    }

    /**
     * Ends a write that left the content alone, such as a new status, or of which nobody knows whether it arrived. What both sides
     * agreed on stays, so an edit made in Zoho at the same moment is found by the next reading and not taken for agreed.
     */
    public function end(WriteTicket $ticket, string $why): void
    {
        try {
            $this->reconciliation->abandonWrite($ticket, $why);
        } catch (ReconciliationException $e) {
            $this->logger?->warning('aZoho: ' . $e->getMessage());
        }
    }

    /**
     * Agrees on an invoice Zoho just created or rewrote. Its answer is the invoice as it was written, before anybody could edit it.
     * One with other lines or taxes than were sent is compared instead, so that a person is asked. A total that is not the one of
     * the order is no edit: the draft is flagged for it and can still follow its order.
     *
     * @param array<string, mixed>|null $answer Zoho's; null when it is not known
     * @param WriteTicket|null $ticket null for a new invoice
     */
    public function written(OrderSnapshot $order, Connection $connection, ExternalReference $reference, InvoiceDraft $draft, ?array $answer, ?WriteTicket $ticket = null): void
    {
        $external = $answer === null ? null : InvoiceFields::external($answer);

        if ($external?->state !== Observation::PRESENT) {
            $ticket === null || $this->end($ticket, 'Zoho did not tell the invoice as it was written.');

            return;
        }

        $fields = self::sent($order, $draft, self::total($external));
        $local = Observation::present($fields);

        if (!InvoiceFields::taken($fields, $external)) {
            $ticket === null || $this->end($ticket, 'Zoho wrote another invoice than was sent.');
            $this->compare($order, $connection, $reference, $local, $external, $answer, $this->token());

            return;
        }

        $this->agree($order, $connection, $reference, $local, $external, $ticket);
    }

    /** What {@see adopted()} recognises the invoice of this request by. */
    public static function digest(OrderSnapshot $order, InvoiceDraft $draft): ?string
    {
        return InvoiceFields::digest(self::sent($order, $draft, null));
    }

    /**
     * Agrees on the invoice of a create whose answer was lost, when it is still the one that was sent. Otherwise nothing is agreed,
     * and the next reading asks a person unless both sides are equal.
     *
     * @param array<string, mixed> $invoice as Zoho has it now
     */
    public function adopted(OrderSnapshot $order, Connection $connection, ExternalReference $reference, string $digest, array $invoice): void
    {
        $external = InvoiceFields::external($invoice);

        if ($external->state === Observation::PRESENT && InvoiceFields::digest($external->fields, $digest) === $digest) {
            // The order may have changed since, so what was sent is told by the invoice itself.
            $this->agree($order, $connection, $reference, Observation::present($external->fields), $external, null);
        }
    }

    private function agree(OrderSnapshot $order, Connection $connection, ExternalReference $reference, Observation $local, Observation $external, ?WriteTicket $ticket): void
    {
        try {
            $ticket === null
                ? $this->reconciliation->agree(self::identity($connection, $reference->externalId), InvoiceFields::schema(), self::subject(ConnectionRouter::orderType($order), $order->localId), $local, $external)
                : $this->reconciliation->finishWrite($ticket, InvoiceFields::schema(), $local, $external);
        } catch (ReconciliationException $e) {
            $this->logger?->warning('aZoho: ' . $e->getMessage(), ['invoice_id' => $reference->externalId]);
        }
    }

    /** @return array<string, mixed> */
    private static function sent(OrderSnapshot $order, InvoiceDraft $draft, ?string $total): array
    {
        return InvoiceFields::local($draft->payload, self::known($order, $draft->customerId(), self::align($draft->orderTotal, $draft->tolerance, $total), false));
    }

    /**
     * The fields the open reviews of invoices are about, all invoices at once for a list.
     *
     * @param array<string> $invoiceIds
     * @return array<string, non-empty-list<string>> by invoice id
     */
    public function asked(Connection $connection, array $invoiceIds): array
    {
        $identity = self::identity($connection, '-');
        $followed = array_filter(InvoiceFields::schema()->fields, static fn (FieldSpec $field) => $field->owner === FieldSpec::EXTERNAL);
        $asked = [];

        foreach (DB::table(ReconciliationQueries::RECORDS)->where(['provider' => $identity->provider, 'environment' => $identity->environment, 'entity_type' => $identity->entityType,
            'connection_id' => $identity->connectionId, 'organization' => $identity->organization])->whereIn('stable_id', array_values($invoiceIds))->whereNotNull('review_code')
            ->get(['stable_id', 'review_code', 'comparison']) as $row) {
            $comparison = (array) json_decode((string) $row->comparison, true);
            $fields = array_filter((array) ($comparison['fields'] ?? []), static fn (mixed $class) => !in_array($class, [Classification::UNCHANGED, Classification::CONVERGED, Classification::LOCAL_ONLY], true));
            $keys = array_keys(array_diff_key($fields, $followed)) ?: array_values((array) ($comparison['overwrites'] ?? []));
            $asked[(string) $row->stable_id] = $keys ?: [(string) $row->review_code];
        }

        return $asked;
    }

    /** @return array{actor: string, reason: string, at: string}|null who accepted the pair both sides are agreed on; null when nobody did or an export came after it */
    private function decision(ReconciliationRecord $record): ?array
    {
        foreach (array_reverse($this->queries->history($record->id)) as $event) {
            if ($event['event'] === 'agreed') {
                return null;
            }

            if ($event['event'] === 'decided' && ($event['data']['settles'] ?? false) === true) {
                return ['actor' => (string) $event['actor'], 'reason' => (string) $event['reason'], 'at' => $event['at']];
            }
        }

        return null;
    }

    private function reference(Connection $connection, string $type, string $localId): ?ExternalReference
    {
        return $this->references->find(new ReferenceQuery(ZohoConnections::PROVIDER, ConnectionRouter::INVOICE_ENTITY, $type, $localId, $connection->id(), $connection->environment()));
    }

    private function order(string $localId): ?OrderSnapshot
    {
        try {
            $order = $this->orders->get($localId);
        } catch (NotFoundException) {
            return null;
        }

        return $order->deleted ? null : $order;
    }

    private static function orderGone(string $localId): Observation
    {
        return Observation::deleted(DeletionEvidence::localRecord("order {$localId}"));
    }

    /** @param array<string, mixed> $invoice */
    private function compare(OrderSnapshot $order, Connection $connection, ExternalReference $reference, Observation $local, Observation $external, array $invoice, int $token, ?AZohoException $refused = null): ?InvoiceComparison
    {
        $result = $this->record($connection, self::subject(ConnectionRouter::orderType($order), $order->localId), $reference->externalId, $local, $external, $token);

        return $result === null ? null : new InvoiceComparison($result, $this->carryOver($order, $connection, $invoice, $result) || $this->accepted($result), $refused);
    }

    private function record(Connection $connection, Subject $order, string $invoiceId, Observation $local, Observation $external, int $token): ?ObserveResult
    {
        try {
            return $this->reconciliation->observe(self::identity($connection, $invoiceId), InvoiceFields::schema(), $order, $local, $external, $token);
        } catch (ReconciliationException $e) {
            $this->logger?->warning('aZoho: ' . $e->getMessage(), ['invoice_id' => $invoiceId]);

            return null;
        }
    }

    /** Whether both sides differ and a person said that this is right. */
    private function accepted(ObserveResult $result): bool
    {
        $differs = array_filter($result->comparison->fields ?? [], static fn (FieldComparison $field) => !$field->followed && $field->equal === false) !== [];

        return $differs && $result->record->reviewCode === null && $this->decision($result->record) !== null;
    }

    /**
     * Tells aFina what was accepted on the Orders tab, also before aZoho compared with aFina, while both sides are exactly the ones
     * that were accepted. A difference in anything that acceptance does not cover, such as the date, stays open.
     *
     * @param array<string, mixed> $invoice
     */
    private function carryOver(OrderSnapshot $order, Connection $connection, array $invoice, ObserveResult $result): bool
    {
        $record = $result->record;
        $comparison = $result->comparison;
        $asked = $comparison === null || $record->reviewCode === null ? [] : [...$comparison->undecided(), ...$comparison->overwrites];
        // Other lines bring their accounts along, as these rows tell the whole line; on its own another account is nothing the Orders tab shows.
        $covered = array_intersect(['lines', 'line_details'], $asked) !== [] ? [...self::ACCEPTED_CONTENT, 'accounts'] : self::ACCEPTED_CONTENT;
        $row = $asked === [] ? null : $this->documents->find($connection, $record->identity->stableId);
        $accepted = $row === null ? null : $this->documents->accepted->open((int) $row->id);

        if ($accepted === null || array_diff($asked, $covered) !== [] || (int) $accepted->hash_version !== Content::VERSION
            || $accepted->invoice_hash !== Content::invoice($invoice) || $accepted->order_hash !== Content::order($order)) {
            return false;
        }

        try {
            $this->reconciliation->decide($record->id, $record->revision, InvoiceFields::schema(), Reconciliation::ACCEPT, 'manager:' . $accepted->accepted_by, (string) $accepted->reason, true,
                "Accepted on the Orders tab of aZoho, no. {$accepted->id} of {$accepted->accepted_at} UTC");
        } catch (ReconciliationException) {
            // Somebody was faster; the next reading looks again.
            return false;
        }

        return true;
    }

    /**
     * The invoice aZoho would send for the order now. When it cannot be made, as a mapping is missing, its lines and taxes are unknown.
     *
     * @param string|null $total the total of the invoice, as far as it is known
     * @param bool $void whether the invoice is void
     * @return array{0: array<string, mixed>, 1: AZohoException|null} the fields, and why the invoice cannot be made
     */
    private function local(OrderSnapshot $order, Connection $connection, ExternalReference $reference, ?string $total, bool $void): array
    {
        $exported = (string) ($reference->metadata['contact_id'] ?? '');
        $contacts = $this->builder->knownContacts($order, $connection) ?: ($exported !== '' && InvoiceExporter::sameCustomer($order, $reference->metadata) ? [$exported] : []);
        $customer = in_array($exported, $contacts, true) ? $exported : ($contacts[0] ?? InvoiceFields::NEW_CUSTOMER);

        // Those it was made with: a gift card used since is no edit made in Zoho.
        $vouchers = OrderVouchers::applied($reference->metadata);

        try {
            $draft = $this->builder->preview($order, $connection, $customer, (string) ($reference->metadata['date'] ?? ''), $vouchers);
        } catch (AZohoException $e) {
            return [InvoiceFields::local([], self::known($order, $customer, $vouchers->total($order, InvoiceBuilder::precision($connection, $order->currency)), $void)), $e];
        }

        return [InvoiceFields::local($draft->payload, self::known($order, $customer, self::align($draft->orderTotal, $draft->tolerance, $total), $void)), null];
    }

    /** @return array<string, mixed> */
    private static function known(OrderSnapshot $order, string $customer, string $total, bool $void): array
    {
        // The invoice of a cancelled order may be void, or closed by a credit note: either is right.
        return ['customer' => $customer, 'currency' => strtoupper($order->currency), 'total' => $total, 'voided' => $void && $order->status === InvoiceCanceller::CANCELLED];
    }

    /** Within the rounding tolerance the total of the invoice is the one of the order. */
    private static function align(string $orderTotal, string $tolerance, ?string $total): string
    {
        return $total !== null && Decimal::cmp(Decimal::abs(Decimal::sub($total, $orderTotal)), $tolerance) <= 0 ? $total : $orderTotal;
    }

    private static function isVoid(Observation $external): bool
    {
        return ($external->fields['voided'] ?? null) === true;
    }

    private static function total(Observation $external): ?string
    {
        $total = $external->fields['total'] ?? null;

        return is_string($total) ? $total : null;
    }
}
