<?php

namespace Rrq\ArtaJasa\Tests;

/** The two Redis calls the client makes, in memory. */
class FakeRedis
{
    /** @var array<string, int> */
    public array $counters = [];

    /** @var array<string, int> */
    public array $ttls = [];

    public function connection($name = null): self
    {
        return $this;
    }

    public function incr(string $key): int
    {
        return $this->counters[$key] = ($this->counters[$key] ?? 0) + 1;
    }

    public function expire(string $key, int $seconds): bool
    {
        $this->ttls[$key] = $seconds;

        return true;
    }
}
