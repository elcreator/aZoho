<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Manager\ZohoTab;

/**
 * URLs aZoho hands out: the OAuth redirect URI registered in the Zoho API console, and the
 * fixed manager page the callback returns to. Both come from the site's constants, never from
 * request input, so the callback cannot be turned into an open redirect.
 */
final class SiteUrls
{
    public const CALLBACK_PATH = 'azoho/oauth/callback';

    /** @param ?bool $afinaManager whether aFina's manager module is mounted; null reads aFina's config */
    public function __construct(
        private readonly ?string $siteUrl = null,
        private readonly ?string $managerUrl = null,
        private readonly ?bool $afinaManager = null,
    ) {
    }

    /** `{site_url}azoho/oauth/callback` (§7.1). */
    public function callback(): string
    {
        return rtrim($this->siteUrl ?? self::constant(['EVO_SITE_URL', 'MODX_SITE_URL'], '/'), '/') . '/' . self::CALLBACK_PATH;
    }

    /** The aZoho manager module, `modules/{md5(name)}` as `registerRoutingModule()` mounts it. */
    public function module(): string
    {
        return rtrim($this->managerUrl ?? self::constant(['EVO_MANAGER_URL', 'MODX_MANAGER_URL'], '/manager/'), '/')
            . '/modules/' . md5(aZohoServiceProvider::NAME);
    }

    /** aFina's manager module, whose connections screen is where a Zoho connection is made and its organization chosen. */
    public function afinaModule(): string
    {
        return rtrim($this->managerUrl ?? self::constant(['EVO_MANAGER_URL', 'MODX_MANAGER_URL'], '/manager/'), '/')
            . '/modules/' . md5('aFina') . '?tab=connections';
    }

    /** aZoho's tab in aFina's manager module ({@see \Elcreator\aZoho\Manager\ZohoTab}), at a connection when one is given. */
    public function zohoTab(?string $connectionId = null): string
    {
        return substr($this->afinaModule(), 0, -strlen('connections')) . 'zoho'
            . ($connectionId !== null && preg_match('~^[0-9a-f-]{36}$~D', $connectionId) === 1 ? '#connection-' . $connectionId : '');
    }

    /** The order in the Orders part of aZoho's tab. */
    public function zohoOrder(string $orderId): string
    {
        return $this->zohoTab() . '&' . http_build_query(['view' => ZohoTab::ORDERS, 'q' => $orderId]);
    }

    /** A refund left to the accountant in the Refunds part of aZoho's tab, or that part. */
    public function zohoRefund(?string $taskId): string
    {
        return $this->zohoTab() . '&' . http_build_query(['view' => ZohoTab::REFUNDS] + ($taskId === null ? [] : ['task' => $taskId]));
    }

    /** Where the callback sends the browser: the module page with the outcome, never input. */
    public function afterCallback(?string $connectionId, ?string $errorCode): string
    {
        $query = $errorCode === null ? ['oauth' => 'ok'] : ['oauth' => 'error', 'code' => $errorCode];
        $fragment = $connectionId !== null && preg_match('~^[0-9a-f-]{36}$~', $connectionId) === 1 ? '#connection/' . $connectionId : '';

        return $this->module() . '?' . http_build_query($query) . $fragment;
    }

    /** Whether aFina's manager module exists: aFina mounts it unless `cms.settings.aFina.manager.enabled` is false. */
    public function afinaManagerEnabled(): bool
    {
        if ($this->afinaManager !== null) {
            return $this->afinaManager;
        }

        try {
            $container = \Illuminate\Container\Container::getInstance();

            return !$container->bound('config') || (bool) $container['config']->get('cms.settings.aFina.manager.enabled', true);
        } catch (\Throwable) {
            return true;
        }
    }

    /** @param list<string> $names */
    private static function constant(array $names, string $default): string
    {
        foreach ($names as $name) {
            if (defined($name) && is_string(constant($name)) && constant($name) !== '') {
                return constant($name);
            }
        }

        return $default;
    }
}
