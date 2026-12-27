<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;

/**
 * Contrato único para todos los proveedores de redes sociales y fuentes de contenido.
 */
interface SocialProviderInterface
{
  /**
   * Identificador canónico en minúsculas de la red (ej. "bluesky", "youtube", "instagram", "rss").
   */
  public function name(): string;

  /**
   * Matriz declarativa de capacidades reales soportadas por este proveedor.
   */
  public function capabilities(): ProviderCapabilities;

  /**
   * Dominios permitidos por defecto para llamadas salientes de este proveedor.
   * Un array vacío indica que el proveedor opera con dominios federados o dinámicos validados por UrlGuard.
   *
   * @return list<string>
   */
  public function allowedDomains(): array;

  /**
   * Obtiene el perfil normalizado de un handle, ID de canal o cuenta conectada.
   */
  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile;

  /**
   * Obtiene las publicaciones recientes normalizadas de un handle, URL de feed o cuenta conectada.
   *
   * @return list<SocialPost>
   */
  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array;

  /**
   * Genera la URL de autorización OAuth 2.0 (con PKCE S256 cuando aplique).
   *
   * @param list<string> $scopes
   */
  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string;

  /**
   * Intercambia el código de autorización OAuth por un SocialToken normalizado.
   */
  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken;

  /**
   * Refresca un token expirado o próximo a expirar.
   */
  public function refreshToken(SocialToken $token): SocialToken;

  /**
   * Revoca un token activo en la plataforma (cumplimiento de App Reviews).
   */
  public function revokeToken(SocialToken $token): void;

  /**
   * Publica contenido inmediato o crea un contenedor asíncrono en la red.
   */
  public function publish(PublishPayload $payload, SocialToken $token): PublishResult;

  /**
   * Consulta el estado de una publicación o contenedor asíncrono pendiente.
   */
  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult;
}
