<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use InvalidArgumentException;
use RuntimeException;

final readonly class ProgressHeartbeat
{
    public function __construct(private string $directory) {}

    public function mark(string $role): void
    {
        $file = $this->file($role);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create progress heartbeat directory.');
        }
        if (!touch($file)) {
            throw new RuntimeException('Cannot write progress heartbeat.');
        }
    }

    public function isFresh(string $role, int $maxAgeSeconds = 120): bool
    {
        $file = $this->file($role);
        clearstatcache(true, $file);
        $updated = @filemtime($file);
        $now = time();

        return $updated !== false && $updated <= $now && ($now - $updated) <= $maxAgeSeconds;
    }

    private function file(string $role): string
    {
        if (preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $role) !== 1) {
            throw new InvalidArgumentException('Invalid heartbeat role.');
        }

        return $this->directory.'/'.$role;
    }
}
