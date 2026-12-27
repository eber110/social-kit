<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

use DateTimeImmutable;

/**
 * Contenido estructurado a validar, publicar o programar en una red social.
 */
final class PublishPayload
{
  /**
   * @param list<SocialMediaItem> $media
   * @param array<string, mixed> $extraOptions
   */
  public function __construct(
    public readonly string $text = "",
    public readonly array $media = [],
    public readonly ?string $linkUrl = null,
    public readonly ?string $title = null,
    public readonly ?string $boardId = null,
    public readonly string $visibility = "public",
    public readonly ?DateTimeImmutable $scheduledAt = null,
    public readonly array $extraOptions = [],
  ) {
  }

  /**
   * Longitud aproximada en caracteres UTF-8 del texto principal.
   */
  public function characterCount(): int
  {
    if (function_exists("mb_strlen")) {
      return mb_strlen($this->text, "UTF-8");
    }

    return strlen($this->text);
  }

  /**
   * Detecta si el payload incluye enlace explícito o una URL embebida en el texto.
   */
  public function hasLinks(): bool
  {
    if ($this->linkUrl !== null && trim($this->linkUrl) !== "") {
      return true;
    }

    return preg_match('/https?:\/\/\S+/i', $this->text) === 1;
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "text" => $this->text,
      "media" => array_map(static fn (SocialMediaItem $item): array => $item->toArray(), $this->media),
      "linkUrl" => $this->linkUrl,
      "title" => $this->title,
      "boardId" => $this->boardId,
      "visibility" => $this->visibility,
      "scheduledAt" => $this->scheduledAt?->format(DateTimeImmutable::ATOM),
      "extraOptions" => $this->extraOptions,
    ];
  }
}
