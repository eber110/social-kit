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
use Eber110\SocialKit\Exceptions\SocialBudgetException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Security\CostGuard;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de X (Twitter) API v2 (`https://api.x.com/2`) con OAuth 2.0 PKCE y `CostGuard` obligatorio.
 *
 * Protege contra sobrecostos del modelo Pay-Per-Use de X:
 * - Post estándar: ~\$0.015 USD; post con enlace (*link tax*): ~\$0.200 USD (requiere confirmación explícita o `allowLinkTax: true`).
 * - Lectura de perfil: ~\$0.010 USD; lectura de posts: ~\$0.005 USD por post.
 */
final class XProvider extends AbstractProvider
{
  public const COST_POST_USD = 0.015;
  public const COST_POST_WITH_LINK_USD = 0.200;
  public const COST_PROFILE_USD = 0.010;
  public const COST_READ_POST_USD = 0.005;

  private const AUTH_URL = "https://x.com/i/oauth2/authorize";
  private const API_ORIGIN = "https://api.x.com/2";

  private readonly CostGuard $costGuard;

  public function __construct(
    private readonly PsrHttpTransport $transport,
    ?CostGuard $costGuard = null,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
    private readonly bool $allowLinkTax = false,
  ) {
    $this->costGuard = $costGuard ?? new CostGuard();
  }

