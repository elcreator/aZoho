<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_refund_tasks.afina_refund_id`: aFina's refund the task is for, which settles its credit note; null when the event does not tell. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_refund_tasks') && !Schema::hasColumn('azoho_refund_tasks', 'afina_refund_id')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->string('afina_refund_id', 191)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_refund_tasks', 'afina_refund_id')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->dropColumn('afina_refund_id');
            });
        }
    }
};
