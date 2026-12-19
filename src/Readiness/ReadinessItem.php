<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Readiness;

/** One point of the readiness check: whether it is met, and what the owner does about it. */
final readonly class ReadinessItem
{
    public const OK = 'ok';
    /** Keeps the export from being switched on. */
    public const MISSING = 'missing';
    /** Shown to the owner only: nothing records it yet, so it never blocks. */
    public const UNCONFIRMED = 'unconfirmed';

    /** Where the owner fixes it: aFina's connection form, its Mappings tab or the refresh button. */
    public const FIX_CONNECTION = 'connection';
    public const FIX_MAPPINGS = 'mappings';
    public const FIX_REFRESH = 'refresh';

    /**
     * @param string $key the point; `readiness_{key}` is its label
     * @param string $detail translated text, plain (not HTML)
     */
    public function __construct(public string $key, public string $state, public string $detail, public ?string $fix = null)
    {
    }
}
