<?php

declare(strict_types=1);

namespace Eber110\SocialKit;

use DateTimeImmutable;
use Eber110\SocialKit\Cache\StaleFeedCache;
use Eber110\SocialKit\Contracts\OEmbedResolverInterface;
use Eber110\SocialKit\Contracts\ScheduleStoreInterface;
use Eber110\SocialKit\Contracts\SocialProviderInterface;
use Eber110\SocialKit\Contracts\TokenStoreInterface;
use Eber110\SocialKit\Contracts\UrlGuardInterface;
use Eber110\SocialKit\Dto\OEmbedResult;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\ScheduledPost;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Planner\ContentValidator;
use Eber110\SocialKit\Planner\PublishPlanner;
use Eber110\SocialKit\Security\CostGuard;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\Security\OAuthPkceHelper;
use Eber110\SocialKit\Stores\MemoryScheduleStore;
use Eber110\SocialKit\Stores\MemoryTokenStore;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Fachada principal PSR-friendly de eber110/social-kit.
 *
 * Ofrece una API directa para ambos enfoques (público y personal/equipo):
 * `profile()`, `feed()`, `oembed()`, `aggregateFeed()`, `authUrl()`, `connectCallback()`,
 * `connectToken()`, `publish()` y `schedule()`.
 */
final class SocialClient
{
  public const VERSION = "0.2.0";

  /** @var array<string, SocialProviderInterface> */
  private array $providers = [];

  /** @var list<OEmbedResolverInterface> */
  private array $oembedResolvers = [];

