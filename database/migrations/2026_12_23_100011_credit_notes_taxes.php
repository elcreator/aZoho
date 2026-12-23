<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_credit_notes.taxes`: the tax by rate the status check compared; null until it is read, so one read before is read again. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_credit_notes') && !Schema::hasColumn('azoho_credit_notes', 'taxes')) {
            Schema::table('azoho_credit_notes', static function (Blueprint $table) {
                $table->text('taxes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_credit_notes', 'taxes')) {
            Schema::table('azoho_credit_notes', static function (Blueprint $table) {
                $table->dropColumn('taxes');
            });
        }
    }
};
