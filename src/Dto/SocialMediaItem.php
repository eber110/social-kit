<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

/**
 * Elemento multimedia adjunto a una publicación o payload de publicación.
 */
final class SocialMediaItem
{
  public function __construct(
    public readonly string $type,
    public readonly string $url,
    public readonly ?string $thumbnailUrl = null,
    public readonly ?string $altText = null,
    public readonly ?int $width = null,
    public readonly ?int $height = null,
    public readonly ?int $durationSeconds = null,
  ) {
  }

  public static function image(string $url, ?string $altText = null, ?int $width = null, ?int $height = null): self
  {
    return new self(
      type: "image",
      url: $url,
      thumbnailUrl: $url,
      altText: $altText,
      width: $width,
      height: $height,
    );
  }

  public static function video(string $url, ?string $thumbnailUrl = null, ?string $altText = null, ?int $durationSeconds = null): self
  {
    return new self(
      type: "video",
      url: $url,
      thumbnailUrl: $thumbnailUrl,
      altText: $altText,
      durationSeconds: $durationSeconds,
    );
  }

  public static function link(string $url, ?string $thumbnailUrl = null, ?string $altText = null): self
  {
    return new self(
      type: "link",
      url: $url,
      thumbnailUrl: $thumbnailUrl,
      altText: $altText,
    );
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "type" => $this->type,
      "url" => $this->url,
      "thumbnailUrl" => $this->thumbnailUrl,
      "altText" => $this->altText,
      "width" => $this->width,
      "height" => $this->height,
      "durationSeconds" => $this->durationSeconds,
    ];
  }

  /**
   * @param array<string, mixed> $data
   */
  public static function fromArray(array $data): self
  {
    return new self(
      type: (string) ($data["type"] ?? "image"),
      url: (string) ($data["url"] ?? ""),
      thumbnailUrl: isset($data["thumbnailUrl"]) ? (string) $data["thumbnailUrl"] : null,
      altText: isset($data["altText"]) ? (string) $data["altText"] : null,
      width: isset($data["width"]) ? (int) $data["width"] : null,
      height: isset($data["height"]) ? (int) $data["height"] : null,
      durationSeconds: isset($data["durationSeconds"]) ? (int) $data["durationSeconds"] : null,
    );
  }
}
