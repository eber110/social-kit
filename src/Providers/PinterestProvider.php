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
 * Proveedor oficial de Pinterest API v5 (`api.pinterest.com/v5` y sandbox Trial).
 *
 * Soporta OAuth 2.0 (tokens de 30 días + refresh de 60 días), listado de tableros (`listBoards()`),
 * lectura de perfil/pines y publicación de pines con enlace e imagen (`POST /v5/pins`).
 */
final class PinterestProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.pinterest.com/oauth/";
  private const PROD_ORIGIN = "https://api.pinterest.com";
  private const SANDBOX_ORIGIN = "https://api-sandbox.pinterest.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
    private readonly bool $sandbox = false,
  ) {
  }

  public function name(): string
  {
    return "pinterest";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: false,
      canPublishImage: true,
      canPublishVideo: false,
      canPublishCarousel: false,
      maxChars: 500,
      maxMedia: 1,
      notes: $this->sandbox
        ? "Pinterest API v5 en modo Sandbox (Trial Access). Publicación requiere boardId e imagen."
        : "Pinterest API v5 (Standard Access). Publicación requiere boardId e imagen.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.pinterest.com", "api.pinterest.com", "api-sandbox.pinterest.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Pinterest para generar la URL OAuth.", $this->name());
    }

    $defaultScopes = ["user_accounts:read", "boards:read", "pins:read", "pins:write"];
    $params = [
      "client_id" => $this->clientId,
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
    $basicAuth = $this->buildBasicAuthHeader();

    $data = $this->transport->postForm(
      $this->apiOrigin() . "/v5/oauth/token",
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "redirect_uri" => $redirectUri,
      ],
      ["Authorization" => $basicAuth],
      [$this->apiHost()],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de Pinterest no contiene refresh_token.", $this->name());
    }

    $data = $this->transport->postForm(
      $this->apiOrigin() . "/v5/oauth/token",
      [
        "grant_type" => "refresh_token",
        "refresh_token" => $token->refreshToken,
      ],
      ["Authorization" => $this->buildBasicAuthHeader()],
      [$this->apiHost()],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken);
  }

  /**
   * Lista los tableros disponibles de la cuenta para obtener el `boardId` requerido al publicar pines.
   *
   * @return list<array{id: string, name: string, privacy: string}>
   */
  public function listBoards(SocialToken $token, int $pageSize = 25): array
  {
    $url = $this->apiOrigin() . "/v5/boards?page_size=" . max(1, min(100, $pageSize));
    $data = $this->transport->getJson(
      $url,
      ["Authorization" => "Bearer " . $token->accessToken],
      [$this->apiHost()],
      $this->name(),
    );

    $items = isset($data["items"]) && is_array($data["items"]) ? $data["items"] : [];
    $boards = [];

    foreach ($items as $board) {
      if (!is_array($board) || !isset($board["id"])) {
        continue;
      }

      $boards[] = [
        "id" => (string) $board["id"],
        "name" => (string) ($board["name"] ?? ""),
        "privacy" => (string) ($board["privacy"] ?? "PUBLIC"),
      ];
    }

    return $boards;
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $data = $this->transport->getJson(
      $this->apiOrigin() . "/v5/user_account",
      ["Authorization" => "Bearer " . $validToken->accessToken],
      [$this->apiHost()],
      $this->name(),
    );

    $username = (string) ($data["username"] ?? $target);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["id"] ?? $username),
      username: $username,
      displayName: (string) ($data["business_name"] ?? $username),
      bio: isset($data["about"]) && trim((string) $data["about"]) !== "" ? (string) $data["about"] : null,
      avatarUrl: isset($data["profile_image"]) ? (string) $data["profile_image"] : null,
      profileUrl: $username !== "" ? ("https://www.pinterest.com/" . rawurlencode($username) . "/") : null,
      followersCount: isset($data["follower_count"]) ? (int) $data["follower_count"] : null,
      followingCount: isset($data["following_count"]) ? (int) $data["following_count"] : null,
      postsCount: isset($data["pin_count"]) ? (int) $data["pin_count"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $safeLimit = max(1, min(100, $limit));
    $trimmed = trim($target);

    $path = ($trimmed !== "" && strtolower($trimmed) !== "me")
      ? "/v5/boards/" . rawurlencode($trimmed) . "/pins"
      : "/v5/pins";

    $data = $this->transport->getJson(
      $this->apiOrigin() . $path . "?page_size=" . $safeLimit,
      ["Authorization" => "Bearer " . $validToken->accessToken],
      [$this->apiHost()],
      $this->name(),
    );

    $items = isset($data["items"]) && is_array($data["items"]) ? $data["items"] : [];
    $posts = [];

    foreach ($items as $pin) {
      if (!is_array($pin)) {
        continue;
      }

      $pinId = (string) ($pin["id"] ?? "");
      $title = trim((string) ($pin["title"] ?? ""));
      $desc = trim((string) ($pin["description"] ?? ""));
      $text = $title !== "" && $desc !== "" ? "{$title}\n\n{$desc}" : ($title !== "" ? $title : $desc);

      $imageUrl = (string) ($pin["media"]["images"]["600x"]["url"]
        ?? $pin["media"]["images"]["originals"]["url"]
        ?? $pin["media"]["images"]["400x300"]["url"]
        ?? "");

      $media = $imageUrl !== ""
        ? [SocialMediaItem::image($imageUrl, isset($pin["alt_text"]) ? (string) $pin["alt_text"] : null)]
        : [];

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $pinId,
        authorHandle: (string) ($pin["board_owner"]["username"] ?? $validToken->accountHandle ?? "pinterest"),
        text: $text,
        media: $media,
        permalink: $pinId !== "" ? ("https://www.pinterest.com/pin/" . rawurlencode($pinId) . "/") : null,
        publishedAt: SafeXmlParser::parseDate(isset($pin["created_at"]) ? (string) $pin["created_at"] : null),
        raw: $pin,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $boardId = trim((string) ($payload->boardId ?? $payload->extraOptions["boardId"] ?? ""));
    if ($boardId === "") {
      throw new SocialCapabilityException("Pinterest requiere indicar un boardId para publicar un Pin.", $this->name());
    }

    $media = $payload->media[0] ?? null;
    if ($media === null || $media->type !== "image") {
      throw new SocialCapabilityException("Pinterest requiere una imagen en PublishPayload::media para crear un Pin.", $this->name());
    }

    $body = [
      "board_id" => $boardId,
      "title" => $payload->title ?? substr($payload->text, 0, 100),
      "description" => $payload->text,
      "alt_text" => $media->altText ?? $payload->title ?? "",
      "media_source" => [
        "source_type" => "image_url",
        "url" => $media->url,
      ],
    ];

    if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "") {
      $body["link"] = trim($payload->linkUrl);
    }

    $data = $this->transport->postJson(
      $this->apiOrigin() . "/v5/pins",
      $body,
      ["Authorization" => "Bearer " . $token->accessToken],
      [$this->apiHost()],
      $this->name(),
    );

    $pinId = isset($data["id"]) ? (string) $data["id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $pinId,
      permalink: $pinId !== null ? ("https://www.pinterest.com/pin/" . rawurlencode($pinId) . "/") : null,
      raw: $data,
    );
  }

  private function apiOrigin(): string
  {
    return $this->sandbox ? self::SANDBOX_ORIGIN : self::PROD_ORIGIN;
  }

  private function apiHost(): string
  {
    return $this->sandbox ? "api-sandbox.pinterest.com" : "api.pinterest.com";
  }

  private function buildBasicAuthHeader(): string
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con Pinterest.", $this->name());
    }

    return "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret);
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Pinterest requiere un SocialToken OAuth válido.", $this->name());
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
      throw new SocialAuthException("Pinterest no devolvió un access_token válido.", $this->name());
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
      meta: ["sandbox" => $this->sandbox],
    );
  }
}
