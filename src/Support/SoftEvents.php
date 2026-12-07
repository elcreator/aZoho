<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Illuminate\Container\Container;

/**
 * String events with array payloads for packages aZoho does not depend on (aCloudflare,
 * aAnalytics), in the shape aFina uses for its own. Without a dispatcher or listeners nothing
 * happens; a listener that throws is skipped and never reaches the caller. Payloads carry no
 * request data, secrets or personal data beyond the client IP, which comes from
 * `request()->ip()` alone.
 */
final class SoftEvents
{
    /** Fired by aCloudflare while it builds its rules; answered by EdgeBypass. */
    public const COLLECT_BYPASS = 'aCloudflare.CollectBypass';

    /** `{route, reason, ip, at}` */
    public const WEBHOOK_REJECTED = 'azoho.WebhookRejected';

    /** @param string $route the route's URI template, e.g. `azoho/oauth/callback` */
    public static function webhookRejected(string $route, string $reason): void
    {
        self::fire(self::WEBHOOK_REJECTED, [
            'route' => $route,
            'reason' => $reason,
            'ip' => self::ip(),
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** @param array<string, mixed> $payload */
    public static function fire(string $event, array $payload): void
    {
        try {
            $app = Container::getInstance();

            if (!$app->bound('events')) {
                return;
            }

            $events = $app->make('events');
            $listeners = method_exists($events, 'getListeners') ? $events->getListeners($event) : null;
        } catch (\Throwable) {
            return;
        }

        if ($listeners === null) {
            try {
                $events->dispatch($event, [$payload]);
            } catch (\Throwable) {
                // A failing listener never changes what aZoho does.
            }

            return;
        }

        foreach ($listeners as $listener) {
            try {
                $listener($event, [$payload]);
            } catch (\Throwable) {
                // Same: skipped.
            }
        }
    }

    /** The client IP as the request reports it, null outside a request. Never forwarded headers directly. */
    public static function ip(): ?string
    {
        try {
            $app = Container::getInstance();

            if (!$app->bound('request')) {
                return null;
            }

            $ip = (function_exists('request') ? request() : $app->make('request'))->ip();

            return is_string($ip) && $ip !== '' ? $ip : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
