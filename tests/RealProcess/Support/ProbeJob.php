<?php

namespace Tests\RealProcess\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** A queued job that leaves a file behind when a worker takes it: proof a worker is alive and working. */
class ProbeJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $probeId, public string $directory)
    {
    }

    public function handle(): void
    {
        file_put_contents($this->directory . '/probe-' . $this->probeId, (string) getmypid());
    }
}
