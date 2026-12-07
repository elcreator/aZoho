<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One Zoho connection per (data centre, organization): the primary key makes two concurrent
 * organization choices on different connections unable to both succeed. Re-runnable.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_organization_claims')) {
            return;
        }

        Schema::create('azoho_organization_claims', function (Blueprint $table) {
            $table->string('data_centre', 8);
            $table->string('organization_id', 32);
            // Kernel connection uuid.
            $table->string('connection_id', 36);
            $table->dateTime('claimed_at');

            $table->primary(['data_centre', 'organization_id']);
            $table->index('connection_id', 'azoho_organization_claims_connection');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('azoho_organization_claims');
    }
};
