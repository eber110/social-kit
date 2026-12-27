<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

use DateTimeImmutable;

/**
 * Representación de una publicación en cola dentro del planificador.
 */
final class ScheduledPost
{
  public const STATUS_PENDING = "pending";
  public const STATUS_PROCESSING = "processing";
  public const STATUS_PUBLISHED = "published";
  public const STATUS_FAILED = "failed";

  public function __construct(
    public readonly string $id,
    public readonly string $network,
    public readonly string $accountId,
    public readonly PublishPayload $payload,
    public readonly DateTimeImmutable $publishAt,
    public readonly string $status = self::STATUS_PENDING,
    public readonly int $attempts = 0,
    public readonly ?string $lastError = null,
    public readonly ?string $externalPostId = null,
    public readonly ?string $containerId = null,
  ) {
  }

  public function withUpdate(
    string $status,
    ?int $attempts = null,
    ?string $lastError = null,
    ?string $externalPostId = null,
    ?string $containerId = null,
    ?DateTimeImmutable $publishAt = null,
  ): self {
    return new self(
      id: $this->id,
      network: $this->network,
      accountId: $this->accountId,
      payload: $this->payload,
      publishAt: $publishAt ?? $this->publishAt,
      status: $status,
      attempts: $attempts ?? $this->attempts,
      lastError: $lastError,
      externalPostId: $externalPostId ?? $this->externalPostId,
      containerId: $containerId ?? $this->containerId,
    );
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "id" => $this->id,
      "network" => $this->network,
      "accountId" => $this->accountId,
      "payload" => $this->payload->toArray(),
      "publishAt" => $this->publishAt->format(DateTimeImmutable::ATOM),
      "status" => $this->status,
      "attempts" => $this->attempts,
      "lastError" => $this->lastError,
      "externalPostId" => $this->externalPostId,
      "containerId" => $this->containerId,
    ];
  }
}
