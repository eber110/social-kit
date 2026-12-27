<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Dto;

use DateTimeImmutable;

/**
 * Credencial de acceso normalizada para una cuenta conectada en una red social.
 */
final class SocialToken
{
  /**
   * @param list<string> $scopes
   * @param array<string, mixed> $meta
   */
  public function __construct(
    public readonly string $network,
    public readonly string $accessToken,
    public readonly ?string $refreshToken = null,
    public readonly ?DateTimeImmutable $expiresAt = null,
    public readonly array $scopes = [],
    public readonly ?string $externalAccountId = null,
    public readonly ?string $accountHandle = null,
    public readonly array $meta = [],
  ) {
  }

  /**
   * Determina si el token está expirado o a punto de expirar según el margen dado.
   */
  public function isExpired(DateTimeImmutable $now, int $leewaySeconds = 60): bool
  {
    if ($this->expiresAt === null) {
      return false;
    }

    return $this->expiresAt->getTimestamp() <= ($now->getTimestamp() + max(0, $leewaySeconds));
  }

  /**
   * Crea una copia reemplazando los secretos (útil para cifrado/descifrado en reposo).
   */
  public function withTokens(string $accessToken, ?string $refreshToken): self
  {
    return new self(
      network: $this->network,
      accessToken: $accessToken,
      refreshToken: $refreshToken,
      expiresAt: $this->expiresAt,
      scopes: $this->scopes,
      externalAccountId: $this->externalAccountId,
      accountHandle: $this->accountHandle,
      meta: $this->meta,
    );
  }

  /**
   * Redacta secretos automáticamente en volcados de depuración.
   *
   * @return array<string, mixed>
   */
  public function __debugInfo(): array
  {
    return [
      "network" => $this->network,
      "accessToken" => "[REDACTED]",
      "refreshToken" => $this->refreshToken !== null ? "[REDACTED]" : null,
      "expiresAt" => $this->expiresAt?->format(DateTimeImmutable::ATOM),
      "scopes" => $this->scopes,
      "externalAccountId" => $this->externalAccountId,
      "accountHandle" => $this->accountHandle,
      "meta" => $this->meta,
    ];
  }

  /**
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      "network" => $this->network,
      "accessToken" => $this->accessToken,
      "refreshToken" => $this->refreshToken,
      "expiresAt" => $this->expiresAt?->format(DateTimeImmutable::ATOM),
      "scopes" => $this->scopes,
      "externalAccountId" => $this->externalAccountId,
      "accountHandle" => $this->accountHandle,
      "meta" => $this->meta,
    ];
  }

  /**
   * @param array<string, mixed> $data
   */
  public static function fromArray(array $data): self
  {
    $expiresAt = null;
    if (isset($data["expiresAt"]) && is_string($data["expiresAt"]) && $data["expiresAt"] !== "") {
      $expiresAt = new DateTimeImmutable($data["expiresAt"]);
    }

    return new self(
      network: (string) ($data["network"] ?? ""),
      accessToken: (string) ($data["accessToken"] ?? ""),
      refreshToken: isset($data["refreshToken"]) ? (string) $data["refreshToken"] : null,
      expiresAt: $expiresAt,
      scopes: isset($data["scopes"]) && is_array($data["scopes"]) ? array_values(array_map("strval", $data["scopes"])) : [],
      externalAccountId: isset($data["externalAccountId"]) ? (string) $data["externalAccountId"] : null,
      accountHandle: isset($data["accountHandle"]) ? (string) $data["accountHandle"] : null,
      meta: isset($data["meta"]) && is_array($data["meta"]) ? $data["meta"] : [],
    );
  }
}
