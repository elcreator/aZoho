<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Orders;

use Elcreator\aFina\Events\IntegrationEvent;
use Illuminate\Support\Facades\DB;

/**
 * The order status before and after the change an event reports, from aFina's source journal. An order event says
 * only that something changed, and an order cancelled long ago makes one too when its note is edited.
 */
final class OrderJournal
{
    private const TABLE = 'afina_source_journal';

    /** @return array{before: ?int, after: ?int} null: not known, as for an order aFina had not seen before, or after an erasure */
    public function statuses(IntegrationEvent $event): array
    {
        $row = DB::table(self::TABLE)
            ->where(['source' => $event->source, 'aggregate_key' => 'order:' . $event->source_entity_id, 'event_id' => $event->event_id])
            ->first(['before', 'after']);

        return ['before' => self::status($row?->before), 'after' => self::status($row?->after)];
    }

    private static function status(mixed $snapshot): ?int
    {
        $status = is_string($snapshot) ? (json_decode($snapshot, true)['status'] ?? null) : null;

        return is_int($status) ? $status : null;
    }
}
