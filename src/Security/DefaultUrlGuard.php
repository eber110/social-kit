<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Security;

use Eber110\SocialKit\Contracts\UrlGuardInterface;
use Eber110\SocialKit\Exceptions\SocialSecurityException;

/**
 * Implementación anti-SSRF por defecto de SocialKit (agnóstica de framework).
 *
 * Bloquea esquemas no HTTPS, credenciales embebidas en URL, hosts locales (.local/.internal/localhost),
 * direcciones IP privadas/reservadas (IPv4 e IPv6) y dominios fuera de lista blanca cuando se especifica.
 */
final class DefaultUrlGuard implements UrlGuardInterface
{
  /** @var callable(string): list<string> */
  private $dnsResolver;

  /**
   * @param (callable(string): list<string>)|null $dnsResolver Resolver DNS opcional (útil para tests offline).
   */
  public function __construct(?callable $dnsResolver = null)
  {
    $this->dnsResolver = $dnsResolver ?? static function (string $host): array {
      $ips = [];
      $v4 = @gethostbynamel($host);
      if (is_array($v4)) {
        $ips = array_merge($ips, $v4);
      }

      if (function_exists("dns_get_record")) {
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
          foreach ($aaaa as $record) {
            if (isset($record["ipv6"]) && is_string($record["ipv6"])) {
              $ips[] = $record["ipv6"];
            }
          }
        }
      }

      return array_values(array_unique($ips));
    };
  }

  public function assertSafeUrl(string $url, array $allowedDomains = [], bool $requireHttps = true): void
  {
    $trimmed = trim($url);
    if ($trimmed === "") {
      throw new SocialSecurityException("La URL no puede estar vacía.");
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || !isset($parts["scheme"], $parts["host"])) {
      throw new SocialSecurityException("La URL proporcionada no tiene un formato válido.");
    }

    if (isset($parts["user"]) || isset($parts["pass"])) {
      throw new SocialSecurityException("No se permiten credenciales embebidas en la URL.");
    }

    $scheme = strtolower((string) $parts["scheme"]);
    if ($requireHttps && $scheme !== "https") {
      throw new SocialSecurityException("Solo se permiten URLs HTTPS.");
    }

    if (!$requireHttps && !in_array($scheme, ["https", "http"], true)) {
      throw new SocialSecurityException("Esquema de URL no permitido: {$scheme}.");
    }

    $host = strtolower(trim((string) $parts["host"], "[]"));
    if ($host === "") {
      throw new SocialSecurityException("El host de la URL es inválido.");
    }

    if ($this->isForbiddenLocalHostname($host)) {
      throw new SocialSecurityException("Host local o interno bloqueado por protección SSRF: {$host}.");
    }

    if ($allowedDomains !== [] && !$this->matchesAllowedDomain($host, $allowedDomains)) {
      throw new SocialSecurityException("El dominio \"{$host}\" no está en la lista blanca permitida.");
    }

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
      $this->assertPublicIp($host);
      return;
    }

    $resolvedIps = ($this->dnsResolver)($host);
    if ($resolvedIps === []) {
      throw new SocialSecurityException("No se pudo resolver el host \"{$host}\" de forma segura.");
    }

    foreach ($resolvedIps as $ip) {
      $this->assertPublicIp($ip);
    }
  }

  private function isForbiddenLocalHostname(string $host): bool
  {
    if ($host === "localhost" || str_ends_with($host, ".localhost") || str_ends_with($host, ".local") || str_ends_with($host, ".internal")) {
      return true;
    }

    return false;
  }

  /**
   * @param list<string> $allowedDomains
   */
  private function matchesAllowedDomain(string $host, array $allowedDomains): bool
  {
    foreach ($allowedDomains as $allowed) {
      $normalized = strtolower(ltrim(trim($allowed), "."));
      if ($normalized === "") {
        continue;
      }

      if ($host === $normalized || str_ends_with($host, "." . $normalized)) {
        return true;
      }
    }

    return false;
  }

  private function assertPublicIp(string $ip): void
  {
    $validPublic = filter_var(
      $ip,
      FILTER_VALIDATE_IP,
      FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
    );

    if ($validPublic === false) {
      throw new SocialSecurityException("Dirección IP privada o reservada bloqueada por protección SSRF: {$ip}.");
    }
  }
}
