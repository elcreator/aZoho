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
        if (Schema::hasTable('azoho_refund_tasks') && !Schema::hasColumn('azoho_refund_tasks', 'dismissed_ts')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->unsignedInteger('dismissed_by')->nullable();
                $table->string('dismissed_by_name', 100)->nullable();
                $table->string('dismissal_reason', 500)->nullable();
                $table->bigInteger('dismissed_ts')->nullable();
                $table->string('dismissed_zone', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_refund_tasks', 'dismissed_ts')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->dropColumn(self::COLUMNS);
            });
        }
    }
};
