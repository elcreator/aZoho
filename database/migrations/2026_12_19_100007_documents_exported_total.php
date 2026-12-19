<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_documents.exported_total`: the total aZoho last exported, once the status check stored another one from Zoho in `total`. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('azoho_documents', 'exported_total')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->decimal('exported_total', 18, 4)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_documents', 'exported_total')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dropColumn('exported_total'));
        }
    }
};
