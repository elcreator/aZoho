<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/** What the fake answers. A timeout carries no answer the client may see. */
final class FakeResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?Fault $timeout = null,
    ) {
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, array $body, array $headers = []): self
    {
        return new self(
            $status,
            (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            $headers + ['Content-Type' => 'application/json;charset=UTF-8'],
        );
    }

    public function withTimeout(Fault $fault): self
    {
        return new self($this->status, $this->body, $this->headers, $fault);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
