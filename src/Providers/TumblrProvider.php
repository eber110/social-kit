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
 * Proveedor oficial de Tumblr API v2 (`api.tumblr.com/v2`) con formato moderno NPF (Neue Post Format).
 *
 * Ideal para artistas, ilustradores y blogs visuales: lectura pública con API Key (o Bearer OAuth 2.0)
 * y publicación NPF de texto, imágenes y enlaces.
 */
final class TumblrProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.tumblr.com/oauth2/authorize";
  private const API_ORIGIN = "https://api.tumblr.com/v2";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $apiKey = null,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "tumblr";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: $this->apiKey !== null && trim($this->apiKey) !== "",
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: false,
      canPublishCarousel: true,
      maxChars: 4096,
      maxMedia: 10,
      supportsNativeSchedule: true,
      notes: "Tumblr API v2 con Neue Post Format (NPF): lectura pública por blog y publicación de texto/imágenes/enlaces.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.tumblr.com", "api.tumblr.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Tumblr para generar la URL OAuth 2.0.", $this->name());
    }

    $params = [
      "client_id" => $this->clientId,
      "response_type" => "code",
      "scope" => implode(" ", $scopes !== [] ? $scopes : ["basic", "write", "offline_access"]),
      "state" => $state,
      "redirect_uri" => $redirectUri,
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con Tumblr.", $this->name());
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/oauth2/token",
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "redirect_uri" => $redirectUri,
      ],
      [],
      ["api.tumblr.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para refrescar el token de Tumblr.", $this->name());
    }

    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de Tumblr no contiene refresh_token.", $this->name());
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/oauth2/token",
      [
        "grant_type" => "refresh_token",
        "refresh_token" => $token->refreshToken,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
      ],
      [],
      ["api.tumblr.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken, $token->externalAccountId);
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $blogId = $this->normalizeBlogIdentifier($target, $token);
    [$url, $headers] = $this->buildAuthRequest("/blog/" . rawurlencode($blogId) . "/info", [], $token);

    $resp = $this->transport->getJson($url, $headers, ["api.tumblr.com"], $this->name());
    $blog = isset($resp["response"]["blog"]) && is_array($resp["response"]["blog"]) ? $resp["response"]["blog"] : [];

    $name = (string) ($blog["name"] ?? $blogId);
    $avatar = null;
    if (isset($blog["avatar"][0]["url"]) && is_string($blog["avatar"][0]["url"])) {
      $avatar = $blog["avatar"][0]["url"];
    }

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($blog["uuid"] ?? $name),
      username: $name,
      displayName: (string) ($blog["title"] ?? $name),
      bio: isset($blog["description"]) ? SafeXmlParser::htmlToPlainText((string) $blog["description"]) : null,
      avatarUrl: $avatar,
      profileUrl: isset($blog["url"]) ? (string) $blog["url"] : ("https://{$name}.tumblr.com"),
      followersCount: isset($blog["followers"]) ? (int) $blog["followers"] : null,
      postsCount: isset($blog["posts"]) ? (int) $blog["posts"] : null,
      raw: $blog,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $blogId = $this->normalizeBlogIdentifier($target, $token);
    $safeLimit = max(1, min(20, $limit));
    [$url, $headers] = $this->buildAuthRequest(
      "/blog/" . rawurlencode($blogId) . "/posts",
      ["npf" => "true", "limit" => (string) $safeLimit],
      $token,
    );

    $resp = $this->transport->getJson($url, $headers, ["api.tumblr.com"], $this->name());
    $rawPosts = isset($resp["response"]["posts"]) && is_array($resp["response"]["posts"]) ? $resp["response"]["posts"] : [];
    $posts = [];

    foreach ($rawPosts as $rawPost) {
      if (!is_array($rawPost)) {
        continue;
      }

      $textParts = [];
      $media = [];
      $contentBlocks = isset($rawPost["content"]) && is_array($rawPost["content"]) ? $rawPost["content"] : [];

      foreach ($contentBlocks as $block) {
        if (!is_array($block)) {
          continue;
        }
        $blockType = (string) ($block["type"] ?? "");
        if ($blockType === "text" && isset($block["text"])) {
          $textParts[] = trim((string) $block["text"]);
        } elseif ($blockType === "image" && isset($block["media"][0]["url"])) {
          $first = $block["media"][0];
          $media[] = SocialMediaItem::image(
            url: (string) $first["url"],
            altText: isset($block["alt_text"]) ? (string) $block["alt_text"] : null,
            width: isset($first["width"]) ? (int) $first["width"] : null,
            height: isset($first["height"]) ? (int) $first["height"] : null,
          );
        }
      }

      $text = $textParts !== []
        ? implode("\n\n", array_filter($textParts))
        : (string) ($rawPost["summary"] ?? "");

      $publishedAt = isset($rawPost["timestamp"]) && is_numeric($rawPost["timestamp"])
        ? SafeXmlParser::parseDate("@" . (int) $rawPost["timestamp"])
        : SafeXmlParser::parseDate(isset($rawPost["date"]) ? (string) $rawPost["date"] : null);

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($rawPost["id_string"] ?? $rawPost["id"] ?? ""),
        authorHandle: (string) ($rawPost["blog_name"] ?? $blogId),
        text: $text,
        media: $media,
        permalink: isset($rawPost["post_url"]) ? (string) $rawPost["post_url"] : null,
        publishedAt: $publishedAt,
        likesCount: isset($rawPost["note_count"]) ? (int) $rawPost["note_count"] : null,
        raw: $rawPost,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $blogId = $this->normalizeBlogIdentifier((string) ($payload->extraOptions["blogIdentifier"] ?? ""), $token);
    $blocks = [];

    if ($payload->title !== null && trim($payload->title) !== "") {
      $blocks[] = [
        "type" => "text",
        "subtype" => "heading1",
        "text" => trim($payload->title),
      ];
    }

    if (trim($payload->text) !== "") {
      $blocks[] = [
        "type" => "text",
        "text" => $payload->text,
      ];
    }

    foreach (array_slice($payload->media, 0, 10) as $item) {
      if ($item->type === "image") {
        $blocks[] = [
          "type" => "image",
          "media" => [["url" => $item->url]],
          "alt_text" => $item->altText ?? "",
        ];
      }
    }

    if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "") {
      $blocks[] = [
        "type" => "link",
        "url" => trim($payload->linkUrl),
        "title" => $payload->title ?? trim($payload->linkUrl),
      ];
    }

    $body = [
      "content" => $blocks,
      "state" => $payload->scheduledAt !== null ? "queue" : "published",
    ];

    if ($payload->scheduledAt !== null) {
      $body["publish_on"] = $payload->scheduledAt->format(DateTimeImmutable::ATOM);
    }

    if (isset($payload->extraOptions["tags"]) && is_array($payload->extraOptions["tags"])) {
      $body["tags"] = implode(",", array_map("strval", $payload->extraOptions["tags"]));
    }

    $resp = $this->transport->postJson(
      self::API_ORIGIN . "/blog/" . rawurlencode($blogId) . "/posts",
      $body,
      ["Authorization" => "Bearer " . $token->accessToken],
      ["api.tumblr.com"],
      $this->name(),
    );

    $postId = isset($resp["response"]["id_string"])
      ? (string) $resp["response"]["id_string"]
      : (isset($resp["response"]["id"]) ? (string) $resp["response"]["id"] : null);

    return new PublishResult(
      network: $this->name(),
      status: $payload->scheduledAt !== null ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
      externalPostId: $postId,
      permalink: $postId !== null ? ("https://www.tumblr.com/" . rawurlencode($blogId) . "/" . rawurlencode($postId)) : null,
      raw: $resp,
    );
  }

  /**
   * @param array<string, string> $query
   * @return array{0: string, 1: array<string, string>}
   */
  private function buildAuthRequest(string $path, array $query, ?SocialToken $token): array
  {
    $headers = [];
    if ($token !== null && trim($token->accessToken) !== "") {
      $headers["Authorization"] = "Bearer " . $token->accessToken;
    } elseif ($this->apiKey !== null && trim($this->apiKey) !== "") {
      $query["api_key"] = $this->apiKey;
    } else {
      throw new SocialAuthException("Tumblr requiere apiKey o SocialToken OAuth 2.0.", $this->name());
    }

    $url = self::API_ORIGIN . $path;
    if ($query !== []) {
      $url .= "?" . http_build_query($query, "", "&", PHP_QUERY_RFC3986);
    }

    return [$url, $headers];
  }

  private function normalizeBlogIdentifier(string $target, ?SocialToken $token): string
  {
    $candidate = trim($target !== "" ? $target : (string) ($token?->externalAccountId ?? $token?->accountHandle ?? ""));
    if ($candidate === "") {
      throw new SocialException("Se requiere el nombre o dominio del blog de Tumblr.", $this->name());
    }

    return ltrim($candidate, "@");
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(
    array $data,
    ?string $fallbackRefresh = null,
    ?string $fallbackExternalId = null,
  ): SocialToken {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Tumblr no devolvió un access_token válido.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      refreshToken: isset($data["refresh_token"]) ? (string) $data["refresh_token"] : $fallbackRefresh,
      expiresAt: $expiresAt,
      externalAccountId: $fallbackExternalId,
    );
  }
}
