<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

use DateTimeImmutable;

/**
 * Información de cuotas y límites de frecuencia extraída de headers HTTP.
 */
final class RateLimitInfo
{
  public function __construct(
    public readonly ?int $remaining = null,
    public readonly ?int $limit = null,
    public readonly ?DateTimeImmutable $resetAt = null,
    public readonly ?string $sourceHeader = null,
  ) {
  }

  /**
   * Extrae cabeceras estándar de rate-limit (X-RateLimit-*, RateLimit-*, Retry-After).
   *
   * @param array<string, list<string>|string> $headers
   */
  public static function fromHeaders(array $headers): ?self
  {
    $normalized = [];
    foreach ($headers as $name => $value) {
      $key = strtolower((string) $name);
      $normalized[$key] = is_array($value) ? (string) ($value[0] ?? "") : (string) $value;
    }

    $limit = self::firstInt($normalized, ["x-ratelimit-limit", "ratelimit-limit"]);
    $remaining = self::firstInt($normalized, ["x-ratelimit-remaining", "ratelimit-remaining"]);
    $resetRaw = $normalized["x-ratelimit-reset"] ?? $normalized["ratelimit-reset"] ?? null;
    $retryAfter = $normalized["retry-after"] ?? null;

    $resetAt = null;
    $sourceHeader = null;

    if ($resetRaw !== null && $resetRaw !== "") {
      $sourceHeader = isset($normalized["x-ratelimit-reset"]) ? "x-ratelimit-reset" : "ratelimit-reset";
      if (ctype_digit($resetRaw)) {
        $intVal = (int) $resetRaw;
        $resetAt = $intVal > 1_000_000_000
          ? (new DateTimeImmutable())->setTimestamp($intVal)
          : (new DateTimeImmutable())->modify("+{$intVal} seconds");
      } else {
        try {
          $resetAt = new DateTimeImmutable($resetRaw);
        } catch (\Throwable) {
          $resetAt = null;
        }
      }
    } elseif ($retryAfter !== null && $retryAfter !== "") {
      $sourceHeader = "retry-after";
      if (ctype_digit($retryAfter)) {
        $resetAt = (new DateTimeImmutable())->modify("+" . ((int) $retryAfter) . " seconds");
      } else {
        try {
          $resetAt = new DateTimeImmutable($retryAfter);
        } catch (\Throwable) {
          $resetAt = null;
        }
      }
    }

    if ($limit === null && $remaining === null && $resetAt === null) {
      return null;
    }

    return new self(
      remaining: $remaining,
      limit: $limit,
      resetAt: $resetAt,
      sourceHeader: $sourceHeader ?? (isset($normalized["x-ratelimit-limit"]) ? "x-ratelimit-limit" : "ratelimit-limit"),
    );
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "remaining" => $this->remaining,
      "limit" => $this->limit,
      "resetAt" => $this->resetAt?->format(DateTimeImmutable::ATOM),
      "sourceHeader" => $this->sourceHeader,
    ];
  }

  /**
   * @param array<string, string> $normalized
   * @param list<string> $keys
   */
  private static function firstInt(array $normalized, array $keys): ?int
  {
    foreach ($keys as $key) {
      if (isset($normalized[$key]) && is_numeric($normalized[$key])) {
        return (int) $normalized[$key];
      }
    }

    return null;
  }
}
