<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/** One journal entry: what reached the fake, what it answered and when (fake clock). */
final class FakeCall
{
    /**
     * @param array<string, string> $query
     * @param array<string, mixed>|string $body decoded JSON or form body; the raw string otherwise
     * @param array<string, string> $headers lower-case names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $host,
        public readonly string $path,
        public readonly array $query,
        public readonly array|string $body,
        public readonly array $headers,
        public readonly int $status,
        public readonly string $at,
        public readonly ?string $fault = null,
        public readonly ?string $dataCentre = null,
    ) {
    }

    public function isWrite(): bool
    {
        return $this->method !== 'GET';
    }

    /** The answer was applied by the fake (the client may still not have seen it). */
    public function applied(): bool
    {
        return $this->fault === null || $this->fault === Fault::TIMEOUT_AFTER_WRITE
            || ($this->fault === Fault::INVALID_JSON && $this->status >= 200 && $this->status < 300);
    }

    public function at(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->at);
    }

    public function toArray(): array
    {
        return [
            'method' => $this->method,
            'host' => $this->host,
            'path' => $this->path,
            'query' => $this->query,
            'body' => $this->body,
            'headers' => $this->headers,
            'status' => $this->status,
            'at' => $this->at,
            'fault' => $this->fault,
            'dc' => $this->dataCentre,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['method'],
            (string) $data['host'],
            (string) $data['path'],
            (array) ($data['query'] ?? []),
            is_array($data['body'] ?? null) ? $data['body'] : (string) ($data['body'] ?? ''),
            (array) ($data['headers'] ?? []),
            (int) $data['status'],
            (string) $data['at'],
            isset($data['fault']) ? (string) $data['fault'] : null,
            isset($data['dc']) ? (string) $data['dc'] : null,
        );
    }
}
