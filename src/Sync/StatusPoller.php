<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Sync;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceMails;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Settings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Learns what became in Zoho of the invoices aZoho exported (§19.1): lists the invoices changed since the last check,
 * then reads a few open ones by id that no list named for long, which finds the deleted ones. It only reads Zoho,
 * ignores invoices aZoho does not know, and makes no document or delivery; {@see PaymentImporter} records the payments entered in Zoho. An invoice that changed
 * is also read by id, as a list does not show its lines, and compared with its order in aFina ({@see InvoiceLedger}).
 *
 * The cursor belongs to a window: `since` stays until the last page of the list, however many runs that takes, so
 * it needs no certain order of the list. What changes meanwhile is in the next window. An invoice deleted in Zoho between two
 * pages can shift one past the check; an open one is then read by id.
 */
final class StatusPoller
{
    public const CONSUMER = 'azoho.sync';
    public const INVOICES = 'azoho.books.invoices';

    public const PER_PAGE = 200;

    /** Invoices read by id in one run. */
    public const REREADS = 5;

    /** Invoices read by id in one run because Zoho changed them, and as many with an accepted difference. The others wait for the next run. */
    public const COMPARES = 10;

    /** Share of the daily request budget (`rate.per_day`) after which the check stops and leaves the rest to the exports. */
    public const BUDGET_SHARE = 0.75;

    /** The least overlap: an export may store what it read from Zoho a moment after the check passed the invoice. */
    private const MIN_OVERLAP = 60;

    /**
     * How long the newest known change holds the cursor when nothing follows it. Until then a clock of this server ahead of
     * Zoho's hides no change; after it the check stops listing the same invoices again, which may be many pages.
     */
    private const QUIET_SECONDS = 3600;

    private const DEFAULT_STALE_DAYS = 7;

