<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Stores;

use DateTimeImmutable;
use Eber110\SocialKit\Contracts\TokenCipherInterface;
use Eber110\SocialKit\Contracts\TokenStoreInterface;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Security\NullTokenCipher;

/**
 * Almacén de tokens en memoria con cifrado automático mediante TokenCipherInterface.
 */
final class MemoryTokenStore implements TokenStoreInterface
{
  /** @var array<string, SocialToken> */
  private array $encrypted = [];

  private readonly TokenCipherInterface $cipher;

  public function __construct(?TokenCipherInterface $cipher = null)
  {
    $this->cipher = $cipher ?? new NullTokenCipher();
  }

  public function save(string $accountId, SocialToken $token): void
  {
    $this->encrypted[$accountId] = $token->withTokens(
      accessToken: $this->cipher->encrypt($token->accessToken),
      refreshToken: $token->refreshToken !== null ? $this->cipher->encrypt($token->refreshToken) : null,
    );
  }

  public function find(string $accountId): ?SocialToken
  {
    if (!isset($this->encrypted[$accountId])) {
      return null;
    }

    $stored = $this->encrypted[$accountId];

    return $stored->withTokens(
      accessToken: $this->cipher->decrypt($stored->accessToken),
      refreshToken: $stored->refreshToken !== null ? $this->cipher->decrypt($stored->refreshToken) : null,
    );
  }

  public function delete(string $accountId): void
  {
    unset($this->encrypted[$accountId]);
  }

  public function listExpiringBefore(DateTimeImmutable $threshold): array
  {
    $expiring = [];
    foreach ($this->encrypted as $accountId => $stored) {
      if ($stored->expiresAt !== null && $stored->expiresAt <= $threshold) {
        $decrypted = $this->find($accountId);
        if ($decrypted !== null) {
          $expiring[$accountId] = $decrypted;
        }
      }
    }

    return $expiring;
  }

  /**
   * Expone el token cifrado almacenado (útil exclusivamente para verificar cifrado en reposo en tests).
   */
  public function rawEncrypted(string $accountId): ?SocialToken
  {
    return $this->encrypted[$accountId] ?? null;
  }
}
