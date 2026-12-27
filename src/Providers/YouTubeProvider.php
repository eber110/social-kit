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
 * Proveedor de YouTube para lectura pública (Enfoque Público sin App Review).
 *
 * Estrategia híbrida de costo mínimo:
 * - Feed gratis e ilimitado sin API Key vía Atom oficial (`youtube.com/feeds/videos.xml?channel_id=...`).
 * - Con `$apiKey` opcional: perfil completo con suscriptores/videos (`channels.list`, 1 unidad)
 *   y soporte de `@handle` o más de 15 videos (`playlistItems.list`, 1 unidad).
 */
final class YouTubeProvider extends AbstractProvider
{
  private const YT_NS = "http://www.youtube.com/xml/schemas/2015";
  private const MEDIA_NS = "http://search.yahoo.com/mrss/";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $apiKey = null,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "youtube";
  }

  public function capabilities(): ProviderCapabilities
  {
    $hasApiKey = $this->hasApiKey();
    $hasOAuth = $this->clientId !== null && trim($this->clientId) !== "";

    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: $hasApiKey || $hasOAuth,
      canReadPublicWithoutAuth: true,
      canOEmbed: true,
      canPublishText: false,
      canPublishVideo: true,
      maxChars: 5000,
      maxMedia: 1,
      supportsNativeSchedule: true,
      notes: "Lectura pública gratis vía RSS Atom, perfil con suscriptores vía API Key y subida Resumable Upload (Videos/Shorts) vía OAuth 2.0.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.youtube.com", "www.googleapis.com", "accounts.google.com", "oauth2.googleapis.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Google OAuth para autorizar YouTube.", $this->name());
    }

    $defaultScopes = [
      "https://www.googleapis.com/auth/youtube.readonly",
      "https://www.googleapis.com/auth/youtube.upload",
    ];

    $params = [
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "response_type" => "code",
      "scope" => implode(" ", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
      "access_type" => "offline",
      "prompt" => "consent",
    ];

    if ($codeChallenge !== null && $codeChallenge !== "") {
      $params["code_challenge"] = $codeChallenge;
      $params["code_challenge_method"] = "S256";
    }

    return "https://accounts.google.com/o/oauth2/v2/auth?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para intercambiar el código de YouTube.", $this->name());
    }

    $data = $this->transport->postForm(
      "https://oauth2.googleapis.com/token",
      [
        "code" => $code,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "redirect_uri" => $redirectUri,
        "grant_type" => "authorization_code",
        "code_verifier" => $codeVerifier,
      ],
      [],
      ["oauth2.googleapis.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para refrescar el token de YouTube.", $this->name());
    }

    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de YouTube no contiene refreshToken.", $this->name());
    }

    $data = $this->transport->postForm(
      "https://oauth2.googleapis.com/token",
      [
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "refresh_token" => $token->refreshToken,
        "grant_type" => "refresh_token",
      ],
      [],
      ["oauth2.googleapis.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken);
  }

  public function revokeToken(SocialToken $token): void
  {
    $this->transport->postForm(
      "https://oauth2.googleapis.com/revoke",
      ["token" => $token->accessToken],
      [],
      ["oauth2.googleapis.com"],
      $this->name(),
    );
  }

  /**
   * Inicia una subida resumible de video o Short en YouTube Data API v3 (`videos.insert`).
   *
   * Si se pasan bytes en `$payload->extraOptions["videoBytes"]`, completa el envío `PUT` inmediatamente;
   * en caso contrario retorna `STATUS_PENDING_PROCESSING` con la URL de sesión resumible en `containerId`.
   */
  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $title = trim((string) ($payload->title ?? ""));
    if ($title === "") {
      $firstLine = strtok($payload->text, "\n");
      $title = is_string($firstLine) && trim($firstLine) !== "" ? substr(trim($firstLine), 0, 100) : "Video sin título";
    }

    $privacyStatus = in_array($payload->visibility, ["public", "private", "unlisted"], true)
      ? $payload->visibility
      : "private";

    $status = ["privacyStatus" => $privacyStatus];
    if ($payload->scheduledAt !== null) {
      // YouTube exige privacyStatus=private al programar con publishAt.
      $status["privacyStatus"] = "private";
      $status["publishAt"] = $payload->scheduledAt->format(DateTimeImmutable::ATOM);
    }

    $metadata = [
      "snippet" => [
        "title" => $title,
        "description" => $payload->text,
        "categoryId" => (string) ($payload->extraOptions["categoryId"] ?? "22"),
      ],
      "status" => $status,
    ];

    if (isset($payload->extraOptions["tags"]) && is_array($payload->extraOptions["tags"])) {
      $metadata["snippet"]["tags"] = array_values(array_map("strval", $payload->extraOptions["tags"]));
    }

    $mimeType = (string) ($payload->extraOptions["mimeType"] ?? "video/mp4");
    $videoBytes = isset($payload->extraOptions["videoBytes"]) && is_string($payload->extraOptions["videoBytes"])
      ? $payload->extraOptions["videoBytes"]
      : null;

    $initHeaders = [
      "Authorization" => "Bearer " . $token->accessToken,
      "Content-Type" => "application/json; charset=UTF-8",
      "X-Upload-Content-Type" => $mimeType,
    ];

    if ($videoBytes !== null) {
      $initHeaders["X-Upload-Content-Length"] = (string) strlen($videoBytes);
    }

    $jsonMeta = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($jsonMeta === false) {
      throw new SocialException("No se pudieron serializar los metadatos del video de YouTube.", $this->name());
    }

    $initResponse = $this->transport->send(
      "POST",
      "https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status",
      $initHeaders,
      $jsonMeta,
      ["www.googleapis.com"],
      $this->name(),
    );

    $uploadSessionUrl = trim($initResponse->getHeaderLine("Location"));
    if ($uploadSessionUrl === "") {
      throw new SocialException("YouTube no devolvió la cabecera Location para la subida resumible.", $this->name());
    }

    if ($videoBytes === null) {
      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_PENDING_PROCESSING,
        containerId: $uploadSessionUrl,
        raw: ["uploadUrl" => $uploadSessionUrl],
      );
    }

    $uploadResponse = $this->transport->send(
      "PUT",
      $uploadSessionUrl,
      [
        "Authorization" => "Bearer " . $token->accessToken,
        "Content-Type" => $mimeType,
        "Accept" => "application/json",
      ],
      $videoBytes,
      ["www.googleapis.com"],
      $this->name(),
    );

    $decoded = json_decode((string) $uploadResponse->getBody(), true);
    $videoId = is_array($decoded) && isset($decoded["id"]) ? (string) $decoded["id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: $payload->scheduledAt !== null ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
      externalPostId: $videoId,
      permalink: $videoId !== null ? ("https://www.youtube.com/watch?v=" . rawurlencode($videoId)) : null,
      raw: is_array($decoded) ? $decoded : [],
    );
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(array $data, ?string $fallbackRefresh = null): SocialToken
  {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Google OAuth no devolvió un access_token válido para YouTube.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;
    $scopes = isset($data["scope"]) && is_string($data["scope"])
      ? array_values(array_filter(explode(" ", trim($data["scope"]))))
      : [];

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      refreshToken: isset($data["refresh_token"]) ? (string) $data["refresh_token"] : $fallbackRefresh,
      expiresAt: $expiresAt,
      scopes: $scopes,
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $parsed = $this->parseTarget($target);

    if ($this->hasApiKey()) {
      return $this->fetchProfileViaApi($parsed["type"], $parsed["value"]);
    }

    if ($parsed["type"] !== "channel_id") {
      throw new SocialAuthException(
        "Para consultar un canal de YouTube por @handle se requiere configurar una API Key de YouTube Data API v3, o pasar el channel_id (UC...).",
        $this->name(),
      );
    }

    return $this->fetchProfileViaRss($parsed["value"]);
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $safeLimit = max(1, min(50, $limit));
    $parsed = $this->parseTarget($target);

    if ($parsed["type"] === "channel_id" && ($safeLimit <= 15 || !$this->hasApiKey())) {
      return $this->fetchFeedViaRss($parsed["value"], $safeLimit);
    }

    if (!$this->hasApiKey()) {
      throw new SocialAuthException(
        "Para leer el feed de YouTube por @handle sin channel_id (UC...) se requiere configurar una API Key.",
        $this->name(),
      );
    }

    $channelId = $parsed["type"] === "channel_id"
      ? $parsed["value"]
      : $this->resolveChannelIdByHandle($parsed["value"]);

    return $this->fetchFeedViaPlaylistApi($channelId, $safeLimit);
  }

  private function fetchProfileViaApi(string $targetType, string $value): SocialProfile
  {
    $params = [
      "part" => "snippet,statistics",
      "key" => (string) $this->apiKey,
    ];

    if ($targetType === "channel_id") {
      $params["id"] = $value;
    } else {
      $params["forHandle"] = ltrim($value, "@");
    }

    $url = "https://www.googleapis.com/youtube/v3/channels?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
    $data = $this->transport->getJson($url, [], ["www.googleapis.com"], $this->name());

    $item = $data["items"][0] ?? null;
    if (!is_array($item)) {
      throw new SocialException("No se encontró el canal de YouTube solicitado.", $this->name());
    }

    $snippet = isset($item["snippet"]) && is_array($item["snippet"]) ? $item["snippet"] : [];
    $stats = isset($item["statistics"]) && is_array($item["statistics"]) ? $item["statistics"] : [];
    $channelId = (string) ($item["id"] ?? $value);
    $customUrl = isset($snippet["customUrl"]) ? ltrim((string) $snippet["customUrl"], "@") : $channelId;
    $thumbnails = isset($snippet["thumbnails"]) && is_array($snippet["thumbnails"]) ? $snippet["thumbnails"] : [];
    $avatar = (string) ($thumbnails["high"]["url"] ?? $thumbnails["medium"]["url"] ?? $thumbnails["default"]["url"] ?? "");

    $hiddenSubscribers = (bool) ($stats["hiddenSubscriberCount"] ?? false);
    $subscribers = (!$hiddenSubscribers && isset($stats["subscriberCount"])) ? (int) $stats["subscriberCount"] : null;

    return new SocialProfile(
      network: $this->name(),
      id: $channelId,
      username: $customUrl,
      displayName: (string) ($snippet["title"] ?? $customUrl),
      bio: isset($snippet["description"]) && trim((string) $snippet["description"]) !== ""
        ? (string) $snippet["description"]
        : null,
      avatarUrl: $avatar !== "" ? $avatar : null,
      profileUrl: "https://www.youtube.com/channel/" . rawurlencode($channelId),
      verified: false,
      followersCount: $subscribers,
      followingCount: null,
      postsCount: isset($stats["videoCount"]) ? (int) $stats["videoCount"] : null,
      raw: $item,
    );
  }

  private function fetchProfileViaRss(string $channelId): SocialProfile
  {
    $url = "https://www.youtube.com/feeds/videos.xml?channel_id=" . rawurlencode($channelId);
    $raw = $this->transport->getRaw($url, [], ["www.youtube.com"], $this->name());
    $xml = SafeXmlParser::parse($raw, $this->name());

    $title = trim((string) ($xml->title ?: ($xml->author->name ?? $channelId)));
    $authorUri = trim((string) ($xml->author->uri ?? ("https://www.youtube.com/channel/" . rawurlencode($channelId))));

    return new SocialProfile(
      network: $this->name(),
      id: $channelId,
      username: $channelId,
      displayName: $title,
      bio: null,
      avatarUrl: null,
      profileUrl: $authorUri,
      verified: false,
      followersCount: null,
      followingCount: null,
      postsCount: isset($xml->entry) ? count($xml->entry) : null,
      raw: ["channelId" => $channelId, "source" => "rss"],
    );
  }

  /**
   * @return list<SocialPost>
   */
  private function fetchFeedViaRss(string $channelId, int $limit): array
  {
    $url = "https://www.youtube.com/feeds/videos.xml?channel_id=" . rawurlencode($channelId);
    $raw = $this->transport->getRaw($url, [], ["www.youtube.com"], $this->name());
    $xml = SafeXmlParser::parse($raw, $this->name());

    $channelName = trim((string) ($xml->author->name ?? $xml->title ?? $channelId));
    $posts = [];

    foreach ($xml->entry as $entry) {
      $yt = $entry->children(self::YT_NS);
      $mediaNs = $entry->children(self::MEDIA_NS);
      $mediaGroup = $mediaNs->group ?? null;

      $videoId = trim((string) ($yt->videoId ?? ""));
      $title = trim((string) $entry->title);
      $description = "";
      $thumbUrl = null;
      $views = null;
      $likes = null;

      if ($mediaGroup !== null) {
        $groupMedia = $mediaGroup->children(self::MEDIA_NS);
        $description = trim((string) ($groupMedia->description ?? ""));

        if (isset($groupMedia->thumbnail)) {
          $thumbAttrs = $groupMedia->thumbnail->attributes();
          if ($thumbAttrs !== null && isset($thumbAttrs["url"])) {
            $thumbUrl = trim((string) $thumbAttrs["url"]);
          }
        }

        if (isset($groupMedia->community)) {
          $community = $groupMedia->community->children(self::MEDIA_NS);
          if (isset($community->statistics)) {
            $statsAttrs = $community->statistics->attributes();
            if ($statsAttrs !== null && isset($statsAttrs["views"])) {
              $views = (int) $statsAttrs["views"];
            }
          }
          if (isset($community->starRating)) {
            $ratingAttrs = $community->starRating->attributes();
            if ($ratingAttrs !== null && isset($ratingAttrs["count"])) {
              $likes = (int) $ratingAttrs["count"];
            }
          }
        }
      }

      $videoUrl = $videoId !== ""
        ? "https://www.youtube.com/watch?v=" . rawurlencode($videoId)
        : $this->extractEntryLink($entry);

      $media = [];
      if ($videoUrl !== null) {
        $media[] = SocialMediaItem::video(
          url: $videoUrl,
          thumbnailUrl: $thumbUrl,
          altText: $title !== "" ? $title : null,
        );
      }

      $text = $description !== "" ? ($title . "\n\n" . $description) : $title;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $videoId !== "" ? $videoId : trim((string) $entry->id),
        authorHandle: $channelId,
        text: $text,
        media: $media,
        permalink: $videoUrl,
        publishedAt: SafeXmlParser::parseDate((string) ($entry->published ?: $entry->updated)),
        authorName: trim((string) ($entry->author->name ?? $channelName)),
        likesCount: $likes,
        commentsCount: null,
        sharesCount: null,
        viewsCount: $views,
        raw: [
          "videoId" => $videoId,
          "title" => $title,
          "source" => "rss",
        ],
      );

      if (count($posts) >= $limit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * @return list<SocialPost>
   */
  private function fetchFeedViaPlaylistApi(string $channelId, int $limit): array
  {
    $uploadsPlaylistId = str_starts_with($channelId, "UC")
      ? "UU" . substr($channelId, 2)
      : $channelId;

    $url = "https://www.googleapis.com/youtube/v3/playlistItems?" . http_build_query([
      "part" => "snippet",
      "playlistId" => $uploadsPlaylistId,
      "maxResults" => $limit,
      "key" => (string) $this->apiKey,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, [], ["www.googleapis.com"], $this->name());
    $items = isset($data["items"]) && is_array($data["items"]) ? $data["items"] : [];
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item) || !isset($item["snippet"]) || !is_array($item["snippet"])) {
        continue;
      }

      $snippet = $item["snippet"];
      $videoId = (string) ($snippet["resourceId"]["videoId"] ?? "");
      $title = (string) ($snippet["title"] ?? "");
      $description = (string) ($snippet["description"] ?? "");
      $thumbnails = isset($snippet["thumbnails"]) && is_array($snippet["thumbnails"]) ? $snippet["thumbnails"] : [];
      $thumb = (string) ($thumbnails["high"]["url"] ?? $thumbnails["medium"]["url"] ?? $thumbnails["default"]["url"] ?? "");
      $videoUrl = $videoId !== "" ? "https://www.youtube.com/watch?v=" . rawurlencode($videoId) : null;

      $media = $videoUrl !== null
        ? [SocialMediaItem::video($videoUrl, $thumb !== "" ? $thumb : null, $title !== "" ? $title : null)]
        : [];

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $videoId !== "" ? $videoId : (string) ($item["id"] ?? ""),
        authorHandle: $channelId,
        text: $description !== "" ? ($title . "\n\n" . $description) : $title,
        media: $media,
        permalink: $videoUrl,
        publishedAt: SafeXmlParser::parseDate(isset($snippet["publishedAt"]) ? (string) $snippet["publishedAt"] : null),
        authorName: isset($snippet["channelTitle"]) ? (string) $snippet["channelTitle"] : null,
        raw: $item,
      );

      if (count($posts) >= $limit) {
        break;
      }
    }

    return $posts;
  }

  private function resolveChannelIdByHandle(string $handle): string
  {
    $url = "https://www.googleapis.com/youtube/v3/channels?" . http_build_query([
      "part" => "id",
      "forHandle" => ltrim($handle, "@"),
      "key" => (string) $this->apiKey,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, [], ["www.googleapis.com"], $this->name());
    $channelId = $data["items"][0]["id"] ?? null;

    if (!is_string($channelId) || $channelId === "") {
      throw new SocialException("No se pudo resolver el channel_id para el handle de YouTube \"{$handle}\".", $this->name());
    }

    return $channelId;
  }

  private function extractEntryLink(\SimpleXMLElement $entry): ?string
  {
    foreach ($entry->link as $link) {
      $attrs = $link->attributes();
      if ($attrs !== null && isset($attrs["href"])) {
        $href = trim((string) $attrs["href"]);
        if ($href !== "") {
          return $href;
        }
      }
    }

    return null;
  }

  /**
   * @return array{type: 'channel_id'|'handle', value: string}
   */
  private function parseTarget(string $target): array
  {
    $trimmed = trim($target);
    if ($trimmed === "") {
      throw new SocialException("El channel_id o @handle de YouTube no puede estar vacío.", $this->name());
    }

    if (preg_match('#youtube\.com/channel/(UC[a-zA-Z0-9_-]+)#i', $trimmed, $matches) === 1) {
      return ["type" => "channel_id", "value" => $matches[1]];
    }

    if (preg_match('#youtube\.com/(@[a-zA-Z0-9._-]+)#i', $trimmed, $matches) === 1) {
      return ["type" => "handle", "value" => $matches[1]];
    }

    if (str_starts_with($trimmed, "UC") && strlen($trimmed) >= 16) {
      return ["type" => "channel_id", "value" => $trimmed];
    }

    return ["type" => "handle", "value" => "@" . ltrim($trimmed, "@")];
  }

  private function hasApiKey(): bool
  {
    return $this->apiKey !== null && trim($this->apiKey) !== "";
  }
}
