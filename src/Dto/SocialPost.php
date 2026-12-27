<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

use DateTimeImmutable;

/**
 * Publicación normalizada proveniente de cualquier red social o feed RSS/Atom.
 */
final class SocialPost
{
  /**
   * @param list<SocialMediaItem> $media
   * @param array<string, mixed> $raw
   */
  public function __construct(
    public readonly string $network,
    public readonly string $id,
    public readonly string $authorHandle,
    public readonly string $text,
    public readonly array $media = [],
    public readonly ?string $permalink = null,
    public readonly ?DateTimeImmutable $publishedAt = null,
    public readonly ?string $authorName = null,
    public readonly ?int $likesCount = null,
    public readonly ?int $commentsCount = null,
    public readonly ?int $sharesCount = null,
    public readonly ?int $viewsCount = null,
    public readonly array $raw = [],
  ) {
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "network" => $this->network,
      "id" => $this->id,
      "authorHandle" => $this->authorHandle,
      "authorName" => $this->authorName,
      "text" => $this->text,
      "media" => array_map(static fn (SocialMediaItem $item): array => $item->toArray(), $this->media),
      "permalink" => $this->permalink,
      "publishedAt" => $this->publishedAt?->format(DateTimeImmutable::ATOM),
      "likesCount" => $this->likesCount,
      "commentsCount" => $this->commentsCount,
      "sharesCount" => $this->sharesCount,
      "viewsCount" => $this->viewsCount,
      "raw" => $this->raw,
    ];
  }

  /**
   * @param array<string, mixed> $data
   */
  public static function fromArray(array $data): self
  {
    $media = [];
    if (isset($data["media"]) && is_array($data["media"])) {
      foreach ($data["media"] as $item) {
        if ($item instanceof SocialMediaItem) {
          $media[] = $item;
        } elseif (is_array($item)) {
          $media[] = SocialMediaItem::fromArray($item);
        }
      }
    }

    $publishedAt = null;
    if (isset($data["publishedAt"]) && is_string($data["publishedAt"]) && $data["publishedAt"] !== "") {
      $publishedAt = new DateTimeImmutable($data["publishedAt"]);
    }

    return new self(
      network: (string) ($data["network"] ?? ""),
      id: (string) ($data["id"] ?? ""),
      authorHandle: (string) ($data["authorHandle"] ?? ""),
      text: (string) ($data["text"] ?? ""),
      media: $media,
      permalink: isset($data["permalink"]) ? (string) $data["permalink"] : null,
      publishedAt: $publishedAt,
      authorName: isset($data["authorName"]) ? (string) $data["authorName"] : null,
      likesCount: isset($data["likesCount"]) ? (int) $data["likesCount"] : null,
      commentsCount: isset($data["commentsCount"]) ? (int) $data["commentsCount"] : null,
      sharesCount: isset($data["sharesCount"]) ? (int) $data["sharesCount"] : null,
      viewsCount: isset($data["viewsCount"]) ? (int) $data["viewsCount"] : null,
      raw: isset($data["raw"]) && is_array($data["raw"]) ? $data["raw"] : [],
    );
  }
}
