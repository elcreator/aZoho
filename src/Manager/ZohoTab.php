<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\aZohoServiceProvider;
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
 * organization it uses. Shows only what is stored; nothing here calls Zoho. aFina prints the
 * HTML as it is, so every value goes through `e()`.
 */
final class ZohoTab
{
    public const KEY = 'zoho';
    public const LABEL = 'aZoho::global.tab_zoho';
    public const FILTERS = ['connection'];

    private const DELETED_SHOWN = 10;

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ReadinessChecker $readiness,
        private readonly ManagerAccess $access,
        private readonly TaskQueue $jobs,
        private readonly StatusPoller $poller,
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
        $all = $this->connections->all();
        $wanted = (string) ($filters['connection'] ?? '');
        $shown = $wanted === '' ? $all : array_values(array_filter($all, static fn (Connection $c) => $c->id() === $wanted));
        $manage = $this->access->allows($this->access->currentUserId(), Permissions::MANAGE);
        $html = $this->filter($all, $wanted, $ui);

        if ($shown === []) {
            return $html . '<p class="af-muted">' . self::t('module_no_connections') . ' <a href="' . self::e($ui->url(['tab' => 'connections'])) . '">'
                . self::t('module_open_afina') . '</a></p>';
        }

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

    /** @param list<Connection> $all */
    private function filter(array $all, string $wanted, Ui $ui): string
    {
        if (count($all) < 2) {
            return '';
        }

        $link = static fn (?string $id, string $html) => '<a href="' . self::e($ui->url(['connection' => $id])) . '"'
            . ($wanted === (string) $id ? ' aria-current="true"' : '') . '>' . $html . '</a>';

        return '<p>' . implode(' · ', [
            $link(null, self::t('tab_all_connections')),
            ...array_map(static fn (Connection $c) => $link($c->id(), self::e(self::name($c))), $all),
        ]) . '</p>';
    }

    private function connection(Connection $connection, bool $manage, Ui $ui): string
    {
        $exporting = ($connection->config()['export_enabled'] ?? false) === true;

        return '<section class="af-panel" id="connection-' . self::e($connection->id()) . '"><h2>' . self::e(self::name($connection)) . '</h2><p>'
            . self::badge(self::e($connection->environment())) . ' '
            . self::badge(self::e($connection->status()), $connection->status() === 'active' ? 'is-ok' : 'is-warn') . ' '
            . self::badge(self::t('module_col_export') . ': ' . self::t($exporting ? 'module_export_on' : 'module_export_off'), $exporting ? 'is-ok' : '') . '</p>'
            . $this->readiness($connection, $this->readiness->check($connection), $exporting, $ui)
            . $this->invoices($connection, $exporting, $ui)
            . $this->organization($connection, $manage, $ui) . '</section>';
    }

    private function readiness(Connection $connection, Readiness $readiness, bool $exporting, Ui $ui): string
    {
        $missing = array_map(static fn (ReadinessItem $item) => $item->key, $readiness->missing());
        // Nothing refreshes the snapshot by itself and no export waits for a fresh one: no alarm on a running export.
        $fine = $missing === [] || ($exporting && $missing === ['snapshot']);
        $summary = match (true) {
            $missing === [] => $exporting ? 'readiness_ready_on' : 'readiness_ready_off',
            $fine => 'readiness_stale_on',
            default => $exporting ? 'readiness_not_ready_on' : 'readiness_not_ready_off',
        };
        $rows = '';

        foreach ($readiness->items as $item) {
            $class = match ($item->state) {
                ReadinessItem::OK => 'is-ok',
                ReadinessItem::MISSING => 'is-bad',
                default => '',
            };
            $rows .= '<tr><th scope="row">' . self::t('readiness_' . $item->key) . '</th><td>' . self::badge(self::t('readiness_state_' . $item->state), $class)
                . '</td><td>' . self::e($item->detail) . $this->fix($connection, $item, $ui) . '</td></tr>';
        }

        return '<h3>' . self::t('readiness_title') . '</h3><div class="af-alert ' . ($fine ? 'af-ok' : 'af-warn') . '">' . self::t($summary) . '</div>'
            . '<div class="af-wrap"><table class="af-table"><tbody>' . $rows . '</tbody></table></div>';
    }

    private function fix(Connection $connection, ReadinessItem $item, Ui $ui): string
    {
        $href = match ($item->fix) {
            ReadinessItem::FIX_CONNECTION => $ui->url(['tab' => 'connections', 'edit' => $connection->id()]),
            ReadinessItem::FIX_MAPPINGS => $ui->url(['tab' => 'mappings', 'connection' => $connection->id()]),
            ReadinessItem::FIX_REFRESH => '#organization-' . $connection->id(),
            default => null,
        };

        return $href === null ? '' : ' <a href="' . self::e($href) . '">' . self::t('readiness_fix_' . $item->fix) . '</a>';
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
                JobStatus::DEAD => $alert('af-error', self::t('poll_failed', ['error' => $job->remedy !== null ? Lang::get($job->remedy) : (string) $job->lastError])),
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
        $html .= '<div class="af-wrap"><table class="af-table"><tbody>';

        foreach ($rows as $label => $value) {
            $html .= '<tr><th scope="row">' . self::t($label) . '</th><td>' . self::e($value) . '</td></tr>';
        }

        $url = ZohoLinks::organization($connection);

        return $html . '</tbody></table></div>'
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
            $job->state === JobStatus::DEAD => $alert('af-error', 'organization_refresh_failed', $job->remedy !== null ? Lang::get($job->remedy) : (string) $job->lastError),
            default => '',
        };

        if (!$manage || !TabActionsController::refreshable($connection)) {
            return $html;
        }

        // aZoho's module is mounted next to aFina's, whose address the page was opened with.
        $action = substr($ui->moduleUrl, 0, (int) strrpos($ui->moduleUrl, '/') + 1) . md5(aZohoServiceProvider::NAME) . '/connections/' . $connection->id() . '/metadata/enqueue';

        return $html . '<form class="af-form" method="post" action="' . self::e($action) . '"><input type="hidden" name="_token" value="' . self::e($ui->csrf) . '">'
            . '<button type="submit" class="af-btn">' . self::t('organization_refresh') . '</button> <span class="af-muted">' . self::t('organization_refresh_help') . '</span></form>';
    }

    private static function name(Connection $connection): string
    {
        $label = self::text($connection->config()['label'] ?? null);

        return $label === '' || $label === $connection->accountKey() ? $connection->accountKey() : $label . ' (' . $connection->accountKey() . ')';
    }

    /** @param string $html escaped */
    private static function badge(string $html, string $class = ''): string
    {
        return '<span class="af-badge' . ($class === '' ? '' : ' ' . $class) . '">' . $html . '</span>';
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string, scalar> $replace */
    private static function t(string $key, array $replace = []): string
    {
        return self::e(Lang::get($key, $replace));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
