<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Exceptions;

use Eber110\SocialKit\Dto\RateLimitInfo;
use Throwable;

/**
 * Error emitido cuando una API social devuelve HTTP 429 o agota la cuota permitida.
 */
final class SocialRateLimitException extends SocialException
{
  public function __construct(
    string $message,
    ?string $network = null,
    private readonly ?int $retryAfterSeconds = null,
    private readonly ?RateLimitInfo $rateLimit = null,
    ?Throwable $previous = null,
  ) {
    parent::__construct($message, $network, [], 429, $previous);
  }

  public function retryAfterSeconds(): ?int
  {
    return $this->retryAfterSeconds;
  }

  public function rateLimit(): ?RateLimitInfo
  {
    return $this->rateLimit;
  }
}
