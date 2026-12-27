<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Contracts\SocialProviderInterface;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;

/**
 * Clase base para proveedores de SocialKit.
 *
 * Implementa respuestas explícitas SocialCapabilityException en las operaciones que una plataforma
 * no soporte, permitiendo que cada proveedor implemente únicamente sus capacidades reales.
 */
abstract class AbstractProvider implements SocialProviderInterface
{
  public function allowedDomains(): array
  {
    return [];
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    throw $this->unsupported("lectura de perfil");
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    throw $this->unsupported("lectura de feed");
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    throw $this->unsupported("autorización OAuth 2.0");
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    throw $this->unsupported("intercambio de código OAuth 2.0");
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    throw $this->unsupported("refresco de token");
  }

  public function revokeToken(SocialToken $token): void
  {
    throw $this->unsupported("revocación de token");
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    throw $this->unsupported("publicación de contenido");
  }

  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
  {
    throw $this->unsupported("consulta de estado asíncrono");
  }

  protected function unsupported(string $action): SocialCapabilityException
  {
    $network = $this->name();

    return new SocialCapabilityException(
      "El proveedor \"{$network}\" no soporta la operación: {$action}.",
      $network,
    );
  }
}
