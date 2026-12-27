<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

/**
 * Resultado normalizado de una consulta oEmbed oficial.
 */
final class OEmbedResult
{
  /**
   * @param array<string, mixed> $raw
   */
  public function __construct(
    public readonly string $network,
    public readonly string $url,
    public readonly string $html,
    public readonly ?string $title = null,
    public readonly ?string $authorName = null,
    public readonly ?string $authorUrl = null,
    public readonly ?string $thumbnailUrl = null,
    public readonly ?int $width = null,
    public readonly ?int $height = null,
    public readonly ?string $providerName = null,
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
      "url" => $this->url,
      "html" => $this->html,
      "title" => $this->title,
      "authorName" => $this->authorName,
      "authorUrl" => $this->authorUrl,
      "thumbnailUrl" => $this->thumbnailUrl,
      "width" => $this->width,
      "height" => $this->height,
      "providerName" => $this->providerName,
      "raw" => $this->raw,
    ];
  }

  /**
   * @param array<string, mixed> $data
   */
  public static function fromArray(array $data): self
  {
    return new self(
      network: (string) ($data["network"] ?? ""),
      url: (string) ($data["url"] ?? ""),
      html: (string) ($data["html"] ?? ""),
      title: isset($data["title"]) ? (string) $data["title"] : null,
      authorName: isset($data["authorName"]) ? (string) $data["authorName"] : null,
      authorUrl: isset($data["authorUrl"]) ? (string) $data["authorUrl"] : null,
      thumbnailUrl: isset($data["thumbnailUrl"]) ? (string) $data["thumbnailUrl"] : null,
      width: isset($data["width"]) ? (int) $data["width"] : null,
      height: isset($data["height"]) ? (int) $data["height"] : null,
      providerName: isset($data["providerName"]) ? (string) $data["providerName"] : null,
      raw: isset($data["raw"]) && is_array($data["raw"]) ? $data["raw"] : [],
    );
  }
}
