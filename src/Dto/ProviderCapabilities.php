<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

/**
 * Matriz declarativa de capacidades reales soportadas por un proveedor social.
 */
final class ProviderCapabilities
{
  public function __construct(
    public readonly bool $canReadProfile = false,
    public readonly bool $canReadFeed = false,
    public readonly bool $canReadFollowers = false,
    public readonly bool $canReadPublicWithoutAuth = false,
    public readonly bool $canOEmbed = false,
    public readonly bool $canPublishText = false,
    public readonly bool $canPublishImage = false,
    public readonly bool $canPublishVideo = false,
    public readonly bool $canPublishCarousel = false,
    public readonly ?int $maxChars = null,
    public readonly ?int $maxMedia = null,
    public readonly bool $requiresAsyncPoll = false,
    public readonly bool $hasPerCallCost = false,
    public readonly bool $supportsNativeSchedule = false,
    public readonly string $notes = "",
  ) {
  }

  /**
   * Consulta una capacidad booleana por nombre de propiedad.
   */
  public function supports(string $capability): bool
  {
    return match ($capability) {
      "read_profile", "canReadProfile" => $this->canReadProfile,
      "read_feed", "canReadFeed" => $this->canReadFeed,
      "read_followers", "canReadFollowers" => $this->canReadFollowers,
      "read_public", "canReadPublicWithoutAuth" => $this->canReadPublicWithoutAuth,
      "oembed", "canOEmbed" => $this->canOEmbed,
      "publish_text", "canPublishText" => $this->canPublishText,
      "publish_image", "canPublishImage" => $this->canPublishImage,
      "publish_video", "canPublishVideo" => $this->canPublishVideo,
      "publish_carousel", "canPublishCarousel" => $this->canPublishCarousel,
      "native_schedule", "supportsNativeSchedule" => $this->supportsNativeSchedule,
      default => false,
    };
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "canReadProfile" => $this->canReadProfile,
      "canReadFeed" => $this->canReadFeed,
      "canReadFollowers" => $this->canReadFollowers,
      "canReadPublicWithoutAuth" => $this->canReadPublicWithoutAuth,
      "canOEmbed" => $this->canOEmbed,
      "canPublishText" => $this->canPublishText,
      "canPublishImage" => $this->canPublishImage,
      "canPublishVideo" => $this->canPublishVideo,
      "canPublishCarousel" => $this->canPublishCarousel,
      "maxChars" => $this->maxChars,
      "maxMedia" => $this->maxMedia,
      "requiresAsyncPoll" => $this->requiresAsyncPoll,
      "hasPerCallCost" => $this->hasPerCallCost,
      "supportsNativeSchedule" => $this->supportsNativeSchedule,
      "notes" => $this->notes,
    ];
  }
}
