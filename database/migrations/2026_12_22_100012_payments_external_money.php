<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `azoho_payments.money_id`: aFina's movement (ExternalMoneyLedger) a payment entered in Zoho was reported as. Null for one
 * recorded in Finance by aZoho itself before, which the ledger never adopts.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_payments') && !Schema::hasColumn('azoho_payments', 'money_id')) {
            Schema::table('azoho_payments', static function (Blueprint $table) {
                $table->string('money_id', 36)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_payments', 'money_id')) {
            Schema::table('azoho_payments', static function (Blueprint $table) {
                $table->dropColumn('money_id');
            });
        }
    }
};
