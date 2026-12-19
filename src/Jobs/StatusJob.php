<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Support\Facades\DB;

/** The `azoho.sync` job: one status check of the exported invoices of a connection (§19.1, §24.1). */
final class StatusJob implements JobHandlerInterface
{
    public const TYPE = 'azoho.sync';

    /** How long the schedule rests after a check that failed for good, so a lasting fault makes a few failed jobs a day and not a hundred. */
    private const REST_SECONDS = 21600;

    public function __construct(private readonly ZohoConnections $connections, private readonly StatusPoller $poller, private readonly ZohoClientFactory $clients)
    {
    }

    /** One unfinished check per connection, whoever asks. */
    public static function request(Connection $connection): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id(), 'mode' => 'poll'], new ExecutionContext('azoho', $connection->id(), $connection->environment()),
            $connection->id(), retryPolicy: new RetryPolicy(8, 60, 1800), principal: PrincipalReference::system('azoho'));
    }

    public static function last(TaskQueue $jobs, string $connectionId): ?JobStatus
    {
        return MetadataJob::lastOf($jobs, self::TYPE, $connectionId);
    }

    /** Whether the last check failed for good less than some hours ago. */
    public static function resting(string $connectionId): bool
    {
        $last = DB::table(JobTable::TABLE)->where('job_type', self::TYPE)->where('deduplication_key', $connectionId)->orderByDesc('created_at')->orderByDesc('updated_at')->first(['status', 'updated_at']);

        return $last?->status === JobStatus::DEAD && Carbon::parse($last->updated_at)->gt(Carbon::now()->subSeconds(self::REST_SECONDS));
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        try {
            $result = $this->poller->poll($this->connections->get((string) ($request->payload['connection_id'] ?? '')),
                static fn (): bool => !$runtime->cancellationRequested() && $runtime->heartbeat());

            return $result['stopped'] === 'filter_ignored'
                ? JobOutcome::permanent('Zoho ignores the last_modified_time filter, so changed invoices are not looked for.')
                : JobOutcome::succeeded($result);
        } catch (RateLimitException $e) {
            // The limit ends by itself at a known time, so waiting for it is no failed attempt.
            return JobOutcome::deferred($e->deliveryReason(), $this->seconds($e->retryAt) ?? 60);
        } catch (TransientException|InDoubtException $e) {
            return JobOutcome::retry($e->deliveryReason(), $this->seconds($e->retryAt));
        } catch (AZohoException $e) {
            return JobOutcome::permanent($e->deliveryReason(), $e->messageKey());
        }
    }

    private function seconds(?\DateTimeImmutable $at): ?int
    {
        return $at === null ? null : max(1, $at->getTimestamp() - $this->clients->clock()->now()->getTimestamp());
    }
}