    /** Nothing changes these but a person who opens or voids the invoice, and that is in the list. */
    private const SETTLED = [InvoiceDocuments::VOID, InvoiceDocuments::DELETED, 'paid'];

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly InvoiceDocuments $documents,
        private readonly InvoiceExporter $invoices,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly CheckpointRepository $checkpoints,
        private readonly InvoiceLedger $ledger,
        private readonly array $package,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?PaymentImporter $payments = null,
        private readonly ?CreditNoteDiscovery $creditNotes = null,
        private readonly ?InvoiceMails $mails = null,
    ) {
    }

    /** Whether the connection is checked at all: it exports, the check is not switched off and there is an invoice to ask about. */
    public function wanted(Connection $connection): bool
    {
        $config = $connection->config();

        return $connection->status() === 'active' && ($config['export_enabled'] ?? false) === true
            && (string) ($config['organization_id'] ?? '') !== '' && !ZohoConnections::organizationPending($connection)
            && (bool) Settings::get($connection, $this->package, 'poll.enabled', true)
            && $this->known($connection)->exists();
    }

    /**
     * @param (\Closure(): bool)|null $goOn asked before each request; false ends the run, the next one continues
     * @return array{pages: int, changed: int, reread: int, deleted: int, payments: int, credit_notes: int, stopped: string|null} `stopped`: why the run ended early
     * @throws AZohoException when Zoho refuses or does not answer; every page handled before is kept
     */
    public function poll(Connection $connection, ?\Closure $goOn = null): array
    {
        $result = ['pages' => 0, 'changed' => 0, 'reread' => 0, 'deleted' => 0, 'payments' => 0, 'credit_notes' => 0, 'stopped' => null];

        if (!$this->wanted($connection)) {
            return ['stopped' => 'not_wanted'] + $result;
        }

        $client = $this->clients->forConnection($connection);
        $stop = static fn (): ?string => match (true) {
            $goOn !== null && !$goOn() => 'cancelled',
            $client->dayBudgetUsed() >= self::BUDGET_SHARE => 'budget',
            default => null,
        };
        $result = $this->changed($connection, $client, $stop, $result);

        // Only after a list Zoho answered: a wrong address would answer 404 for every invoice.
        try {
            foreach ([$this->payments(...), $this->creditNotes(...), $this->compare(...), $this->stale(...)] as $step) {
                $result = in_array($result['stopped'], [null, 'max_pages', 'filter_ignored'], true) ? $step($connection, $stop, $result) : $result;
            }
        } finally {
            // Asks Zoho nothing.
            $this->mails?->sweep($connection);
        }

        return $result;
    }

    public function checkpoint(Connection $connection): ?Checkpoint
    {
        return $this->checkpoints->get(self::scope($connection));
    }

    /** @return list<object> invoices known as deleted in Zoho, the latest first */
    public function deleted(Connection $connection, int $limit): array
    {
        return $this->known($connection)->where('status', InvoiceDocuments::DELETED)->orderByDesc('last_seen_at')->orderByDesc('id')->limit($limit)->get()->all();
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function changed(Connection $connection, ZohoHttpClient $client, \Closure $stop, array $result): array
    {
        $saved = $this->checkpoint($connection);
        $revision = $saved?->revision ?? 0;
        $cursor = $saved?->cursor ?? [];
        $since = self::time($cursor['since'] ?? null) ?? $this->firstSince($connection);
        $overlap = max(self::MIN_OVERLAP, (int) Settings::get($connection, $this->package, 'poll.overlap_seconds', 300));
        $from = $since->modify("-{$overlap} seconds");
        $pages = max(1, (int) Settings::get($connection, $this->package, 'poll.max_pages', 25));
        $page = max(1, (int) ($cursor['page'] ?? 1));
        $started = $page > 1 ? self::time($cursor['started'] ?? null) : null;
        $latest = $page > 1 ? self::time($cursor['latest'] ?? null) : null;
        $held = $page > 1 ? self::time($cursor['held'] ?? null) : null;

        while (true) {
            if ($result['pages'] >= $pages) {
                return ['stopped' => 'max_pages'] + $result;
            }

            if (($why = $stop()) !== null) {
                return ['stopped' => $why] + $result;
            }

            $readAt = $this->clients->clock()->now();
            $started ??= $readAt;
            $response = $client->get('/invoices', ['last_modified_time' => $from->format('Y-m-d\TH:i:sO'), 'page' => $page, 'per_page' => self::PER_PAGE]);
            $rows = $response->json('invoices');

            if (!is_array($rows)) {
                throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the list of invoices without a list.');
            }

            $listed = [];

            foreach (array_filter($rows, is_array(...)) as $row) {
                $listed[(string) ($row['invoice_id'] ?? '')] = $seen = self::seen($row);
                $latest = self::later($latest, $seen['modified']);

                // A day of grace for a filter that takes the date only. Reading everything again and again would eat the budget.
                if ($seen['modified'] !== null && $seen['modified'] < $from->modify('-1 day')) {
                    $this->logger?->warning('aZoho: Zoho ignores the last_modified_time filter; changed invoices are not looked for', ['connection_id' => $connection->id()]);

                    return ['stopped' => 'filter_ignored'] + $result;
                }
            }

            foreach ($this->known($connection)->whereIn('zoho_id', array_map('strval', array_keys($listed)))->orderBy('id')->get() as $known) {
                $seen = $listed[(string) $known->zoho_id];
                $changed = $this->observe($connection, $known, $seen, $readAt);

                if ($changed === null) {
                    // Stored since the list was read: look at it again next time.
                    $held = self::earlier($held, $seen['modified']);
                } elseif ($changed) {
                    $result['changed']++;
                }
            }

            $result['pages']++;
            $more = $rows !== [] && (bool) $response->json('page_context.has_more_page', false);
            $page++;
            $next = $more
                ? ['since' => self::text($since), 'page' => $page, 'started' => self::text($started), 'latest' => self::text($latest), 'held' => self::text($held)]
                // Not past what Zoho showed, unless that is long ago, nor past the start, as a page read early may miss what changed later.
                : ['since' => self::text(max($since, self::earlier(self::earlier(max($latest ?? $since, $started->modify('-' . self::QUIET_SECONDS . ' seconds')), $started), $held)))];
            $stored = $this->checkpoints->locked(self::scope($connection), static fn (Checkpoint $now) => $now->revision === $revision ? $next : null);

            if ($stored->revision !== ++$revision) {
                return ['stopped' => 'other_run'] + $result;
            }

            if (!$more) {
                return $result;
            }
        }
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function payments(Connection $connection, \Closure $stop, array $result): array
    {
        return $this->payments?->run($connection, $stop, $result) ?? $result;
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function creditNotes(Connection $connection, \Closure $stop, array $result): array
    {
        return $this->creditNotes?->run($connection, $stop, $result) ?? $result;
    }

    /**
     * Reads the invoices Zoho changed since their content was last compared, those with an accepted difference first.
     *
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function compare(Connection $connection, \Closure $stop, array $result): array
    {
        $result = $this->reread($connection, $this->documents->accepted->changed($connection->id(), self::COMPARES), $stop, $result);

        return in_array($result['stopped'], ['cancelled', 'budget'], true) ? $result : $this->reread($connection, $this->documents->unread($connection->id(), self::COMPARES), $stop, $result);
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function stale(Connection $connection, \Closure $stop, array $result): array
    {
        $days = (int) Settings::get($connection, $this->package, 'reconcile.stale_days', self::DEFAULT_STALE_DAYS);

        if ($days < 1) {
            return $result;
        }

        $before = $this->clients->clock()->now()->modify("-{$days} days")->format('Y-m-d H:i:s');
        $rows = $this->known($connection)->whereNotIn('status', self::SETTLED)
            ->where(static fn (Builder $q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $before))
            ->orderBy('last_seen_at')->orderBy('id')->limit(self::REREADS)->get()->all();

        return $this->reread($connection, $rows, $stop, $result);
    }

    /**
     * @param list<object> $rows
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function reread(Connection $connection, array $rows, \Closure $stop, array $result): array
    {
        foreach ($rows as $row) {
            if (($why = $stop()) !== null) {
                return ['stopped' => $result['stopped'] ?? $why] + $result;
            }

            $readAt = $this->clients->clock()->now();
            $accepted = $this->documents->accepted->open((int) $row->id);
            $accepted === null || $this->documents->accepted->trying($accepted);
            $this->documents->trying($row);
            $token = $this->ledger->token();
            $invoice = $this->invoices->raw($connection, (string) $row->zoho_id);
            $result['reread']++;

            if ($invoice !== null) {
                $seen = self::seen($invoice);
                $result['changed'] += (int) $this->observe($connection, $row, $seen, $readAt);
                $modified = $seen['modified'] ?? self::stored($row->zoho_last_modified_at);
                $accepted === null || $this->documents->accepted->invoiceRead($accepted, $invoice, $modified, $readAt);
                $this->ledger->check($connection, $row, $invoice, $token) && $this->documents->contentRead($row, $modified, $readAt);

                try {
                    $this->mails?->seen($connection, (string) $row->local_id, $invoice);
                } catch (\Throwable $e) {
                    // An order the shop cannot read does not end the check of the others.
                    $this->logger?->warning('aZoho: it could not be looked at whether an invoice was e-mailed in Zoho', self::context($connection, $row) + ['exception' => $e::class]);
                }
            } elseif ($this->documents->missing($row, $readAt)) {
                $result['deleted']++;
                $this->ledger->check($connection, $row, null, $token);
                $this->logger?->warning('aZoho: an exported invoice was deleted in Zoho; it is not created again', self::context($connection, $row));
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $seen
     * @return bool|null whether the invoice changed; null when its row is newer than the reading
     */
    private function observe(Connection $connection, object $row, array $seen, \DateTimeImmutable $readAt): ?bool
    {
        $reference = $this->references->find(new ReferenceQuery(ZohoConnections::PROVIDER, ConnectionRouter::INVOICE_ENTITY,
            (string) $row->local_type, (string) $row->local_id, $connection->id(), $connection->environment()));
        $stored = $this->documents->observe($connection, $row, $seen, $readAt, Decimal::of(Settings::get($connection, $this->package, 'rounding.tolerance_max', 0.05)), $reference);

        if ($stored === null) {
            return null;
        }

        ['before' => $before, 'after' => $after] = $stored;

        if ($before->status !== $after->status && in_array($before->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            $this->logger?->warning('aZoho: an invoice known as void or deleted is open again in Zoho', self::context($connection, $after) + ['status' => $after->status]);
        }

        return [$before->status, $before->zoho_number] !== [$after->status, $after->zoho_number]
            || Decimal::cmp((string) $before->total, (string) $after->total) !== 0 || Decimal::cmp((string) $before->balance, (string) $after->balance) !== 0;
    }

    /**
     * Where the very first list starts: when the known invoices were last seen. Open ones pull it back no further than the days
     * after which {@see stale()} reads them by id anyway. A settled one is never read by id, so the list has to reach it; one
     * request of it covers 200 invoices. A deleted one is in no list.
     */
    private function firstSince(Connection $connection): \DateTimeImmutable
    {
        $days = (int) Settings::get($connection, $this->package, 'reconcile.stale_days', self::DEFAULT_STALE_DAYS);
        $limit = $this->clients->clock()->now()->modify('-' . ($days < 1 ? self::DEFAULT_STALE_DAYS : $days) . ' days');
        $seen = static function (Builder $invoices): ?\DateTimeImmutable {
            $first = $invoices->min(DB::raw('COALESCE(last_seen_at, created_at)'));

            return $first === null ? null : new \DateTimeImmutable((string) $first, new \DateTimeZone('UTC'));
        };
        $open = $seen($this->known($connection)->whereNotIn('status', self::SETTLED));
        $settled = $seen($this->known($connection)->whereIn('status', self::SETTLED)->where('status', '<>', InvoiceDocuments::DELETED));

        return self::earlier($open === null || $days < 1 ? $open : max($limit, $open), $settled) ?? $limit;
    }

    private function known(Connection $connection): Builder
    {
        return DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE]);
    }

    private static function scope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope(self::CONSUMER, self::INVOICES, $connection->id(), InvoiceDocuments::SOURCE, $connection->environment());
    }

    /**
     * What Zoho tells of an invoice. A field it leaves out stays unknown and never becomes a default.
     *
     * @param array<string, mixed> $invoice
     * @return array{status: ?string, number: ?string, total: ?string, balance: ?string, modified: ?\DateTimeImmutable}
     */
    public static function seen(array $invoice): array
    {
        $status = is_string($invoice['status'] ?? null) && preg_match('/^[a-z_]{1,32}$/D', $invoice['status']) === 1 ? $invoice['status'] : null;
        $number = is_scalar($invoice['invoice_number'] ?? null) ? trim((string) $invoice['invoice_number']) : '';

        return [
            'status' => $status,
            'number' => $number === '' || mb_strlen($number) > 64 ? null : $number,
            'total' => is_numeric($invoice['total'] ?? null) ? Decimal::of($invoice['total']) : null,
            'balance' => is_numeric($invoice['balance'] ?? null) ? Decimal::of($invoice['balance']) : null,
            'modified' => self::time($invoice['last_modified_time'] ?? null),
        ];
    }

    /** @return array<string, string> */
    private static function context(Connection $connection, object $row): array
    {
        return ['connection_id' => $connection->id(), 'invoice_id' => (string) $row->zoho_id, 'order' => (string) $row->local_id];
    }

    public static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function stored(?string $time): ?\DateTimeImmutable
    {
        return $time === null ? null : new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    private static function text(?\DateTimeImmutable $time): ?string
    {
        return $time?->format(DATE_ATOM);
    }

    private static function later(?\DateTimeImmutable $a, ?\DateTimeImmutable $b): ?\DateTimeImmutable
    {
        return $a === null || $b === null ? $a ?? $b : max($a, $b);
    }

    private static function earlier(?\DateTimeImmutable $a, ?\DateTimeImmutable $b): ?\DateTimeImmutable
    {
        return $a === null || $b === null ? $a ?? $b : min($a, $b);
    }
}
