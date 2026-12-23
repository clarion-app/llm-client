<?php

namespace ClarionApp\LlmClient\Models;

use ClarionApp\LlmClient\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The status message a messaging-channel task shows, and the record of how
 * often it has been sent, edited or refreshed. One row per root run.
 *
 * Ephemeral operational state: it is purged with its run and is not mirrored
 * to the ledger.
 */
class AgentRunStatusMessage extends Model
{
    use HasOrderedUuids;

    public const MODE_EDIT = 'edit';
    public const MODE_APPEND = 'append';

    public const MESSAGE_REF_MAX = 255;
    public const FAILURE_REASON_MAX = 512;
    public const CHANNEL_MAX = 50;
    public const STATE_MAX = 32;

    protected $table = 'agent_run_status_messages';

    protected $guarded = [];

    protected $casts = [
        'messages_sent' => 'integer',
        'edits' => 'integer',
        'consecutive_edit_failures' => 'integer',
        'failures' => 'integer',
        'last_emitted_at' => 'datetime:Y-m-d H:i:s.u',
        'last_refreshed_at' => 'datetime:Y-m-d H:i:s.u',
        'last_failure_at' => 'datetime:Y-m-d H:i:s.u',
        'claimed_until' => 'datetime:Y-m-d H:i:s.u',
        'finalized_at' => 'datetime:Y-m-d H:i:s.u',
    ];

    /**
     * Cut a value to a column's length in characters. Every writer goes
     * through this: SQLite never enforces lengths, strict MariaDB refuses
     * the write.
     */
    public static function cut(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
