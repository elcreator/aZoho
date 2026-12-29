<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Review;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Redactor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `azoho_reviews`: what aZoho found in Zoho and leaves to a person, one open review for each subject and code. aFina shows them in its
 * Reviews tab ({@see ZohoReviewSource}). Closed ones stay as history. Details hold ids, amounts, dates and codes, no personal data.
 */
final class Reviews
{
    public const TABLE = 'azoho_reviews';

    public const OPEN = 'open';
    public const RESOLVED = 'resolved';
    public const DISMISSED = 'dismissed';

    /** A payment entered in Zoho that is recorded only when a person says so. */
    public const PAYMENT_DECISION = 'ZOHO_PAYMENT_DECISION';

    /** A recorded payment has another amount or day in Zoho now, or is no longer on the invoice. */
    public const PAYMENT_CHANGED = 'ZOHO_PAYMENT_CHANGED';
    public const PAYMENT_REMOVED = 'ZOHO_PAYMENT_REMOVED';

    /** A refund waits for the accountant's credit note in Zoho, or the one found differs from it. Both close themselves. */
    public const CREDIT_NOTE_TASK = 'ZOHO_CREDIT_NOTE_TASK';
    public const CREDIT_NOTE_DIFFERS = 'ZOHO_CREDIT_NOTE_DIFFERS';

    /** A credit note made in Zoho for a customer of the shop that belongs to no refund of the shop. Nothing is refunded in the shop. */
    public const CREDIT_NOTE_UNMATCHED = 'ZOHO_CREDIT_NOTE_UNMATCHED';

    /** A gift card paid an order, and nobody has decided how that payment is treated. */
    public const VOUCHER_TREATMENT = 'ZOHO_VOUCHER_TREATMENT';

    /** Zoho shows the invoice of an order under another contact than the one its customer is linked to. */
    public const CUSTOMER_CHANGED = 'ZOHO_CUSTOMER_CHANGED';

    /** Closed only by what they ask for, never by a general button. */
    public const SELF_CLOSING = [self::PAYMENT_DECISION, self::CREDIT_NOTE_TASK, self::CREDIT_NOTE_DIFFERS, self::VOUCHER_TREATMENT, self::CUSTOMER_CHANGED];

    /** Who closed a review whose cause is gone. */
    public const ITSELF = 'azoho';

    public function __construct(private readonly Clock $clock)
    {
    }

    /** The subject of a question about the gift card of a payment. */
    public static function voucher(string $payment): string
    {
        return 'voucher:' . $payment;
    }

    /**
     * A question about something else than before is a new one, so an answer given on a page opened earlier is refused.
     *
     * @param array<string, scalar|null|list<string>> $details
     */
    public function raise(Connection $connection, string $code, string $subject, array $details): void
    {
        $key = ['connection_id' => $connection->id(), 'code' => $code, 'subject_key' => $subject, 'open_marker' => 1];
        $open = DB::table(self::TABLE)->where($key)->first();

        if ($open !== null && json_decode((string) $open->details, true) === json_decode(json_encode($details, JSON_THROW_ON_ERROR), true)) {
            DB::table(self::TABLE)->where('id', $open->id)->update(['updated_at' => $this->now()]);

            return;
        }

        if ($open !== null) {
            $this->close((int) $open->id, self::RESOLVED, self::ITSELF, 'What was asked about changed.');
        }

        DB::table(self::TABLE)->insertOrIgnore($key + ['details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'environment' => $connection->environment(),
            'status' => self::OPEN, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    /** The newest question about a subject, open or not. */
    public function last(Connection $connection, string $code, string $subject): ?object
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'code' => $code, 'subject_key' => $subject])->orderByDesc('id')->first();
    }

    /** @return list<object> */
    public function openOf(Connection $connection, string $code): array
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'code' => $code, 'status' => self::OPEN])->orderBy('id')->get()->all();
    }

    public function find(int $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /** @return bool false when it is not open any more */
    public function close(int $id, string $status, string $actor, string $reason, ?string $action = null): bool
    {
        return $this->end(DB::table(self::TABLE)->where('id', $id), $status, $actor, $reason, $action) > 0;
    }

    /** Closes what was asked about a subject, as its cause is gone; with a code, only that question. */
    public function settled(Connection $connection, string $subject, string $reason, ?string $code = null): void
    {
        $this->end(DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'subject_key' => $subject])->when($code !== null, static fn (Builder $q) => $q->where('code', $code)),
            self::RESOLVED, self::ITSELF, $reason);
    }

    private function end(Builder $reviews, string $status, string $actor, string $reason, ?string $action = null): int
    {
        return $reviews->where('status', self::OPEN)->update(['status' => $status, 'open_marker' => null, 'action' => $action, 'closed_by' => mb_substr($actor, 0, 64),
            'reason' => $reason === '' ? null : mb_substr(Redactor::text($reason, 500), 0, 500), 'updated_at' => $this->now()]);
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return DB::table(self::TABLE)->where('status', self::OPEN)
            ->when($since !== null, static fn (Builder $q) => $q->where('created_at', '>=', \DateTimeImmutable::createFromInterface($since)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')))->count();
    }

    /** @return list<object> the oldest first */
    public function open(int $offset, int $limit, ?string $code = null): array
    {
        return DB::table(self::TABLE)->where('status', self::OPEN)->when($code !== null, static fn (Builder $q) => $q->where('code', $code))
            ->orderBy('id')->offset($offset)->limit($limit)->get()->all();
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
