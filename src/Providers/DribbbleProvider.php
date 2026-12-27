<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Dribbble API v2 (`api.dribbble.com/v2`).
 *
 * Orientado a portfolios de diseñadores gráficos y UI/UX: permite leer perfil y últimos shots
 * mediante OAuth 2.0 (`public`).
 */
final class DribbbleProvider extends AbstractProvider
{
  private const AUTH_URL = "https://dribbble.com/oauth/authorize";
  private const TOKEN_URL = "https://dribbble.com/oauth/token";
  private const API_ORIGIN = "https://api.dribbble.com/v2";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "dribbble";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      notes: "Dribbble API v2 para portfolios de diseño (lectura de perfil y shots mediante OAuth 2.0).",
    );
  }

  public function allowedDomains(): array
  {
    return ["dribbble.com", "api.dribbble.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Dribbble para generar la URL OAuth.", $this->name());
    }

    $params = [
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "scope" => implode(" ", $scopes !== [] ? $scopes : ["public"]),
      "state" => $state,
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con Dribbble.", $this->name());
    }

    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "code" => $code,
        "redirect_uri" => $redirectUri,
      ],
      [],
      ["dribbble.com"],
      $this->name(),
    );

    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Dribbble no devolvió un access_token válido.", $this->name());
    }

    $scopes = isset($data["scope"]) && is_string($data["scope"])
      ? array_values(array_filter(explode(" ", trim($data["scope"]))))
      : [];

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      scopes: $scopes,
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $validToken = $this->requireToken($token);
    $data = $this->transport->getJson(
      self::API_ORIGIN . "/user",
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["api.dribbble.com"],
      $this->name(),
    );

    $login = (string) ($data["login"] ?? $target);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["id"] ?? $login),
      username: $login,
      displayName: (string) ($data["name"] ?? $login),
      bio: isset($data["bio"]) ? SafeXmlParser::htmlToPlainText((string) $data["bio"]) : null,
      avatarUrl: isset($data["avatar_url"]) ? (string) $data["avatar_url"] : null,
      profileUrl: isset($data["html_url"]) ? (string) $data["html_url"] : null,
      followersCount: isset($data["followers_count"]) ? (int) $data["followers_count"] : null,
      followingCount: isset($data["followings_count"]) ? (int) $data["followings_count"] : null,
      postsCount: isset($data["shots_count"]) ? (int) $data["shots_count"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $validToken = $this->requireToken($token);
    $safeLimit = max(1, min(100, $limit));

    $shots = $this->transport->getJson(
      self::API_ORIGIN . "/user/shots?per_page=" . $safeLimit,
      ["Authorization" => "Bearer " . $validToken->accessToken],
      ["api.dribbble.com"],
      $this->name(),
    );

    $posts = [];
    foreach ($shots as $shot) {
      if (!is_array($shot)) {
        continue;
      }

      $title = trim((string) ($shot["title"] ?? ""));
      $desc = SafeXmlParser::htmlToPlainText(isset($shot["description"]) ? (string) $shot["description"] : null);
      $text = $desc !== "" ? "{$title}\n\n{$desc}" : $title;
      $imgUrl = (string) ($shot["images"]["hidpi"] ?? $shot["images"]["normal"] ?? $shot["images"]["teaser"] ?? "");
      $thumbUrl = isset($shot["images"]["teaser"]) ? (string) $shot["images"]["teaser"] : $imgUrl;

      $media = $imgUrl !== ""
        ? [new SocialMediaItem(
          type: "image",
          url: $imgUrl,
          thumbnailUrl: $thumbUrl !== "" ? $thumbUrl : $imgUrl,
          altText: $title !== "" ? $title : null,
          width: isset($shot["width"]) ? (int) $shot["width"] : null,
          height: isset($shot["height"]) ? (int) $shot["height"] : null,
        )]
        : [];

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($shot["id"] ?? ""),
        authorHandle: $validToken->accountHandle ?? $target,
        text: $text,
        media: $media,
        permalink: isset($shot["html_url"]) ? (string) $shot["html_url"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($shot["published_at"]) ? (string) $shot["published_at"] : null),
        raw: $shot,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  private function requireToken(?SocialToken $token): SocialToken
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Dribbble requiere un SocialToken OAuth válido.", $this->name());
    }

    return $token;
  }
}
