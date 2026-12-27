<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Support;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Implementación PSR-16 en memoria con control de TTL determinista mediante ClockInterface.
 */
final class ArraySimpleCache implements CacheInterface
{
  /** @var array<string, array{value: mixed, expiresAt: ?int}> */
  private array $items = [];

  public function __construct(
    private readonly ClockInterface $clock,
  ) {
  }

  public function get(string $key, mixed $default = null): mixed
  {
    if (!$this->has($key)) {
      return $default;
    }

    return $this->items[$key]["value"];
  }

  public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
  {
    $expiresAt = null;
    if ($ttl instanceof DateInterval) {
      $expiresAt = $this->clock->now()->add($ttl)->getTimestamp();
    } elseif (is_int($ttl)) {
      if ($ttl <= 0) {
        unset($this->items[$key]);
        return true;
      }
      $expiresAt = $this->clock->now()->getTimestamp() + $ttl;
    }

    $this->items[$key] = [
      "value" => $value,
      "expiresAt" => $expiresAt,
    ];

    return true;
  }

  public function delete(string $key): bool
  {
    unset($this->items[$key]);

    return true;
  }

  public function clear(): bool
  {
    $this->items = [];

    return true;
  }

  public function getMultiple(iterable $keys, mixed $default = null): iterable
  {
    $result = [];
    foreach ($keys as $key) {
      $result[$key] = $this->get((string) $key, $default);
    }

    return $result;
  }

  public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
  {
    foreach ($values as $key => $value) {
      $this->set((string) $key, $value, $ttl);
    }

    return true;
  }

  public function deleteMultiple(iterable $keys): bool
  {
    foreach ($keys as $key) {
      $this->delete((string) $key);
    }

    return true;
  }

  public function has(string $key): bool
  {
    if (!isset($this->items[$key])) {
      return false;
    }

    $expiresAt = $this->items[$key]["expiresAt"];
    if ($expiresAt !== null && $expiresAt <= $this->clock->now()->getTimestamp()) {
      unset($this->items[$key]);
      return false;
    }

    return true;
  }
}
