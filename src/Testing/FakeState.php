<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * Everything the fake remembers, as plain arrays so the HTTP mode can keep it in a file
 * between requests.
 */
final class FakeState
{
    /** @var array<string, array{secret: string}> OAuth clients by client_id */
    public array $clients = [];

    /** @var array<string, array<string, mixed>> grant codes */
    public array $codes = [];

    /** @var array<string, array<string, mixed>> refresh tokens */
    public array $refreshTokens = [];

    /** @var array<string, array<string, mixed>> access tokens */
    public array $accessTokens = [];

    /**
     * Per organization: `dc`, `organization`, `taxes`, `currencies` and the documents
     * `contacts`, `items`, `invoices`, `customerpayments`, `creditnotes`, `creditnote_refunds`.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $organizations = [];

    /** @var list<array{fault: array, method: string, path: string, remaining: int}> */
    public array $faults = [];

    /** @var list<array<string, mixed>> */
    public array $journal = [];

    public int $sequence = 0;

    /** ISO time the clock is frozen at, or null for the real time plus `$offset`. */
    public ?string $frozenAt = null;

    public int $offset = 0;

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        $state = new self();

        foreach (get_object_vars($state) as $name => $default) {
            if (array_key_exists($name, $data)) {
                $state->{$name} = $data[$name];
            }
        }

        return $state;
    }
}