  public function name(): string
  {
    return "x";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: true,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: false,
      canPublishCarousel: true,
      maxChars: 280,
      maxMedia: 4,
      hasPerCallCost: true,
      notes: "X API v2 Pay-Per-Use protegida con CostGuard y guardia contra link tax (posts con enlace cuestan ~USD 0.200 vs 0.015).",
    );
  }

  public function allowedDomains(): array
  {
    return ["x.com", "api.x.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de X para generar la URL OAuth 2.0 PKCE.", $this->name());
    }

    if ($codeChallenge === null || trim($codeChallenge) === "") {
      throw new SocialAuthException("X API v2 exige PKCE (codeChallenge S256) para autorización OAuth 2.0.", $this->name());
    }

    $defaultScopes = ["tweet.read", "tweet.write", "users.read", "offline.access"];
    $params = [
      "response_type" => "code",
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "scope" => implode(" ", $scopes !== [] ? $scopes : $defaultScopes),
      "state" => $state,
      "code_challenge" => $codeChallenge,
      "code_challenge_method" => "S256",
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de X para intercambiar el código OAuth.", $this->name());
    }

    $headers = [];
    if ($this->clientSecret !== null && trim($this->clientSecret) !== "") {
      $headers["Authorization"] = "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret);
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/oauth2/token",
      [
        "code" => $code,
        "grant_type" => "authorization_code",
        "client_id" => $this->clientId,
        "redirect_uri" => $redirectUri,
        "code_verifier" => $codeVerifier,
      ],
      $headers,
      ["api.x.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de X para refrescar el token.", $this->name());
    }

    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de X no posee refresh_token (asegura el scope offline.access).", $this->name());
    }

    $headers = [];
    if ($this->clientSecret !== null && trim($this->clientSecret) !== "") {
      $headers["Authorization"] = "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret);
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/oauth2/token",
      [
        "refresh_token" => $token->refreshToken,
        "grant_type" => "refresh_token",
        "client_id" => $this->clientId,
      ],
      $headers,
      ["api.x.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken, $token->externalAccountId);
  }

  public function revokeToken(SocialToken $token): void
  {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de X para revocar el token.", $this->name());
    }

    $headers = [];
    if ($this->clientSecret !== null && trim($this->clientSecret) !== "") {
      $headers["Authorization"] = "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret);
    }

    $this->transport->postForm(
      self::API_ORIGIN . "/oauth2/revoke",
      [
        "token" => $token->accessToken,
        "client_id" => $this->clientId,
      ],
      $headers,
      ["api.x.com"],
      $this->name(),
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $this->costGuard->assertWithinBudget($this->name(), self::COST_PROFILE_USD);

    $clean = ltrim(trim($target), "@");
    $endpoint = ($clean === "" || strtolower($clean) === "me")
      ? self::API_ORIGIN . "/users/me"
      : self::API_ORIGIN . "/users/by/username/" . rawurlencode($clean);

    $url = $endpoint . "?user.fields=" . rawurlencode("id,name,username,description,profile_image_url,verified,public_metrics");
    $resp = $this->transport->getJson(
      $url,
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["api.x.com"],
      $this->name(),
    );
    $this->costGuard->record($this->name(), self::COST_PROFILE_USD);

    $user = isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
    $username = (string) ($user["username"] ?? $clean);
    $metrics = isset($user["public_metrics"]) && is_array($user["public_metrics"]) ? $user["public_metrics"] : [];

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($user["id"] ?? $validToken->externalAccountId ?? ""),
      username: $username,
      displayName: (string) ($user["name"] ?? $username),
      bio: isset($user["description"]) && trim((string) $user["description"]) !== "" ? (string) $user["description"] : null,
      avatarUrl: isset($user["profile_image_url"]) ? (string) $user["profile_image_url"] : null,
      profileUrl: $username !== "" ? ("https://x.com/" . rawurlencode($username)) : null,
      verified: (bool) ($user["verified"] ?? false),
      followersCount: isset($metrics["followers_count"]) ? (int) $metrics["followers_count"] : null,
      followingCount: isset($metrics["following_count"]) ? (int) $metrics["following_count"] : null,
      postsCount: isset($metrics["tweet_count"]) ? (int) $metrics["tweet_count"] : null,
      raw: $user,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $safeLimit = max(5, min(100, $limit));
    $estimated = self::COST_READ_POST_USD * $safeLimit;
    $this->costGuard->assertWithinBudget($this->name(), $estimated);

    $userId = trim($target !== "" && strtolower($target) !== "me" ? $target : (string) ($validToken->externalAccountId ?? ""));
    if ($userId === "") {
      throw new SocialException("Se requiere el ID numérico de usuario de X (o externalAccountId en el token) para leer el timeline.", $this->name());
    }

    $url = self::API_ORIGIN . "/users/" . rawurlencode($userId) . "/tweets?" . http_build_query([
      "max_results" => (string) $safeLimit,
      "tweet.fields" => "created_at,public_metrics,author_id",
    ], "", "&", PHP_QUERY_RFC3986);

    $resp = $this->transport->getJson(
      $url,
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["api.x.com"],
      $this->name(),
    );

    $tweets = isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
    $this->costGuard->record($this->name(), self::COST_READ_POST_USD * max(1, count($tweets)));

    $posts = [];
    foreach ($tweets as $tweet) {
      if (!is_array($tweet)) {
        continue;
      }

      $id = (string) ($tweet["id"] ?? "");
      $metrics = isset($tweet["public_metrics"]) && is_array($tweet["public_metrics"]) ? $tweet["public_metrics"] : [];
      $handle = $validToken->accountHandle ?? $userId;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $id,
        authorHandle: $handle,
        text: (string) ($tweet["text"] ?? ""),
        permalink: $id !== "" ? ("https://x.com/i/web/status/" . rawurlencode($id)) : null,
        publishedAt: SafeXmlParser::parseDate(isset($tweet["created_at"]) ? (string) $tweet["created_at"] : null),
        likesCount: isset($metrics["like_count"]) ? (int) $metrics["like_count"] : null,
        commentsCount: isset($metrics["reply_count"]) ? (int) $metrics["reply_count"] : null,
        sharesCount: isset($metrics["retweet_count"]) ? (int) $metrics["retweet_count"] : null,
        viewsCount: isset($metrics["impression_count"]) ? (int) $metrics["impression_count"] : null,
        raw: $tweet,
      );

      if (count($posts) >= $limit) {
        break;
      }
    }

    return $posts;
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $hasLinks = $payload->hasLinks();
    $estimatedCost = $hasLinks ? self::COST_POST_WITH_LINK_USD : self::COST_POST_USD;

    if ($hasLinks && !$this->allowLinkTax && ($payload->extraOptions["confirmLinkTax"] ?? false) !== true) {
      throw new SocialBudgetException(
        "El post para X contiene un enlace y activa el recargo Pay-Per-Use (~\$0.200 USD frente a \$0.015 USD). Configura allowLinkTax: true o extraOptions['confirmLinkTax'] = true para autorizarlo.",
        $this->name(),
        ["estimatedUsd" => $estimatedCost],
      );
    }

    $this->costGuard->assertWithinBudget($this->name(), $estimatedCost);

    $text = trim($payload->text);
    if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "" && !str_contains($text, trim($payload->linkUrl))) {
      $text = trim($text . " " . trim($payload->linkUrl));
    }

    $body = ["text" => $text];
    if (isset($payload->extraOptions["mediaIds"]) && is_array($payload->extraOptions["mediaIds"]) && $payload->extraOptions["mediaIds"] !== []) {
      $body["media"] = [
        "media_ids" => array_values(array_map("strval", $payload->extraOptions["mediaIds"])),
      ];
    }

    if (isset($payload->extraOptions["replyToTweetId"]) && is_string($payload->extraOptions["replyToTweetId"])) {
      $body["reply"] = ["in_reply_to_tweet_id" => $payload->extraOptions["replyToTweetId"]];
    }

    $resp = $this->transport->postJson(
      self::API_ORIGIN . "/tweets",
      $body,
      ["Authorization" => "Bearer " . $token->accessToken],
      ["api.x.com"],
      $this->name(),
    );

    $this->costGuard->record($this->name(), $estimatedCost);
    $tweetId = isset($resp["data"]["id"]) ? (string) $resp["data"]["id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $tweetId,
      permalink: $tweetId !== null ? ("https://x.com/i/web/status/" . rawurlencode($tweetId)) : null,
      costEstimateUsd: $estimatedCost,
      raw: $resp,
    );
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("X API v2 requiere un SocialToken OAuth 2.0 válido.", $this->name());
    }

    return $token;
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(
    array $data,
    ?string $fallbackRefresh = null,
    ?string $fallbackUserId = null,
  ): SocialToken {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("X no devolvió un access_token válido.", $this->name());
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
      externalAccountId: $fallbackUserId,
    );
  }
}
