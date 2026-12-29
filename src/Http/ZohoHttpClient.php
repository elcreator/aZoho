<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Redactor;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The Zoho Books transport of one connection (§5.1, §22, §23, §30.2).
 *
 * - URLs come from the connection's data centre and validated `api_domain`; `organization_id`
 *   goes on every request except `/organizations…`.
 * - `Authorization: Zoho-oauthtoken …` from the AccessTokenProvider; on a 401 the token is
 *   refreshed once and the request sent once more.
 * - Every request takes a slot from the shared RateLimiter first. While the connection is
 *   throttled (daily budget, code 45) nothing but a health check is sent.
 * - No other retries happen here: the delivery or job that called decides, from the exception
 *   (see OutcomeMapper). A write whose answer was lost, or that got a 5xx, is never sent again
 *   (InDoubtException).
 * - One log line per request, without query string, body or token.
 */
final class ZohoHttpClient
{
    private readonly Clock $clock;

    private readonly RetryTimes $times;

    private readonly RateLimiter $limiter;

    private readonly ZohoErrorMap $errors;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly ZohoClientConfig $config,
        private readonly AccessTokenProvider $tokens,
        private readonly Factory $http,
        private readonly ThrottleStore $throttle,
        ?LoggerInterface $logger = null,
        ?Clock $clock = null,
        ?RetryTimes $times = null,
        ?ZohoErrorMap $errors = null,
        ?RateLimiter $limiter = null,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->times = $times ?? new RetryTimes($this->clock);
        $this->limiter = $limiter ?? new RateLimiter($this->times);
        $this->errors = $errors ?? new ZohoErrorMap();
        $this->logger = $logger ?? new NullLogger();
    }

    public function config(): ZohoClientConfig
    {
        return $this->config;
    }

    /** The used share of the organization's daily budget, 1.0 when it is spent. */
    public function dayBudgetUsed(): float
    {
        $usage = $this->limiter->usage($this->config);

        return $usage['per_day'] < 1 ? 1.0 : $usage['day'] / $usage['per_day'];
    }

    /** @param array<string, scalar|null> $query */
    public function get(string $path, array $query = []): ZohoResponse
    {
        return $this->send('GET', $path, $query);
    }

    /** @param array<string, mixed>|null $body JSON body; null sends none */
    public function post(string $path, ?array $body = null, array $query = []): ZohoResponse
    {
        return $this->send('POST', $path, $query, $body);
    }

    /** @param array<string, mixed>|null $body */
    public function put(string $path, ?array $body = null, array $query = []): ZohoResponse
    {
        return $this->send('PUT', $path, $query, $body);
    }

    public function delete(string $path, array $query = []): ZohoResponse
    {
        return $this->send('DELETE', $path, $query);
    }

    /** One read of the connection's organization that passes the daily budget and the throttle. */
    public function health(): ZohoResponse
    {
        return $this->send('GET', '/organizations/' . rawurlencode($this->config->organizationId), health: true);
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $json
     * @param bool $health a health check: never refused by the daily budget or the throttle
     * @throws AZohoException RateLimitException, ZohoAuthException, TransientException,
     *     InDoubtException, ValidationException or PolicyException
     */
    public function send(string $method, string $path, array $query = [], ?array $json = null, bool $health = false): ZohoResponse
    {
        return $this->exchange($method, $path, $query, $json, $health, 'application/json', $this->interpret(...));
    }

    /**
     * A document as Zoho renders it, with the limits, the token refresh and the errors of every other read.
     *
     * @return string|null null when it is larger than `$maxBytes`
     * @throws AZohoException TransientException INVALID_RESPONSE when the answer is no PDF
     */
    public function pdf(string $path, int $maxBytes): ?string
    {
        return $this->exchange('GET', $path, ['accept' => 'pdf'], null, false, 'application/pdf', function (string $method, Response $response) use ($maxBytes): ?string {
            if (!$response->successful()) {
                $data = json_decode($response->body(), true);

                throw $this->failure($method, $response, is_array($data) ? $data : []);
            }

            // Asked before the content is read into memory.
            if ($response->toPsrResponse()->getBody()->getSize() > $maxBytes) {
                return null;
            }

            $content = $response->body();

            return match (true) {
                strlen($content) > $maxBytes => null,
                str_starts_with($content, '%PDF-') => $content,
                default => throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the request for a PDF with something else.', $response->status()),
            };
        });
    }

    /**
     * @template T
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $json
     * @param \Closure(string, Response, int, string, bool): T $read takes the answer, or throws what it means
     * @return T
     */
    private function exchange(string $method, string $path, array $query, ?array $json, bool $health, string $accept, \Closure $read): mixed
    {
        $method = strtoupper($method);
        $path = '/' . ltrim($path, '/');
        $requestId = bin2hex(random_bytes(8));
        $started = hrtime(true);
        $status = null;

        try {
            if ($this->config->accountLevel) {
                // Listing the login's organizations, once while connecting: no organization budget to count it against yet.
                if ($method !== 'GET' || $health || preg_match('~^/organizations(/[A-Za-z0-9]{1,32})?$~', $path) !== 1) {
                    throw new ConfigurationException(ConfigurationException::ORGANIZATION, 'The connection has no Zoho organization selected yet.', ['connection_id' => $this->config->connectionId]);
                }
            } else {
                $this->admit($health);
            }

            if (!str_starts_with($path, '/organizations')) {
                $query = array_merge($query, ['organization_id' => $this->config->organizationId]);
            }

            $response = $this->transmit($method, $path, $query, $json, $this->tokens->accessToken(), $accept);

            if ($response->status() === 401) {
                if (!$this->config->accountLevel) {
                    $this->admit($health);
                }

                $response = $this->transmit($method, $path, $query, $json, $this->tokens->accessToken(true), $accept);
            }

            $status = $response->status();
            // Zoho may repeat a refused recipient in its message.
            $result = $read($method, $response, $started, $requestId, str_ends_with($path, '/email'));
            $this->log($method, $path, $status, $started, $requestId, $health, null);

            return $result;
        } catch (AZohoException $e) {
            $this->log($method, $path, $e->context['http_status'] ?? $status, $started, $requestId, $health, $e);

            throw $e;
        }
    }

    /** Throttle first (no write), then one slot from the minute and day windows. */
    private function admit(bool $health): void
    {
        $config = $this->config;

        if (!$health) {
            $until = $this->throttle->throttledUntil($config->connectionId, $config->organizationId);

            if ($until !== null && $until > $this->clock->now()) {
                throw new RateLimitException(RateLimitException::SCOPE_DAY, $until, 'local',
                    'The connection is throttled until ' . $until->format(DATE_ATOM) . ': the daily Zoho budget is used up.', ['organization_id' => $config->organizationId]);
            }
        }

        try {
            $this->limiter->acquire($config, $health);
        } catch (RateLimitException $e) {
            if ($e->scope === RateLimitException::SCOPE_DAY) {
                $this->throttle->throttle($config->connectionId, $config->organizationId, $e->retryAt, 'local daily budget');
            }

            throw $e;
        }
    }

    /** @param array<string, scalar|null> $query */
    private function transmit(string $method, string $path, array $query, ?array $json, string $token, string $accept): Response
    {
        try {
            return $this->http
                ->withHeaders(['Authorization' => 'Zoho-oauthtoken ' . $token, 'Accept' => $accept])
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->withoutRedirecting()
                ->send($method, $this->config->booksBase() . $path, array_filter([
                    'query' => $query === [] ? null : $query,
                    'json' => $json,
                ], static fn ($v) => $v !== null));
        } catch (ConnectionException|TransferException $e) {
            throw $this->transportFailure($method, $e->getMessage());
        }
    }

    /**
     * Only a failure that provably happened before the request left (DNS, refused connection, TLS
     * handshake, connect timeout) is safe to send again. Anything else on a write is in doubt.
     * The transport message is not kept: it can echo the URL.
     */
    private function transportFailure(string $method, string $message): AZohoException
    {
        $curl = preg_match('~cURL error (\d+)~', $message, $m) === 1 ? (int) $m[1] : null;
        $context = array_filter(['curl_error' => $curl], static fn ($v) => $v !== null);
        $connectTimeout = preg_match('~connection time(d )?out after|resolving timed out after~i', $message) === 1;
        // The cURL number decides when there is one: 56 "Recv failure: Connection timed out" came after sending.
        $beforeSend = $curl !== null
            ? in_array($curl, [6, 7, 35, 51, 58, 60, 77, 83], true) || ($curl === 28 && $connectTimeout)
            : $connectTimeout || preg_match('~could not resolve|failed to connect|connection refused~i', $message) === 1;
        $timeout = $curl !== null ? $curl === 28 : preg_match('~timed out|timeout~i', $message) === 1;

        if ($beforeSend) {
            return new TransientException(TransientException::NETWORK, 'Zoho could not be reached; nothing was sent.', context: $context);
        }

        if ($method !== 'GET') {
            return new InDoubtException($timeout
                ? 'Zoho did not answer the write in time; it may have been applied.'
                : 'The connection to Zoho broke during the write; it may have been applied.', context: $context);
        }

        return $timeout
            ? new TransientException(TransientException::TIMEOUT, 'Zoho did not answer in time.', context: $context)
            : new TransientException(TransientException::NETWORK, 'The connection to Zoho broke.', context: $context);
    }

    private function interpret(string $method, Response $response, int $started, string $requestId, bool $private = false): ZohoResponse
    {
        $status = $response->status();
        $data = json_decode($response->body(), true);

        if ($status >= 200 && $status < 300) {
            if (!is_array($data)) {
                if ($method !== 'GET') {
                    throw new InDoubtException("Zoho accepted the write with HTTP {$status} but the answer is not readable JSON.", $status);
                }

                throw new TransientException(TransientException::INVALID_RESPONSE, "Zoho answered HTTP {$status} with a body that is not readable JSON.", $status);
            }

            return new ZohoResponse($status, $data, (int) ((hrtime(true) - $started) / 1_000_000), $requestId);
        }

        throw $this->failure($method, $response, is_array($data) ? $data : [], $private);
    }

    /**
     * @param array<array-key, mixed> $envelope Zoho's `{"code": …, "message": …}`, when there is one
     * @param bool $private leaves the message out, as it may hold personal data
     */
    private function failure(string $method, Response $response, array $envelope, bool $private = false): AZohoException
    {
        $status = $response->status();
        $code = isset($envelope['code']) && is_numeric($envelope['code']) ? (int) $envelope['code'] : null;
        $zohoMessage = !$private && is_string($envelope['message'] ?? null) ? mb_substr($envelope['message'], 0, 200) : '';
        $kind = $this->errors->kind($code);
        $context = array_filter([
            'http_status' => $status,
            'zoho_code' => $code,
            'zoho_message' => $zohoMessage !== '' ? $zohoMessage : null,
            'organization_id' => $this->config->organizationId ?: null,
        ], static fn ($v) => $v !== null);
        $detail = "HTTP {$status}" . ($code !== null ? ", Zoho code {$code}" : '') . ($zohoMessage !== '' ? ": {$zohoMessage}" : '');
        $retryAfter = $this->times->retryAfter($response->header('Retry-After'));

        if ($status === 429 || in_array($kind, [ZohoErrorMap::RATE_MINUTE, ZohoErrorMap::RATE_DAY, ZohoErrorMap::RATE_CONCURRENCY], true)) {
            return $this->rateLimited($kind, $retryAfter, $detail, $context);
        }

        return match (true) {
            $status === 401 || $kind === ZohoErrorMap::AUTH => new ZohoAuthException(ZohoAuthException::TOKEN_REJECTED, "Zoho refused the access token. {$detail}.", $context),
            $kind === ZohoErrorMap::VALIDATION => new ValidationException(ValidationException::ZOHO, "Zoho refused the data ({$detail}).", $context),
            $kind === ZohoErrorMap::POLICY => new PolicyException(PolicyException::ZOHO, "Zoho refused the change ({$detail}).", $context),
            // A gateway may answer 5xx after Zoho applied the write (§21.3): never a plain re-send.
            $status >= 500 && $method !== 'GET' => new InDoubtException("Zoho failed during the write ({$detail}); it may have been applied.", $status, $context, $retryAfter),
            $status >= 500 => new TransientException(TransientException::SERVER, "Zoho failed ({$detail}).", $status, $retryAfter, $context),
            default => new TransientException(TransientException::UNKNOWN, "Zoho answered with an error aZoho does not know ({$detail}).", $status, $retryAfter, $context),
        };
    }

    /** Retry-After wins over the computed time (§22.3). */
    private function rateLimited(?string $kind, ?\DateTimeImmutable $retryAfter, string $detail, array $context): RateLimitException
    {
        $config = $this->config;

        if ($kind === ZohoErrorMap::RATE_DAY) {
            $until = $retryAfter ?? $this->times->nextMidnight($config->timeZone);

            if (!$config->accountLevel) {
                $this->throttle->throttle($config->connectionId, $config->organizationId, $until, 'Zoho code 45');
            }

            return new RateLimitException(RateLimitException::SCOPE_DAY, $until, 'zoho', "Zoho's daily API limit is reached ({$detail}).", $context);
        }

        if ($kind === ZohoErrorMap::RATE_CONCURRENCY) {
            return new RateLimitException(RateLimitException::SCOPE_CONCURRENCY, $retryAfter ?? $this->times->concurrency(), 'zoho',
                "Too many concurrent Zoho requests ({$detail}).", $context);
        }

        if (!$config->accountLevel) {
            $this->limiter->exhaustMinute($config, $retryAfter);
        }

        return new RateLimitException(RateLimitException::SCOPE_MINUTE, $retryAfter ?? $this->times->nextMinute(), 'zoho',
            "Zoho's per-minute API limit is reached ({$detail}).", $context);
    }

    private function log(string $method, string $path, ?int $status, int $started, string $requestId, bool $health, ?AZohoException $error): void
    {
        if ($error === null && $method === 'GET' && !$this->config->logReads && !$health) {
            return;
        }

        $this->logger->log($error === null ? 'info' : 'warning', 'azoho.http', array_filter([
            'method' => $method,
            'path' => Redactor::url($path),
            'status' => $status,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'organization_id' => $this->config->organizationId ?: null,
            'connection_id' => $this->config->connectionId,
            'request_id' => $requestId,
            'health' => $health ?: null,
            'error_code' => $error?->errorCode,
            'error' => $error?->getMessage(),
        ], static fn ($v) => $v !== null));
    }
}
