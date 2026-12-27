<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Security;

use Eber110\SocialKit\Contracts\TokenCipherInterface;

/**
 * Cifrador transparente (sin cifrado) exclusivo para pruebas unitarias o prototipos en memoria.
 *
 * En producción inyecta siempre una implementación AEAD (por ejemplo, FrameTokenCipher sobre ConfigVault).
 */
final class NullTokenCipher implements TokenCipherInterface
{
  public function encrypt(string $plaintext): string
  {
    return $plaintext;
  }

  public function decrypt(string $ciphertext): string
  {
    return $ciphertext;
  }
}
