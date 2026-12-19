<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Illuminate\Support\Facades\DB;

/**
 * The Tasks part of the Zoho tab: aZoho's jobs that wait, run or failed. Finished ones are left out: aFina keeps them
 * all, and no index leads to the few of aZoho's among them.
 */
final class TasksPanel
{
    use RendersHtml;

    private const PAGE = 20;
    private const TYPES = [PushJob::TYPE => 'tasks_push', MetadataJob::TYPE => 'tasks_metadata', StatusJob::TYPE => 'tasks_sync'];
    private const STATES = [JobStatus::QUEUED, JobStatus::RUNNING, JobStatus::RETRY, JobStatus::DEAD];

    /**
     * @param list<Connection> $all
     * @param array<string, string> $filters
     */
    public function render(array $all, array $filters, bool $manage, Ui $ui): string
    {
        $names = [];
        $exporting = [];

        foreach ($all as $connection) {
            $names[$connection->id()] = self::name($connection);
            $exporting[$connection->id()] = ConnectionRouter::exports($connection);
        }

        $page = self::page($filters);
        $rows = DB::table(JobTable::TABLE)->where('backend', JobTable::BACKEND)->whereIn('status', self::STATES)->whereIn('job_type', array_keys(self::TYPES))
            ->orderByDesc('updated_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['job_type', 'payload', 'status', 'attempts', 'max_attempts', 'available_at', 'last_error', 'updated_at'])->all();
        $html = '<p class="af-muted">' . self::t('tasks_help') . '</p>';

        if ($rows === []) {
            return $html . '<p class="af-muted">' . self::t('tasks_none') . '</p>';
        }

        return $html . self::table(['list_time', 'tasks_task', 'module_col_label', 'list_status', 'list_attempts', ''],
            array_map(static fn (object $row) => self::row($row, $names, $manage ? $exporting : [], $ui), array_slice($rows, 0, self::PAGE)))
            . self::pager($page, count($rows) > self::PAGE, $ui, 'list_limit_tasks');
    }

    /**
     * @param array<string, string> $names of the connections by id
     * @param array<string, bool> $exporting by connection id, whether an export can be offered over it
     * @return array{0: list<string>}
     */
    private static function row(object $row, array $names, array $exporting, Ui $ui): array
    {
        $payload = json_decode((string) $row->payload, true);
        $connection = self::text($payload['connection_id'] ?? null);
        $order = self::text($payload['order'] ?? null);
        $dead = $row->status === JobStatus::DEAD;
        $retry = $row->status === JobStatus::RETRY;
        $problem = $row->last_error === null || !($dead || $retry) ? '' : '<div>' . self::problem(ErrorCode::of((string) $row->last_error), $dead) . '</div>';

        return [['<span class="af-small">' . self::e($ui->time((string) $row->updated_at)) . '</span>', self::t(self::TYPES[$row->job_type])
            . ($order === '' ? '' : ' <a href="' . self::e($ui->url(['view' => ZohoTab::ORDERS, 'connection' => null, 'q' => $order, 'status' => null, 'page' => null])) . '">' . self::t('poll_order', ['order' => $order]) . '</a>'),
            self::e($names[$connection] ?? ''),
            self::badge(self::t('tasks_state_' . $row->status), $dead ? 'is-bad' : ($retry ? 'is-warn' : '')) . $problem
            . ($retry ? '<div class="af-small af-muted">' . self::t('tasks_next', ['time' => $ui->time((string) $row->available_at)]) . '</div>' : '')
            . ($dead ? '<div class="af-small af-muted">' . self::t($order === '' ? 'tasks_stopped' : 'tasks_stopped_push') . '</div>' : ''),
            (int) $row->attempts . ' / ' . (int) $row->max_attempts,
            ($dead && ($exporting[$connection] ?? false) && $order !== '' ? self::push(self::text($payload['source'] ?? null) . '.order', $order, 'orders_push_again', $ui, true) : '')]];
    }
}
