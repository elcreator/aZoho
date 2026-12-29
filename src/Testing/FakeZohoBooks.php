<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * A stateful fake of Zoho Accounts (OAuth) and the Zoho Books v3 API, for tests and the demo.
 * No request ever leaves the process (or the HTTP stub): there are no real Zoho calls.
 *
 * - In-process: `install($http)` answers every request to a Zoho host made through a Laravel
 *   HTTP client factory; requests to other hosts fall through to the factory's other fakes.
 * - HTTP: `FakeHttpServer` serves the same engine behind `php -S`, keeping state in a file.
 *
 * Every request is journaled (method, host, path, query, body, headers, status, fake-clock
 * time) with its secrets masked (see journalSafe()); faults can be injected per method and path. The engine itself depends on plain PHP
 * only, so the HTTP stub runs without the CMS autoloader.
 *
 * Response shapes follow Appendix A of the spec; anything not verified there is listed as
 * "to verify" in docs/zoho-api-notes.md.
 */
final class FakeZohoBooks
{
    /** Accounts and API hosts per data centre (the API host is the fallback `api_domain`). */
    public const DATA_CENTRES = [
        'us' => ['accounts' => 'accounts.zoho.com', 'api' => 'www.zohoapis.com'],
        'eu' => ['accounts' => 'accounts.zoho.eu', 'api' => 'www.zohoapis.eu'],
        'in' => ['accounts' => 'accounts.zoho.in', 'api' => 'www.zohoapis.in'],
        'au' => ['accounts' => 'accounts.zoho.com.au', 'api' => 'www.zohoapis.com.au'],
        'jp' => ['accounts' => 'accounts.zoho.jp', 'api' => 'www.zohoapis.jp'],
        'ca' => ['accounts' => 'accounts.zohocloud.ca', 'api' => 'www.zohoapis.ca'],
        'sa' => ['accounts' => 'accounts.zoho.sa', 'api' => 'www.zohoapis.sa'],
        'uk' => ['accounts' => 'accounts.zoho.uk', 'api' => 'www.zohoapis.uk'],
        'ae' => ['accounts' => 'accounts.zoho.ae', 'api' => 'www.zohoapis.ae'],
        'cn' => ['accounts' => 'accounts.zoho.com.cn', 'api' => 'www.zohoapis.com.cn'],
    ];

    public const API_PREFIX = '/books/v3';

    /** The seeded OAuth client. Invented values: the fake accepts nothing else unless registered. */
    public const CLIENT_ID = '1000.FAKEAZOHOCLIENT0000000000000000';
    public const CLIENT_SECRET = 'fake-client-secret-for-tests-only';

    /** Seeded organizations, both in the EU data centre. */
    public const ORGANIZATION_ID = '20000000001';
    public const SECOND_ORGANIZATION_ID = '20000000002';

    /** What the journal shows instead of a secret. */
    public const MASK = '********';

    /** Request keys the journal masks; `code` and the OAuth `state` only on the accounts host (Books uses `code` otherwise). */
    private const SECRET_KEYS = ['access_token', 'refresh_token', 'client_secret', 'code_verifier', 'token', 'webhook_secret'];

    /** Access-token lifetime in seconds (verified: 3600). */
    public const TOKEN_TTL = 3600;

    /** Grant-code lifetime in seconds (verified: 2 minutes). */
    public const CODE_TTL = 120;

    /** Access tokens one refresh token may mint per 10 minutes (believed 10; to verify). */
    public int $refreshLimit = 10;

    /** The OAuth error for a revoked or unknown refresh token (`invalid_code` or `invalid_grant`; to verify). */
    public string $refusedRefreshError = 'invalid_code';

    /** Whether the list of customer payments tells their `description`; a single payment always does (to verify). */
    public bool $listDescriptions = true;

    /** Whether marking an invoice as sent sets its `is_emailed` too (to verify). */
    public bool $markingSetsEmailed = false;

    /** Whether token responses list the granted scopes in `scope` (to verify). */
    public bool $echoScope = false;

