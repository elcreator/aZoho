<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * A failure the fake answers with instead of (or after) handling a request.
 *
 * `timeout_after_write` is the in-doubt case: the fake applies the write and records it,
 * and the client never sees the answer. In-process the client gets a connection error;
 * over HTTP the fake sleeps `delaySeconds` before answering, past the client's timeout.
 */
final class Fault
{
    public const RATE_LIMITED = 'rate_limited';
    public const SERVER_ERROR = 'server_error';
    public const TIMEOUT = 'timeout';
    public const TIMEOUT_AFTER_WRITE = 'timeout_after_write';

    private function __construct(
        public readonly string $kind,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
        public readonly ?int $code = null,
        public readonly float $delaySeconds = 0.0,
    ) {
    }

    /** HTTP 429; Zoho codes: 44 per-minute, 45 per-day, 1070 concurrency (wording to verify). */
    public static function rateLimited(?int $retryAfter = 60, int $code = 44): self
    {
        return new self(self::RATE_LIMITED, 429, $retryAfter, $code);
    }

    public static function serverError(int $status = 500): self
    {
        if ($status < 500 || $status > 599) {
            throw new \InvalidArgumentException('A server error needs a 5xx status.');
        }

        return new self(self::SERVER_ERROR, $status);
    }

    /** The request never reaches Zoho: nothing is applied. */
    public static function timeout(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT, 0, null, null, $delaySeconds);
    }

    /** Zoho applies the request, then the answer is lost. */
    public static function timeoutAfterWrite(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT_AFTER_WRITE, 0, null, null, $delaySeconds);
    }

    public function appliesRequest(): bool
    {
        return $this->kind === self::TIMEOUT_AFTER_WRITE;
    }

    public function isTimeout(): bool
    {
        return $this->kind === self::TIMEOUT || $this->kind === self::TIMEOUT_AFTER_WRITE;
    }

    /** @return array{kind: string, status: int, retry_after: ?int, code: ?int, delay: float} */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'status' => $this->status,
            'retry_after' => $this->retryAfter,
            'code' => $this->code,
            'delay' => $this->delaySeconds,
        ];
    }

    public static function fromArray(array $data): self
    {
        $delay = isset($data['delay']) ? (float) $data['delay'] : 31.0;

        return match ($data['kind'] ?? null) {
            self::RATE_LIMITED => self::rateLimited(
                array_key_exists('retry_after', $data) && $data['retry_after'] !== null ? (int) $data['retry_after'] : (array_key_exists('retry_after', $data) ? null : 60),
                (int) ($data['code'] ?? 44),
            ),
            self::SERVER_ERROR => self::serverError((int) ($data['status'] ?? 500)),
            self::TIMEOUT => self::timeout($delay),
            self::TIMEOUT_AFTER_WRITE => self::timeoutAfterWrite($delay),
            default => throw new \InvalidArgumentException('Unknown fault kind.'),
        };
    }
}
