<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Contacts;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * A customer whose invoice Zoho shows under another contact than aZoho keeps, e.g. after two contacts were merged there. Nothing
 * follows Zoho by itself: a person in aFina's Reviews links the customer to that contact ({@see Reviews::CUSTOMER_CHANGED}).
 */
final class CustomerLinks
{
    /** Why the old link ended, in aFina's references. */
    public const RELINKED = 'azoho_relinked';

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ContactResolver $contacts,
        private readonly ExternalReferenceRepository $references,
        private readonly OrderSource $orders,
        private readonly ZohoClientFactory $clients,
        private readonly Reviews $reviews,
        private readonly array $package,
    ) {
    }

    /** Asks about the invoice that $why holds back; one question for each pair of contacts, however many invoices were moved. */
    public function ask(Connection $connection, \Throwable $why): void
    {
        if (!$why instanceof PolicyException || $why->errorCode !== PolicyException::INVOICE_CUSTOMER || ($why->context['reason'] ?? null) !== 'customer_changed') {
            return;
        }

        ['order' => $order, 'invoice_id' => $invoice, 'customer_id' => $now, 'expected' => $before, 'customer' => $customer] = $why->context;
        $subject = self::subject($before, $now);
        $last = $this->reviews->last($connection, Reviews::CUSTOMER_CHANGED, $subject);

        $asked = $last === null ? [] : (array) json_decode((string) $last->details, true);
        // The order got another customer since: what was asked about it is asked anew.
        $moved = ($asked['order'] ?? null) === $order && ($asked['customer'] ?? null) !== $customer;

        // Asked already, or a person kept the link for this very invoice.
        if (!$moved && ($last?->status === Reviews::OPEN || ($last?->status === Reviews::DISMISSED && ($asked['invoice_id'] ?? null) === $invoice))) {
            return;
        }

        $this->reviews->raise($connection, Reviews::CUSTOMER_CHANGED, $subject, ['order' => $order, 'invoice_id' => $invoice, 'contact_before' => $before, 'contact_now' => $now, 'customer' => $customer]);
    }

    /** Tells whether an order still has the customer it had, without naming anybody. Null when the order names none. */
    public static function fingerprint(OrderSnapshot $order): ?string
    {
        try {
            // Shorter than what the redaction of an exception takes for a secret.
            return substr(hash('sha256', $order->source . ':' . $order->localId . "\n" . ContactIdentity::of($order)->subject()), 0, 24);
        } catch (MappingException) {
            return null;
        }
    }

    /**
     * Closes what was asked about the invoices of these orders, as they belong to the contact of their customer again.
     *
     * @param list<string> $orders local ids
     */
    public function agree(Connection $connection, array $orders): void
    {
        foreach ($this->reviews->openOf($connection, Reviews::CUSTOMER_CHANGED) as $review) {
            if (in_array(json_decode((string) $review->details, true)['order'] ?? null, $orders, true)) {
                $this->reviews->close((int) $review->id, Reviews::RESOLVED, Reviews::ITSELF, 'The invoice belongs to the contact of its customer again.');
            }
        }
    }

    /**
     * Links the customer of the order to the contact the invoice has now. Reads Zoho first and changes nothing there.
     *
     * @param array<string, mixed> $details of the review, as the person saw it
     * @param \Closure(): void $close closes the review, in the same transaction; throws when somebody else did
     * @throws ReviewException when Zoho or the shop shows something else by now
     */
    public function relink(Connection $connection, array $details, string $actor, \Closure $close): void
    {
        $before = (string) $details['contact_before'];
        $now = (string) $details['contact_now'];
        $refused = static fn () => new ReviewException(Lang::get('review_relink_refused'));

        try {
            $order = $this->orders->get((string) $details['order']);

            // Another customer may hold the same old contact; nobody was asked about that one.
            if (!hash_equals((string) ($details['customer'] ?? ''), (string) self::fingerprint($order))) {
                throw $refused();
            }

            $queries = $this->contacts->queries(ContactIdentity::of($order), $order->currency, $connection);
            $client = $this->clients->forConnection($connection);
            $invoice = $client->get('/invoices/' . rawurlencode((string) $details['invoice_id']))->json('invoice', []);
            $contact = $client->get('/contacts/' . rawurlencode($now))->json('contact', []);
        } catch (NotFoundException|MappingException) {
            throw $refused();
        } catch (AZohoException $e) {
            throw ($e->context['http_status'] ?? null) === 404 ? $refused() : new ReviewException($e->userMessage());
        }

        // A contact has one currency, so the one of the invoice must be that of the link.
        $currency = strtoupper((string) ($contact['currency_code'] ?? ''));

        if ((string) ($invoice['customer_id'] ?? '') !== $now || (string) ($contact['contact_id'] ?? '') !== $now || ($contact['status'] ?? 'active') !== 'active'
            || ($contact['contact_type'] ?? 'customer') !== 'customer'
            || ($currency !== strtoupper($order->currency) && (bool) Settings::get($connection, $this->package, 'contacts.per_currency', true))) {
            throw $refused();
        }

        DB::connection()->transaction(function () use ($queries, $before, $now, $currency, $actor, $close, $refused): void {
            $close();

            // Also one kept from before `contacts.per_currency` was switched: the question may be about that one.
            $held = array_filter($queries, fn (ReferenceQuery $query) => $this->references->find($query)?->externalId === $before);

            if ($held === []) {
                throw $refused();
            }

            // A new invoice takes the contact of the first one, so that is bound also when only the other was.
            $bind = $this->references->find($queries[0]) === null ? [$queries[0], ...$held] : $held;

            foreach ($bind as $query) {
                if (in_array($query, $held, true) && $this->references->detach($query, self::RELINKED)?->isLive() !== false) {
                    throw $refused();
                }

                try {
                    // As one aZoho found in Zoho: its address is never overwritten.
                    $this->references->attach(new ReferenceBinding($query, $now, ['currency' => $currency, 'adopted' => true, 'relinked_from' => $before, 'relinked_by' => $actor]));
                } catch (ReferenceException) {
                    throw $refused();
                }
            }
        });
    }

    private static function subject(string $before, string $now): string
    {
        return 'zoho_contact:' . (strlen($before . $now) <= 110 ? $before . ':' . $now : hash('sha256', $before . "\n" . $now));
    }
}