    /** Synthetic chart of accounts and invoice templates given to every organization. */
    public const DEFAULT_ACCOUNTS = [
        ['account_id' => '9000000000901', 'account_name' => 'Bank Account', 'account_code' => '221', 'account_type' => 'bank', 'is_active' => true],
        ['account_id' => '9000000000902', 'account_name' => 'Petty Cash', 'account_code' => '211', 'account_type' => 'cash', 'is_active' => true],
        ['account_id' => '9000000000903', 'account_name' => 'Sales', 'account_code' => '602', 'account_type' => 'income', 'is_active' => true],
        ['account_id' => '9000000000904', 'account_name' => 'Customer Advances', 'account_code' => '324', 'account_type' => 'other_current_liability', 'is_active' => true],
        ['account_id' => '9000000000905', 'account_name' => 'Office Supplies', 'account_code' => '501', 'account_type' => 'expense', 'is_active' => true],
    ];

    public const DEFAULT_TEMPLATES = [
        ['template_id' => '9000000000951', 'template_name' => 'Standard', 'template_type' => 'standard', 'is_default' => true],
        ['template_id' => '9000000000952', 'template_name' => 'Spreadsheet', 'template_type' => 'spreadsheet', 'is_default' => false],
    ];

    private FakeState $state;

    private FakeAccounts $accounts;

    private FakeBooksApi $books;

    /** HTTP mode: the data centre for requests whose host is not a Zoho host. */
    private ?string $anyHostDc = null;

    /** HTTP mode: the URL the stub is reached at, returned as `api_domain` and `accounts-server`. */
    private ?string $publicBaseUrl = null;

    public function __construct(?FakeState $state = null)
    {
        $this->state = $state ?? self::seededState();
        $this->accounts = new FakeAccounts($this);
        $this->books = new FakeBooksApi($this);
    }

    public static function seeded(): self
    {
        return new self();
    }

    public static function fromArray(array $data): self
    {
        return new self(FakeState::fromArray($data));
    }

    public function toArray(): array
    {
        return $this->state->toArray();
    }

