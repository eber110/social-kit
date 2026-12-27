<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de Twitch (Helix API).
 *
 * Permite leer perfiles, seguidores y videos recientes (VODs) usando `Client-Id` y un
 * App Access Token (`client_credentials`, sin App Review) o un `SocialToken` Bearer.
 */
final class TwitchProvider extends AbstractProvider
{
  private const HELIX_ORIGIN = "https://api.twitch.tv/helix";
  private const TOKEN_URL = "https://id.twitch.tv/oauth2/token";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly string $clientId,
    private readonly ?string $appAccessToken = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "twitch";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      notes: "Helix API sin App Review mediante Client-Id y App Access Token (OAuth client_credentials).",
    );
  }

  public function allowedDomains(): array
  {
    return ["api.twitch.tv", "id.twitch.tv"];
  }

  /**
   * Solicita un App Access Token (`client_credentials`) a Twitch OAuth usando Client-Id y Client-Secret.
   */
  public function requestAppAccessToken(): SocialToken
  {
    if (trim($this->clientId) === "" || $this->clientSecret === null || trim($this->clientSecret) === "") {
      throw new SocialAuthException(
        "Se requieren clientId y clientSecret para solicitar un App Access Token de Twitch.",
        $this->name(),
      );
    }

    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "grant_type" => "client_credentials",
      ],
      [],
      ["id.twitch.tv"],
      $this->name(),
    );

    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Twitch no devolvió un access_token válido.", $this->name());
    }

    $expiresIn = isset($data["expires_in"]) ? (int) $data["expires_in"] : 0;
    $expiresAt = $expiresIn > 0 ? (new DateTimeImmutable())->modify("+{$expiresIn} seconds") : null;

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      expiresAt: $expiresAt,
      meta: ["token_type" => (string) ($data["token_type"] ?? "bearer")],
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $headers = $this->buildHelixHeaders($token);
    $user = $this->fetchUser($target, $headers);
    $userId = (string) ($user["id"] ?? "");
    $login = (string) ($user["login"] ?? "");

    $followers = null;
    if ($userId !== "") {
      try {
        $followersUrl = self::HELIX_ORIGIN . "/channels/followers?" . http_build_query([
          "broadcaster_id" => $userId,
          "first" => 1,
        ], "", "&", PHP_QUERY_RFC3986);
        $followersData = $this->transport->getJson($followersUrl, $headers, ["api.twitch.tv"], $this->name());
        if (isset($followersData["total"])) {
          $followers = (int) $followersData["total"];
        }
      } catch (SocialException) {
        $followers = null;
      }
    }

    return new SocialProfile(
      network: $this->name(),
      id: $userId,
      username: $login,
      displayName: (string) ($user["display_name"] ?? $login),
      bio: isset($user["description"]) && trim((string) $user["description"]) !== ""
        ? (string) $user["description"]
        : null,
      avatarUrl: isset($user["profile_image_url"]) ? (string) $user["profile_image_url"] : null,
      profileUrl: $login !== "" ? ("https://www.twitch.tv/" . rawurlencode($login)) : null,
      verified: strtolower((string) ($user["broadcaster_type"] ?? "")) === "partner",
      followersCount: $followers,
      followingCount: null,
      postsCount: null,
      raw: $user,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $headers = $this->buildHelixHeaders($token);
    $cleanTarget = $this->normalizeLogin($target);
    $userId = ctype_digit($cleanTarget) ? $cleanTarget : (string) ($this->fetchUser($cleanTarget, $headers)["id"] ?? "");

    if ($userId === "") {
      throw new SocialException("No se pudo resolver el identificador de usuario de Twitch.", $this->name());
    }

    $safeLimit = max(1, min(100, $limit));
    $url = self::HELIX_ORIGIN . "/videos?" . http_build_query([
      "user_id" => $userId,
      "first" => $safeLimit,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, $headers, ["api.twitch.tv"], $this->name());
    $videos = isset($data["data"]) && is_array($data["data"]) ? $data["data"] : [];
    $posts = [];

    foreach ($videos as $video) {
      if (!is_array($video)) {
        continue;
      }

      $title = trim((string) ($video["title"] ?? ""));
      $description = trim((string) ($video["description"] ?? ""));
      $text = $description !== "" ? "{$title}\n\n{$description}" : $title;
      $videoUrl = (string) ($video["url"] ?? "");
      $thumbTemplate = (string) ($video["thumbnail_url"] ?? "");
      $thumbUrl = $thumbTemplate !== ""
        ? str_replace(["%{width}", "%{height}"], ["640", "360"], $thumbTemplate)
        : null;

      $durationSeconds = isset($video["duration"]) ? $this->parseDuration((string) $video["duration"]) : null;
      $media = $videoUrl !== ""
        ? [SocialMediaItem::video($videoUrl, $thumbUrl, $title !== "" ? $title : null, $durationSeconds)]
        : [];

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($video["id"] ?? ""),
        authorHandle: (string) ($video["user_login"] ?? $cleanTarget),
        text: $text,
        media: $media,
        permalink: $videoUrl !== "" ? $videoUrl : null,
        publishedAt: SafeXmlParser::parseDate(isset($video["published_at"]) ? (string) $video["published_at"] : null),
        authorName: isset($video["user_name"]) ? (string) $video["user_name"] : null,
        likesCount: null,
        commentsCount: null,
        sharesCount: null,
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
   * @param array<string, string> $headers
   * @return array<string, mixed>
   */
  private function fetchUser(string $target, array $headers): array
  {
    $clean = $this->normalizeLogin($target);
    $paramKey = ctype_digit($clean) ? "id" : "login";
    $url = self::HELIX_ORIGIN . "/users?" . http_build_query([$paramKey => $clean], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, $headers, ["api.twitch.tv"], $this->name());
    $user = $data["data"][0] ?? null;

    if (!is_array($user)) {
      throw new SocialException("No se encontró el canal de Twitch \"{$clean}\".", $this->name());
    }

    return $user;
  }

  private function normalizeLogin(string $target): string
  {
    $trimmed = trim($target);
    if (preg_match('#twitch\.tv/([a-zA-Z0-9_]+)#i', $trimmed, $matches) === 1) {
      $trimmed = $matches[1];
    }

    $login = strtolower(ltrim($trimmed, "@"));
    if ($login === "" || preg_match('/^[a-z0-9_]+$/', $login) !== 1) {
      throw new SocialException("Nombre de canal o ID de Twitch inválido.", $this->name());
    }

    return $login;
  }

  /**
   * @return array<string, string>
   */
  private function buildHelixHeaders(?SocialToken $token): array
  {
    if (trim($this->clientId) === "") {
      throw new SocialAuthException("El Client-Id de Twitch es obligatorio para consultar la API Helix.", $this->name());
    }

    $bearer = $token !== null && $token->accessToken !== ""
      ? $token->accessToken
      : $this->appAccessToken;

    if ($bearer === null || trim($bearer) === "") {
      throw new SocialAuthException(
        "Se requiere un App Access Token o SocialToken Bearer para consultar Twitch Helix.",
        $this->name(),
      );
    }

    return [
      "Client-Id" => $this->clientId,
      "Authorization" => "Bearer " . trim($bearer),
    ];
  }

  private function parseDuration(string $duration): ?int
  {
    if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/i', trim($duration), $matches) !== 1) {
      return null;
    }

    $hours = isset($matches[1]) && $matches[1] !== "" ? (int) $matches[1] : 0;
    $minutes = isset($matches[2]) && $matches[2] !== "" ? (int) $matches[2] : 0;
    $seconds = isset($matches[3]) && $matches[3] !== "" ? (int) $matches[3] : 0;
    $total = ($hours * 3600) + ($minutes * 60) + $seconds;

    return $total > 0 ? $total : null;
  }
}
