<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Excepción base para todos los errores de SocialKit.
 */
class SocialException extends RuntimeException
{
  /**
   * @param array<string, mixed> $context
   */
  public function __construct(
    string $message,
    private readonly ?string $network = null,
    private readonly array $context = [],
    int $code = 0,
    ?Throwable $previous = null,
  ) {
    parent::__construct($message, $code, $previous);
  }

  public function network(): ?string
  {
    return $this->network;
  }

  /**
   * @return array<string, mixed>
   */
  public function context(): array
  {
    return $this->context;
  }
}
