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
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Meta Threads API (`graph.threads.net`).
 *
 * Soporta OAuth 2.0 con intercambio long-lived (60 días), lectura de perfil/seguidores/feed
 * y publicación en 2 pasos (TEXT, IMAGE, VIDEO, CAROUSEL hasta 20 ítems) con polling asíncrono.
 */
final class ThreadsProvider extends AbstractProvider
{
  private const AUTH_URL = "https://threads.net/oauth/authorize";
  private const GRAPH_ORIGIN = "https://graph.threads.net";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $appId = null,
    private readonly ?string $appSecret = null,
    private readonly string $apiVersion = "v1.0",
    private readonly bool $autoExchangeLongLived = true,
  ) {
  }

  public function name(): string
  {
    return "threads";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: true,
      canPublishCarousel: true,
      maxChars: 500,
      maxMedia: 20,
      requiresAsyncPoll: true,
      notes: "Meta Threads API oficial (texto hasta 500 chars, imagen, video y carrusel en 2 pasos; hasta 250 posts/24h).",
    );
  }

  public function allowedDomains(): array
  {
    return ["threads.net", "graph.threads.net"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->appId === null || trim($this->appId) === "") {
      throw new SocialAuthException("Se requiere appId de Threads para generar la URL OAuth.", $this->name());
    }

    $defaultScopes = [
      "threads_basic",
      "threads_content_publish",
      "threads_manage_insights",
    ];

    $params = [
      "client_id" => $this->appId,
      "redirect_uri" => $redirectUri,
      "response_type" => "code",
      "scope" => implode(",", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->appId === null || $this->appSecret === null) {
      throw new SocialAuthException("Se requieren appId y appSecret para autenticar con Threads.", $this->name());
    }

    $shortData = $this->transport->postForm(
      self::GRAPH_ORIGIN . "/oauth/access_token",
      [
        "client_id" => $this->appId,
        "client_secret" => $this->appSecret,
        "grant_type" => "authorization_code",
        "redirect_uri" => $redirectUri,
        "code" => $code,
      ],
      [],
      ["graph.threads.net"],
      $this->name(),
    );

    $accessToken = (string) ($shortData["access_token"] ?? "");
    $userId = isset($shortData["user_id"]) ? (string) $shortData["user_id"] : null;
    if ($accessToken === "") {
      throw new SocialAuthException("Threads no devolvió un access_token válido.", $this->name());
    }

    $expiresAt = (new DateTimeImmutable())->modify("+1 hour");

    if ($this->autoExchangeLongLived) {
      $exchangeUrl = self::GRAPH_ORIGIN . "/access_token?" . http_build_query([
        "grant_type" => "th_exchange_token",
        "client_secret" => $this->appSecret,
        "access_token" => $accessToken,
      ], "", "&", PHP_QUERY_RFC3986);

      $longData = $this->transport->getJson($exchangeUrl, [], ["graph.threads.net"], $this->name());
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
      "grant_type" => "th_refresh_token",
      "access_token" => $token->accessToken,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, [], ["graph.threads.net"], $this->name());
    $newToken = (string) ($data["access_token"] ?? "");
    if ($newToken === "") {
      throw new SocialAuthException("Threads no devolvió un token renovado válido.", $this->name());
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
      "fields" => "id,username,name,threads_profile_picture_url,threads_biography",
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.threads.net"], $this->name());
    $userId = (string) ($data["id"] ?? $validToken->externalAccountId ?? "");
    $username = (string) ($data["username"] ?? $target);

    // Intento suave de leer followers_count desde threads_insights si el token posee permiso
    $followers = null;
    if ($userId !== "") {
      try {
        $insightsUrl = $this->graphUrl("/{$userId}/threads_insights", [
          "metric" => "followers_count",
          "access_token" => $validToken->accessToken,
        ]);
        $insights = $this->transport->getJson($insightsUrl, [], ["graph.threads.net"], $this->name());
        $value = $insights["data"][0]["total_value"]["value"] ?? null;
        if (is_numeric($value)) {
          $followers = (int) $value;
        }
      } catch (SocialException) {
        $followers = null;
      }
    }

    return new SocialProfile(
      network: $this->name(),
      id: $userId,
      username: $username,
      displayName: (string) ($data["name"] ?? $username),
      bio: isset($data["threads_biography"]) && trim((string) $data["threads_biography"]) !== ""
        ? (string) $data["threads_biography"]
        : null,
      avatarUrl: isset($data["threads_profile_picture_url"]) ? (string) $data["threads_profile_picture_url"] : null,
      profileUrl: $username !== "" ? ("https://www.threads.net/@" . rawurlencode($username)) : null,
      followersCount: $followers,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $node = ($target === "" || $target === "me") ? "me" : rawurlencode($target);
    $safeLimit = max(1, min(100, $limit));

    $url = $this->graphUrl("/{$node}/threads", [
      "fields" => "id,text,media_type,media_url,thumbnail_url,permalink,timestamp,username",
      "limit" => (string) $safeLimit,
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.threads.net"], $this->name());
    $items = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $mediaType = strtoupper((string) ($item["media_type"] ?? "TEXT_POST"));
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
        text: (string) ($item["text"] ?? ""),
        media: $media,
        permalink: isset($item["permalink"]) ? (string) $item["permalink"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($item["timestamp"]) ? (string) $item["timestamp"] : null),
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
    $userId = $this->resolveUserId($token);
    $mediaCount = count($payload->media);

    $containerId = match (true) {
      $mediaCount === 0 => $this->createContainer($userId, [
        "media_type" => "TEXT",
        "text" => $payload->text,
        "access_token" => $token->accessToken,
      ]),
      $mediaCount === 1 => $this->createSingleMediaContainer($userId, $payload->media[0], $payload->text, $token->accessToken),
      default => $this->createCarouselContainer($userId, $payload->media, $payload->text, $token->accessToken),
    };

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

    return $this->publishContainer($userId, $containerId, $token->accessToken);
  }

  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
  {
    $url = $this->graphUrl("/" . rawurlencode($containerId), [
      "fields" => "id,status,error_message",
      "access_token" => $token->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.threads.net"], $this->name());
    $status = strtoupper((string) ($data["status"] ?? "IN_PROGRESS"));

    if ($status === "FINISHED" || $status === "PUBLISHED") {
      return $this->publishContainer($this->resolveUserId($token), $containerId, $token->accessToken);
    }

    if ($status === "ERROR" || $status === "EXPIRED") {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_FAILED,
        containerId: $containerId,
        error: (string) ($data["error_message"] ?? "El contenedor de Threads falló ({$status})."),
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

  private function createSingleMediaContainer(
    string $userId,
    SocialMediaItem $media,
    string $text,
    string $accessToken,
  ): string {
    $params = [
      "text" => $text,
      "access_token" => $accessToken,
    ];

    if ($media->type === "video") {
      $params["media_type"] = "VIDEO";
      $params["video_url"] = $media->url;
    } else {
      $params["media_type"] = "IMAGE";
      $params["image_url"] = $media->url;
    }

    return $this->createContainer($userId, $params);
  }

  /**
   * @param list<SocialMediaItem> $items
   */
  private function createCarouselContainer(
    string $userId,
    array $items,
    string $text,
    string $accessToken,
  ): string {
    $children = [];
    foreach (array_slice($items, 0, 20) as $item) {
      $childParams = [
        "is_carousel_item" => "true",
        "access_token" => $accessToken,
      ];
      if ($item->type === "video") {
        $childParams["media_type"] = "VIDEO";
        $childParams["video_url"] = $item->url;
      } else {
        $childParams["media_type"] = "IMAGE";
        $childParams["image_url"] = $item->url;
      }

      $children[] = $this->createContainer($userId, $childParams);
    }

    return $this->createContainer($userId, [
      "media_type" => "CAROUSEL",
      "children" => implode(",", $children),
      "text" => $text,
      "access_token" => $accessToken,
    ]);
  }

  /**
   * @param array<string, string> $params
   */
  private function createContainer(string $userId, array $params): string
  {
    $data = $this->transport->postForm(
      $this->graphUrl("/{$userId}/threads"),
      $params,
      [],
      ["graph.threads.net"],
      $this->name(),
    );

    $id = (string) ($data["id"] ?? "");
    if ($id === "") {
      throw new SocialException("Threads no devolvió un containerId válido.", $this->name());
    }

    return $id;
  }

  private function publishContainer(string $userId, string $containerId, string $accessToken): PublishResult
  {
    $data = $this->transport->postForm(
      $this->graphUrl("/{$userId}/threads_publish"),
      [
        "creation_id" => $containerId,
        "access_token" => $accessToken,
      ],
      [],
      ["graph.threads.net"],
      $this->name(),
    );

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: isset($data["id"]) ? (string) $data["id"] : null,
      containerId: $containerId,
      raw: $data,
    );
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Threads requiere un SocialToken OAuth válido.", $this->name());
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
