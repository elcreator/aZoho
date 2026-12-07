<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aZoho\Exceptions\RateLimitException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Client-side Zoho budget per organization (§22.2), shared by every process through
 * `azoho_rate_windows`: a slot is taken with one conditional UPDATE (`used < limit`), so two
 * workers can never both take the last one.
 *
 * - Minute window (kind `m`): the current UTC minute, `rate.per_minute`.
 * - Day window (kind `d`): the current day in the organization's time zone, `rate.per_day`.
 *   A health check is counted but never refused by it.
 * - Pause (kind `p`, `window_start` = its end): a code 44 whose Retry-After reaches past the
 *   current minute. Every request, health checks too, waits until the latest pause ends.
 */
final class RateLimiter
{
    public const TABLE = 'azoho_rate_windows';
    public const FORMAT = 'Y-m-d H:i:s';
    public const MINUTE = 'm';
    public const DAY = 'd';
    public const PAUSE = 'p';

    /** Throttle rows of Z02's interim store; no longer written, purged once they pass. */
    private const LEGACY_THROTTLE = 't';

    /** Old windows are deleted when a new one opens; two days covers any time zone. */
    private const KEEP_SECONDS = 172800;

    public function __construct(private readonly RetryTimes $times = new RetryTimes(), private readonly ?string $connection = null)
    {
    }

    /** Takes one request from both windows, or throws without taking any. */
    public function acquire(ZohoClientConfig $config, bool $health = false): void
    {
        $org = $config->organizationId;
        $minute = $this->minuteStart();
        $paused = $this->db()->table(self::TABLE)->where('organization_id', $org)->where('window_kind', self::PAUSE)
            ->where('window_start', '>', $this->now())->max('window_start');

        if ($paused !== null) {
            $until = new \DateTimeImmutable((string) $paused, new \DateTimeZone('UTC'));

            throw new RateLimitException(RateLimitException::SCOPE_MINUTE, $until, 'local',
                'Zoho asked to wait until ' . $until->format(DATE_ATOM) . ' (per-minute limit).', ['organization_id' => $org]);
        }

        if (!$this->take($org, self::MINUTE, $minute, $config->perMinute)) {
            throw new RateLimitException(RateLimitException::SCOPE_MINUTE, $this->times->nextMinute(), 'local',
                "The local budget of {$config->perMinute} Zoho requests per minute is used up.", ['organization_id' => $org]);
        }

        $day = $this->times->dayStart($config->timeZone)->format(self::FORMAT);

        if ($health) {
            $this->take($org, self::DAY, $day, PHP_INT_MAX);

            return;
        }

        if (!$this->take($org, self::DAY, $day, $config->perDay)) {
            $this->db()->table(self::TABLE)->where($this->key($org, self::MINUTE, $minute))->where('used', '>', 0)->decrement('used');

            throw new RateLimitException(RateLimitException::SCOPE_DAY, $this->times->nextMidnight($config->timeZone), 'local',
                "The local budget of {$config->perDay} Zoho requests per day is used up.", ['organization_id' => $org]);
        }
    }

    /**
     * Zoho answered code 44: no process sends to this organization again this minute, nor before
     * `$until` (its Retry-After) when that is later.
     */
    public function exhaustMinute(ZohoClientConfig $config, ?\DateTimeImmutable $until = null): void
    {
        $minute = $this->minuteStart();
        $this->open($config->organizationId, self::MINUTE, $minute);
        $this->db()->table(self::TABLE)->where($this->key($config->organizationId, self::MINUTE, $minute))
            ->where('used', '<', $config->perMinute)
            ->update(['used' => $config->perMinute, 'updated_at' => $this->now()]);

        $end = $until?->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);

        if ($end !== null && $end > (new \DateTimeImmutable($minute, new \DateTimeZone('UTC')))->modify('+1 minute')->format(self::FORMAT)) {
            $this->db()->table(self::TABLE)->insertOrIgnore($this->key($config->organizationId, self::PAUSE, $end) + ['used' => 0, 'updated_at' => $this->now()]);
        }
    }

    /** @return array{minute: int, day: int, per_minute: int, per_day: int} for the UI */
    public function usage(ZohoClientConfig $config): array
    {
        $used = fn (string $kind, string $start) => (int) $this->db()->table(self::TABLE)->where($this->key($config->organizationId, $kind, $start))->value('used');

        return [
            'minute' => $used(self::MINUTE, $this->minuteStart()),
            'day' => $used(self::DAY, $this->times->dayStart($config->timeZone)->format(self::FORMAT)),
            'per_minute' => $config->perMinute,
            'per_day' => $config->perDay,
        ];
    }

    private function take(string $org, string $kind, string $start, int $limit): bool
    {
        $this->open($org, $kind, $start);

        return $this->db()->table(self::TABLE)->where($this->key($org, $kind, $start))
            ->where('used', '<', $limit)
            ->update(['used' => DB::raw('used + 1'), 'updated_at' => $this->now()]) === 1;
    }

    private function open(string $org, string $kind, string $start): void
    {
        $opened = $this->db()->table(self::TABLE)->insertOrIgnore($this->key($org, $kind, $start) + ['used' => 0, 'updated_at' => $this->now()]);

        if ($opened > 0) {
            $now = $this->times->now();
            $this->db()->table(self::TABLE)->where('organization_id', $org)
                ->where(function ($q) use ($now) {
                    $q->where(fn ($w) => $w->whereIn('window_kind', [self::MINUTE, self::DAY])
                        ->where('window_start', '<', $now->modify('-' . self::KEEP_SECONDS . ' seconds')->format(self::FORMAT)))
                        ->orWhere(fn ($w) => $w->whereIn('window_kind', [self::LEGACY_THROTTLE, self::PAUSE])->where('window_start', '<', $now->format(self::FORMAT)));
                })
                ->delete();
        }
    }

    /** @return array{organization_id: string, window_kind: string, window_start: string} */
    private function key(string $org, string $kind, string $start): array
    {
        return ['organization_id' => $org, 'window_kind' => $kind, 'window_start' => $start];
    }

    private function minuteStart(): string
    {
        return $this->times->now()->format('Y-m-d H:i:00');
    }

    private function now(): string
    {
        return $this->times->now()->format(self::FORMAT);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
