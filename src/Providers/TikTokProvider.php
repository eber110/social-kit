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
 * Proveedor oficial de TikTok (Login Kit + Display API + Content Posting API v2).
 *
 * Soporta dos flujos oficiales de publicación:
 * - **`inbox_draft` (por defecto):** envía el video como borrador a la app móvil TikTok del creador (sin exigir auditoría Direct Post).
 * - **`direct_post`:** consulta obligatoriamente `creator_info/query` y publica directamente (`PULL_FROM_URL`), con seguimiento vía `checkPublishStatus()`.
 */
final class TikTokProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.tiktok.com/v2/auth/authorize/";
  private const API_ORIGIN = "https://open.tiktokapis.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientKey = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "tiktok";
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
      canPublishImage: false,
      canPublishVideo: true,
      canPublishCarousel: false,
      maxChars: 2200,
      maxMedia: 1,
      requiresAsyncPoll: true,
      notes: "Soporta Display API y Content Posting API en modo inbox_draft (sin auditoría Direct Post) o direct_post (con creator_info/query).",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.tiktok.com", "open.tiktokapis.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientKey === null || trim($this->clientKey) === "") {
      throw new SocialAuthException("Se requiere clientKey de TikTok para generar la URL OAuth.", $this->name());
    }

    $defaultScopes = ["user.info.basic", "user.info.stats", "video.list", "video.upload"];
    $params = [
      "client_key" => $this->clientKey,
      "redirect_uri" => $redirectUri,
      "response_type" => "code",
      "scope" => implode(",", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
    ];

    if ($codeChallenge !== null && $codeChallenge !== "") {
      $params["code_challenge"] = $codeChallenge;
      $params["code_challenge_method"] = "S256";
    }

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientKey === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientKey y clientSecret para autenticar con TikTok.", $this->name());
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/v2/oauth/token/",
      [
        "client_key" => $this->clientKey,
        "client_secret" => $this->clientSecret,
        "code" => $code,
        "grant_type" => "authorization_code",
        "redirect_uri" => $redirectUri,
        "code_verifier" => $codeVerifier,
      ],
      [],
      ["open.tiktokapis.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->clientKey === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientKey y clientSecret para refrescar el token de TikTok.", $this->name());
    }

    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de TikTok no contiene refresh_token.", $this->name());
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/v2/oauth/token/",
      [
        "client_key" => $this->clientKey,
        "client_secret" => $this->clientSecret,
        "grant_type" => "refresh_token",
        "refresh_token" => $token->refreshToken,
      ],
      [],
      ["open.tiktokapis.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken, $token->externalAccountId);
  }

  public function revokeToken(SocialToken $token): void
  {
    if ($this->clientKey === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientKey y clientSecret para revocar el token de TikTok.", $this->name());
    }

    $this->transport->postForm(
      self::API_ORIGIN . "/v2/oauth/revoke/",
      [
        "client_key" => $this->clientKey,
        "client_secret" => $this->clientSecret,
        "token" => $token->accessToken,
      ],
      [],
      ["open.tiktokapis.com"],
      $this->name(),
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $url = self::API_ORIGIN . "/v2/user/info/?fields=" . rawurlencode(
      "open_id,union_id,avatar_url,display_name,bio_description,profile_deep_link,is_verified,follower_count,following_count,video_count",
    );

    $resp = $this->transport->getJson(
      $url,
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["open.tiktokapis.com"],
      $this->name(),
    );
    $this->assertApiOk($resp);

    $user = isset($resp["data"]["user"]) && is_array($resp["data"]["user"]) ? $resp["data"]["user"] : [];
    $openId = (string) ($user["open_id"] ?? $validToken->externalAccountId ?? $target);
    $displayName = (string) ($user["display_name"] ?? $openId);

    return new SocialProfile(
      network: $this->name(),
      id: $openId,
      username: $displayName,
      displayName: $displayName,
      bio: isset($user["bio_description"]) && trim((string) $user["bio_description"]) !== ""
        ? (string) $user["bio_description"]
        : null,
      avatarUrl: isset($user["avatar_url"]) ? (string) $user["avatar_url"] : null,
      profileUrl: isset($user["profile_deep_link"]) ? (string) $user["profile_deep_link"] : null,
      verified: (bool) ($user["is_verified"] ?? false),
      followersCount: isset($user["follower_count"]) ? (int) $user["follower_count"] : null,
      followingCount: isset($user["following_count"]) ? (int) $user["following_count"] : null,
      postsCount: isset($user["video_count"]) ? (int) $user["video_count"] : null,
      raw: $user,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $safeLimit = max(1, min(20, $limit));
    $url = self::API_ORIGIN . "/v2/video/list/?fields=" . rawurlencode(
      "id,title,video_description,cover_image_url,share_url,create_time,duration,like_count,comment_count,share_count,view_count",
    );

    $resp = $this->transport->postJson(
      $url,
      ["max_count" => $safeLimit],
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["open.tiktokapis.com"],
      $this->name(),
    );
    $this->assertApiOk($resp);

    $videos = isset($resp["data"]["videos"]) && is_array($resp["data"]["videos"]) ? $resp["data"]["videos"] : [];
    $posts = [];

    foreach ($videos as $video) {
      if (!is_array($video)) {
        continue;
      }

      $videoId = (string) ($video["id"] ?? "");
      $shareUrl = isset($video["share_url"]) ? (string) $video["share_url"] : null;
      $cover = isset($video["cover_image_url"]) ? (string) $video["cover_image_url"] : null;
      $title = trim((string) ($video["title"] ?? ""));
      $desc = trim((string) ($video["video_description"] ?? ""));
      $text = $desc !== "" ? $desc : $title;
      $duration = isset($video["duration"]) ? (int) $video["duration"] : null;

      $media = $shareUrl !== null
        ? [SocialMediaItem::video($shareUrl, $cover, $title !== "" ? $title : null, $duration)]
        : [];

      $publishedAt = isset($video["create_time"]) && is_numeric($video["create_time"])
        ? SafeXmlParser::parseDate("@" . (int) $video["create_time"])
        : null;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $videoId,
        authorHandle: $validToken->accountHandle ?? $target,
        text: $text,
        media: $media,
        permalink: $shareUrl,
        publishedAt: $publishedAt,
        likesCount: isset($video["like_count"]) ? (int) $video["like_count"] : null,
        commentsCount: isset($video["comment_count"]) ? (int) $video["comment_count"] : null,
        sharesCount: isset($video["share_count"]) ? (int) $video["share_count"] : null,
        viewsCount: isset($video["view_count"]) ? (int) $video["view_count"] : null,
        raw: $video,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * Consulta las restricciones del creador (`privacy_level_options`, duración máxima, etc.) exigidas por TikTok.
   *
   * @return array<string, mixed>
   */
  public function queryCreatorInfo(SocialToken $token): array
  {
    $resp = $this->transport->postJson(
      self::API_ORIGIN . "/v2/post/publish/creator_info/query/",
      [],
      ["Authorization" => "Bearer " . $token->accessToken],
      ["open.tiktokapis.com"],
      $this->name(),
    );
    $this->assertApiOk($resp);

    return isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $video = $payload->media[0] ?? null;
    if ($video === null || $video->type !== "video") {
      throw new SocialCapabilityException("TikTok requiere un video en PublishPayload::media para publicar.", $this->name());
    }

    $postMode = strtolower((string) ($payload->extraOptions["postMode"] ?? "inbox_draft"));

    if ($postMode === "direct_post") {
      if (($payload->extraOptions["skipCreatorInfoQuery"] ?? false) !== true) {
        $this->queryCreatorInfo($token);
      }

      $privacyLevel = (string) ($payload->extraOptions["privacyLevel"] ?? match (strtolower($payload->visibility)) {
        "public" => "PUBLIC_TO_EVERYONE",
        "friends" => "MUTUAL_FOLLOW_FRIENDS",
        "followers" => "FOLLOWER_OF_CREATOR",
        default => "SELF_ONLY",
      });

      $resp = $this->transport->postJson(
        self::API_ORIGIN . "/v2/post/publish/video/init/",
        [
          "post_info" => [
            "title" => $payload->title ?? $payload->text,
            "privacy_level" => $privacyLevel,
            "disable_duet" => (bool) ($payload->extraOptions["disableDuet"] ?? false),
            "disable_comment" => (bool) ($payload->extraOptions["disableComment"] ?? false),
            "disable_stitch" => (bool) ($payload->extraOptions["disableStitch"] ?? false),
          ],
          "source_info" => [
            "source" => "PULL_FROM_URL",
            "video_url" => $video->url,
          ],
        ],
        ["Authorization" => "Bearer " . $token->accessToken],
        ["open.tiktokapis.com"],
        $this->name(),
      );
      $this->assertApiOk($resp);

      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_PENDING_PROCESSING,
        containerId: isset($resp["data"]["publish_id"]) ? (string) $resp["data"]["publish_id"] : null,
        raw: $resp,
      );
    }

    // Modo por defecto: Inbox Draft (envía borrador a la app móvil TikTok del creador sin requerir auditoría Direct Post)
    $resp = $this->transport->postJson(
      self::API_ORIGIN . "/v2/post/publish/inbox/video/init/",
      [
        "source_info" => [
          "source" => "PULL_FROM_URL",
          "video_url" => $video->url,
        ],
      ],
      ["Authorization" => "Bearer " . $token->accessToken],
      ["open.tiktokapis.com"],
      $this->name(),
    );
    $this->assertApiOk($resp);

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_DRAFT_INBOX,
      containerId: isset($resp["data"]["publish_id"]) ? (string) $resp["data"]["publish_id"] : null,
      raw: $resp,
    );
  }

  public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
  {
    $resp = $this->transport->postJson(
      self::API_ORIGIN . "/v2/post/publish/status/fetch/",
      ["publish_id" => $containerId],
      ["Authorization" => "Bearer " . $token->accessToken],
      ["open.tiktokapis.com"],
      $this->name(),
    );
    $this->assertApiOk($resp);

    $data = isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
    $rawStatus = strtoupper((string) ($data["status"] ?? "PROCESSING_UPLOAD"));

    if ($rawStatus === "PUBLISH_COMPLETE") {
      $postIds = isset($data["publicaly_available_post_id"]) && is_array($data["publicaly_available_post_id"])
        ? $data["publicaly_available_post_id"]
        : [];
      $firstId = isset($postIds[0]) ? (string) $postIds[0] : null;

      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_PUBLISHED,
        externalPostId: $firstId,
        containerId: $containerId,
        raw: $data,
      );
    }

    if ($rawStatus === "SEND_TO_USER_INBOX") {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_DRAFT_INBOX,
        containerId: $containerId,
        raw: $data,
      );
    }

    if ($rawStatus === "FAILED") {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_FAILED,
        containerId: $containerId,
        error: (string) ($data["fail_reason"] ?? "Error al procesar el video en TikTok."),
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

  /**
   * @param array<string, mixed> $resp
   */
  private function assertApiOk(array $resp): void
  {
    $error = isset($resp["error"]) && is_array($resp["error"]) ? $resp["error"] : [];
    $code = strtolower((string) ($error["code"] ?? "ok"));
    if ($code !== "" && $code !== "ok") {
      throw new SocialException(
        "TikTok API devolvió error ({$code}): " . (string) ($error["message"] ?? "error desconocido"),
        $this->name(),
        $error,
      );
    }
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("TikTok requiere un SocialToken OAuth válido.", $this->name());
    }

    return $token;
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(
    array $data,
    ?string $fallbackRefresh = null,
    ?string $fallbackOpenId = null,
  ): SocialToken {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("TikTok no devolvió un access_token válido.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;
    $scopes = isset($data["scope"]) && is_string($data["scope"])
      ? array_values(array_filter(explode(",", trim($data["scope"]))))
      : [];

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      refreshToken: isset($data["refresh_token"]) ? (string) $data["refresh_token"] : $fallbackRefresh,
      expiresAt: $expiresAt,
      scopes: $scopes,
      externalAccountId: isset($data["open_id"]) ? (string) $data["open_id"] : $fallbackOpenId,
    );
  }
}
