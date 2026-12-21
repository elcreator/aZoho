<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Readiness\Readiness;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Readiness\ReadinessItem;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\ZohoLinks;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Container\Container;

/**
 * The Zoho tab of aFina's manager module (§26): per connection, whether it is ready to export and the
 * organization it uses; and the orders, the sync log and the tasks. Shows only what is stored; nothing here calls Zoho.
 */
final class ZohoTab
{
    use RendersHtml;

    public const KEY = 'zoho';
    public const LABEL = 'aZoho::global.tab_zoho';
    public const FILTERS = ['connection', 'view', 'q', 'status', 'page', 'task'];

    public const ORDERS = 'orders';
    public const LOG = 'log';
    public const TASKS = 'tasks';
    public const REFUNDS = 'refunds';

    private const DELETED_SHOWN = 10;

    /** On top of aFina's styles. On a narrow page the hidden column names stay for screen readers; `/ ""` keeps the labels from being read twice. */
    private const STYLE = <<<'CSS'
        .azoho .af-btn, .azoho-nowrap { white-space: nowrap; }
        .azoho-picker { display: flex; flex-wrap: wrap; gap: .4rem .9rem; align-items: center; }
        .azoho-chosen { padding: .15rem .65rem; border: 2px solid var(--af-accent); border-radius: 4px; }
        .azoho .azoho-needs > td { background: var(--af-warn-soft); }
        .azoho .azoho-needs > td:first-child { box-shadow: inset 4px 0 0 var(--af-warn); font-weight: 600; }
        .azoho .azoho-needs > td:first-child .af-small { font-weight: 400; }
        .azoho-needs .af-badge { border: 1px solid currentColor; }
        @media (max-width: 800px) {
            .azoho .af-table, .azoho .af-table tbody, .azoho .af-table tr, .azoho .af-table td, .azoho .af-table tbody th { display: block; box-sizing: border-box; }
            .azoho-list thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
            .azoho .af-wrap { position: relative; }
            .azoho .af-table { border-bottom: 0; }
            .azoho .af-table tr { border-bottom: 1px solid var(--af-border); padding: .35rem 0; }
            .azoho .af-table td, .azoho .af-table tbody th { border: 0; padding: .25rem .7rem; white-space: normal; overflow-wrap: anywhere; }
            .azoho .af-table td:empty { display: none; }
            .azoho-list td[data-label]::before { content: attr(data-label); content: attr(data-label) / ""; display: block; font-size: .78rem; font-weight: 400; color: var(--af-muted); }
            .azoho .azoho-needs { box-shadow: inset 4px 0 0 var(--af-warn); background: var(--af-warn-soft); }
            .azoho .azoho-needs > td, .azoho .azoho-needs > td:first-child { background: none; box-shadow: none; }
            .azoho code, .azoho .af-badge { white-space: normal; overflow-wrap: anywhere; }
            .azoho .af-pager { flex-wrap: wrap; }
        }
        CSS;

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ReadinessChecker $readiness,
        private readonly ManagerAccess $access,
        private readonly TaskQueue $jobs,
        private readonly StatusPoller $poller,
        private readonly OrdersPanel $orders,
        private readonly LogPanel $log,
        private readonly TasksPanel $tasks,
        private readonly ?RefundsPanel $refunds = null,
    ) {
    }

    /** Whether aFina shows this tab; not on an aFina without package tabs, or when another package took the key. */
    public static function registered(): bool
    {
        $app = Container::getInstance();

        return class_exists(PackageTabs::class) && $app->bound(PackageTabs::class)
            && $app->make(PackageTabs::class)->get(self::KEY)?->label === self::LABEL;
    }

    /** @param array<string, string> $filters */
    public function render(array $filters, Ui $ui): string
    {
        return '<style>' . self::STYLE . '</style><div class="azoho">' . $this->parts($filters, $ui) . '</div>';
    }

    /** @param array<string, string> $filters */
    private function parts(array $filters, Ui $ui): string
    {
        $all = $this->connections->all();
        $wanted = (string) ($filters['connection'] ?? '');
        $shown = $wanted === '' ? $all : array_values(array_filter($all, static fn (Connection $c) => $c->id() === $wanted));
        $manage = $this->access->allows($this->access->currentUserId(), Permissions::MANAGE);
        $view = self::view($filters);
        $view = $view === self::REFUNDS && $this->refunds === null ? '' : $view;
        $html = self::nav($view, $ui, $this->refunds !== null);

        if ($shown === []) {
            return $html . '<p class="af-muted">' . self::t('module_no_connections') . ' <a href="' . self::e($ui->url(['tab' => 'connections'])) . '">'
                . self::t('module_open_afina') . '</a></p>';
        }

        if ($view !== '') {
            try {
                return $html . match ($view) {
                    self::ORDERS => $this->orders->render($all, $filters, $manage, $ui),
                    self::LOG => $this->log->render($all, $filters, $ui),
                    self::TASKS => $this->tasks->render($all, $filters, $manage, $ui),
                    self::REFUNDS => $this->refunds?->render($all, $filters, $this->access->allows($this->access->currentUserId(), Permissions::CREDIT_NOTES), $ui) ?? '',
                };
            } catch (\Throwable $e) {
                return $html . '<p class="af-alert af-error">' . self::t('list_unreadable', ['error' => (new \ReflectionClass($e))->getShortName()]) . '</p>';
            }
        }

        $html .= self::picker($all, $wanted, true, $ui);

        foreach ($shown as $connection) {
            try {
                $html .= $this->connection($connection, $manage, $ui);
            } catch (\Throwable $e) {
                // One connection that cannot be shown leaves the others on the page.
                $html .= '<section class="af-panel"><h2>' . self::e($connection->accountKey()) . '</h2><p class="af-alert af-error">'
                    . self::t('readiness_unreadable', ['error' => (new \ReflectionClass($e))->getShortName()]) . '</p></section>';
            }
        }

        return $html;
    }

    /**
     * The part of the tab to show, '' for the connections. A link with an order id alone leads to the orders.
     *
     * @param array<string, string> $filters
     */
    private static function view(array $filters): string
    {
        $view = (string) ($filters['view'] ?? '');

        return in_array($view, [self::ORDERS, self::LOG, self::TASKS, self::REFUNDS], true) ? $view : (($filters['q'] ?? '') !== '' ? self::ORDERS : '');
    }

    private static function nav(string $view, Ui $ui, bool $refunds = false): string
    {
        $links = [];
        $views = ['' => 'view_connections', self::ORDERS => 'view_orders'] + ($refunds ? [self::REFUNDS => 'view_refunds'] : []) + [self::LOG => 'view_log', self::TASKS => 'view_tasks'];

        foreach ($views as $key => $label) {
            $links[] = '<a class="af-tab" href="' . self::e($ui->url(['view' => $key === '' ? null : $key, 'q' => null, 'status' => null, 'page' => null, 'task' => null])) . '"'
                . ($view === $key ? ' aria-current="page"' : '') . '>' . self::t($label) . '</a>';
        }

        return '<nav class="af-tabs">' . implode('', $links) . '</nav>';
    }

    private function connection(Connection $connection, bool $manage, Ui $ui): string
    {
        $exporting = ($connection->config()['export_enabled'] ?? false) === true;

        return '<section class="af-panel" id="connection-' . self::e($connection->id()) . '"><h2>' . self::e(self::name($connection)) . '</h2><p>'
            . self::badge(self::e($connection->environment())) . ' '
            . self::badge(self::e($connection->status()), $connection->status() === 'active' ? 'is-ok' : 'is-warn') . ' '
            . self::badge(self::t('module_col_export') . ': ' . self::t($exporting ? 'module_export_on' : 'module_export_off'), $exporting ? 'is-ok' : '') . '</p>'
            . $this->readiness($connection, $this->readiness->check($connection), $exporting, $manage, $ui)
            . $this->invoices($connection, $exporting, $ui)
            . $this->organization($connection, $manage, $ui) . '</section>';
    }

    private function readiness(Connection $connection, Readiness $readiness, bool $exporting, bool $manage, Ui $ui): string
    {
        $missing = array_map(static fn (ReadinessItem $item) => $item->key, $readiness->missing());
        // Nothing refreshes the snapshot by itself and no export waits for a fresh one: no alarm on a running export.
        $fine = $missing === [] || ($exporting && $missing === ['snapshot']);
        $summary = match (true) {
            $missing === [] => $exporting ? 'readiness_ready_on' : 'readiness_ready_off',
            $fine => 'readiness_stale_on',
            default => $exporting ? 'readiness_not_ready_on' : 'readiness_not_ready_off',
        };
        $rows = [];

        foreach ($readiness->items as $item) {
            $class = match ($item->state) {
                ReadinessItem::OK => 'is-ok',
                ReadinessItem::MISSING => 'is-bad',
                default => '',
            };
            $rows[] = [self::t('readiness_' . $item->key), self::badge(self::t('readiness_state_' . $item->state), $class),
                self::e($item->detail) . $this->fix($connection, $item, $manage, $ui)];
        }

        return '<h3>' . self::t('readiness_title') . '</h3><div class="af-alert ' . ($fine ? 'af-ok' : 'af-warn') . '">' . self::t($summary) . '</div>' . self::facts($rows);
    }

    private function fix(Connection $connection, ReadinessItem $item, bool $manage, Ui $ui): string
    {
        // The refresh has no button before aZoho may call the connection: that comes first.
        $fix = $item->fix === ReadinessItem::FIX_REFRESH && !TabActionsController::refreshable($connection) ? ReadinessItem::FIX_CONNECTION : $item->fix;
        $href = match ($fix) {
            ReadinessItem::FIX_CONNECTION => $ui->url(['tab' => 'connections', 'edit' => $connection->id()]),
            ReadinessItem::FIX_MAPPINGS => $ui->url(['tab' => 'mappings', 'connection' => $connection->id()]),
            ReadinessItem::FIX_REFRESH => $manage ? '#organization-' . $connection->id() : null,
            default => null,
        };

        return $href === null ? '' : ' <a href="' . self::e($href) . '">' . self::t('readiness_fix_' . $fix) . '</a>';
    }

    /** When the exported invoices were last checked in Zoho, what keeps the check from running, and the invoices deleted there. */
    private function invoices(Connection $connection, bool $exporting, Ui $ui): string
    {
        $deleted = $this->poller->deleted($connection, self::DELETED_SHOWN + 1);
        $wanted = $this->poller->wanted($connection);

        if (!$exporting && $deleted === []) {
            return '';
        }

        $checked = $this->poller->checkpoint($connection)?->lastSuccessAt;
        $job = $wanted ? StatusJob::last($this->jobs, $connection->id()) : null;
        $alert = static fn (string $class, string $html) => '<p class="af-alert ' . $class . '" role="status">' . $html . '</p>';
        $html = '<h3>' . self::t('poll_title') . '</h3><p class="af-muted">' . ($checked === null ? self::t('poll_never') : self::t('poll_last', ['time' => $ui->time($checked->toIso8601String())]))
            . ($wanted || $checked === null ? '' : ' ' . self::t('poll_off')) . '</p>'
            . match ($job?->state) {
                JobStatus::RETRY => $alert('af-warn', self::t('poll_retry', ['error' => (string) $job->lastError])),
                JobStatus::DEAD => $alert('af-error', self::t('poll_failed', ['error' => $job->remedy !== null ? self::stopped($job->remedy) : (string) $job->lastError])),
                default => '',
            };

        if ($deleted === []) {
            return $html;
        }

        $names = array_map(static fn (object $row) => trim($row->zoho_number . ' (' . Lang::get('poll_order', ['order' => $row->local_id]) . ')'), array_slice($deleted, 0, self::DELETED_SHOWN));

        return $html . $alert('af-warn', self::t('poll_deleted', ['list' => implode(', ', $names) . (count($deleted) > self::DELETED_SHOWN ? ', …' : '')]));
    }

    private function organization(Connection $connection, bool $manage, Ui $ui): string
    {
        $config = $connection->config();
        $organization = is_array($config['organization'] ?? null) ? $config['organization'] : [];
        $snapshot = is_array($config['org_snapshot'] ?? null) ? $config['org_snapshot'] : [];
        $html = '<h3 id="organization-' . self::e($connection->id()) . '">' . self::t('organization_title') . '</h3>';

        if ((string) ($config['organization_id'] ?? '') === '') {
            return $html . '<p class="af-muted">' . self::t('readiness_organization_none') . '</p>';
        }

        $fetched = is_string($snapshot['fetched_at'] ?? null) ? $ui->time($snapshot['fetched_at']) : '';
        $rows = array_filter([
            'organization_name' => self::text($organization['name'] ?? null),
            'organization_id' => self::text($config['organization_id']),
            'organization_country' => self::text($organization['country_code'] ?? null) ?: self::text($organization['country'] ?? null),
            'organization_edition' => self::text($organization['edition'] ?? null),
            'organization_currency' => self::text($organization['currency_code'] ?? null),
            'organization_time_zone' => self::text($organization['time_zone'] ?? null),
            'organization_fetched' => $fetched !== '' ? $fetched : Lang::get('readiness_snapshot_none'),
            'organization_unavailable' => implode(', ', array_keys(is_array($snapshot['unavailable'] ?? null) ? $snapshot['unavailable'] : [])),
        ], static fn (string $value) => $value !== '');
        $url = ZohoLinks::organization($connection);

        return $html . self::facts(array_map(static fn (string $label, string $value) => [self::t($label), self::e($value)], array_keys($rows), $rows))
            . ($url === null ? '' : '<p><a href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">' . self::t('link_organization') . '</a></p>')
            . $this->refresh($connection, $manage, $ui);
    }

    private function refresh(Connection $connection, bool $manage, Ui $ui): string
    {
        try {
            $job = MetadataJob::last($this->jobs, $connection->id());
        } catch (\Throwable) {
            $job = null; // the state of a refresh never hides the rest
        }

        $alert = static fn (string $class, string $key, string $error = '') => '<p class="af-alert ' . $class . '" role="status">' . self::t($key, ['error' => $error]) . '</p>';
        $html = match (true) {
            $job === null => '',
            $job->state === JobStatus::RETRY => $alert('af-warn', 'organization_refresh_retry', (string) $job->lastError),
            !$job->isFinished() => $alert('af-ok', 'organization_refresh_queued'),
            $job->state === JobStatus::DEAD => $alert('af-error', 'organization_refresh_failed', $job->remedy !== null ? self::stopped($job->remedy) : (string) $job->lastError),
            default => '',
        };

        if (!$manage || !TabActionsController::refreshable($connection)) {
            return $html;
        }

        return $html . self::post('connections/' . $connection->id() . '/metadata/enqueue', '', 'organization_refresh', $ui)
            . '<p class="af-muted">' . self::t('organization_refresh_help') . '</p>';
    }
}
