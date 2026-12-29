<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Review;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Support\Facades\DB;

/**
 * aZoho's reviews in aFina's Reviews tab. Whether a payment entered in Zoho is recorded is decided with its own actions only, so that
 * no general button records or drops money. How a gift card is treated and which contact a customer has is decided by a person only.
 */
final class ZohoReviewSource implements ResolvesWithAction
{
    /** The payment is other money than the shop has: it is recorded. */
    public const REAL = 'real';

    /** The shop has the money already, or it is not for this order: the payment is never recorded. */
    public const DUPLICATE = 'duplicate';

    /** The customer is linked to the contact Zoho shows. */
    public const RELINK = 'relink';

    /** The customer keeps the contact aZoho has; the invoice is corrected in Zoho. */
    public const KEEP = 'keep';

    /**
     * @param \Closure(): Reviews $reviews
     * @param \Closure(): PaymentRows $rows
     * @param \Closure(string): bool $takesPayments whether the connection with this id takes payments over at all
     * @param \Closure(string): void $check asks for a status check of the connection with this id
     * @param (\Closure(string, string, string, string, string): void)|null $decide keeps the treatment of a gift card payment: connection id, payment id, treatment, actor, reason
     * @param (\Closure(string, array<string, mixed>, string, \Closure): void)|null $relink links a customer again: connection id, details of the review, actor, what closes the review
     */
    public function __construct(
        private readonly \Closure $reviews,
        private readonly \Closure $rows,
        private readonly \Closure $takesPayments,
        private readonly \Closure $check,
        private readonly ?\Closure $decide = null,
        private readonly ?\Closure $relink = null,
    ) {
    }

    public function key(): string
    {
        return PaymentImporter::SOURCE;
    }

    public function label(): string
    {
        return Lang::PREFIX . 'reviews_label';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return ($this->reviews)()->openCount($since);
    }

    public function open(int $page, array $filters = []): array
    {
        $code = (string) ($filters['code'] ?? '');

        return array_map($this->item(...), ($this->reviews)()->open((max(1, $page) - 1) * self::PAGE_SIZE, self::PAGE_SIZE, $code === '' ? null : $code));
    }

