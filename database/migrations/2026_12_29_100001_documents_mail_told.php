<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_documents.mail_told`: the Zoho status of the issued invoice that aFina's ledger of e-mails was last told; null when it was not told yet. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_documents') && !Schema::hasColumn('azoho_documents', 'mail_told')) {
            Schema::table('azoho_documents', static function (Blueprint $table) {
                $table->string('mail_told', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_documents', 'mail_told')) {
            Schema::table('azoho_documents', static function (Blueprint $table) {
                $table->dropColumn('mail_told');
            });
        }
    }
};
