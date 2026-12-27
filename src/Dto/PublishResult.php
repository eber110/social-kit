<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

/**
 * Resultado normalizado de una publicación o creación de contenedor asíncrono.
 */
final class PublishResult
{
  public const STATUS_PUBLISHED = "published";
  public const STATUS_PENDING_PROCESSING = "pending_processing";
  public const STATUS_DRAFT_INBOX = "draft_inbox";
  public const STATUS_SCHEDULED = "scheduled";
  public const STATUS_FAILED = "failed";

  /**
   * @param array<string, mixed> $raw
   */
  public function __construct(
    public readonly string $network,
    public readonly string $status,
    public readonly ?string $externalPostId = null,
    public readonly ?string $permalink = null,
    public readonly ?string $containerId = null,
    public readonly ?float $costEstimateUsd = null,
    public readonly ?string $error = null,
    public readonly array $raw = [],
  ) {
  }

  public function isSuccess(): bool
  {
    return $this->status !== self::STATUS_FAILED;
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "network" => $this->network,
      "status" => $this->status,
      "externalPostId" => $this->externalPostId,
      "permalink" => $this->permalink,
      "containerId" => $this->containerId,
      "costEstimateUsd" => $this->costEstimateUsd,
      "error" => $this->error,
      "raw" => $this->raw,
    ];
  }
}
