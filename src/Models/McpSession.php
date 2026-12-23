<?php

namespace ClarionApp\LlmClient\Models;

use ClarionApp\LlmClient\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class McpSession extends Model
{
    use HasOrderedUuids, SoftDeletes;

    protected $table = 'mcp_sessions';

    protected $fillable = [
        'id',
        'user_id',
        'protocol_version',
        'client_name',
        'client_version',
        'capabilities',
    ];

    protected $casts = [
        'capabilities' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(\ClarionApp\Backend\Models\User::class, 'user_id');
    }

    public function confirmationTokens()
    {
        return $this->hasMany(McpConfirmationToken::class, 'session_id');
    }
}
