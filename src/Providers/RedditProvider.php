<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Reddit Data API (`oauth.reddit.com`) con User-Agent descriptivo obligatorio.
 *
 * Aviso de licencia: el acceso gratuito a la API de Reddit aplica únicamente a usos no comerciales;
 * aplicaciones comerciales requieren licencia comercial directa con Reddit.
 */
final class RedditProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.reddit.com/api/v1/authorize";
  private const TOKEN_URL = "https://www.reddit.com/api/v1/access_token";
  private const REVOKE_URL = "https://www.reddit.com/api/v1/revoke_token";
  private const API_ORIGIN = "https://oauth.reddit.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
    private readonly string $appUserAgent = "php:eber110.socialkit:v1.0 (by /u/eber110)",
  ) {
  }

  public function name(): string
  {
    return "reddit";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: false,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: false,
      canPublishVideo: false,
      canPublishCarousel: false,
      maxChars: 40000,
      maxMedia: 0,
      notes: "Reddit Data API OAuth 2.0 con User-Agent obligatorio. Acceso gratuito limitado a uso no comercial.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.reddit.com", "oauth.reddit.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Reddit para generar la URL OAuth.", $this->name());
    }

    $params = [
      "client_id" => $this->clientId,
      "response_type" => "code",
      "state" => $state,
      "redirect_uri" => $redirectUri,
      "duration" => "permanent",
      "scope" => implode(" ", $scopes !== [] ? $scopes : ["identity", "read", "submit"]),
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "redirect_uri" => $redirectUri,
      ],
      [
        "Authorization" => $this->buildBasicAuthHeader(),
        "User-Agent" => $this->appUserAgent,
      ],
      ["www.reddit.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de Reddit no contiene refresh_token.", $this->name());
    }

    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "grant_type" => "refresh_token",
        "refresh_token" => $token->refreshToken,
      ],
      [
        "Authorization" => $this->buildBasicAuthHeader(),
        "User-Agent" => $this->appUserAgent,
      ],
      ["www.reddit.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken);
  }

  public function revokeToken(SocialToken $token): void
  {
    $this->transport->postForm(
      self::REVOKE_URL,
      ["token" => $token->accessToken],
      [
        "Authorization" => $this->buildBasicAuthHeader(),
        "User-Agent" => $this->appUserAgent,
      ],
      ["www.reddit.com"],
      $this->name(),
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $clean = ltrim(trim($target), "u/");

    if ($clean === "" || strtolower($clean) === "me") {
      $user = $this->transport->getJson(
        self::API_ORIGIN . "/api/v1/me",
        $this->buildHeaders($validToken),
        ["oauth.reddit.com"],
        $this->name(),
      );
    } else {
      $resp = $this->transport->getJson(
        self::API_ORIGIN . "/user/" . rawurlencode($clean) . "/about",
        $this->buildHeaders($validToken),
        ["oauth.reddit.com"],
        $this->name(),
      );
      $user = isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
    }

    $name = (string) ($user["name"] ?? $clean);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($user["id"] ?? $name),
      username: $name,
      displayName: (string) ($user["subreddit"]["title"] ?? $name),
      bio: isset($user["subreddit"]["public_description"]) && trim((string) $user["subreddit"]["public_description"]) !== ""
        ? (string) $user["subreddit"]["public_description"]
        : null,
      avatarUrl: isset($user["icon_img"]) ? (string) $user["icon_img"] : null,
      profileUrl: $name !== "" ? ("https://www.reddit.com/user/" . rawurlencode($name)) : null,
      verified: (bool) ($user["verified"] ?? false),
      followersCount: isset($user["subreddit"]["subscribers"]) ? (int) $user["subreddit"]["subscribers"] : null,
      raw: $user,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $safeLimit = max(1, min(100, $limit));
    $trimmed = trim($target);

    if (str_starts_with(strtolower($trimmed), "r/")) {
      $subreddit = substr($trimmed, 2);
      $path = "/r/" . rawurlencode($subreddit) . "/new";
    } else {
      $user = ltrim($trimmed, "u/");
      $path = "/user/" . rawurlencode($user) . "/submitted";
    }

    $resp = $this->transport->getJson(
      self::API_ORIGIN . $path . "?limit=" . $safeLimit,
      $this->buildHeaders($validToken),
      ["oauth.reddit.com"],
      $this->name(),
    );

    $children = isset($resp["data"]["children"]) && is_array($resp["data"]["children"]) ? $resp["data"]["children"] : [];
    $posts = [];

    foreach ($children as $child) {
      $item = isset($child["data"]) && is_array($child["data"]) ? $child["data"] : null;
      if ($item === null) {
        continue;
      }

      $title = trim((string) ($item["title"] ?? ""));
      $body = trim((string) ($item["selftext"] ?? ""));
      $text = $body !== "" ? "{$title}\n\n{$body}" : $title;
      $permalink = isset($item["permalink"]) ? ("https://www.reddit.com" . (string) $item["permalink"]) : null;
      $publishedAt = isset($item["created_utc"]) && is_numeric($item["created_utc"])
        ? SafeXmlParser::parseDate("@" . (int) $item["created_utc"])
        : null;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($item["name"] ?? $item["id"] ?? ""),
        authorHandle: (string) ($item["author"] ?? $trimmed),
        text: $text,
        permalink: $permalink,
        publishedAt: $publishedAt,
        likesCount: isset($item["ups"]) ? (int) $item["ups"] : null,
        commentsCount: isset($item["num_comments"]) ? (int) $item["num_comments"] : null,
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
    $subreddit = trim((string) ($payload->boardId ?? $payload->extraOptions["subreddit"] ?? ""));
    $subreddit = preg_replace('/^r\//i', "", $subreddit) ?? $subreddit;
    if ($subreddit === "") {
      throw new SocialCapabilityException("Reddit requiere indicar el subreddit en boardId o extraOptions['subreddit'].", $this->name());
    }

    $title = trim((string) ($payload->title ?? ""));
    if ($title === "") {
      $title = substr(trim($payload->text), 0, 300);
    }

    $isLink = $payload->linkUrl !== null && trim($payload->linkUrl) !== "";
    $params = [
      "api_type" => "json",
      "sr" => $subreddit,
      "title" => $title,
      "kind" => $isLink ? "link" : "self",
      "resubmit" => "true",
    ];

    if ($isLink) {
      $params["url"] = trim((string) $payload->linkUrl);
    } else {
      $params["text"] = $payload->text;
    }

    $resp = $this->transport->postForm(
      self::API_ORIGIN . "/api/submit",
      $params,
      $this->buildHeaders($token),
      ["oauth.reddit.com"],
      $this->name(),
    );

    $errors = $resp["json"]["errors"] ?? [];
    if (is_array($errors) && $errors !== []) {
      throw new SocialException("Reddit rechazó la publicación: " . json_encode($errors), $this->name(), $resp);
    }

    $data = isset($resp["json"]["data"]) && is_array($resp["json"]["data"]) ? $resp["json"]["data"] : [];

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: isset($data["name"]) ? (string) $data["name"] : (isset($data["id"]) ? (string) $data["id"] : null),
      permalink: isset($data["url"]) ? (string) $data["url"] : null,
      raw: $resp,
    );
  }

  /**
   * @return array<string, string>
   */
  private function buildHeaders(SocialToken $token): array
  {
    return [
      "Authorization" => "Bearer " . $token->accessToken,
      "User-Agent" => $this->appUserAgent,
    ];
  }

  private function buildBasicAuthHeader(): string
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con Reddit.", $this->name());
    }

    return "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret);
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Reddit requiere un SocialToken OAuth 2.0 válido.", $this->name());
    }

    return $token;
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(array $data, ?string $fallbackRefresh = null): SocialToken
  {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Reddit no devolvió un access_token válido.", $this->name());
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
}
