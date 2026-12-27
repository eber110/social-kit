<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

use Eber110\SocialKit\Exceptions\SocialSecurityException;

/**
 * Guardián anti-SSRF para validar URLs y hosts antes de realizar llamadas HTTP salientes.
 */
interface UrlGuardInterface
{
  /**
   * Verifica que la URL cumpla esquema seguro, lista blanca de dominios y no apunte a redes privadas.
   *
   * @param list<string> $allowedDomains
   * @throws SocialSecurityException Si la URL es inválida, no usa HTTPS o resuelve a una IP prohibida.
   */
  public function assertSafeUrl(string $url, array $allowedDomains = [], bool $requireHttps = true): void;
}
