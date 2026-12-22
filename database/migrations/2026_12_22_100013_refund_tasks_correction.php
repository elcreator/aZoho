<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the task holds in aFina's correction ledger: `ledger_state` (null while not tried), the reserved `correction_id`, and the
 * ledger's reason code when it refused the reservation.
 */
return new class extends Migration {
    private const COLUMNS = ['ledger_state', 'correction_id', 'ledger_refusal'];

    public function up(): void
    {
        if (Schema::hasTable('azoho_refund_tasks') && !Schema::hasColumn('azoho_refund_tasks', 'ledger_state')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->string('ledger_state', 32)->nullable();
                $table->string('correction_id', 36)->nullable();
                $table->string('ledger_refusal', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_refund_tasks', 'ledger_state')) {
            Schema::table('azoho_refund_tasks', static function (Blueprint $table) {
                $table->dropColumn(self::COLUMNS);
            });
        }
    }
};
