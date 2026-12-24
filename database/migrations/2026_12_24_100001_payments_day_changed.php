<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `azoho_payments.day_changed`: Zoho showed another day than the recorded one for a payment aFina's ledger has counted, so
 * the ledger is told Zoho's day from then on, also when it is the recorded one again.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_payments') && !Schema::hasColumn('azoho_payments', 'day_changed')) {
            Schema::table('azoho_payments', static function (Blueprint $table) {
                $table->boolean('day_changed')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_payments', 'day_changed')) {
            Schema::table('azoho_payments', static function (Blueprint $table) {
                $table->dropColumn('day_changed');
            });
        }
    }
};