  private readonly PsrHttpTransport $transport;
  private readonly StaleFeedCache $feedCache;
  private readonly TokenStoreInterface $tokenStore;
  private readonly ScheduleStoreInterface $scheduleStore;
  private readonly UrlGuardInterface $urlGuard;
  private readonly ContentValidator $validator;
  private readonly CostGuard $costGuard;

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly RequestFactoryInterface $requestFactory,
    private readonly StreamFactoryInterface $streamFactory,
    private readonly ?CacheInterface $cache = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly ?ClockInterface $clock = null,
    ?TokenStoreInterface $tokenStore = null,
    ?ScheduleStoreInterface $scheduleStore = null,
    ?UrlGuardInterface $urlGuard = null,
    ?CostGuard $costGuard = null,
    ?ContentValidator $validator = null,
  ) {
    $this->urlGuard = $urlGuard ?? new DefaultUrlGuard();
    $this->transport = new PsrHttpTransport(
      httpClient: $this->httpClient,
      requestFactory: $this->requestFactory,
      streamFactory: $this->streamFactory,
      urlGuard: $this->urlGuard,
      logger: $this->logger,
    );
    $this->feedCache = new StaleFeedCache($this->cache, $this->logger);
    $this->tokenStore = $tokenStore ?? new MemoryTokenStore();
    $this->scheduleStore = $scheduleStore ?? new MemoryScheduleStore();
    $this->costGuard = $costGuard ?? new CostGuard();
    $this->validator = $validator ?? new ContentValidator();
  }

  /**
   * Registra un proveedor de red social en el cliente.
   */
  public function registerProvider(SocialProviderInterface $provider): self
  {
    $key = $this->normalizeNetworkName($provider->name());
    $this->providers[$key] = $provider;

    return $this;
  }

  /**
   * Registra un resolvedor oEmbed oficial.
   */
  public function registerOEmbedResolver(OEmbedResolverInterface $resolver): self
  {
    $this->oembedResolvers[] = $resolver;

    return $this;
  }

  /**
   * Indica si un proveedor está registrado por su identificador canónico.
   */
  public function hasProvider(string $network): bool
  {
    return isset($this->providers[$this->normalizeNetworkName($network)]);
  }

  /**
   * Obtiene un proveedor registrado o lanza InvalidArgumentException si no existe.
   */
  public function provider(string $network): SocialProviderInterface
  {
    $key = $this->normalizeNetworkName($network);

    if (!isset($this->providers[$key])) {
      throw new InvalidArgumentException("El proveedor social \"{$key}\" no está registrado en SocialClient.");
    }

    return $this->providers[$key];
  }

  /**
   * Lista los nombres canónicos de los proveedores registrados.
   *
   * @return list<string>
   */
  public function registeredProviders(): array
  {
    return array_keys($this->providers);
  }

  /**
   * Devuelve las capacidades declaradas por un proveedor.
   */
  public function capabilities(string $network): ProviderCapabilities
  {
    return $this->provider($network)->capabilities();
  }

  /**
   * Obtiene un perfil normalizado (público sin auth o usando una cuenta conectada) con caché stale-on-error.
   */
  public function profile(
    string $network,
    string $target,
    int $ttl = 3600,
    bool $staleOnError = true,
    ?string $accountId = null,
  ): SocialProfile {
    $provider = $this->provider($network);
    $key = sprintf("profile:%s:%s:%s", $provider->name(), $target, $accountId ?? "public");

    return $this->feedCache->remember(
      $key,
      $ttl,
      function () use ($provider, $target, $accountId): SocialProfile {
        $token = $accountId !== null ? $this->resolveValidToken($provider, $accountId) : null;
        return $provider->getProfile($target, $token);
      },
      $staleOnError,
    );
  }

  /**
   * Obtiene las publicaciones recientes de un usuario/canal/feed con caché stale-on-error.
   *
   * @return list<SocialPost>
   */
  public function feed(
    string $network,
    string $target,
    int $limit = 10,
    int $ttl = 1800,
    bool $staleOnError = true,
    ?string $accountId = null,
  ): array {
    $provider = $this->provider($network);
    $safeLimit = max(1, $limit);
    $key = sprintf("feed:%s:%s:%d:%s", $provider->name(), $target, $safeLimit, $accountId ?? "public");

    return $this->feedCache->remember(
      $key,
      $ttl,
      function () use ($provider, $target, $safeLimit, $accountId): array {
        $token = $accountId !== null ? $this->resolveValidToken($provider, $accountId) : null;
        return $provider->getFeed($target, $safeLimit, $token);
      },
      $staleOnError,
    );
  }

  /**
   * Resuelve una URL pública a su tarjeta oEmbed oficial usando el resolvedor compatible.
   */
  public function oembed(string $url, int $ttl = 86400, bool $staleOnError = true): OEmbedResult
  {
    $this->urlGuard->assertSafeUrl($url);

    $resolver = null;
    foreach ($this->oembedResolvers as $candidate) {
      if ($candidate->supportsUrl($url)) {
        $resolver = $candidate;
        break;
      }
    }

    if ($resolver === null) {
      throw new SocialCapabilityException("No hay ningún resolvedor oEmbed registrado para la URL proporcionada.");
    }

    return $this->feedCache->remember(
      "oembed:" . $url,
      $ttl,
      static fn (): OEmbedResult => $resolver->resolve($url),
      $staleOnError,
    );
  }

  /**
   * Combina feeds de múltiples redes/fuentes en orden cronológico descendente con aislamiento de fallos.
   *
   * Cada elemento de `$sources` admite:
   * `["network" => "youtube", "target" => "UC...", "limit" => 6, "accountId" => null]`
   * (también acepta `"handle"` o `"url"` como alias de `"target"`).
   *
   * @param list<array<string, mixed>> $sources
   * @return list<SocialPost>
   */
  public function aggregateFeed(
    array $sources,
    int $limit = 12,
    int $ttl = 1800,
    bool $staleOnError = true,
  ): array {
    $safeLimit = max(1, $limit);
    $collected = [];

    foreach ($sources as $source) {
      $network = isset($source["network"]) ? (string) $source["network"] : "";
      $target = (string) ($source["target"] ?? $source["handle"] ?? $source["url"] ?? "");
      $perSourceLimit = isset($source["limit"]) ? max(1, (int) $source["limit"]) : $safeLimit;
      $accountId = isset($source["accountId"]) ? (string) $source["accountId"] : null;

      if ($network === "" || $target === "") {
        continue;
      }

      try {
        $posts = $this->feed($network, $target, $perSourceLimit, $ttl, $staleOnError, $accountId);
        foreach ($posts as $post) {
          $collected[] = $post;
        }
      } catch (Throwable $e) {
        $this->logger?->warning("Fuente omitida en aggregateFeed por error aislado: {message}", [
          "network" => $network,
          "target" => $target,
          "message" => $e->getMessage(),
        ]);
      }
    }

    usort($collected, static function (SocialPost $a, SocialPost $b): int {
      $tsA = $a->publishedAt?->getTimestamp() ?? 0;
      $tsB = $b->publishedAt?->getTimestamp() ?? 0;
      return $tsB <=> $tsA;
    });

    return array_slice($collected, 0, $safeLimit);
  }

  /**
   * Genera una URL de autorización OAuth 2.0 segura junto con `state` y opcionalmente PKCE `codeVerifier`.
   *
   * @param list<string> $scopes
   * @return array{url: string, state: string, codeVerifier: ?string}
   */
  public function authUrl(
    string $network,
    string $redirectUri,
    array $scopes = [],
    ?string $state = null,
    bool $usePkce = true,
  ): array {
    $provider = $this->provider($network);
    $resolvedState = $state ?? OAuthPkceHelper::generateState();
    $codeVerifier = $usePkce ? OAuthPkceHelper::generateCodeVerifier() : null;
    $codeChallenge = $codeVerifier !== null ? OAuthPkceHelper::generateCodeChallengeS256($codeVerifier) : null;

    $url = $provider->getAuthorizationUrl($redirectUri, $resolvedState, $scopes, $codeChallenge);

    return [
      "url" => $url,
      "state" => $resolvedState,
      "codeVerifier" => $codeVerifier,
    ];
  }

  /**
   * Procesa el callback OAuth 2.0 verificando `state` anti-CSRF y persiste el token en TokenStoreInterface.
   */
  public function connectCallback(
    string $network,
    string $accountId,
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
    ?string $expectedState = null,
    ?string $receivedState = null,
  ): SocialToken {
    if ($expectedState !== null && !OAuthPkceHelper::verifyState($expectedState, $receivedState)) {
      throw new SocialAuthException(
        "El parámetro state de OAuth 2.0 no coincide o es inválido.",
        $this->normalizeNetworkName($network),
      );
    }

    $provider = $this->provider($network);
    $token = $provider->exchangeAuthorizationCode($code, $redirectUri, $codeVerifier);
    $this->tokenStore->save($accountId, $token);

    return $token;
  }

  /**
   * Conecta directamente una credencial (ej. App Password de Bluesky, Bot Token de Telegram o PAT).
   */
  public function connectToken(string $network, string $accountId, SocialToken $token): SocialToken
  {
    $this->provider($network);
    $this->tokenStore->save($accountId, $token);

    return $token;
  }

  /**
   * Desconecta una cuenta local y opcionalmente revoca el token en el proveedor remoto.
   */
  public function disconnect(string $network, string $accountId, bool $revokeRemote = true): void
  {
    $provider = $this->provider($network);
    $token = $this->tokenStore->find($accountId);

    if ($revokeRemote && $token !== null) {
      try {
        $provider->revokeToken($token);
      } catch (SocialCapabilityException) {
        // Algunos proveedores (ej. webhooks o tokens manuales) no ofrecen endpoint remoto de revocación.
      }
    }

    $this->tokenStore->delete($accountId);
  }

  /**
   * Valida un PublishPayload contra las capacidades declaradas de la red antes de publicar o programar.
   *
   * @return array{valid: bool, errors: list<string>, warnings: list<string>}
   */
  public function validatePayload(string $network, PublishPayload $payload): array
  {
    $provider = $this->provider($network);

    return $this->validator->validate($provider->name(), $provider->capabilities(), $payload);
  }

  /**
   * Publica contenido inmediato validando capacidades y refrescando el token automáticamente si expiró.
   */
  public function publish(string $network, string $accountId, PublishPayload $payload): PublishResult
  {
    $provider = $this->provider($network);
    $this->validator->assertValid($provider->name(), $provider->capabilities(), $payload);
    $token = $this->resolveValidToken($provider, $accountId);

    return $provider->publish($payload, $token);
  }

  /**
   * Consulta el estado de una publicación o contenedor asíncrono (ej. Instagram Reels, Threads Video).
   */
  public function checkPublishStatus(string $network, string $accountId, string $containerId): PublishResult
  {
    $provider = $this->provider($network);
    $token = $this->resolveValidToken($provider, $accountId);

    return $provider->checkPublishStatus($containerId, $token);
  }

  /**
   * Obtiene una instancia del planificador de publicaciones acoplado a este cliente.
   */
  public function planner(int $maxAttempts = 3, int $baseBackoffSeconds = 60): PublishPlanner
  {
    return new PublishPlanner($this, $maxAttempts, $baseBackoffSeconds);
  }

  /**
   * Valida y encola una publicación programada en ScheduleStoreInterface.
   */
  public function schedule(
    string $network,
    string $accountId,
    PublishPayload $payload,
    DateTimeImmutable $publishAt,
    ?string $id = null,
  ): ScheduledPost {
    $provider = $this->provider($network);
    $this->validator->assertValid($provider->name(), $provider->capabilities(), $payload);

    $scheduled = new ScheduledPost(
      id: $id ?? bin2hex(random_bytes(16)),
      network: $provider->name(),
      accountId: $accountId,
      payload: $payload,
      publishAt: $publishAt,
      status: ScheduledPost::STATUS_PENDING,
    );

    $this->scheduleStore->save($scheduled);

    return $scheduled;
  }

  public function httpClient(): ClientInterface
  {
    return $this->httpClient;
  }

  public function requestFactory(): RequestFactoryInterface
  {
    return $this->requestFactory;
  }

  public function streamFactory(): StreamFactoryInterface
  {
    return $this->streamFactory;
  }

  public function transport(): PsrHttpTransport
  {
    return $this->transport;
  }

  public function cache(): ?CacheInterface
  {
    return $this->cache;
  }

  public function logger(): ?LoggerInterface
  {
    return $this->logger;
  }

  public function clock(): ?ClockInterface
  {
    return $this->clock;
  }

  public function tokenStore(): TokenStoreInterface
  {
    return $this->tokenStore;
  }

  public function scheduleStore(): ScheduleStoreInterface
  {
    return $this->scheduleStore;
  }

  public function urlGuard(): UrlGuardInterface
  {
    return $this->urlGuard;
  }

  public function costGuard(): CostGuard
  {
    return $this->costGuard;
  }

  private function resolveValidToken(SocialProviderInterface $provider, string $accountId): SocialToken
  {
    $token = $this->tokenStore->find($accountId);
    if ($token === null) {
      throw new SocialAuthException(
        "No existe una cuenta conectada con identificador \"{$accountId}\" para \"{$provider->name()}\".",
        $provider->name(),
      );
    }

    $now = $this->clock?->now() ?? new DateTimeImmutable();
    if ($token->isExpired($now)) {
      if ($token->refreshToken === null || $token->refreshToken === "") {
        throw new SocialAuthException(
          "El token de la cuenta \"{$accountId}\" ha expirado y no posee refresh token.",
          $provider->name(),
        );
      }

      $refreshed = $provider->refreshToken($token);
      $this->tokenStore->save($accountId, $refreshed);
      return $refreshed;
    }

    return $token;
  }

  private function normalizeNetworkName(string $network): string
  {
    $normalized = strtolower(trim($network));

    if ($normalized === "") {
      throw new InvalidArgumentException("El identificador de red social no puede estar vacío.");
    }

    return $normalized;
  }
}
