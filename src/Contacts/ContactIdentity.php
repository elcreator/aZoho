<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Contacts;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aZoho\Exceptions\MappingException;

/**
 * The local identity of an order's customer (§11.1): a registered EVO web user by id, a guest by
 * the sha256 of the lower-cased, trimmed email. The raw email is never a key.
 */
final readonly class ContactIdentity
{
    public const WEB_USER = 'evo.web_user';
    public const GUEST_EMAIL = 'evo.guest_email';

    private function __construct(public string $localType, public string $localId, public string $email)
    {
    }

    /** @throws MappingException CONTACT_IDENTITY for a guest without an email */
    public static function of(OrderSnapshot $order): self
    {
        $email = mb_strtolower(trim((string) ($order->customer?->email ?? $order->contact['email'] ?? '')));
        $userId = trim((string) $order->customerId);

        if ($userId !== '' && $userId !== '0') {
            return new self(self::WEB_USER, $userId, $email);
        }

        if ($email === '') {
            throw new MappingException(MappingException::CONTACT_IDENTITY, 'The guest order has no email to identify the Zoho contact by.', [
                'order' => $order->source . ':' . $order->localId,
            ]);
        }

        return new self(self::GUEST_EMAIL, hash('sha256', $email), $email);
    }

    public function isGuest(): bool
    {
        return $this->localType === self::GUEST_EMAIL;
    }

    /** The subject segment of an operation key (§21.1): `user-15`, `guest-{32 hex}`. */
    public function subject(): string
    {
        return $this->isGuest() ? 'guest-' . substr($this->localId, 0, 32) : 'user-' . $this->localId;
    }

    /** Appended to a contact name that Zoho already holds for someone else. */
    public function tag(): string
    {
        return $this->isGuest() ? 'EVO guest ' . substr($this->localId, 0, 8) : 'EVO #' . $this->localId;
    }

    public function note(): string
    {
        return $this->isGuest() ? 'EVO guest' : 'EVO user #' . $this->localId;
    }
}
