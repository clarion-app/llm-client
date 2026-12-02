<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Progress on every channel: the run's sign-of-life column and the table
 * that records a task's status message and its emission limits.
 * Purely additive: every change is guarded by Schema::hasColumn/hasTable
 * and no existing column, ENUM or index is altered. Never run outside the
 * real-db harness's run-created ephemeral database (constitution §V).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_runs') && !Schema::hasColumn('agent_runs', 'last_alive_at')) {
            Schema::table('agent_runs', function (Blueprint $table) {
                $table->timestamp('last_alive_at', 6)->nullable();
            });
        }

        if (!Schema::hasTable('agent_run_status_messages')) {
            Schema::create('agent_run_status_messages', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('run_id')->unique();
                $table->uuid('conversation_id');
                $table->string('channel', 50);
                $table->string('mode', 8);
                $table->string('message_ref', 255)->nullable();
                $table->unsignedSmallInteger('messages_sent')->default(0);
                $table->unsignedInteger('edits')->default(0);
                $table->string('last_state', 32)->nullable();
                $table->char('last_signature', 64)->nullable();
                $table->timestamp('last_emitted_at', 6)->nullable();
                $table->timestamp('last_refreshed_at', 6)->nullable();
                $table->unsignedTinyInteger('consecutive_edit_failures')->default(0);
                $table->unsignedInteger('failures')->default(0);
                $table->string('last_failure_reason', 512)->nullable();
                $table->timestamp('last_failure_at', 6)->nullable();
                $table->uuid('claim_token')->nullable();
                $table->timestamp('claimed_until', 6)->nullable();
                $table->timestamp('finalized_at', 6)->nullable();
                $table->timestamp('created_at', 6)->nullable();
                $table->timestamp('updated_at', 6)->nullable();

                $table->index(['finalized_at', 'claimed_until']);
                $table->index('conversation_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_status_messages');

        if (Schema::hasTable('agent_runs') && Schema::hasColumn('agent_runs', 'last_alive_at')) {
            Schema::table('agent_runs', function (Blueprint $table) {
                $table->dropColumn('last_alive_at');
            });
        }
    }
};
