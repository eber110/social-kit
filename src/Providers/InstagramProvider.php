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
 * Proveedor oficial de Instagram (Instagram API with Instagram Login — `graph.instagram.com`).
 *
 * Exclusivo para cuentas Business o Creator (ya no exige Facebook Page).
 * Soporta OAuth 2.0 con intercambio automático a token long-lived (60 días), lectura de perfil/feed
 * y publicación en 2 pasos (Container → Poll → Publish) para imágenes, Reels y carruseles.
 */
final class InstagramProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.instagram.com/oauth/authorize";
  private const SHORT_TOKEN_URL = "https://api.instagram.com/oauth/access_token";
  private const GRAPH_ORIGIN = "https://graph.instagram.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $appId = null,
    private readonly ?string $appSecret = null,
    private readonly string $apiVersion = "v21.0",
    private readonly bool $autoExchangeLongLived = true,
  ) {
  }

  public function name(): string
  {
    return "instagram";
  }

  public function capabilities(): ProviderCapabilities
  {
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
      notes: "Instagram API with Instagram Login (cuentas Business/Creator; no exige Facebook Page). Publicación en 2 pasos Container -> Poll -> Publish.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.instagram.com", "api.instagram.com", "graph.instagram.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->appId === null || trim($this->appId) === "") {
      throw new SocialAuthException("Se requiere appId de Instagram para generar la URL OAuth.", $this->name());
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
    );
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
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
    $node = ($target === "" || $target === "me") ? "me" : rawurlencode($target);

    $url = $this->graphUrl("/{$node}", [
      "fields" => "id,username,name,biography,profile_picture_url,followers_count,follows_count,media_count",
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.instagram.com"], $this->name());
    $username = (string) ($data["username"] ?? $target);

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
    $node = ($target === "" || $target === "me") ? "me" : rawurlencode($target);
    $safeLimit = max(1, min(100, $limit));

    $url = $this->graphUrl("/{$node}/media", [
      "fields" => "id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,username",
      "limit" => (string) $safeLimit,
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.instagram.com"], $this->name());
    $items = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $mediaType = strtoupper((string) ($item["media_type"] ?? "IMAGE"));
      $mediaUrl = (string) ($item["media_url"] ?? "");
      $thumbUrl = isset($item["thumbnail_url"]) ? (string) $item["thumbnail_url"] : null;
      $media = [];

      if ($mediaUrl !== "") {
        $media[] = $mediaType === "VIDEO"
          ? SocialMediaItem::video($mediaUrl, $thumbUrl)
          : SocialMediaItem::image($mediaUrl);
      }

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

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $igUserId = $this->resolveUserId($token);
    $mediaCount = count($payload->media);

    if ($mediaCount === 0) {
      throw new SocialCapabilityException("Instagram requiere al menos una imagen o video para publicar.", $this->name());
    }

    $containerId = $mediaCount === 1
      ? $this->createSingleContainer($igUserId, $payload->media[0], $payload->text, $token->accessToken)
      : $this->createCarouselContainer($igUserId, $payload->media, $payload->text, $token->accessToken);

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

    return $this->publishContainer($igUserId, $containerId, $token->accessToken);
  }

  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
  {
    $url = $this->graphUrl("/" . rawurlencode($containerId), [
      "fields" => "id,status_code,status",
      "access_token" => $token->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.instagram.com"], $this->name());
    $statusCode = strtoupper((string) ($data["status_code"] ?? "IN_PROGRESS"));

    if ($statusCode === "FINISHED" || $statusCode === "PUBLISHED") {
      return $this->publishContainer($this->resolveUserId($token), $containerId, $token->accessToken);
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

  private function createSingleContainer(
    string $igUserId,
    SocialMediaItem $media,
    string $caption,
    string $accessToken,
  ): string {
    $params = [
      "caption" => $caption,
      "access_token" => $accessToken,
    ];

    if ($media->type === "video") {
      $params["media_type"] = "REELS";
      $params["video_url"] = $media->url;
    } else {
      $params["image_url"] = $media->url;
    }

    $data = $this->transport->postForm(
      $this->graphUrl("/{$igUserId}/media"),
      $params,
      [],
      ["graph.instagram.com"],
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
    string $accessToken,
  ): string {
    $childIds = [];
    foreach (array_slice($items, 0, 10) as $item) {
      $childParams = [
        "is_carousel_item" => "true",
        "access_token" => $accessToken,
      ];
      if ($item->type === "video") {
        $childParams["media_type"] = "VIDEO";
        $childParams["video_url"] = $item->url;
      } else {
        $childParams["image_url"] = $item->url;
      }

      $childData = $this->transport->postForm(
        $this->graphUrl("/{$igUserId}/media"),
        $childParams,
        [],
        ["graph.instagram.com"],
        $this->name(),
      );

      if (!isset($childData["id"]) || (string) $childData["id"] === "") {
        throw new SocialException("No se pudo crear un elemento hijo del carrusel de Instagram.", $this->name());
      }

      $childIds[] = (string) $childData["id"];
    }

    $parentData = $this->transport->postForm(
      $this->graphUrl("/{$igUserId}/media"),
      [
        "media_type" => "CAROUSEL",
        "children" => implode(",", $childIds),
        "caption" => $caption,
        "access_token" => $accessToken,
      ],
      [],
      ["graph.instagram.com"],
      $this->name(),
    );

    $parentId = (string) ($parentData["id"] ?? "");
    if ($parentId === "") {
      throw new SocialException("Instagram no devolvió un containerId para el carrusel.", $this->name());
    }

    return $parentId;
  }

  private function publishContainer(string $igUserId, string $containerId, string $accessToken): PublishResult
  {
    $data = $this->transport->postForm(
      $this->graphUrl("/{$igUserId}/media_publish"),
      [
        "creation_id" => $containerId,
        "access_token" => $accessToken,
      ],
      [],
      ["graph.instagram.com"],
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
    $id = trim((string) ($token->externalAccountId ?? "me"));

    return $id !== "" ? rawurlencode($id) : "me";
  }

  /**
   * @param array<string, string> $query
   */
  private function graphUrl(string $path, array $query = []): string
  {
    $base = self::GRAPH_ORIGIN . "/" . trim($this->apiVersion, "/") . "/" . ltrim($path, "/");

    return $query === [] ? $base : ($base . "?" . http_build_query($query, "", "&", PHP_QUERY_RFC3986));
  }
}
