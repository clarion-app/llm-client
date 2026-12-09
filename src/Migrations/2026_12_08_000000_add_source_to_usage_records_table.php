<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usage records written for a named source rather than a conversation:
 * conversation_id becomes nullable (every row and its existing index are
 * kept), and source, server_id and server_name are added as nullable
 * columns. The server is stored by id and name as they were at write time,
 * with no foreign key, so a renamed or removed server never rewrites or
 * orphans a record. No index is added. Every change is guarded, so the
 * migration is safe to run twice.
 *
 * down() drops the three columns and does not make conversation_id NOT NULL
 * again: that would fail once a source record exists, and deleting those
 * records would destroy spend history. So after down() on a node that
 * already has source records, those rows keep conversation_id NULL and lose
 * source: they have neither a conversation nor a source. They still count
 * in the summary totals already incremented, and running up() again does
 * not restore their source.
 *
 * Never run outside the real-db harness's run-created ephemeral database
 * (constitution §V).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('usage_records')) {
            return;
        }

        if ($this->conversationIdIsNotNull()) {
            Schema::table('usage_records', function (Blueprint $table) {
                $table->uuid('conversation_id')->nullable()->change();
            });
        }

        Schema::table('usage_records', function (Blueprint $table) {
            if (!Schema::hasColumn('usage_records', 'source')) {
                $table->string('source', 64)->nullable();
            }
            if (!Schema::hasColumn('usage_records', 'server_id')) {
                $table->uuid('server_id')->nullable();
            }
            if (!Schema::hasColumn('usage_records', 'server_name')) {
                $table->string('server_name', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('usage_records')) {
            return;
        }

        foreach (['source', 'server_id', 'server_name'] as $column) {
            if (Schema::hasColumn('usage_records', $column)) {
                Schema::table('usage_records', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function conversationIdIsNotNull(): bool
    {
        foreach (Schema::getColumns('usage_records') as $column) {
            if ($column['name'] === 'conversation_id') {
                return !$column['nullable'];
            }
        }

        return false;
    }
};
