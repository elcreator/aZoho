<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Contacts;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Support\Settings;

/**
 * Finds or creates the Zoho contact of an order's customer (§11.2):
 *
 * 1. the kernel external reference of (connection, local identity[, currency]), with the billing
 *    address pushed again first when it changed since aZoho last pushed it (§11.5);
 * 2. with `contacts.dedupe_by_email`, an active Zoho customer with the email (and currency):
 *    one is adopted, several follow `contacts.on_ambiguous`;
 * 3. otherwise `POST /contacts` through the kernel OperationRunner.
 *
 * With `contacts.per_currency` (default) the reference carries the currency as its role, so a
 * customer buying in two currencies gets two contacts. aZoho never deletes or merges contacts.
 */
final class ContactResolver
{
    public const ENTITY = 'zoho.books.contact';

    /** Zoho's "contact name already exists" (to verify on a real organization). */
    public const DUPLICATE_NAME = 3062;

    private readonly ContactPayload $payloads;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly Mappings $mappings,
        private readonly ZohoOperations $operations,
        private readonly array $package,
    ) {
        $this->payloads = new ContactPayload($mappings, $package);
    }

    /**
     * @param array<string, mixed> $taxFields contact fields of the tax decision (§13)
     * @return string the Zoho `contact_id`
     * @throws AZohoException MappingException (identity, currency, country, ambiguous), ConflictException, transport failures
     */
    public function resolve(OrderSnapshot $order, Connection $connection, array $taxFields = []): string
    {
        $identity = ContactIdentity::of($order);
        $currency = strtoupper($order->currency);
        $query = $this->query($identity, $currency, $connection);
        $client = $this->clients->forConnection($connection);
        $existing = $this->references->find($query);

        if ($existing !== null) {
            $this->refreshAddress($existing, $order, $identity, $connection, $client);

            return $existing->externalId;
        }

        $payload = $this->payloads->build($order, $identity, $connection, $taxFields);
        $adopted = $this->dedupe($identity, $currency, $connection, $client);

        if ($adopted !== null) {
            return $this->attach($query, $adopted, ['currency' => $currency, 'adopted' => true]);
        }

        $key = ZohoOperations::key($connection->id(), 'contact.create', $identity->subject(), $currency);

        try {
            $id = $this->create($connection, $client, $key, $payload, $currency);
        } catch (AZohoException $e) {
            if (($e->context['zoho_code'] ?? null) !== self::DUPLICATE_NAME) {
                throw $e;
            }

            // Someone else holds the name; the email check above found no contact of this customer.
            $payload = $this->payloads->build($order, $identity, $connection, $taxFields, $identity->tag());
            $id = $this->create($connection, $client, ZohoOperations::key($connection->id(), 'contact.create', $identity->subject(), $currency . '-2'), $payload, $currency);
        }

        return $this->attach($query, $id, ['currency' => $currency, 'address_hash' => ContactPayload::addressHash($payload['billing_address'] ?? null)]);
    }

    /** The reference binding of a customer's contact in a connection. */
    public function query(ContactIdentity $identity, string $currency, Connection $connection): ReferenceQuery
    {
        $perCurrency = (bool) Settings::get($connection, $this->package, 'contacts.per_currency', true);

        return new ReferenceQuery(ZohoConnections::PROVIDER, self::ENTITY, $identity->localType, $identity->localId, $connection->id(),
            $connection->environment(), '', $perCurrency ? 'currency:' . strtoupper($currency) : '');
    }

    /** @return string|null the adopted contact id */
    private function dedupe(ContactIdentity $identity, string $currency, Connection $connection, ZohoHttpClient $client): ?string
    {
        if ($identity->email === '' || !(bool) Settings::get($connection, $this->package, 'contacts.dedupe_by_email', true)) {
            return null;
        }

        // The `email` filter is to verify; Zoho documents `search_text` as the fallback.
        $rows = $client->get('/contacts', ['email' => $identity->email, 'contact_type' => 'customer'])->json('contacts', []);
        $perCurrency = (bool) Settings::get($connection, $this->package, 'contacts.per_currency', true);
        $matches = array_values(array_filter(is_array($rows) ? $rows : [], static fn ($row) => is_array($row)
            && ($row['status'] ?? 'active') === 'active'
            && ($row['contact_type'] ?? 'customer') === 'customer'
            && strcasecmp((string) ($row['email'] ?? ''), $identity->email) === 0
            && (!$perCurrency || strtoupper((string) ($row['currency_code'] ?? '')) === $currency)));

        if (count($matches) <= 1) {
            return isset($matches[0]['contact_id']) ? (string) $matches[0]['contact_id'] : null;
        }

        $ids = array_map(static fn (array $row) => (string) ($row['contact_id'] ?? ''), $matches);

        return match ((string) Settings::get($connection, $this->package, 'contacts.on_ambiguous', 'park')) {
            'create_new' => null,
            'oldest' => (string) array_reduce($matches, static fn (?array $old, array $row) => $old === null
                || strcmp((string) ($row['created_time'] ?? ''), (string) ($old['created_time'] ?? '')) < 0 ? $row : $old)['contact_id'],
            default => throw new MappingException(MappingException::CONTACT_AMBIGUOUS, 'Zoho holds several active customers with this email.', [
                'candidates' => $ids,
                'currency' => $currency,
            ]),
        };
    }

    /** @param array<string, mixed> $payload */
    private function create(Connection $connection, ZohoHttpClient $client, string $key, array $payload, string $currency): string
    {
        $name = (string) $payload['contact_name'];
        $result = $this->operations->write($connection, 'contact.create', $key, $payload,
            static function () use ($client, $payload) {
                $contact = $client->post('/contacts', $payload)->json('contact', []);

                return ['zoho_id' => (string) ($contact['contact_id'] ?? ''), 'name' => (string) ($contact['contact_name'] ?? '')];
            },
            static function () use ($client, $name, $currency) {
                $rows = $client->get('/contacts', ['contact_name' => $name])->json('contacts', []);
                $found = array_values(array_filter(is_array($rows) ? $rows : [], static fn ($row) => is_array($row)
                    && (string) ($row['contact_name'] ?? '') === $name && strtoupper((string) ($row['currency_code'] ?? $currency)) === $currency));

                return match (count($found)) {
                    0 => Recovery::absent(),
                    1 => Recovery::found(['zoho_id' => (string) $found[0]['contact_id'], 'name' => $name]),
                    default => Recovery::inconclusive('Zoho holds several contacts with this name.'),
                };
            });

        if (($result['zoho_id'] ?? '') === '') {
            throw new ConflictException(ConflictException::REFERENCE, 'Zoho created the contact without returning its id.', ['key' => $key]);
        }

        return (string) $result['zoho_id'];
    }

    /** Pushes the order's billing address when it differs from the one aZoho pushed last (§11.5). */
    private function refreshAddress(ExternalReference $reference, OrderSnapshot $order, ContactIdentity $identity, Connection $connection, ZohoHttpClient $client): void
    {
        $pushed = $reference->metadata['address_hash'] ?? null;

        // A contact aZoho adopted keeps the address its owner gave it in Zoho.
        if (!is_string($pushed) || !(bool) Settings::get($connection, $this->package, 'contacts.refresh_address_before_invoice', true)) {
            return;
        }

        $address = $this->payloads->address($order, $connection);
        $hash = ContactPayload::addressHash($address);

        if ($hash === null || hash_equals($pushed, $hash)) {
            return;
        }

        $body = ['billing_address' => $address];
        $path = '/contacts/' . rawurlencode($reference->externalId);
        $key = ZohoOperations::key($connection->id(), 'contact.update', $identity->subject(), strtolower($order->currency) . '/' . substr($hash, 0, 16));
        $this->operations->write($connection, 'contact.update', $key, $body,
            static function () use ($client, $path, $body) {
                $client->put($path, $body);

                return ['zoho_id' => basename($path)];
            },
            static function () use ($client, $path, $address) {
                $current = $client->get($path)->json('contact.billing_address', []);

                return is_array($current) && array_intersect_key($current, $address) == $address ? Recovery::found(['zoho_id' => basename($path)]) : Recovery::absent();
            });

        $this->attach($reference->local, $reference->externalId, ['address_hash' => $hash] + ($reference->metadata ?? []));
    }

    /** @param array<string, mixed> $metadata */
    private function attach(ReferenceQuery $query, string $contactId, array $metadata): string
    {
        try {
            return $this->references->attach(new ReferenceBinding($query, $contactId, $metadata))->externalId;
        } catch (ReferenceException $e) {
            throw new ConflictException(ConflictException::REFERENCE, $e->getMessage(), ['entity' => self::ENTITY]);
        }
    }
}
