<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * HTTP mode of the fake, for the demo stack and black-box tests:
 *
 *     AZOHO_FAKE_STATE=/tmp/fake-zoho.json AZOHO_FAKE_DC=eu AZOHO_FAKE_PUBLIC_URL=http://fake-zoho:8099 \
 *         php -S 0.0.0.0:8099 src/Testing/fake-zoho-router.php
 *
 * `php -S` runs every request as a fresh script, so the state lives in a JSON file and each
 * request holds an exclusive lock while it reads, handles and writes it. Any host is served:
 * `/oauth/...` as Zoho Accounts, everything else as the Books API of `AZOHO_FAKE_DC`; a real Zoho
 * host name in the Host header (behind a proxy) selects its own data centre.
 *
 * `/__fake/...` drives the fake (journal, faults, clock, reset) and is not journaled. Local and
 * demo use only: it has no authentication.
 */
final class FakeHttpServer
{
    public function __construct(
        private readonly string $stateFile,
        private readonly string $dataCentre = 'eu',
        private readonly ?string $publicBaseUrl = null,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $state = (string) getenv('AZOHO_FAKE_STATE');
        $url = (string) getenv('AZOHO_FAKE_PUBLIC_URL');

        return new self(
            $state !== '' ? $state : sys_get_temp_dir() . '/azoho-fake-zoho.json',
            (string) (getenv('AZOHO_FAKE_DC') ?: 'eu'),
            $url !== '' ? $url : null,
        );
    }

    /** Serves the current `php -S` request. */
    public function serve(): void
    {
        $headers = function_exists('getallheaders') ? (array) getallheaders() : [];
        $response = $this->respond(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            $headers,
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        );

        if ($response->timeout !== null) {
            // Outlive the client's timeout; the state is already saved and unlocked.
            usleep((int) ($response->timeout->delaySeconds * 1_000_000));
        }

        $status = $response->status > 0 ? $response->status : 504;
        http_response_code($status);

        foreach ($response->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        echo $response->status > 0 ? $response->body : '{"code":504,"message":"Timed out (injected by FakeZohoBooks)."}';
    }

    /** @param array<string, string> $headers */
    public function respond(string $method, string $uri, array $headers, string $body, string $host): FakeResponse
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);

        return $this->locked(function (FakeZohoBooks $fake) use ($method, $uri, $headers, $body, $host, $path): FakeResponse {
            if (str_starts_with($path, '/__fake/')) {
                return $this->control($fake, strtoupper($method), substr($path, strlen('/__fake/')), $uri, $body);
            }

            return $fake->handle($method, 'http://' . $host . $uri, $headers, $body);
        });
    }

    private function control(FakeZohoBooks $fake, string $method, string $action, string $uri, string $body): FakeResponse
    {
        $input = json_decode($body, true);
        $input = is_array($input) ? $input : [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        try {
            switch (true) {
                case $method === 'GET' && $action === 'health':
                    return FakeResponse::json(200, ['ok' => true, 'dc' => $this->dataCentre]);
                case $method === 'GET' && $action === 'journal':
                    return FakeResponse::json(200, ['calls' => array_map(static fn (FakeCall $c) => $c->toArray(), $fake->calls())]);
                case $method === 'DELETE' && $action === 'journal':
                    $fake->clearJournal();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'reset':
                    $fake->resetTo(FakeZohoBooks::seededState());

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'faults':
                    $fake->inject(Fault::fromArray($input), (string) ($input['method'] ?? '*'), (string) ($input['path'] ?? '**'), (int) ($input['times'] ?? 1));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'DELETE' && $action === 'faults':
                    $fake->clearFaults();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'clock':
                    if (isset($input['freeze'])) {
                        $fake->freeze((string) $input['freeze']);
                    }

                    $fake->advance((int) ($input['advance'] ?? 0));

                    return FakeResponse::json(200, ['ok' => true, 'now' => $fake->now()->format(DATE_ATOM)]);
                case $method === 'POST' && $action === 'expire-tokens':
                    $fake->expireAccessTokens();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'self-client-code':
                    return FakeResponse::json(200, ['code' => $fake->issueSelfClientCode((array) ($input['scopes'] ?? []), (string) ($input['dc'] ?? $this->dataCentre))]);
                case $method === 'GET' && str_starts_with($action, 'records/'):
                    return FakeResponse::json(200, ['records' => $fake->records(substr($action, strlen('records/')), (string) ($query['organization_id'] ?? FakeZohoBooks::ORGANIZATION_ID))]);
            }
        } catch (\InvalidArgumentException $e) {
            return FakeResponse::json(400, ['ok' => false, 'error' => $e->getMessage()]);
        }

        return FakeResponse::json(404, ['ok' => false, 'error' => 'unknown control action']);
    }

    /** @param callable(FakeZohoBooks): FakeResponse $work */
    private function locked(callable $work): FakeResponse
    {
        $lock = fopen($this->stateFile . '.lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX)) {
            return FakeResponse::json(500, ['code' => 500, 'message' => 'FakeZohoBooks cannot lock its state file.']);
        }

        try {
            $raw = is_file($this->stateFile) ? (string) file_get_contents($this->stateFile) : '';
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $fake = is_array($data) ? FakeZohoBooks::fromArray($data) : FakeZohoBooks::seeded();
            $fake->serveAnyHost($this->dataCentre, $this->publicBaseUrl);

            $response = $work($fake);
            file_put_contents($this->stateFile, json_encode($fake->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

            return $response;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
