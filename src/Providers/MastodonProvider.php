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
 * Proveedor federado de Mastodon (ActivityPub).
 *
 * Soporta handles federados (`usuario@instancia.org`), URLs de perfil (`https://instancia.org/@usuario`)
 * y handles locales en una instancia por defecto. Toda instancia es validada por `UrlGuardInterface`
 * contra SSRF antes de realizar cualquier llamada HTTP.
 */
final class MastodonProvider extends AbstractProvider
{
  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly string $defaultInstance = "mastodon.social",
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
  ) {
  }

  public function name(): string
  {
    return "mastodon";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: true,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: true,
      canPublishCarousel: true,
      maxChars: 500,
      maxMedia: 4,
      supportsNativeSchedule: true,
      notes: "Lectura pública federada, registro dinámico de app OAuth 2.0 y publicación directa/programada con Idempotency-Key.",
    );
  }

  /**
   * Registra dinámicamente una aplicación OAuth 2.0 en cualquier instancia Mastodon validada contra SSRF.
   *
   * @param list<string> $scopes
   * @return array{clientId: string, clientSecret: string, instance: string, raw: array<string, mixed>}
   */
  public function registerApplication(
    string $instance,
    string $appName,
    string $redirectUri,
    array $scopes = ["read", "write"],
    ?string $website = null,
  ): array {
    $host = strtolower(trim($instance));
    if ($host === "") {
      throw new SocialException("El dominio de instancia Mastodon no puede estar vacío.", $this->name());
    }

    $data = $this->transport->postForm(
      "https://{$host}/api/v1/apps",
      [
        "client_name" => $appName,
        "redirect_uris" => $redirectUri,
        "scopes" => implode(" ", $scopes),
        "website" => $website,
      ],
      [],
      [],
      $this->name(),
    );

    $clientId = (string) ($data["client_id"] ?? "");
    $clientSecret = (string) ($data["client_secret"] ?? "");
    if ($clientId === "" || $clientSecret === "") {
      throw new SocialException("La instancia Mastodon no devolvió credenciales OAuth válidas.", $this->name());
    }

    return [
      "clientId" => $clientId,
      "clientSecret" => $clientSecret,
      "instance" => $host,
      "raw" => $data,
    ];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId para generar la URL OAuth de Mastodon.", $this->name());
    }

    $instance = strtolower(trim($this->defaultInstance));
    $params = [
      "response_type" => "code",
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "scope" => implode(" ", $scopes !== [] ? $scopes : ["read", "write"]),
      "state" => $state,
    ];

    if ($codeChallenge !== null && $codeChallenge !== "") {
      $params["code_challenge"] = $codeChallenge;
      $params["code_challenge_method"] = "S256";
    }

    return "https://{$instance}/oauth/authorize?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para intercambiar el código en Mastodon.", $this->name());
    }

    $instance = strtolower(trim($this->defaultInstance));
    $data = $this->transport->postForm(
      "https://{$instance}/oauth/token",
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "redirect_uri" => $redirectUri,
        "code_verifier" => $codeVerifier,
      ],
      [],
      [],
      $this->name(),
    );

    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("Mastodon no devolvió un access_token válido.", $this->name());
    }

    $scopeList = isset($data["scope"]) && is_string($data["scope"])
      ? array_values(array_filter(explode(" ", trim($data["scope"]))))
      : [];

    return new SocialToken(
      network: $this->name(),
      accessToken: $accessToken,
      scopes: $scopeList,
      meta: ["instance" => $instance],
    );
  }

  public function revokeToken(SocialToken $token): void
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para revocar el token en Mastodon.", $this->name());
    }

    $instance = $this->resolveTokenInstance($token);
    $this->transport->postForm(
      "https://{$instance}/oauth/revoke",
      [
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "token" => $token->accessToken,
      ],
      [],
      [],
      $this->name(),
    );
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $instance = $this->resolveTokenInstance($token);
    $body = [
      "status" => $payload->text,
      "visibility" => in_array($payload->visibility, ["public", "unlisted", "private", "direct"], true)
        ? $payload->visibility
        : "public",
    ];

    if ($payload->scheduledAt !== null) {
      $body["scheduled_at"] = $payload->scheduledAt->format(DateTimeImmutable::ATOM);
    }

    if (isset($payload->extraOptions["mediaIds"]) && is_array($payload->extraOptions["mediaIds"])) {
      $body["media_ids"] = array_values(array_map("strval", $payload->extraOptions["mediaIds"]));
    }

    if (isset($payload->extraOptions["spoilerText"]) && is_string($payload->extraOptions["spoilerText"])) {
      $body["spoiler_text"] = $payload->extraOptions["spoilerText"];
    }

    $idempotencyKey = isset($payload->extraOptions["idempotencyKey"]) && is_string($payload->extraOptions["idempotencyKey"])
      ? $payload->extraOptions["idempotencyKey"]
      : hash("sha256", $instance . "|" . $payload->text . "|" . ($payload->scheduledAt?->format(DateTimeImmutable::ATOM) ?? "now"));

    $data = $this->transport->postJson(
      "https://{$instance}/api/v1/statuses",
      $body,
      [
        "Authorization" => "Bearer " . $token->accessToken,
        "Idempotency-Key" => $idempotencyKey,
      ],
      [],
      $this->name(),
    );

    $isScheduled = $payload->scheduledAt !== null && isset($data["scheduled_at"]);

    return new PublishResult(
      network: $this->name(),
      status: $isScheduled ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
      externalPostId: isset($data["id"]) ? (string) $data["id"] : null,
      permalink: isset($data["url"]) ? (string) $data["url"] : null,
      raw: $data,
    );
  }

  private function resolveTokenInstance(SocialToken $token): string
  {
    $instance = isset($token->meta["instance"]) && is_string($token->meta["instance"]) && trim($token->meta["instance"]) !== ""
      ? trim($token->meta["instance"])
      : $this->defaultInstance;

    return strtolower($instance);
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    [$instance, $acct] = $this->parseTarget($target);
    $account = $this->lookupAccount($instance, $acct, $token);

    return $this->mapProfile($account, $instance);
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    [$instance, $acct] = $this->parseTarget($target);
    $account = $this->lookupAccount($instance, $acct, $token);
    $accountId = (string) ($account["id"] ?? "");

    if ($accountId === "") {
      throw new SocialException("No se pudo resolver el identificador de cuenta en Mastodon.", $this->name());
    }

    $safeLimit = max(1, min(40, $limit));
    $url = sprintf(
      "https://%s/api/v1/accounts/%s/statuses?%s",
      $instance,
      rawurlencode($accountId),
      http_build_query([
        "limit" => $safeLimit,
        "exclude_replies" => "true",
      ], "", "&", PHP_QUERY_RFC3986),
    );

    $headers = $this->buildAuthHeaders($token);
    $statuses = $this->transport->getJson($url, $headers, [], $this->name());
    $posts = [];

    foreach ($statuses as $status) {
      if (!is_array($status)) {
        continue;
      }

      $posts[] = $this->mapStatus($status, $instance);
      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * @return array<string, mixed>
   */
  private function lookupAccount(string $instance, string $acct, ?SocialToken $token): array
  {
    $url = sprintf(
      "https://%s/api/v1/accounts/lookup?acct=%s",
      $instance,
      rawurlencode($acct),
    );

    return $this->transport->getJson($url, $this->buildAuthHeaders($token), [], $this->name());
  }

  /**
   * @param array<string, mixed> $account
   */
  private function mapProfile(array $account, string $instance): SocialProfile
  {
    $username = (string) ($account["acct"] ?? $account["username"] ?? "");
    if ($username !== "" && !str_contains($username, "@")) {
      $username .= "@" . $instance;
    }

    $displayName = isset($account["display_name"]) && trim((string) $account["display_name"]) !== ""
      ? (string) $account["display_name"]
      : $username;

    $bio = isset($account["note"]) ? SafeXmlParser::htmlToPlainText((string) $account["note"]) : null;

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($account["id"] ?? $username),
      username: $username,
      displayName: $displayName,
      bio: $bio !== "" ? $bio : null,
      avatarUrl: isset($account["avatar"]) ? (string) $account["avatar"] : null,
      profileUrl: isset($account["url"]) ? (string) $account["url"] : null,
      verified: false,
      followersCount: isset($account["followers_count"]) ? (int) $account["followers_count"] : null,
      followingCount: isset($account["following_count"]) ? (int) $account["following_count"] : null,
      postsCount: isset($account["statuses_count"]) ? (int) $account["statuses_count"] : null,
      raw: $account,
    );
  }

  /**
   * @param array<string, mixed> $status
   */
  private function mapStatus(array $status, string $instance): SocialPost
  {
    $effective = isset($status["reblog"]) && is_array($status["reblog"]) ? $status["reblog"] : $status;
    $account = isset($effective["account"]) && is_array($effective["account"]) ? $effective["account"] : [];

    $handle = (string) ($account["acct"] ?? $account["username"] ?? "");
    if ($handle !== "" && !str_contains($handle, "@")) {
      $handle .= "@" . $instance;
    }

    $displayName = isset($account["display_name"]) && trim((string) $account["display_name"]) !== ""
      ? (string) $account["display_name"]
      : ($handle !== "" ? $handle : null);

    $media = [];
    if (isset($effective["media_attachments"]) && is_array($effective["media_attachments"])) {
      foreach ($effective["media_attachments"] as $attachment) {
        if (!is_array($attachment)) {
          continue;
        }
        $mediaUrl = (string) ($attachment["url"] ?? $attachment["preview_url"] ?? "");
        if ($mediaUrl === "") {
          continue;
        }
        $rawType = strtolower((string) ($attachment["type"] ?? "image"));
        $normalizedType = in_array($rawType, ["video", "gifv"], true) ? "video" : "image";
        $metaOriginal = isset($attachment["meta"]["original"]) && is_array($attachment["meta"]["original"])
          ? $attachment["meta"]["original"]
          : [];

        $media[] = new SocialMediaItem(
          type: $normalizedType,
          url: $mediaUrl,
          thumbnailUrl: isset($attachment["preview_url"]) ? (string) $attachment["preview_url"] : $mediaUrl,
          altText: isset($attachment["description"]) && trim((string) $attachment["description"]) !== ""
            ? (string) $attachment["description"]
            : null,
          width: isset($metaOriginal["width"]) ? (int) $metaOriginal["width"] : null,
          height: isset($metaOriginal["height"]) ? (int) $metaOriginal["height"] : null,
          durationSeconds: isset($metaOriginal["duration"]) ? (int) round((float) $metaOriginal["duration"]) : null,
        );
      }
    }

    return new SocialPost(
      network: $this->name(),
      id: (string) ($status["id"] ?? ""),
      authorHandle: $handle,
      text: SafeXmlParser::htmlToPlainText(isset($effective["content"]) ? (string) $effective["content"] : null),
      media: $media,
      permalink: isset($effective["url"]) ? (string) $effective["url"] : (isset($effective["uri"]) ? (string) $effective["uri"] : null),
      publishedAt: SafeXmlParser::parseDate(isset($status["created_at"]) ? (string) $status["created_at"] : null),
      authorName: $displayName,
      likesCount: isset($effective["favourites_count"]) ? (int) $effective["favourites_count"] : null,
      commentsCount: isset($effective["replies_count"]) ? (int) $effective["replies_count"] : null,
      sharesCount: isset($effective["reblogs_count"]) ? (int) $effective["reblogs_count"] : null,
      viewsCount: null,
      raw: $status,
    );
  }

  /**
   * Resuelve un handle o URL de Mastodon en `[instancia, acct]`.
   *
   * @return array{0: string, 1: string}
   */
  private function parseTarget(string $target): array
  {
    $trimmed = trim($target);
    if ($trimmed === "") {
      throw new SocialException("El usuario o URL de Mastodon no puede estar vacío.", $this->name());
    }

    if (str_starts_with($trimmed, "http://") || str_starts_with($trimmed, "https://")) {
      $parts = parse_url($trimmed);
      if (!is_array($parts) || !isset($parts["host"])) {
        throw new SocialException("URL de perfil de Mastodon inválida.", $this->name());
      }

      $host = strtolower(trim((string) $parts["host"]));
      $path = trim((string) ($parts["path"] ?? ""), "/");
      $segments = explode("/", $path);
      $user = ltrim((string) ($segments[0] ?? ""), "@");

      if ($host === "" || $user === "") {
        throw new SocialException("No se pudo extraer usuario e instancia de la URL de Mastodon.", $this->name());
      }

      return [$host, $user];
    }

    $withoutLeadingAt = ltrim($trimmed, "@");
    if (str_contains($withoutLeadingAt, "@")) {
      $pieces = explode("@", $withoutLeadingAt, 2);
      $user = trim($pieces[0]);
      $host = strtolower(trim($pieces[1]));

      if ($user === "" || $host === "") {
        throw new SocialException("Handle federado de Mastodon inválido (usa formato usuario@instancia).", $this->name());
      }

      return [$host, $user];
    }

    return [strtolower(trim($this->defaultInstance)), $withoutLeadingAt];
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
