<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_refund_tasks.dismissed_*`: who ended the task without a credit note, why, when (seconds since 1970 UTC) and the time zone of the site then. */
return new class extends Migration {
    private const COLUMNS = ['dismissed_by', 'dismissed_by_name', 'dismissal_reason', 'dismissed_ts', 'dismissed_zone'];

    public function up(): void
    {
        // One by one, so a run that stopped halfway goes on.
        foreach (Schema::hasTable('azoho_refund_tasks') ? self::COLUMNS : [] as $column) {
            Schema::hasColumn('azoho_refund_tasks', $column) || Schema::table('azoho_refund_tasks', static function (Blueprint $table) use ($column) {
                (match ($column) {
                    'dismissed_by' => $table->unsignedInteger($column),
                    'dismissed_by_name' => $table->string($column, 100),
                    'dismissal_reason' => $table->string($column, 500),
                    'dismissed_ts' => $table->bigInteger($column),
                    'dismissed_zone' => $table->string($column, 64),
                })->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            Schema::hasColumn('azoho_refund_tasks', $column) && Schema::table('azoho_refund_tasks', static function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }
};
