<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Reloj PSR-20 determinista para pruebas unitarias de expiración de caché y tokens.
 */
final class FrozenClock implements ClockInterface
{
  private DateTimeImmutable $current;

  public function __construct(DateTimeImmutable|string $initial = "2026-12-27T12:00:00+00:00")
  {
    $this->current = $initial instanceof DateTimeImmutable ? $initial : new DateTimeImmutable($initial);
  }

  public function now(): DateTimeImmutable
  {
    return $this->current;
  }

  public function advance(int $seconds): void
  {
    $this->current = $this->current->modify("+{$seconds} seconds");
  }
}
