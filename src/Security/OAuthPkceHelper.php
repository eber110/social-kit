<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Security;

use InvalidArgumentException;

/**
 * Utilidades criptográficas para flujos OAuth 2.0 seguros (state anti-CSRF y PKCE S256 según RFC 7636).
 */
final class OAuthPkceHelper
{
  /**
   * Genera un token `state` aleatorio seguro en formato Base64URL.
   */
  public static function generateState(int $bytes = 32): string
  {
    if ($bytes < 16) {
      throw new InvalidArgumentException("El parámetro state debe tener al menos 16 bytes de entropía.");
    }

    return self::base64UrlEncode(random_bytes($bytes));
  }

  /**
   * Compara el `state` esperado con el recibido en tiempo constante para evitar ataques CSRF/timing.
   */
  public static function verifyState(?string $expected, ?string $received): bool
  {
    if ($expected === null || $received === null || $expected === "" || $received === "") {
      return false;
    }

    return hash_equals($expected, $received);
  }

  /**
   * Genera un `code_verifier` compatible con RFC 7636 (43 a 128 caracteres URL-safe).
   */
  public static function generateCodeVerifier(int $bytes = 48): string
  {
    if ($bytes < 32 || $bytes > 96) {
      throw new InvalidArgumentException("El code_verifier debe generarse entre 32 y 96 bytes.");
    }

    return self::base64UrlEncode(random_bytes($bytes));
  }

  /**
   * Calcula el `code_challenge` usando método S256 (BASE64URL(SHA256(ASCII(code_verifier)))).
   */
  public static function generateCodeChallengeS256(string $codeVerifier): string
  {
    if ($codeVerifier === "") {
      throw new InvalidArgumentException("El code_verifier no puede estar vacío.");
    }

    return self::base64UrlEncode(hash("sha256", $codeVerifier, true));
  }

  public static function base64UrlEncode(string $binary): string
  {
    return rtrim(strtr(base64_encode($binary), "+/", "-_"), "=");
  }
}
