<?php

namespace ClarionApp\LlmClient\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;

/**
 * HasUuids with the generator Laravel 11 uses: a version-4 "COMB" UUID whose first
 * 48 bits are the creation time (Str::orderedUuid()). Laravel 12+ switched HasUuids
 * to UUIDv7; HasVersion4Uuids, the framework's way back, does not exist on 11.
 */
trait HasOrderedUuids
{
    use HasUuids;

    public function newUniqueId(): string
    {
        return (string) Str::orderedUuid();
    }
}
