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
 * Proveedor oficial de Vimeo API (`api.vimeo.com`).
 *
 * Ideal para portfolios audiovisuales y creadores de video: lectura de perfil, seguidores
 * y videos publicados con duración, miniaturas y reproducciones.
 */
final class VimeoProvider extends AbstractProvider
{
  private const API_ORIGIN = "https://api.vimeo.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
    private readonly ?string $defaultAccessToken = null,
  ) {
  }

  public function name(): string
  {
    return "vimeo";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: true,
      notes: "Vimeo API v3.4 para portfolios audiovisuales (lectura de perfil, seguidores y videos con OAuth 2.0 o Access Token).",
    );
  }

  public function allowedDomains(): array
  {
    return ["api.vimeo.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de Vimeo para generar la URL OAuth.", $this->name());
    }

    $params = [
      "response_type" => "code",
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "state" => $state,
      "scope" => implode(" ", $scopes !== [] ? $scopes : ["public", "private"]),
    ];

    return self::API_ORIGIN . "/oauth/authorize?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con Vimeo.", $this->name());
    }

    $data = $this->transport->postForm(
      self::API_ORIGIN . "/oauth/access_token",
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "redirect_uri" => $redirectUri,
      ],
      [
        "Authorization" => "Basic " . base64_encode($this->clientId . ":" . $this->clientSecret),
        "Accept" => "application/vnd.vimeo.*+json;version=3.4",
      ],
      ["api.vimeo.com"],
      $this->name(),
    );

    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Vimeo no devolvió un access_token válido.", $this->name());
    }

    $userUri = isset($data["user"]["uri"]) ? (string) $data["user"]["uri"] : "";
    $userId = $userUri !== "" ? basename($userUri) : null;

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      scopes: isset($data["scope"]) && is_string($data["scope"]) ? array_values(array_filter(explode(" ", trim($data["scope"])))) : [],
      externalAccountId: $userId,
      accountHandle: isset($data["user"]["name"]) ? (string) $data["user"]["name"] : null,
    );
  }

  public function revokeToken(SocialToken $token): void
  {
    $this->transport->send(
      "DELETE",
      self::API_ORIGIN . "/tokens",
      $this->buildHeaders($token),
      null,
      ["api.vimeo.com"],
      $this->name(),
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $clean = trim($target);
    $path = ($clean === "" || strtolower($clean) === "me")
      ? "/me"
      : "/users/" . rawurlencode($clean);

    $data = $this->transport->getJson(
      self::API_ORIGIN . $path,
      $this->buildHeaders($token),
      ["api.vimeo.com"],
      $this->name(),
    );

    $uri = (string) ($data["uri"] ?? $clean);
    $id = basename($uri);
    $avatar = null;
    if (isset($data["pictures"]["sizes"]) && is_array($data["pictures"]["sizes"])) {
      $last = end($data["pictures"]["sizes"]);
      if (is_array($last) && isset($last["link"])) {
        $avatar = (string) $last["link"];
      }
    }

    $connections = isset($data["metadata"]["connections"]) && is_array($data["metadata"]["connections"])
      ? $data["metadata"]["connections"]
      : [];

    return new SocialProfile(
      network: $this->name(),
      id: $id,
      username: $id,
      displayName: (string) ($data["name"] ?? $id),
      bio: isset($data["bio"]) && trim((string) $data["bio"]) !== "" ? (string) $data["bio"] : null,
      avatarUrl: $avatar,
      profileUrl: isset($data["link"]) ? (string) $data["link"] : null,
      followersCount: isset($connections["followers"]["total"]) ? (int) $connections["followers"]["total"] : null,
      followingCount: isset($connections["following"]["total"]) ? (int) $connections["following"]["total"] : null,
      postsCount: isset($connections["videos"]["total"]) ? (int) $connections["videos"]["total"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $clean = trim($target);
    $safeLimit = max(1, min(100, $limit));
    $path = ($clean === "" || strtolower($clean) === "me")
      ? "/me/videos"
      : "/users/" . rawurlencode($clean) . "/videos";

    $url = self::API_ORIGIN . $path . "?" . http_build_query([
      "per_page" => (string) $safeLimit,
      "sort" => "date",
    ], "", "&", PHP_QUERY_RFC3986);

    $resp = $this->transport->getJson($url, $this->buildHeaders($token), ["api.vimeo.com"], $this->name());
    $videos = isset($resp["data"]) && is_array($resp["data"]) ? $resp["data"] : [];
    $posts = [];

    foreach ($videos as $video) {
      if (!is_array($video)) {
        continue;
      }

      $uri = (string) ($video["uri"] ?? "");
      $videoId = basename($uri);
      $title = trim((string) ($video["name"] ?? ""));
      $desc = trim((string) ($video["description"] ?? ""));
      $text = $desc !== "" ? "{$title}\n\n{$desc}" : $title;
      $link = isset($video["link"]) ? (string) $video["link"] : null;

      $thumb = null;
      if (isset($video["pictures"]["sizes"]) && is_array($video["pictures"]["sizes"])) {
        $last = end($video["pictures"]["sizes"]);
        if (is_array($last) && isset($last["link"])) {
          $thumb = (string) $last["link"];
        }
      }

      $duration = isset($video["duration"]) ? (int) $video["duration"] : null;
      $media = $link !== null
        ? [SocialMediaItem::video($link, $thumb, $title !== "" ? $title : null, $duration)]
        : [];

      $likes = isset($video["metadata"]["connections"]["likes"]["total"])
        ? (int) $video["metadata"]["connections"]["likes"]["total"]
        : null;
      $comments = isset($video["metadata"]["connections"]["comments"]["total"])
        ? (int) $video["metadata"]["connections"]["comments"]["total"]
        : null;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $videoId,
        authorHandle: (string) ($video["user"]["name"] ?? $clean),
        text: $text,
        media: $media,
        permalink: $link,
        publishedAt: SafeXmlParser::parseDate(isset($video["created_time"]) ? (string) $video["created_time"] : null),
        authorName: isset($video["user"]["name"]) ? (string) $video["user"]["name"] : null,
        likesCount: $likes,
        commentsCount: $comments,
        viewsCount: isset($video["stats"]["plays"]) ? (int) $video["stats"]["plays"] : null,
        raw: $video,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * @return array<string, string>
   */
  private function buildHeaders(?SocialToken $token): array
  {
    $bearer = $token !== null && trim($token->accessToken) !== ""
      ? trim($token->accessToken)
      : trim((string) ($this->defaultAccessToken ?? ""));

    if ($bearer === "") {
      throw new SocialAuthException("Vimeo requiere un SocialToken OAuth o defaultAccessToken.", $this->name());
    }

    return [
      "Authorization" => "Bearer " . $bearer,
      "Accept" => "application/vnd.vimeo.*+json;version=3.4",
    ];
  }
}
