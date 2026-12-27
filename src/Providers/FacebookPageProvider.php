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
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Facebook Pages (Meta Graph API).
 *
 * Opera exclusivamente sobre **Páginas de Facebook** (Pages): rechaza perfiles personales
 * y Facebook Groups (eliminados permanentemente por Meta).
 */
final class FacebookPageProvider extends AbstractProvider
{
  private const GRAPH_ORIGIN = "https://graph.facebook.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $appId = null,
    private readonly ?string $appSecret = null,
    private readonly string $apiVersion = "v21.0",
  ) {
  }

  public function name(): string
  {
    return "facebook";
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
      canPublishCarousel: false,
      maxChars: 63206,
      maxMedia: 1,
      supportsNativeSchedule: true,
      notes: "Exclusivo para Facebook Pages con Page Access Token. No soporta perfiles personales ni Facebook Groups.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.facebook.com", "graph.facebook.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->appId === null || trim($this->appId) === "") {
      throw new SocialAuthException("Se requiere appId de Meta para autorizar Facebook Pages.", $this->name());
    }

    $defaultScopes = [
      "pages_show_list",
      "pages_read_engagement",
      "pages_manage_posts",
    ];

    $params = [
      "client_id" => $this->appId,
      "redirect_uri" => $redirectUri,
      "response_type" => "code",
      "scope" => implode(",", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
    ];

    return "https://www.facebook.com/" . trim($this->apiVersion, "/") . "/dialog/oauth?"
      . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->appId === null || $this->appSecret === null) {
      throw new SocialAuthException("Se requieren appId y appSecret para autenticar Facebook Pages.", $this->name());
    }

    $url = $this->graphUrl("/oauth/access_token", [
      "client_id" => $this->appId,
      "client_secret" => $this->appSecret,
      "redirect_uri" => $redirectUri,
      "code" => $code,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Meta no devolvió un access_token válido para Facebook.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      expiresAt: $expiresAt,
      meta: ["token_scope" => "user"],
    );
  }

  public function revokeToken(SocialToken $token): void
  {
    $this->transport->send(
      "DELETE",
      $this->graphUrl("/me/permissions", ["access_token" => $token->accessToken]),
      [],
      null,
      ["graph.facebook.com"],
      $this->name(),
    );
  }

  /**
   * Lista las Páginas administradas por el usuario autenticado junto con su Page Access Token listo para guardar.
   *
   * @return list<SocialToken>
   */
  public function listManagedPages(SocialToken $userToken): array
  {
    $url = $this->graphUrl("/me/accounts", [
      "fields" => "id,name,access_token,category",
      "access_token" => $userToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
    $pages = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $tokens = [];

    foreach ($pages as $page) {
      if (!is_array($page) || !isset($page["id"], $page["access_token"])) {
        continue;
      }

      $tokens[] = new SocialToken(
        network: $this->name(),
        accessToken: (string) $page["access_token"],
        externalAccountId: (string) $page["id"],
        accountHandle: isset($page["name"]) ? (string) $page["name"] : null,
        meta: [
          "token_scope" => "page",
          "category" => (string) ($page["category"] ?? ""),
        ],
      );
    }

    return $tokens;
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $pageId = $this->assertPageTarget($target, $validToken);

    $url = $this->graphUrl("/{$pageId}", [
      "fields" => "id,name,username,about,fan_count,followers_count,picture.type(large),link",
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
    $avatar = isset($data["picture"]["data"]["url"]) ? (string) $data["picture"]["data"]["url"] : null;
    $followers = isset($data["followers_count"])
      ? (int) $data["followers_count"]
      : (isset($data["fan_count"]) ? (int) $data["fan_count"] : null);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["id"] ?? $pageId),
      username: (string) ($data["username"] ?? $pageId),
      displayName: (string) ($data["name"] ?? $pageId),
      bio: isset($data["about"]) && trim((string) $data["about"]) !== "" ? (string) $data["about"] : null,
      avatarUrl: $avatar,
      profileUrl: isset($data["link"]) ? (string) $data["link"] : null,
      followersCount: $followers,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $pageId = $this->assertPageTarget($target, $validToken);
    $safeLimit = max(1, min(100, $limit));

    $url = $this->graphUrl("/{$pageId}/posts", [
      "fields" => "id,message,created_time,permalink_url,full_picture,shares,likes.summary(true),comments.summary(true)",
      "limit" => (string) $safeLimit,
      "access_token" => $validToken->accessToken,
    ]);

    $data = $this->transport->getJson($url, [], ["graph.facebook.com"], $this->name());
    $items = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $media = [];
      if (isset($item["full_picture"]) && is_string($item["full_picture"]) && $item["full_picture"] !== "") {
        $media[] = SocialMediaItem::image($item["full_picture"]);
      }

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($item["id"] ?? ""),
        authorHandle: $validToken->accountHandle ?? $pageId,
        text: (string) ($item["message"] ?? ""),
        media: $media,
        permalink: isset($item["permalink_url"]) ? (string) $item["permalink_url"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($item["created_time"]) ? (string) $item["created_time"] : null),
        likesCount: isset($item["likes"]["summary"]["total_count"]) ? (int) $item["likes"]["summary"]["total_count"] : null,
        commentsCount: isset($item["comments"]["summary"]["total_count"]) ? (int) $item["comments"]["summary"]["total_count"] : null,
        sharesCount: isset($item["shares"]["count"]) ? (int) $item["shares"]["count"] : null,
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
    $pageId = $this->assertPageTarget((string) ($payload->extraOptions["pageId"] ?? ""), $token);
    $media = $payload->media[0] ?? null;

    if ($media !== null && $media->type === "video") {
      $params = [
        "file_url" => $media->url,
        "description" => $payload->text,
        "title" => $payload->title,
        "access_token" => $token->accessToken,
      ];
      $data = $this->transport->postForm(
        $this->graphUrl("/{$pageId}/videos"),
        $params,
        [],
        ["graph.facebook.com"],
        $this->name(),
      );

      return new PublishResult(
        network: $this->name(),
        status: PublishResult::STATUS_PUBLISHED,
        externalPostId: isset($data["id"]) ? (string) $data["id"] : null,
        raw: $data,
      );
    }

    if ($media !== null && $media->type === "image") {
      $params = [
        "url" => $media->url,
        "caption" => $payload->text,
        "access_token" => $token->accessToken,
      ];
      if ($payload->scheduledAt !== null) {
        $params["published"] = "false";
        $params["scheduled_publish_time"] = (string) $payload->scheduledAt->getTimestamp();
      }

      $data = $this->transport->postForm(
        $this->graphUrl("/{$pageId}/photos"),
        $params,
        [],
        ["graph.facebook.com"],
        $this->name(),
      );

      return new PublishResult(
        network: $this->name(),
        status: $payload->scheduledAt !== null ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
        externalPostId: isset($data["post_id"]) ? (string) $data["post_id"] : (isset($data["id"]) ? (string) $data["id"] : null),
        raw: $data,
      );
    }

    $params = [
      "message" => $payload->text,
      "link" => $payload->linkUrl,
      "access_token" => $token->accessToken,
    ];
    if ($payload->scheduledAt !== null) {
      $params["published"] = "false";
      $params["scheduled_publish_time"] = (string) $payload->scheduledAt->getTimestamp();
    }

    $data = $this->transport->postForm(
      $this->graphUrl("/{$pageId}/feed"),
      $params,
      [],
      ["graph.facebook.com"],
      $this->name(),
    );

    return new PublishResult(
      network: $this->name(),
      status: $payload->scheduledAt !== null ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
      externalPostId: isset($data["id"]) ? (string) $data["id"] : null,
      raw: $data,
    );
  }

  private function assertPageTarget(string $target, SocialToken $token): string
  {
    $candidate = trim($target !== "" ? $target : (string) ($token->externalAccountId ?? ""));
    $lower = strtolower($candidate);

    if ($candidate === "" || $lower === "me" || str_starts_with($lower, "group:") || str_contains($lower, "groups/")) {
      throw new SocialCapabilityException(
        "FacebookPageProvider solo admite IDs de Facebook Pages (perfiles personales \"me\" y Facebook Groups no están soportados por Meta).",
        $this->name(),
      );
    }

    return rawurlencode($candidate);
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Facebook Pages requiere un Page Access Token válido.", $this->name());
    }

    return $token;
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
