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
 * Proveedor oficial de Bluesky (AT Protocol).
 *
 * Permite leer perfiles, seguidores y feeds públicos sin autenticación ni App Review
 * a través de `public.api.bsky.app`, y crear sesiones con App Password en cualquier PDS válido.
 */
final class BlueskyProvider extends AbstractProvider
{
  private const PUBLIC_API_ORIGIN = "https://public.api.bsky.app";
  private const DEFAULT_PDS_ORIGIN = "https://bsky.social";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly string $publicApiOrigin = self::PUBLIC_API_ORIGIN,
  ) {
  }

  public function name(): string
  {
    return "bluesky";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: true,
      canOEmbed: true,
      canPublishText: true,
      canPublishImage: true,
      canPublishCarousel: true,
      maxChars: 300,
      maxMedia: 4,
      notes: "Lectura pública sin auth vía AT Protocol y publicación con App Password (facets UTF-8, enlaces e imágenes vía uploadBlob).",
    );
  }

  public function allowedDomains(): array
  {
    $host = parse_url($this->publicApiOrigin, PHP_URL_HOST);

    return is_string($host) && $host !== "" ? [$host] : ["public.api.bsky.app"];
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $actor = $this->normalizeActor($target);
    $url = rtrim($this->publicApiOrigin, "/")
      . "/xrpc/app.bsky.actor.getProfile?actor="
      . rawurlencode($actor);

    $headers = $this->buildAuthHeaders($token);
    $data = $this->transport->getJson($url, $headers, $this->allowedDomains(), $this->name());

    $handle = (string) ($data["handle"] ?? $actor);
    $displayName = isset($data["displayName"]) && trim((string) $data["displayName"]) !== ""
      ? (string) $data["displayName"]
      : $handle;

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["did"] ?? $handle),
      username: $handle,
      displayName: $displayName,
      bio: isset($data["description"]) ? (string) $data["description"] : null,
      avatarUrl: isset($data["avatar"]) ? (string) $data["avatar"] : null,
      profileUrl: "https://bsky.app/profile/" . rawurlencode($handle),
      verified: false,
      followersCount: isset($data["followersCount"]) ? (int) $data["followersCount"] : null,
      followingCount: isset($data["followsCount"]) ? (int) $data["followsCount"] : null,
      postsCount: isset($data["postsCount"]) ? (int) $data["postsCount"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $actor = $this->normalizeActor($target);
    $safeLimit = max(1, min(100, $limit));

    $url = rtrim($this->publicApiOrigin, "/")
      . "/xrpc/app.bsky.feed.getAuthorFeed?"
      . http_build_query([
        "actor" => $actor,
        "limit" => $safeLimit,
        "filter" => "posts_no_replies",
      ], "", "&", PHP_QUERY_RFC3986);

    $headers = $this->buildAuthHeaders($token);
    $data = $this->transport->getJson($url, $headers, $this->allowedDomains(), $this->name());

    $items = isset($data["feed"]) && is_array($data["feed"]) ? $data["feed"] : [];
    $posts = [];

    foreach ($items as $entry) {
      if (!is_array($entry) || !isset($entry["post"]) || !is_array($entry["post"])) {
        continue;
      }

      $posts[] = $this->mapPost($entry["post"]);
      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * Crea una sesión autenticada en un PDS de Bluesky usando identificador (handle/email) y App Password.
   *
   * El token devuelto puede guardarse con `$social->connectToken("bluesky", $accountId, $token)`.
   */
  public function createSession(
    string $identifier,
    string $appPassword,
    string $pdsOrigin = self::DEFAULT_PDS_ORIGIN,
  ): SocialToken {
    $cleanIdentifier = ltrim(trim($identifier), "@");
    if ($cleanIdentifier === "" || trim($appPassword) === "") {
      throw new SocialException("El identificador y el App Password de Bluesky son obligatorios.", $this->name());
    }

    $origin = rtrim(trim($pdsOrigin), "/");
    $url = $origin . "/xrpc/com.atproto.server.createSession";

    // Si es un PDS federado se deja allowedDomains vacío para que UrlGuard aplique validación anti-SSRF.
    $allowedDomains = $origin === self::DEFAULT_PDS_ORIGIN ? ["bsky.social"] : [];

    $data = $this->transport->postJson(
      $url,
      [
        "identifier" => $cleanIdentifier,
        "password" => $appPassword,
      ],
      [],
      $allowedDomains,
      $this->name(),
    );

    $accessJwt = (string) ($data["accessJwt"] ?? "");
    if ($accessJwt === "") {
      throw new SocialException("Bluesky no devolvió un accessJwt válido al iniciar sesión.", $this->name());
    }

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessJwt,
      refreshToken: isset($data["refreshJwt"]) ? (string) $data["refreshJwt"] : null,
      externalAccountId: isset($data["did"]) ? (string) $data["did"] : null,
      accountHandle: isset($data["handle"]) ? (string) $data["handle"] : $cleanIdentifier,
      meta: [
        "pds" => $origin,
      ],
    );
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de Bluesky no contiene refreshJwt.", $this->name());
    }

    $pdsOrigin = $this->resolvePdsOrigin($token);
    $allowedDomains = $pdsOrigin === self::DEFAULT_PDS_ORIGIN ? ["bsky.social"] : [];

    $data = $this->transport->postJson(
      $pdsOrigin . "/xrpc/com.atproto.server.refreshSession",
      [],
      ["Authorization" => "Bearer " . $token->refreshToken],
      $allowedDomains,
      $this->name(),
    );

    $accessJwt = (string) ($data["accessJwt"] ?? "");
    if ($accessJwt === "") {
      throw new SocialAuthException("Bluesky no devolvió un accessJwt al refrescar la sesión.", $this->name());
    }

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessJwt,
      refreshToken: isset($data["refreshJwt"]) ? (string) $data["refreshJwt"] : $token->refreshToken,
      externalAccountId: isset($data["did"]) ? (string) $data["did"] : $token->externalAccountId,
      accountHandle: isset($data["handle"]) ? (string) $data["handle"] : $token->accountHandle,
      meta: array_merge($token->meta, ["pds" => $pdsOrigin]),
    );
  }

  /**
   * Publica un post en Bluesky (`app.bsky.feed.post`) generando facets UTF-8 para enlaces y hashtags.
   *
   * Para imágenes binarias, puede enviar `$payload->extraOptions["mediaBlobs"]` con entradas
   * `["bytes" => string, "mimeType" => "image/jpeg", "alt" => "..."]` que se suben vía `uploadBlob`.
   */
  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $repo = trim((string) ($token->externalAccountId ?? $token->accountHandle ?? ""));
    if ($repo === "") {
      throw new SocialAuthException(
        "El SocialToken de Bluesky debe incluir externalAccountId (DID) o accountHandle para publicar.",
        $this->name(),
      );
    }

    $pdsOrigin = $this->resolvePdsOrigin($token);
    $allowedDomains = $pdsOrigin === self::DEFAULT_PDS_ORIGIN ? ["bsky.social"] : [];
    $headers = ["Authorization" => "Bearer " . $token->accessToken];

    $record = [
      '$type' => "app.bsky.feed.post",
      "text" => $payload->text,
      "createdAt" => (new DateTimeImmutable())->format("Y-m-d\\TH:i:s\\Z"),
    ];

    $facets = $this->extractUtf8Facets($payload->text);
    if ($facets !== []) {
      $record["facets"] = $facets;
    }

    $embed = $this->buildPublishEmbed($payload, $pdsOrigin, $headers, $allowedDomains);
    if ($embed !== null) {
      $record["embed"] = $embed;
    }

    $data = $this->transport->postJson(
      $pdsOrigin . "/xrpc/com.atproto.repo.createRecord",
      [
        "repo" => $repo,
        "collection" => "app.bsky.feed.post",
        "record" => $record,
      ],
      $headers,
      $allowedDomains,
      $this->name(),
    );

    $uri = (string) ($data["uri"] ?? "");
    $cid = (string) ($data["cid"] ?? "");
    $rkey = $this->extractRkeyFromUri($uri);
    $handle = (string) ($token->accountHandle ?? $repo);
    $permalink = ($handle !== "" && $rkey !== null)
      ? "https://bsky.app/profile/" . rawurlencode($handle) . "/post/" . rawurlencode($rkey)
      : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $uri !== "" ? $uri : ($cid !== "" ? $cid : null),
      permalink: $permalink,
      raw: $data,
    );
  }

  /**
   * Detecta enlaces HTTPS y hashtags generando índices de bytes UTF-8 válidos para AT Protocol.
   *
   * @return list<array<string, mixed>>
   */
  public function extractUtf8Facets(string $text): array
  {
    $facets = [];

    if (preg_match_all('/https?:\/\/[^\s<>()]+/u', $text, $urlMatches, PREG_OFFSET_CAPTURE) > 0) {
      foreach ($urlMatches[0] as [$matchedUrl, $byteStart]) {
        $cleanUrl = rtrim($matchedUrl, ".,;:!?)");
        $facets[] = [
          "index" => [
            "byteStart" => (int) $byteStart,
            "byteEnd" => (int) $byteStart + strlen($cleanUrl),
          ],
          "features" => [[
            '$type' => "app.bsky.richtext.facet#link",
            "uri" => $cleanUrl,
          ]],
        ];
      }
    }

    if (preg_match_all('/(?:^|[\s])(#[\p{L}\p{N}_]+)/u', $text, $tagMatches, PREG_OFFSET_CAPTURE) > 0) {
      foreach ($tagMatches[1] as [$matchedTag, $byteStart]) {
        $tagName = ltrim($matchedTag, "#");
        $facets[] = [
          "index" => [
            "byteStart" => (int) $byteStart,
            "byteEnd" => (int) $byteStart + strlen($matchedTag),
          ],
          "features" => [[
            '$type' => "app.bsky.richtext.facet#tag",
            "tag" => $tagName,
          ]],
        ];
      }
    }

    return $facets;
  }

  /**
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   * @return array<string, mixed>|null
   */
  private function buildPublishEmbed(
    PublishPayload $payload,
    string $pdsOrigin,
    array $headers,
    array $allowedDomains,
  ): ?array {
    $mediaBlobs = $payload->extraOptions["mediaBlobs"] ?? null;
    if (is_array($mediaBlobs) && $mediaBlobs !== []) {
      $uploadedImages = [];
      foreach (array_slice($mediaBlobs, 0, 4) as $blobSpec) {
        if (!is_array($blobSpec) || !isset($blobSpec["bytes"]) || !is_string($blobSpec["bytes"])) {
          continue;
        }
        $mimeType = (string) ($blobSpec["mimeType"] ?? "image/jpeg");
        $response = $this->transport->send(
          "POST",
          $pdsOrigin . "/xrpc/com.atproto.repo.uploadBlob",
          array_merge($headers, ["Content-Type" => $mimeType, "Accept" => "application/json"]),
          $blobSpec["bytes"],
          $allowedDomains,
          $this->name(),
        );
        $decoded = json_decode((string) $response->getBody(), true);
        if (is_array($decoded) && isset($decoded["blob"]) && is_array($decoded["blob"])) {
          $uploadedImages[] = [
            "alt" => (string) ($blobSpec["alt"] ?? ""),
            "image" => $decoded["blob"],
          ];
        }
      }

      if ($uploadedImages !== []) {
        return [
          '$type' => "app.bsky.embed.images",
          "images" => $uploadedImages,
        ];
      }
    }

    if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "") {
      return [
        '$type' => "app.bsky.embed.external",
        "external" => [
          "uri" => trim($payload->linkUrl),
          "title" => (string) ($payload->title ?? trim($payload->linkUrl)),
          "description" => (string) ($payload->extraOptions["linkDescription"] ?? ""),
        ],
      ];
    }

    return null;
  }

  private function resolvePdsOrigin(SocialToken $token): string
  {
    $pds = isset($token->meta["pds"]) && is_string($token->meta["pds"]) && trim($token->meta["pds"]) !== ""
      ? trim($token->meta["pds"])
      : self::DEFAULT_PDS_ORIGIN;

    return rtrim($pds, "/");
  }

  /**
   * @param array<string, mixed> $post
   */
  private function mapPost(array $post): SocialPost
  {
    $author = isset($post["author"]) && is_array($post["author"]) ? $post["author"] : [];
    $record = isset($post["record"]) && is_array($post["record"]) ? $post["record"] : [];
    $uri = (string) ($post["uri"] ?? "");
    $handle = (string) ($author["handle"] ?? "");
    $displayName = isset($author["displayName"]) && trim((string) $author["displayName"]) !== ""
      ? (string) $author["displayName"]
      : ($handle !== "" ? $handle : null);

    $rkey = $this->extractRkeyFromUri($uri);
    $permalink = ($handle !== "" && $rkey !== null)
      ? "https://bsky.app/profile/" . rawurlencode($handle) . "/post/" . rawurlencode($rkey)
      : null;

    $dateRaw = isset($record["createdAt"]) ? (string) $record["createdAt"] : (isset($post["indexedAt"]) ? (string) $post["indexedAt"] : null);
    $repostCount = isset($post["repostCount"]) ? (int) $post["repostCount"] : 0;
    $quoteCount = isset($post["quoteCount"]) ? (int) $post["quoteCount"] : 0;
    $shares = (isset($post["repostCount"]) || isset($post["quoteCount"])) ? ($repostCount + $quoteCount) : null;

    $media = [];
    if (isset($post["embed"]) && is_array($post["embed"])) {
      $media = $this->extractEmbedMedia($post["embed"]);
    }

    return new SocialPost(
      network: $this->name(),
      id: (string) ($post["cid"] ?? $uri),
      authorHandle: $handle,
      text: (string) ($record["text"] ?? ""),
      media: $media,
      permalink: $permalink,
      publishedAt: SafeXmlParser::parseDate($dateRaw),
      authorName: $displayName,
      likesCount: isset($post["likeCount"]) ? (int) $post["likeCount"] : null,
      commentsCount: isset($post["replyCount"]) ? (int) $post["replyCount"] : null,
      sharesCount: $shares,
      viewsCount: null,
      raw: $post,
    );
  }

  /**
   * @param array<string, mixed> $embed
   * @return list<SocialMediaItem>
   */
  private function extractEmbedMedia(array $embed): array
  {
    $type = (string) ($embed['$type'] ?? "");
    $items = [];

    if ($type === "app.bsky.embed.recordWithMedia#view" && isset($embed["media"]) && is_array($embed["media"])) {
      return $this->extractEmbedMedia($embed["media"]);
    }

    if (isset($embed["images"]) && is_array($embed["images"])) {
      foreach ($embed["images"] as $img) {
        if (!is_array($img)) {
          continue;
        }
        $url = (string) ($img["fullsize"] ?? $img["thumb"] ?? "");
        if ($url === "") {
          continue;
        }
        $aspect = isset($img["aspectRatio"]) && is_array($img["aspectRatio"]) ? $img["aspectRatio"] : [];
        $items[] = new SocialMediaItem(
          type: "image",
          url: $url,
          thumbnailUrl: isset($img["thumb"]) ? (string) $img["thumb"] : $url,
          altText: isset($img["alt"]) && (string) $img["alt"] !== "" ? (string) $img["alt"] : null,
          width: isset($aspect["width"]) ? (int) $aspect["width"] : null,
          height: isset($aspect["height"]) ? (int) $aspect["height"] : null,
        );
      }
      return $items;
    }

    if ($type === "app.bsky.embed.video#view") {
      $playlist = (string) ($embed["playlist"] ?? "");
      $thumb = isset($embed["thumbnail"]) ? (string) $embed["thumbnail"] : null;
      if ($playlist !== "" || $thumb !== null) {
        $items[] = SocialMediaItem::video(
          url: $playlist !== "" ? $playlist : (string) $thumb,
          thumbnailUrl: $thumb,
          altText: isset($embed["alt"]) && (string) $embed["alt"] !== "" ? (string) $embed["alt"] : null,
        );
      }
      return $items;
    }

    if (isset($embed["external"]) && is_array($embed["external"])) {
      $ext = $embed["external"];
      $uri = (string) ($ext["uri"] ?? "");
      if ($uri !== "") {
        $items[] = SocialMediaItem::link(
          url: $uri,
          thumbnailUrl: isset($ext["thumb"]) ? (string) $ext["thumb"] : null,
          altText: isset($ext["title"]) ? (string) $ext["title"] : null,
        );
      }
    }

    return $items;
  }

  private function extractRkeyFromUri(string $uri): ?string
  {
    if ($uri === "") {
      return null;
    }

    $parts = explode("/", $uri);
    $last = end($parts);

    return is_string($last) && $last !== "" ? $last : null;
  }

  private function normalizeActor(string $target): string
  {
    $trimmed = trim($target);
    if (str_starts_with($trimmed, "https://bsky.app/profile/")) {
      $path = substr($trimmed, strlen("https://bsky.app/profile/"));
      $segments = explode("/", trim($path, "/"));
      $trimmed = $segments[0] ?? "";
    }

    $actor = ltrim(trim($trimmed), "@");
    if ($actor === "") {
      throw new SocialException("El handle o DID de Bluesky no puede estar vacío.", $this->name());
    }

    return $actor;
  }

  /**
   * @return array<string, string>
   */
  private function buildAuthHeaders(?SocialToken $token): array
  {
    if ($token === null || $token->accessToken === "") {
      return [];
    }

    return ["Authorization" => "Bearer " . $token->accessToken];
  }
}
