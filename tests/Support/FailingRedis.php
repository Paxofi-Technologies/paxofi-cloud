<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use Paxofi\Core\Contracts\RedisClient;

/** A Redis client whose every call fails, as when the server is down. */
final class FailingRedis implements RedisClient
{
    public function get(string $key): ?string
    {
        throw new \RuntimeException('redis gone');
    }

    public function set(string $key, string $value): void
    {
        throw new \RuntimeException('redis gone');
    }

    public function setEx(string $key, int $seconds, string $value): void
    {
        throw new \RuntimeException('redis gone');
    }

    public function setIfAbsentEx(string $key, int $seconds, string $value): bool
    {
        throw new \RuntimeException('redis gone');
    }

    public function expire(string $key, int $seconds): void
    {
        throw new \RuntimeException('redis gone');
    }

    public function delete(string $key): void
    {
        throw new \RuntimeException('redis gone');
    }

    public function exists(string $key): bool
    {
        throw new \RuntimeException('redis gone');
    }

    public function pushLeft(string $key, string $value): void
    {
        throw new \RuntimeException('redis gone');
    }

    public function popRight(string $key): ?string
    {
        throw new \RuntimeException('redis gone');
    }

    public function moveRightToLeft(string $source, string $destination): ?string
    {
        throw new \RuntimeException('redis gone');
    }

    public function remove(string $key, string $value): int
    {
        throw new \RuntimeException('redis gone');
    }

    public function evaluate(string $script, array $keys = [], array $arguments = []): mixed
    {
        throw new \RuntimeException('redis gone');
    }

    public function length(string $key): int
    {
        throw new \RuntimeException('redis gone');
    }
}