    /** Forgets everything (tokens, documents, journal, faults) and starts from `$state`. */
    public function resetTo(FakeState $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** @internal for the engine's own handlers */
    public function state(): FakeState
    {
        return $this->state;
    }

    /** HTTP mode: treat any host as this data centre and hand out `$publicBaseUrl` as the hosts. */
    public function serveAnyHost(string $dataCentre, ?string $publicBaseUrl = null): self
    {
        if (!isset(self::DATA_CENTRES[$dataCentre])) {
            throw new \InvalidArgumentException("Unknown data centre {$dataCentre}.");
        }

        $this->anyHostDc = $dataCentre;
        $this->publicBaseUrl = $publicBaseUrl !== null && $publicBaseUrl !== '' ? rtrim($publicBaseUrl, '/') : null;

        return $this;
    }

    public function accountsUrl(string $dataCentre): string
    {
        return $this->publicBaseUrl ?? 'https://' . self::DATA_CENTRES[$dataCentre]['accounts'];
    }

    public function apiDomain(string $dataCentre): string
    {
        return $this->publicBaseUrl ?? 'https://' . self::DATA_CENTRES[$dataCentre]['api'];
    }

    // ---- In-process adapter -------------------------------------------------------------

    /** Answers Zoho hosts on `$http`; other hosts fall through to its other fakes. */
    public function install(Factory $http): Factory
    {
        return $http->fake(function (Request $request) {
            if (!$this->recognises($request->url())) {
                return null;
            }

            $headers = [];

            foreach ($request->headers() as $name => $values) {
                $headers[$name] = implode(', ', (array) $values);
            }

            $response = $this->handle($request->method(), $request->url(), $headers, $request->body());

            if ($response->timeout !== null) {
                return Factory::failedConnection('cURL error 28: Operation timed out (FakeZohoBooks ' . $response->timeout->kind . ')');
            }

            return Factory::response($response->body, $response->status, $response->headers);
        });
    }

    public function recognises(string $url): bool
    {
        $parts = parse_url($url);

        return $this->classify(strtolower((string) ($parts['host'] ?? '')), (string) ($parts['path'] ?? '/'))[0] !== null;
    }

    // ---- Engine -------------------------------------------------------------------------

    /** @param array<string, string|list<string>> $headers */
    public function handle(string $method, string $url, array $headers = [], string $body = ''): FakeResponse
    {
        $method = strtoupper($method);
        $parts = parse_url($url) ?: [];
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = '/' . ltrim(rawurldecode((string) ($parts['path'] ?? '/')), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);
        $headers = self::normalizeHeaders($headers);
        $params = self::parseBody($headers, $body);

        [$kind, $dataCentre] = $this->classify($host, $path);
        $fault = $kind !== null ? $this->takeFault($method, $path) : null;

        if ($kind === null) {
            $response = FakeResponse::json(404, ['code' => FakeErrors::INVALID_URL, 'message' => "FakeZohoBooks does not serve host {$host}."]);
        } elseif ($fault !== null && !$fault->appliesRequest()) {
            $response = $this->faultResponse($fault);
        } else {
            $response = $kind === 'accounts'
                ? $this->accounts->handle($method, $dataCentre, $path, $query, is_array($params) ? $params : [])
                : $this->books->handle($method, $dataCentre, $path, $query, $params, $headers);

            if ($fault !== null && $fault->kind === Fault::INVALID_JSON) {
                $response = self::mangled($response->status);
            } elseif ($fault !== null) {
                $response = $response->withTimeout($fault);
            }
        }

        $secretKeys = $kind === 'accounts' ? [...self::SECRET_KEYS, 'code', 'state'] : self::SECRET_KEYS;

        $this->state->journal[] = (new FakeCall(
            $method,
            $host,
            $path,
            self::journalSafe(array_map(static fn ($v) => is_array($v) ? json_encode($v) : (string) $v, $query), $secretKeys),
            is_array($params) ? self::journalSafe($params, $secretKeys) : self::maskTokens($params),
            self::journalSafeHeaders($headers),
            $response->status,
            $this->now()->format('Y-m-d\TH:i:s.vP'),
            $fault?->kind,
            $dataCentre,
        ))->toArray();

        return $response;
    }

    /** @return array{0: ?string, 1: ?string} kind (accounts|api) and data centre */
    private function classify(string $host, string $path): array
    {
        foreach (self::DATA_CENTRES as $dc => $hosts) {
            if ($host === $hosts['accounts']) {
                return ['accounts', $dc];
            }

            if ($host === $hosts['api']) {
                return ['api', $dc];
            }
        }

        if ($this->anyHostDc !== null) {
            return [str_starts_with($path, '/oauth/') ? 'accounts' : 'api', $this->anyHostDc];
        }

        return [null, null];
    }

    private function faultResponse(Fault $fault): FakeResponse
    {
        return match ($fault->kind) {
            Fault::RATE_LIMITED => FakeResponse::json(429, [
                'code' => $fault->code,
                'message' => FakeErrors::RATE_MESSAGES[$fault->code] ?? 'Too many requests.',
            ], $fault->retryAfter !== null ? ['Retry-After' => (string) $fault->retryAfter] : []),
            Fault::SERVER_ERROR => FakeResponse::json($fault->status, ['code' => $fault->status, 'message' => 'Internal error (injected by FakeZohoBooks).'],
                $fault->retryAfter !== null ? ['Retry-After' => (string) $fault->retryAfter] : []),
            Fault::INVALID_JSON => self::mangled($fault->status),
            default => new FakeResponse(0, '', [], $fault),
        };
    }

    private static function mangled(int $status): FakeResponse
    {
        return new FakeResponse($status, '<html><body>Bad gateway (injected by FakeZohoBooks)</body>', ['Content-Type' => 'text/html']);
    }

    // ---- Faults -------------------------------------------------------------------------

    /**
     * Answers the next `$times` matching requests with `$fault`.
     *
     * `$path` is a glob over the request path: `*` is one segment, `**` anything. A pattern
     * without a leading slash is relative to `/books/v3/`, e.g. `invoices/**` or `invoices`.
     */
    public function inject(Fault $fault, string $method = '*', string $path = '**', int $times = 1): self
    {
        $this->state->faults[] = ['fault' => $fault->toArray(), 'method' => strtoupper($method), 'path' => $path, 'remaining' => max(1, $times)];

        return $this;
    }

    public function clearFaults(): self
    {
        $this->state->faults = [];

        return $this;
    }

    private function takeFault(string $method, string $path): ?Fault
    {
        foreach ($this->state->faults as $i => $entry) {
            if (($entry['method'] === '*' || $entry['method'] === $method) && self::pathMatches($entry['path'], $path)) {
                if (--$this->state->faults[$i]['remaining'] <= 0) {
                    array_splice($this->state->faults, $i, 1);
                }

                return Fault::fromArray($entry['fault']);
            }
        }

        return null;
    }

    public static function pathMatches(string $pattern, string $path): bool
    {
        if (!str_starts_with($pattern, '/') && $pattern !== '**') {
            $pattern = self::API_PREFIX . '/' . $pattern;
        }

        $regex = strtr(preg_quote($pattern, '~'), ['\*\*' => '.*', '\*' => '[^/]*']);

        return preg_match('~^' . $regex . '$~', $path) === 1;
    }

    // ---- Journal ------------------------------------------------------------------------

    /** A stable, irreversible stand-in for a secret, so tests can tell which token was sent. */
    public static function fingerprint(string $secret): string
    {
        return 'fp:' . substr(hash('sha256', $secret), 0, 12);
    }

    /**
     * The journal keeps no secret in the clear: masked keys at any depth and token-shaped values.
     *
     * @param list<string> $keys
     */
    private static function journalSafe(array $values, array $keys): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $keys, true)) {
                $values[$key] = $value === '' || $value === null ? '' : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = self::journalSafe($value, $keys);
            } elseif (is_string($value)) {
                $values[$key] = self::maskTokens($value);
            }
        }

        return $values;
    }

    /** `Authorization: Zoho-oauthtoken fp:…` instead of the token; webhook signatures masked. */
    private static function journalSafeHeaders(array $headers): array
    {
        if (isset($headers['authorization'])) {
            $headers['authorization'] = preg_replace_callback('~^(\S+\s+)?(.+)$~', static fn (array $m) => $m[1] . self::fingerprint($m[2]), $headers['authorization']) ?? self::MASK;
        }

        if (isset($headers['x-zoho-webhook-signature'])) {
            $headers['x-zoho-webhook-signature'] = self::MASK;
        }

        return $headers;
    }

    private static function maskTokens(string $text): string
    {
        return (string) preg_replace('~1000\.[0-9a-f]{32}\.[0-9a-f]{32}~i', self::MASK, $text);
    }

    /** @return list<FakeCall> in order, optionally filtered by method and path glob */
    public function calls(?string $method = null, ?string $path = null): array
    {
        $calls = array_map(static fn (array $row) => FakeCall::fromArray($row), $this->state->journal);

        return array_values(array_filter($calls, static fn (FakeCall $call) => ($method === null || $call->method === strtoupper($method))
            && ($path === null || self::pathMatches($path, $call->path))));
    }

    public function lastCall(): ?FakeCall
    {
        $calls = $this->calls();

        return $calls === [] ? null : $calls[count($calls) - 1];
    }

    /** Books API writes Zoho applied, including those whose answer was lost. */
    public function writes(?string $path = null): array
    {
        return array_values(array_filter($this->calls(null, $path), static fn (FakeCall $call) => $call->isWrite()
            && str_starts_with($call->path, self::API_PREFIX . '/') && $call->applied() && $call->status >= 200 && $call->status < 300));
    }

    public function clearJournal(): self
    {
        $this->state->journal = [];

        return $this;
    }

    // ---- Clock --------------------------------------------------------------------------

    public function now(): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        if ($this->state->frozenAt !== null) {
            return (new \DateTimeImmutable($this->state->frozenAt))->setTimezone($utc);
        }

        return (new \DateTimeImmutable('now', $utc))->modify(sprintf('%+d seconds', $this->state->offset));
    }

    public function freeze(\DateTimeInterface|string $at): self
    {
        $at = is_string($at) ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : \DateTimeImmutable::createFromInterface($at);
        $this->state->frozenAt = $at->format('Y-m-d\TH:i:s.uP');

        return $this;
    }

    public function advance(int $seconds): self
    {
        if ($this->state->frozenAt !== null) {
            $this->state->frozenAt = $this->now()->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d\TH:i:s.uP');
        } else {
            $this->state->offset += $seconds;
        }

        return $this;
    }

    // ---- Test helpers -------------------------------------------------------------------

    public function registerClient(string $clientId, string $clientSecret): self
    {
        $this->state->clients[$clientId] = ['secret' => $clientSecret];

        return $this;
    }

    /** A self-client grant code, as the Zoho API console would show it. */
    public function issueSelfClientCode(array $scopes, string $dataCentre = 'eu', string $clientId = self::CLIENT_ID): string
    {
        return $this->accounts->issueCode($clientId, $dataCentre, $scopes, null);
    }

    /** Revokes every refresh token, as the Zoho user would in Zoho's connected apps. */
    public function revokeRefreshTokens(): self
    {
        foreach (array_keys($this->state->refreshTokens) as $token) {
            $this->state->refreshTokens[$token]['revoked'] = true;
        }

        return $this;
    }

    /** Expires every access token now, so the next API call answers 401. */
    public function expireAccessTokens(): self
    {
        foreach ($this->state->accessTokens as $token => $row) {
            $this->state->accessTokens[$token]['expires_at'] = $this->now()->getTimestamp() - 1;
        }

        return $this;
    }

    /** @param array<string, mixed> $organization */
    public function addOrganization(array $organization, string $dataCentre = 'eu', array $taxes = [], array $currencies = []): self
    {
        $id = (string) $organization['organization_id'];
        $this->state->organizations[$id] = self::emptyOrganization($organization, $dataCentre, $taxes, $currencies);

        return $this;
    }

    /** @return list<array<string, mixed>> e.g. records('invoices') */
    public function records(string $collection, string $organizationId = self::ORGANIZATION_ID): array
    {
        return array_values($this->state->organizations[$organizationId][$collection] ?? []);
    }

    public function record(string $collection, string $id, string $organizationId = self::ORGANIZATION_ID): ?array
    {
        return $this->state->organizations[$organizationId][$collection][$id] ?? null;
    }

    /** @internal */
    public function nextId(): string
    {
        return (string) (460000000000000 + ++$this->state->sequence);
    }

    /** @internal deterministic, obviously fake token material */
    public function nextSecret(string $kind): string
    {
        $n = ++$this->state->sequence;

        return '1000.' . substr(hash('sha256', "fake-{$kind}-{$n}"), 0, 32) . '.' . substr(hash('sha256', "fake-{$kind}-{$n}-b"), 0, 32);
    }

    // ---- Seed ---------------------------------------------------------------------------

    public static function fixturePath(string $relative): string
    {
        return __DIR__ . '/fixtures/books/' . ltrim($relative, '/');
    }

    /** @return array<string, mixed> a fixture without its `_meta` */
    public static function fixture(string $relative): array
    {
        $data = json_decode((string) file_get_contents(self::fixturePath($relative)), true, 512, JSON_THROW_ON_ERROR);
        unset($data['_meta']);

        return $data;
    }

    public static function seededState(): FakeState
    {
        $state = new FakeState();
        $state->clients[self::CLIENT_ID] = ['secret' => self::CLIENT_SECRET];

        foreach (self::fixture('organizations/default.json')['organizations'] as $organization) {
            $id = (string) $organization['organization_id'];
            $state->organizations[$id] = self::emptyOrganization(
                $organization,
                'eu',
                self::fixture("settings-taxes/{$id}.json")['taxes'],
                self::fixture("settings-currencies/{$id}.json")['currencies'],
            );
        }

        return $state;
    }

    private static function emptyOrganization(array $organization, string $dataCentre, array $taxes, array $currencies): array
    {
        return [
            'dc' => $dataCentre,
            'organization' => $organization,
            'taxes' => array_column($taxes, null, 'tax_id'),
            'currencies' => array_column($currencies, null, 'currency_id'),
            'accounts' => array_column(self::DEFAULT_ACCOUNTS, null, 'account_id'),
            'templates' => array_column(self::DEFAULT_TEMPLATES, null, 'template_id'),
            'tax_exemptions' => [],
            'contacts' => [],
            'items' => [],
            'invoices' => [],
            'customerpayments' => [],
            'creditnotes' => [],
            'creditnote_refunds' => [],
            'numbers' => ['invoice' => 0, 'creditnote' => 0, 'payment' => 0],
        ];
    }

    // ---- Parsing ------------------------------------------------------------------------

    /** @return array<string, string> */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        ksort($normalized);

        return $normalized;
    }

    /** JSON, or a form whose `JSONString` field (the classic Zoho style) holds JSON. */
    private static function parseBody(array $headers, string $body): array|string
    {
        if ($body === '') {
            return [];
        }

        $type = strtolower($headers['content-type'] ?? '');

        if (str_contains($type, 'json')) {
            $data = json_decode($body, true);

            return is_array($data) ? $data : $body;
        }

        if (str_contains($type, 'x-www-form-urlencoded')) {
            parse_str($body, $form);

            if (isset($form['JSONString']) && is_string($form['JSONString'])) {
                $data = json_decode($form['JSONString'], true);

                return is_array($data) ? $data : $form;
            }

            return $form;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : $body;
    }
}
