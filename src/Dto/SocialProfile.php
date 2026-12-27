<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

/**
 * Perfil normalizado de un usuario, canal o página en una red social.
 */
final class SocialProfile
{
  /**
   * @param array<string, mixed> $raw
   */
  public function __construct(
    public readonly string $network,
    public readonly string $id,
    public readonly string $username,
    public readonly string $displayName,
    public readonly ?string $bio = null,
    public readonly ?string $avatarUrl = null,
    public readonly ?string $profileUrl = null,
    public readonly bool $verified = false,
    public readonly ?int $followersCount = null,
    public readonly ?int $followingCount = null,
    public readonly ?int $postsCount = null,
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
      "username" => $this->username,
      "displayName" => $this->displayName,
      "bio" => $this->bio,
      "avatarUrl" => $this->avatarUrl,
      "profileUrl" => $this->profileUrl,
      "verified" => $this->verified,
      "followersCount" => $this->followersCount,
      "followingCount" => $this->followingCount,
      "postsCount" => $this->postsCount,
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
      id: (string) ($data["id"] ?? ""),
      username: (string) ($data["username"] ?? ""),
      displayName: (string) ($data["displayName"] ?? ""),
      bio: isset($data["bio"]) ? (string) $data["bio"] : null,
      avatarUrl: isset($data["avatarUrl"]) ? (string) $data["avatarUrl"] : null,
      profileUrl: isset($data["profileUrl"]) ? (string) $data["profileUrl"] : null,
      verified: (bool) ($data["verified"] ?? false),
      followersCount: isset($data["followersCount"]) ? (int) $data["followersCount"] : null,
      followingCount: isset($data["followingCount"]) ? (int) $data["followingCount"] : null,
      postsCount: isset($data["postsCount"]) ? (int) $data["postsCount"] : null,
      raw: isset($data["raw"]) && is_array($data["raw"]) ? $data["raw"] : [],
    );
  }
}
