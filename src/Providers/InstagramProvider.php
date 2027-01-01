<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Instagram compatible con los dos flujos vigentes de Meta:
 *
 * 1. **Instagram API with Unified Login (apps nuevas — `graph.facebook.com` + `config_id` + SUAT):**
 *    se activa automáticamente al proporcionar `$configId` (o `$useUnifiedLogin = true`).
 *    Utiliza Meta App ID / Meta App Secret, tokens de usuario del sistema (SUAT, opcionalmente
 *    sin caducidad) y descubre la cuenta profesional vía `/me/assigned_instagram_accounts`.
 * 2. **Instagram API with Instagram Login (legado — `graph.instagram.com`):**
 *    modo por defecto cuando no se pasa `$configId`, manteniendo compatibilidad total con v1.0.x.
 *
 * Exclusivo para cuentas Business o Creator (ninguno de los dos flujos exige página de Facebook).
 */
final class InstagramProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.instagram.com/oauth/authorize";
  private const SHORT_TOKEN_URL = "https://api.instagram.com/oauth/access_token";
  private const GRAPH_ORIGIN = "https://graph.instagram.com";

  private const UNIFIED_AUTH_ORIGIN = "https://www.facebook.com";
  private const UNIFIED_GRAPH_ORIGIN = "https://graph.facebook.com";
  private const UNIFIED_DEFAULT_VERSION = "v27.0";

  private readonly bool $unifiedMode;
  private readonly string $resolvedApiVersion;

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $appId = null,
    private readonly ?string $appSecret = null,
    string $apiVersion = "",
    private readonly bool $autoExchangeLongLived = true,
    private readonly ?string $configId = null,
    bool $useUnifiedLogin = false,
  ) {
    $cleanConfigId = $configId !== null ? trim($configId) : "";
    $this->unifiedMode = $useUnifiedLogin || $cleanConfigId !== "";
    $cleanVersion = trim($apiVersion);
    $this->resolvedApiVersion = $cleanVersion !== ""
      ? trim($cleanVersion, "/")
      : ($this->unifiedMode ? self::UNIFIED_DEFAULT_VERSION : "v21.0");
  }

  public function name(): string
  {
    return "instagram";
  }

  public function capabilities(): ProviderCapabilities
  {
    $modeNotes = $this->unifiedMode
      ? "Instagram API with Unified Login (Meta App ID + config_id + SUAT en graph.facebook.com; cuentas Business/Creator sin Facebook Page)."
      : "Instagram API with Instagram Login (cuentas Business/Creator; no exige Facebook Page). Publicación en 2 pasos Container -> Poll -> Publish.";

    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: true,
      canPublishText: false,
      canPublishImage: true,
      canPublishVideo: true,
      canPublishCarousel: true,
      maxChars: 2200,
      maxMedia: 10,
      requiresAsyncPoll: true,
      notes: $modeNotes,
    );
  }

  public function allowedDomains(): array
  {
    return [
      "www.instagram.com",
      "api.instagram.com",
      "graph.instagram.com",
      "www.facebook.com",
      "graph.facebook.com",
    ];
  }

  /**
   * Indica si el proveedor está configurado en modo Unified Login (`graph.facebook.com`).
   */
  public function isUnifiedLogin(): bool
  {
    return $this->unifiedMode;
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->appId === null || trim($this->appId) === "") {
      throw new SocialAuthException("Se requiere appId de Instagram/Meta para generar la URL OAuth.", $this->name());
    }

    if ($this->unifiedMode) {
      if ($this->configId === null || trim($this->configId) === "") {
        throw new SocialAuthException("Se requiere configId para generar la URL de Inicio de sesión unificado de Instagram.", $this->name());
      }

      // En Unified Login los permisos viven dentro del config_id en Meta Dashboard (no se envía scope dinámico).
      $params = [
        "client_id" => $this->appId,
        "redirect_uri" => $redirectUri,
        "config_id" => trim($this->configId),
        "response_type" => "code",
        "state" => $state,
      ];

      if ($codeChallenge !== null && trim($codeChallenge) !== "") {
        $params["code_challenge"] = trim($codeChallenge);
        $params["code_challenge_method"] = "S256";
      }

      return self::UNIFIED_AUTH_ORIGIN . "/" . $this->resolvedApiVersion . "/dialog/oauth?"
        . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
    }

    $defaultScopes = [
      "instagram_business_basic",
      "instagram_business_content_publish",
    ];

    $params = [
      "client_id" => $this->appId,
      "redirect_uri" => $redirectUri,
      "response_type" => "code",
      "scope" => implode(",", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
      "enable_fb_login" => "0",
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->appId === null || $this->appSecret === null) {
      throw new SocialAuthException("Se requieren appId y appSecret para autenticar con Instagram.", $this->name());
    }

    if ($this->unifiedMode) {
      return $this->exchangeUnifiedAuthorizationCode($code, $redirectUri, $codeVerifier);
    }

    $shortData = $this->transport->postForm(
      self::SHORT_TOKEN_URL,
      [
        "client_id" => $this->appId,
        "client_secret" => $this->appSecret,
        "grant_type" => "authorization_code",
        "redirect_uri" => $redirectUri,
        "code" => $code,
      ],
      [],
      ["api.instagram.com"],
      $this->name(),
    );

    $accessToken = (string) ($shortData["access_token"] ?? "");
    $userId = isset($shortData["user_id"]) ? (string) $shortData["user_id"] : null;
    if ($accessToken === "") {
      throw new SocialAuthException("Instagram no devolvió un access_token válido.", $this->name());
    }

    $expiresAt = (new DateTimeImmutable())->modify("+1 hour");

    if ($this->autoExchangeLongLived) {
      $exchangeUrl = self::GRAPH_ORIGIN . "/access_token?" . http_build_query([
        "grant_type" => "ig_exchange_token",
        "client_secret" => $this->appSecret,
        "access_token" => $accessToken,
      ], "", "&", PHP_QUERY_RFC3986);

      $longData = $this->transport->getJson($exchangeUrl, [], ["graph.instagram.com"], $this->name());
      if (isset($longData["access_token"]) && is_string($longData["access_token"]) && $longData["access_token"] !== "") {
        $accessToken = $longData["access_token"];
        $expiresIn = isset($longData["expires_in"]) ? (int) $longData["expires_in"] : 5184000;
        $expiresAt = (new DateTimeImmutable())->modify("+{$expiresIn} seconds");
      }
    }

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      refreshToken: $accessToken,
      expiresAt: $expiresAt,
      externalAccountId: $userId,
      meta: [
        "auth_mode" => "instagram_login",
        "graph_origin" => self::GRAPH_ORIGIN,
      ],
    );
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->isUnifiedToken($token)) {
      // Los SUAT sin caducidad no requieren ni admiten refresh_access_token de graph.instagram.com.
      if ($token->expiresAt === null) {
        return $token;
      }

      if ($this->appId === null || $this->appSecret === null) {
        return $token;
      }

      $url = $this->unifiedGraphUrl("/oauth/access_token", [
        "grant_type" => "fb_exchange_token",
        "client_id" => $this->appId,
        "client_secret" => $this->appSecret,
        "fb_exchange_token" => $token->accessToken,
      ]);

      $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
      $newToken = (string) ($data["access_token"] ?? "");
      if ($newToken === "") {
        throw new SocialAuthException("Meta no devolvió un token renovado válido para Instagram.", $this->name());
      }

      $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
      $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;

      return new SocialToken(
        network: $this->name(),
        accessToken: $newToken,
        refreshToken: null,
        expiresAt: $expiresAt,
        scopes: $token->scopes,
        externalAccountId: $token->externalAccountId,
        accountHandle: $token->accountHandle,
        meta: $token->meta,
      );
    }

    $url = self::GRAPH_ORIGIN . "/refresh_access_token?" . http_build_query([
      "grant_type" => "ig_refresh_token",
      "access_token" => $token->accessToken,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, [], ["graph.instagram.com"], $this->name());
    $newToken = (string) ($data["access_token"] ?? "");
    if ($newToken === "") {
      throw new SocialAuthException("Instagram no devolvió un token renovado válido.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 5184000;

    return new SocialToken(
      network: $this->name(),
      accessToken: $newToken,
      refreshToken: $newToken,
      expiresAt: (new DateTimeImmutable())->modify("+{$expiresIn} seconds"),
      scopes: $token->scopes,
      externalAccountId: $token->externalAccountId,
      accountHandle: $token->accountHandle,
      meta: $token->meta,
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $node = $this->resolveReadNode($target, $validToken);
    $fields = $this->isUnifiedToken($validToken)
      ? "id,username,name,biography,profile_picture_url,followers_count,follows_count,media_count,website"
      : "id,username,name,biography,profile_picture_url,followers_count,follows_count,media_count";

    $url = $this->graphUrlFor($validToken, "/{$node}", [
      "fields" => $fields,
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], [$this->graphHostFor($validToken)], $this->name());
    $username = (string) ($data["username"] ?? $validToken->accountHandle ?? $target);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["id"] ?? $validToken->externalAccountId ?? ""),
      username: $username,
      displayName: (string) ($data["name"] ?? $username),
      bio: isset($data["biography"]) && trim((string) $data["biography"]) !== "" ? (string) $data["biography"] : null,
      avatarUrl: isset($data["profile_picture_url"]) ? (string) $data["profile_picture_url"] : null,
      profileUrl: $username !== "" ? ("https://www.instagram.com/" . rawurlencode($username) . "/") : null,
      verified: false,
      followersCount: isset($data["followers_count"]) ? (int) $data["followers_count"] : null,
      followingCount: isset($data["follows_count"]) ? (int) $data["follows_count"] : null,
      postsCount: isset($data["media_count"]) ? (int) $data["media_count"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $node = $this->resolveReadNode($target, $validToken);
    $safeLimit = max(1, min(100, $limit));

    $url = $this->graphUrlFor($validToken, "/{$node}/media", [
      "fields" => "id,caption,media_type,media_product_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,username,children{id,media_type,media_url,thumbnail_url}",
      "limit" => (string) $safeLimit,
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], [$this->graphHostFor($validToken)], $this->name());
    $items = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $media = $this->extractMediaItems($item);
      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($item["id"] ?? ""),
        authorHandle: (string) ($item["username"] ?? $validToken->accountHandle ?? $target),
        text: (string) ($item["caption"] ?? ""),
        media: $media,
        permalink: isset($item["permalink"]) ? (string) $item["permalink"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($item["timestamp"]) ? (string) $item["timestamp"] : null),
        likesCount: isset($item["like_count"]) ? (int) $item["like_count"] : null,
        commentsCount: isset($item["comments_count"]) ? (int) $item["comments_count"] : null,
        raw: $item,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * Obtiene las historias activas (últimas 24 h) de la cuenta profesional conectada.
   *
   * @return list<SocialPost>
   */
  public function getStories(string $target, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $node = $this->resolveReadNode($target, $validToken);

    $url = $this->graphUrlFor($validToken, "/{$node}/stories", [
      "fields" => "id,media_type,media_url,thumbnail_url,permalink,timestamp",
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], [$this->graphHostFor($validToken)], $this->name());
    $items = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $stories = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $stories[] = new SocialPost(
        network: $this->name(),
        id: (string) ($item["id"] ?? ""),
        authorHandle: (string) ($validToken->accountHandle ?? $target),
        text: "",
        media: $this->extractMediaItems($item),
        permalink: isset($item["permalink"]) ? (string) $item["permalink"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($item["timestamp"]) ? (string) $item["timestamp"] : null),
        raw: $item,
      );
    }

    return $stories;
  }

  /**
   * Lista las cuentas profesionales de Instagram asignadas a un token SUAT de Unified Login.
   *
   * @return list<array{id: string, username: string}>
   */
  public function fetchAssignedAccounts(string $systemUserAccessToken): array
  {
    $url = $this->unifiedGraphUrl("/me/assigned_instagram_accounts", [
      "fields" => "id,username",
      "access_token" => $systemUserAccessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
    $rows = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $accounts = [];

    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = trim((string) ($row["id"] ?? ""));
      if ($id === "") {
        continue;
      }
      $accounts[] = [
        "id" => $id,
        "username" => trim((string) ($row["username"] ?? "")),
      ];
    }

    return $accounts;
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $igUserId = $this->resolveUserId($token);
    $mediaCount = count($payload->media);

    if ($mediaCount === 0) {
      throw new SocialCapabilityException("Instagram requiere al menos una imagen o video para publicar.", $this->name());
    }

    $containerId = $mediaCount === 1
      ? $this->createSingleContainer($igUserId, $payload->media[0], $payload->text, $token)
      : $this->createCarouselContainer($igUserId, $payload->media, $payload->text, $token);

    $hasVideo = false;
    foreach ($payload->media as $item) {
      if ($item->type === "video") {
        $hasVideo = true;
        break;
      }
    }

    $deferPublish = ($payload->extraOptions["deferPublish"] ?? $hasVideo) === true;
    if ($deferPublish) {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_PENDING_PROCESSING,
        containerId: $containerId,
        raw: ["containerId" => $containerId],
      );
    }

    return $this->publishContainer($igUserId, $containerId, $token);
  }

  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
  {
    $url = $this->graphUrlFor($token, "/" . rawurlencode($containerId), [
      "fields" => "id,status_code,status",
      "access_token" => $token->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], [$this->graphHostFor($token)], $this->name());
    $statusCode = strtoupper((string) ($data["status_code"] ?? "IN_PROGRESS"));

    if ($statusCode === "FINISHED" || $statusCode === "PUBLISHED") {
      return $this->publishContainer($this->resolveUserId($token), $containerId, $token);
    }

    if ($statusCode === "ERROR" || $statusCode === "EXPIRED") {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_FAILED,
        containerId: $containerId,
        error: (string) ($data["status"] ?? "El contenedor de Instagram falló o expiró ({$statusCode})."),
        raw: $data,
      );
    }

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PENDING_PROCESSING,
      containerId: $containerId,
      raw: $data,
    );
  }

  private function exchangeUnifiedAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    $params = [
      "client_id" => (string) $this->appId,
      "client_secret" => (string) $this->appSecret,
      "redirect_uri" => $redirectUri,
      "code" => $code,
    ];

    if ($codeVerifier !== null && trim($codeVerifier) !== "") {
      $params["code_verifier"] = trim($codeVerifier);
    }

    $tokenData = $this->transport->getJson(
      $this->unifiedGraphUrl("/oauth/access_token", $params),
      [],
      ["graph.facebook.com"],
      $this->name(),
    );

    $accessToken = (string) ($tokenData["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Meta no devolvió un token SUAT válido para Instagram.", $this->name());
    }

    $expiresIn = isset($tokenData["expires_in"]) ? (int) $tokenData["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;

    $accounts = $this->fetchAssignedAccounts($accessToken);
    if ($accounts === []) {
      throw new SocialAuthException(
        "La autorización no incluye ninguna cuenta profesional de Instagram asignada (Business o Creator).",
        $this->name(),
      );
    }

    $primary = $accounts[0];

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      refreshToken: null,
      expiresAt: $expiresAt,
      scopes: ["instagram_basic"],
      externalAccountId: $primary["id"],
      accountHandle: $primary["username"] !== "" ? $primary["username"] : null,
      meta: [
        "auth_mode" => "unified",
        "token_type" => (string) ($tokenData["token_type"] ?? "bearer"),
        "graph_origin" => self::UNIFIED_GRAPH_ORIGIN,
        "api_version" => $this->resolvedApiVersion,
        "config_id" => $this->configId !== null ? trim($this->configId) : null,
        "assigned_accounts" => $accounts,
      ],
    );
  }

  /**
   * Extrae elementos multimedia soportando imágenes, videos/reels y álbumes carrusel con `children`.
   *
   * @param array<string, mixed> $item
   * @return list<SocialMediaItem>
   */
  private function extractMediaItems(array $item): array
  {
    $mediaType = strtoupper((string) ($item["media_type"] ?? "IMAGE"));
    $media = [];

    if ($mediaType === "CAROUSEL_ALBUM" && isset($item["children"]["data"]) && is_array($item["children"]["data"])) {
      foreach ($item["children"]["data"] as $child) {
        if (!is_array($child)) {
          continue;
        }
        $childUrl = (string) ($child["media_url"] ?? "");
        if ($childUrl === "") {
          continue;
        }
        $childType = strtoupper((string) ($child["media_type"] ?? "IMAGE"));
        $childThumb = isset($child["thumbnail_url"]) ? (string) $child["thumbnail_url"] : null;
        $media[] = $childType === "VIDEO"
          ? SocialMediaItem::video($childUrl, $childThumb)
          : SocialMediaItem::image($childUrl);
      }
      if ($media !== []) {
        return $media;
      }
    }

    $mediaUrl = (string) ($item["media_url"] ?? "");
    $thumbUrl = isset($item["thumbnail_url"]) ? (string) $item["thumbnail_url"] : null;

    if ($mediaUrl !== "") {
      $media[] = $mediaType === "VIDEO"
        ? SocialMediaItem::video($mediaUrl, $thumbUrl)
        : SocialMediaItem::image($mediaUrl);
    } elseif ($thumbUrl !== null && $thumbUrl !== "") {
      $media[] = SocialMediaItem::image($thumbUrl);
    }

    return $media;
  }

  private function createSingleContainer(
    string $igUserId,
    SocialMediaItem $media,
    string $caption,
    SocialToken $token,
  ): string {
    $params = [
      "caption" => $caption,
      "access_token" => $token->accessToken,
    ];

    if ($media->type === "video") {
      $params["media_type"] = "REELS";
      $params["video_url"] = $media->url;
    } else {
      $params["image_url"] = $media->url;
    }

    $data = $this->transport->postForm(
      $this->graphUrlFor($token, "/{$igUserId}/media"),
      $params,
      [],
      [$this->graphHostFor($token)],
      $this->name(),
    );

    $id = (string) ($data["id"] ?? "");
    if ($id === "") {
      throw new SocialException("Instagram no devolvió un containerId al crear el medio.", $this->name());
    }

    return $id;
  }

  /**
   * @param list<SocialMediaItem> $items
   */
  private function createCarouselContainer(
    string $igUserId,
    array $items,
    string $caption,
    SocialToken $token,
  ): string {
    $host = $this->graphHostFor($token);
    $childIds = [];
    foreach (array_slice($items, 0, 10) as $item) {
      $childParams = [
        "is_carousel_item" => "true",
        "access_token" => $token->accessToken,
      ];
      if ($item->type === "video") {
        $childParams["media_type"] = "VIDEO";
        $childParams["video_url"] = $item->url;
      } else {
        $childParams["image_url"] = $item->url;
      }

      $childData = $this->transport->postForm(
        $this->graphUrlFor($token, "/{$igUserId}/media"),
        $childParams,
        [],
        [$host],
        $this->name(),
      );

      if (!isset($childData["id"]) || (string) $childData["id"] === "") {
        throw new SocialException("No se pudo crear un elemento hijo del carrusel de Instagram.", $this->name());
      }

      $childIds[] = (string) $childData["id"];
    }

    $parentData = $this->transport->postForm(
      $this->graphUrlFor($token, "/{$igUserId}/media"),
      [
        "media_type" => "CAROUSEL",
        "children" => implode(",", $childIds),
        "caption" => $caption,
        "access_token" => $token->accessToken,
      ],
      [],
      [$host],
      $this->name(),
    );

    $parentId = (string) ($parentData["id"] ?? "");
    if ($parentId === "") {
      throw new SocialException("Instagram no devolvió un containerId para el carrusel.", $this->name());
    }

    return $parentId;
  }

  private function publishContainer(string $igUserId, string $containerId, SocialToken $token): PublishResult
  {
    $data = $this->transport->postForm(
      $this->graphUrlFor($token, "/{$igUserId}/media_publish"),
      [
        "creation_id" => $containerId,
        "access_token" => $token->accessToken,
      ],
      [],
      [$this->graphHostFor($token)],
      $this->name(),
    );

    $postId = isset($data["id"]) ? (string) $data["id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $postId,
      containerId: $containerId,
      raw: $data,
    );
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Instagram requiere un SocialToken OAuth válido para esta operación.", $this->name());
    }

    return $token;
  }

  private function resolveUserId(SocialToken $token): string
  {
    $id = trim((string) ($token->externalAccountId ?? ""));
    if ($id !== "") {
      return rawurlencode($id);
    }

    if ($this->isUnifiedToken($token)) {
      throw new SocialAuthException(
        "El token de Unified Login no tiene externalAccountId (IG User ID) asociado.",
        $this->name(),
      );
    }

    return "me";
  }

  private function resolveReadNode(string $target, SocialToken $token): string
  {
    $cleanTarget = trim($target);
    if ($cleanTarget !== "" && $cleanTarget !== "me") {
      return rawurlencode($cleanTarget);
    }

    if ($this->isUnifiedToken($token)) {
      return $this->resolveUserId($token);
    }

    return "me";
  }

  private function isUnifiedToken(?SocialToken $token): bool
  {
    return $this->unifiedMode || (($token?->meta["auth_mode"] ?? "") === "unified");
  }

  private function graphHostFor(?SocialToken $token): string
  {
    return $this->isUnifiedToken($token) ? "graph.facebook.com" : "graph.instagram.com";
  }

  /**
   * @param array<string, string> $query
   */
  private function graphUrlFor(?SocialToken $token, string $path, array $query = []): string
  {
    if ($this->isUnifiedToken($token)) {
      $version = isset($token->meta["api_version"]) && is_string($token->meta["api_version"]) && trim($token->meta["api_version"]) !== ""
        ? trim($token->meta["api_version"], "/")
        : $this->resolvedApiVersion;

      return $this->unifiedGraphUrl($path, $query, $version);
    }

    return $this->graphUrl($path, $query);
  }

  /**
   * @param array<string, string> $query
   */
  private function unifiedGraphUrl(string $path, array $query = [], ?string $version = null): string
  {
    $ver = $version !== null && trim($version) !== "" ? trim($version, "/") : $this->resolvedApiVersion;
    $base = self::UNIFIED_GRAPH_ORIGIN . "/" . $ver . "/" . ltrim($path, "/");

    return $query === [] ? $base : ($base . "?" . http_build_query($query, "", "&", PHP_QUERY_RFC3986));
  }

  /**
   * @param array<string, string> $query
   */
  private function graphUrl(string $path, array $query = []): string
  {
    $base = self::GRAPH_ORIGIN . "/" . $this->resolvedApiVersion . "/" . ltrim($path, "/");

    return $query === [] ? $base : ($base . "?" . http_build_query($query, "", "&", PHP_QUERY_RFC3986));
  }
}
