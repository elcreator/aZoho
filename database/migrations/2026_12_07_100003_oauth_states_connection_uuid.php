<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kernel connection ids are UUIDs, not integers: `azoho_oauth_states.connection_id` becomes a
 * 36-character string. The table holds only states that live ten minutes, so it is rebuilt
 * instead of altered; a flow started during the upgrade has to be started again.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->rebuild(static fn (Blueprint $table) => $table->string('connection_id', 36));
    }

    public function down(): void
    {
        $this->rebuild(static fn (Blueprint $table) => $table->unsignedBigInteger('connection_id'));
    }

    private function rebuild(callable $connectionId): void
    {
        Schema::dropIfExists('azoho_oauth_states');
        Schema::create('azoho_oauth_states', function (Blueprint $table) use ($connectionId) {
            $table->bigIncrements('id');
            // sha256 hex of the state; the raw state is never stored.
            $table->char('state_hash', 64);
            $connectionId($table);
            // Manager user who started the flow.
            $table->unsignedInteger('user_id');
            $table->string('data_centre', 8);
            $table->string('redirect_uri', 500);
            // PKCE verifier, encrypted with the kernel Crypt.
            $table->text('code_verifier_enc')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('created_at');

            $table->unique('state_hash', 'azoho_oauth_states_hash');
            $table->index('expires_at', 'azoho_oauth_states_expiry');
        });
    }
};