    public function find(string $id): ?ReviewItem
    {
        $review = $this->review($id);

        return $review === null ? null : $this->item($review);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close($id, Reviews::RESOLVED, $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close($id, Reviews::DISMISSED, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $review = $this->review($id) ?? throw self::notOpen();
        $details = self::details($review);

        if ($review->code === Reviews::VOUCHER_TREATMENT) {
            // Not left to the flag of the actions: an older aFina does not know it.
            self::byPerson($actor) || throw new ReviewException(Lang::get('review_person_only'));

            if (!in_array($action, array_map(static fn (ReviewAction $offered) => $offered->key, $this->actions($review)), true)) {
                throw new ReviewException(Lang::get('review_action_refused'));
            }

            DB::connection()->transaction(function () use ($review, $details, $action, $actor, $reason): void {
                // Closed first: of two people deciding at once only one is heard.
                ($this->reviews)()->close((int) $review->id, Reviews::RESOLVED, $actor, $reason, $action) || throw self::notOpen();
                ($this->decide)((string) $review->connection_id, (string) $details['payment_id'], $action, $actor, $reason);
            });

            return;
        }

        if ($review->code === Reviews::CUSTOMER_CHANGED) {
            self::byPerson($actor) || throw new ReviewException(Lang::get('review_person_only_customer'));

            if (!in_array($action, array_map(static fn (ReviewAction $offered) => $offered->key, $this->actions($review)), true)) {
                throw new ReviewException(Lang::get('review_action_refused'));
            }

            $close = function () use ($review, $action, $actor, $reason): void {
                ($this->reviews)()->close((int) $review->id, $action === self::RELINK ? Reviews::RESOLVED : Reviews::DISMISSED, $actor, $reason, $action) || throw self::notOpen();
            };

            if ($action === self::KEEP) {
                $close();

                return;
            }

            ($this->relink)((string) $review->connection_id, $details, $actor, $close);
            // Payments held for the customer are read again now.
            ($this->rows)()->again((string) $review->connection_id, (string) $details['invoice_id']);
            ($this->takesPayments)((string) $review->connection_id) && ($this->check)((string) $review->connection_id);

            return;
        }

        $check = DB::connection()->transaction(function () use ($review, $details, $action, $actor, $reason): bool {
            $rows = ($this->rows)();
            // The order of the locks in the status check: first the invoice, then its payment.
            $rows->lock($review->connection_id, (string) ($details['invoice_id'] ?? ''));
            $row = $rows->held($review->connection_id, (string) ($details['payment_id'] ?? ''), (string) ($details['invoice_id'] ?? ''));

            if ($review->code !== Reviews::PAYMENT_DECISION || $row === null || $this->review((string) $review->id) === null) {
                throw self::notOpen();
            }

            // What the person was shown is what is accepted.
            if (!in_array($action, array_map(static fn (ReviewAction $offered) => $offered->key, $this->actions($review)), true) || !self::shown($review, $row)) {
                throw new ReviewException(Lang::get('review_action_refused'));
            }

            if ($action === self::REAL && !($this->takesPayments)((string) $review->connection_id)) {
                throw new ReviewException(Lang::get('review_import_off'));
            }

            $rows->update($row, $action === self::REAL ? ['accepted' => $row->doubts] : ['status' => PaymentRows::DISMISSED]);
            ($this->reviews)()->close((int) $review->id, $action === self::REAL ? Reviews::RESOLVED : Reviews::DISMISSED, $actor, $reason, $action);

            if ($action === self::REAL) {
                $rows->again((string) $review->connection_id, (string) $details['invoice_id']);
            }

            return $action === self::REAL;
        });

        // The check reads the payment in Zoho once more before it is recorded.
        $check && ($this->check)((string) $review->connection_id);
    }

    private function close(string $id, string $status, string $actor, string $reason): void
    {
        $review = $this->review($id);

        if ($review === null) {
            throw self::notOpen();
        }

        if (in_array($review->code, Reviews::SELF_CLOSING, true)) {
            throw new ReviewException(Lang::get(in_array($review->code, [Reviews::PAYMENT_DECISION, Reviews::VOUCHER_TREATMENT, Reviews::CUSTOMER_CHANGED], true) ? 'review_action_refused' : 'review_closes_itself'));
        }

        if (!($this->reviews)()->close((int) $review->id, $status, $actor, $reason)) {
            throw self::notOpen();
        }
    }

    private function review(string $id): ?object
    {
        $review = preg_match('~^[1-9]\d{0,17}$~D', $id) === 1 ? ($this->reviews)()->find((int) $id) : null;

        return $review?->status === Reviews::OPEN ? $review : null;
    }

    private function item(object $review): ReviewItem
    {
        $code = strtolower((string) $review->code);
        $details = self::details($review);
        $details['why'] = implode(' ', array_map(static fn (string $why): string => Lang::get('review_why_' . explode(':', $why, 2)[0]), (array) ($details['why'] ?? [])));
        $actions = $this->actions($review);

        return new ReviewItem((string) $review->id, (string) $review->code, (string) $review->subject_key, Carbon::parse((string) $review->created_at, 'UTC'),
            Lang::get('review_' . $code), Lang::get('review_' . $code . '_remedy'),
            ['connection_id' => (string) $review->connection_id] + array_filter($details, static fn ($value) => $value !== null && $value !== ''),
            $actions, $actions === [] && !in_array($review->code, Reviews::SELF_CLOSING, true) ? ReviewItem::CLOSABLE_ANY : ReviewItem::CLOSABLE_ACTIONS_ONLY);
    }

    /** @return list<ReviewAction> */
    private function actions(object $review): array
    {
        $flag = self::knowsPeopleOnly() ? ['peopleOnly' => true] : [];

        if ($review->code === Reviews::CUSTOMER_CHANGED) {
            return $this->relink === null ? [] : [new ReviewAction(self::RELINK, Lang::get('review_action_relink'), Lang::get('review_action_relink_confirm'), ...$flag),
                new ReviewAction(self::KEEP, Lang::get('review_action_keep'), Lang::get('review_action_keep_confirm'), ...$flag)];
        }

        if ($review->code === Reviews::VOUCHER_TREATMENT) {
            return $this->decide === null ? [] : array_map(static fn (string $treatment) => new ReviewAction($treatment, Lang::get('review_action_voucher_' . $treatment),
                Lang::get('review_action_voucher_confirm'), ...$flag), VoucherUses::DECISIONS);
        }

        if ($review->code !== Reviews::PAYMENT_DECISION) {
            return [];
        }

        $duplicate = new ReviewAction(self::DUPLICATE, Lang::get('review_action_duplicate'), Lang::get('review_action_duplicate_confirm'));

        return (self::details($review)['recordable'] ?? false) === true
            ? [new ReviewAction(self::REAL, Lang::get('review_action_real'), Lang::get('review_action_real_confirm')), $duplicate] : [$duplicate];
    }

    /** aFina names a signed-in manager `manager:<id>` and an agent `mcp:<id>`; an actor of any other form is no known person. */
    private static function byPerson(string $actor): bool
    {
        return preg_match('~^manager:[1-9]\d*$~D', $actor) === 1;
    }

    private static function knowsPeopleOnly(): bool
    {
        return defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true);
    }

    private static function shown(object $review, object $row): bool
    {
        $doubts = (array) json_decode((string) $row->doubts, true);
        $why = (array) (self::details($review)['why'] ?? []);

        return array_values(array_map(static fn (string $doubt) => str_starts_with($doubt, PaymentImporter::BLOCK) ? substr($doubt, strlen(PaymentImporter::BLOCK)) : $doubt,
            array_filter($doubts, static fn (string $doubt) => !str_starts_with($doubt, 'as:')))) === array_values($why);
    }

    /** @return array<string, mixed> */
    private static function details(object $review): array
    {
        return (array) json_decode((string) $review->details, true);
    }

    private static function notOpen(): ReviewException
    {
        return new ReviewException(Lang::get('review_not_open'));
    }
}
