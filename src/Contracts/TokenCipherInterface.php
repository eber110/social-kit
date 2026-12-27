<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

/**
 * Contrato de cifrado en reposo (AEAD recomendado) para tokens y secretos sociales.
 */
interface TokenCipherInterface
{
  public function encrypt(string $plaintext): string;

  public function decrypt(string $ciphertext): string;
}
