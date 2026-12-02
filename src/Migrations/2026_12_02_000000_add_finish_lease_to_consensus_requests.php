<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The consensus finish lease: who is finishing a multi-opinion request,
 * until when, and how many times it has been taken over. Purely additive:
 * every change is guarded and no existing column, ENUM or index is altered.
 * Never run outside the real-db harness's run-created ephemeral database
 * (constitution §V).
 */
return new class extends Migration
{
    private const INDEX = 'consensus_requests_finish_lease_index';

    public function up(): void
    {
        if (!Schema::hasTable('consensus_requests')) {
            return;
        }

        Schema::table('consensus_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('consensus_requests', 'finish_holder')) {
                $table->uuid('finish_holder')->nullable();
            }
            if (!Schema::hasColumn('consensus_requests', 'finish_lease_expires_at')) {
                $table->timestamp('finish_lease_expires_at', 6)->nullable();
            }
            if (!Schema::hasColumn('consensus_requests', 'finish_attempts')) {
                $table->unsignedTinyInteger('finish_attempts')->default(0);
            }
        });

        if (!Schema::hasIndex('consensus_requests', self::INDEX)) {
            Schema::table('consensus_requests', function (Blueprint $table) {
                $table->index(['status', 'finish_lease_expires_at'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('consensus_requests')) {
            return;
        }

        if (Schema::hasIndex('consensus_requests', self::INDEX)) {
            Schema::table('consensus_requests', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        foreach (['finish_holder', 'finish_lease_expires_at', 'finish_attempts'] as $column) {
            if (Schema::hasColumn('consensus_requests', $column)) {
                Schema::table('consensus_requests', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
