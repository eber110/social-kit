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
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor oficial de LinkedIn (OIDC + Posts API `/rest/posts`).
 *
 * Permite publicación self-serve en perfiles personales (`w_member_social`) y opcionalmente
 * en Páginas de Empresa (`urn:li:organization:...`). La lectura de feed está restringida a
 * organizaciones autorizadas por política de LinkedIn (`r_member_social` está cerrado).
 */
final class LinkedInProvider extends AbstractProvider
{
  private const AUTH_URL = "https://www.linkedin.com/oauth/v2/authorization";
  private const TOKEN_URL = "https://www.linkedin.com/oauth/v2/accessToken";
  private const REVOKE_URL = "https://www.linkedin.com/oauth/v2/revoke";
  private const API_ORIGIN = "https://api.linkedin.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $clientId = null,
    private readonly ?string $clientSecret = null,
    private readonly string $apiVersion = "202501",
  ) {
  }

  public function name(): string
  {
    return "linkedin";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: false,
      canReadFollowers: false,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: false,
      canPublishCarousel: false,
      maxChars: 3000,
      maxMedia: 1,
      notes: "Publicación self-serve en perfiles personales (w_member_social) y organizaciones (/rest/posts). Lectura de feed personal cerrada por LinkedIn.",
    );
  }

  public function allowedDomains(): array
  {
    return ["www.linkedin.com", "api.linkedin.com"];
  }

  public function getAuthorizationUrl(
    string $redirectUri,
    string $state,
    array $scopes = [],
    ?string $codeChallenge = null,
  ): string {
    if ($this->clientId === null || trim($this->clientId) === "") {
      throw new SocialAuthException("Se requiere clientId de LinkedIn para generar la URL OAuth.", $this->name());
    }

    $defaultScopes = ["openid", "profile", "w_member_social"];

    $params = [
      "response_type" => "code",
      "client_id" => $this->clientId,
      "redirect_uri" => $redirectUri,
      "state" => $state,
      "scope" => implode(" ", $scopes !== [] ? $scopes : $defaultScopes),
    ];

    return self::AUTH_URL . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
  }

  public function exchangeAuthorizationCode(
    string $code,
    string $redirectUri,
    ?string $codeVerifier = null,
  ): SocialToken {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para autenticar con LinkedIn.", $this->name());
    }

    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "grant_type" => "authorization_code",
        "code" => $code,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "redirect_uri" => $redirectUri,
      ],
      [],
      ["www.linkedin.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data);
  }

  public function refreshToken(SocialToken $token): SocialToken
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para refrescar el token de LinkedIn.", $this->name());
    }

    if ($token->refreshToken === null || trim($token->refreshToken) === "") {
      throw new SocialAuthException("El token de LinkedIn no posee refresh_token.", $this->name());
    }

    $data = $this->transport->postForm(
      self::TOKEN_URL,
      [
        "grant_type" => "refresh_token",
        "refresh_token" => $token->refreshToken,
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
      ],
      [],
      ["www.linkedin.com"],
      $this->name(),
    );

    return $this->mapOAuthToken($data, $token->refreshToken, $token->externalAccountId);
  }

  public function revokeToken(SocialToken $token): void
  {
    if ($this->clientId === null || $this->clientSecret === null) {
      throw new SocialAuthException("Se requieren clientId y clientSecret para revocar el token de LinkedIn.", $this->name());
    }

    $this->transport->postForm(
      self::REVOKE_URL,
      [
        "client_id" => $this->clientId,
        "client_secret" => $this->clientSecret,
        "token" => $token->accessToken,
      ],
      [],
      ["www.linkedin.com"],
      $this->name(),
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("LinkedIn requiere un SocialToken OAuth válido para leer el perfil.", $this->name());
    }

    $data = $this->transport->getJson(
      self::API_ORIGIN . "/v2/userinfo",
      ["Authorization" => "Bearer " . $token->accessToken],
      ["api.linkedin.com"],
      $this->name(),
    );

    $sub = (string) ($data["sub"] ?? $token->externalAccountId ?? "");
    $name = trim((string) ($data["name"] ?? trim(((string) ($data["given_name"] ?? "")) . " " . ((string) ($data["family_name"] ?? "")))));

    return new SocialProfile(
      network: $this->name(),
      id: $sub !== "" && !str_starts_with($sub, "urn:li:") ? "urn:li:person:{$sub}" : $sub,
      username: (string) ($data["email"] ?? $sub),
      displayName: $name !== "" ? $name : $sub,
      avatarUrl: isset($data["picture"]) ? (string) $data["picture"] : null,
      profileUrl: null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    if (!str_starts_with(trim($target), "urn:li:organization:")) {
      throw new SocialCapabilityException(
        "LinkedIn no permite leer el feed de perfiles personales; solo admite URNs de organización (urn:li:organization:...).",
        $this->name(),
      );
    }

    if ($token === null || trim($token->accessToken) === "") {
      throw new SocialAuthException("Se requiere un SocialToken OAuth para leer posts de organización en LinkedIn.", $this->name());
    }

    $safeLimit = max(1, min(100, $limit));
    $url = self::API_ORIGIN . "/rest/posts?" . http_build_query([
      "author" => trim($target),
      "q" => "author",
      "count" => (string) $safeLimit,
    ], "", "&", PHP_QUERY_RFC3986);

    $data = $this->transport->getJson($url, $this->buildRestHeaders($token), ["api.linkedin.com"], $this->name());
    $elements = isset($data["elements"]) && is_array($data["elements"]) ? $data["elements"] : [];
    $posts = [];

    foreach ($elements as $el) {
      if (!is_array($el)) {
        continue;
      }

      $id = (string) ($el["id"] ?? "");
      $createdMs = isset($el["createdAt"]) ? (int) $el["createdAt"] : 0;
      $publishedAt = $createdMs > 0
        ? SafeXmlParser::parseDate("@" . (int) floor($createdMs / 1000))
        : null;

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $id,
        authorHandle: (string) ($el["author"] ?? $target),
        text: (string) ($el["commentary"] ?? ""),
        permalink: $id !== "" ? ("https://www.linkedin.com/feed/update/" . rawurlencode($id) . "/") : null,
        publishedAt: $publishedAt,
        raw: $el,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $authorUrn = $this->resolveAuthorUrn($payload, $token);
    $visibility = strtoupper($payload->visibility) === "CONNECTIONS" ? "CONNECTIONS" : "PUBLIC";

    $body = [
      "author" => $authorUrn,
      "commentary" => $payload->text,
      "visibility" => $visibility,
      "distribution" => [
        "feedDistribution" => "MAIN_FEED",
        "targetEntities" => [],
        "thirdPartyDistributionChannels" => [],
      ],
      "lifecycleState" => "PUBLISHED",
      "isReshareDisabledByAuthor" => false,
    ];

    if (isset($payload->extraOptions["mediaUrn"]) && is_string($payload->extraOptions["mediaUrn"]) && $payload->extraOptions["mediaUrn"] !== "") {
      $body["content"] = [
        "media" => [
          "id" => $payload->extraOptions["mediaUrn"],
          "altText" => (string) ($payload->media[0]->altText ?? $payload->title ?? ""),
        ],
      ];
    } elseif ($payload->linkUrl !== null && trim($payload->linkUrl) !== "") {
      $body["content"] = [
        "article" => [
          "source" => trim($payload->linkUrl),
          "title" => (string) ($payload->title ?? trim($payload->linkUrl)),
          "description" => (string) ($payload->extraOptions["linkDescription"] ?? ""),
        ],
      ];
    }

    $jsonBody = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $response = $this->transport->send(
      "POST",
      self::API_ORIGIN . "/rest/posts",
      array_merge($this->buildRestHeaders($token), ["Content-Type" => "application/json"]),
      is_string($jsonBody) ? $jsonBody : "{}",
      ["api.linkedin.com"],
      $this->name(),
    );

    $postUrn = trim($response->getHeaderLine("x-restli-id"));
    $rawBody = json_decode((string) $response->getBody(), true);
    if ($postUrn === "" && is_array($rawBody) && isset($rawBody["id"])) {
      $postUrn = (string) $rawBody["id"];
    }

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $postUrn !== "" ? $postUrn : null,
      permalink: $postUrn !== "" ? ("https://www.linkedin.com/feed/update/" . rawurlencode($postUrn) . "/") : null,
      raw: is_array($rawBody) ? $rawBody : ["x-restli-id" => $postUrn],
    );
  }

  private function resolveAuthorUrn(PublishPayload $payload, SocialToken $token): string
  {
    $explicit = isset($payload->extraOptions["authorUrn"]) && is_string($payload->extraOptions["authorUrn"])
      ? trim($payload->extraOptions["authorUrn"])
      : "";

    $raw = $explicit !== "" ? $explicit : trim((string) ($token->externalAccountId ?? ""));
    if ($raw === "") {
      throw new SocialAuthException(
        "LinkedIn requiere externalAccountId (person ID o URN urn:li:person:... / urn:li:organization:...) para publicar.",
        $this->name(),
      );
    }

    return str_starts_with($raw, "urn:li:") ? $raw : "urn:li:person:{$raw}";
  }

  /**
   * @return array<string, string>
   */
  private function buildRestHeaders(SocialToken $token): array
  {
    return [
      "Authorization" => "Bearer " . $token->accessToken,
      "Linkedin-Version" => $this->apiVersion,
      "X-Restli-Protocol-Version" => "2.0.0",
      "Accept" => "application/json",
    ];
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapOAuthToken(
    array $data,
    ?string $fallbackRefresh = null,
    ?string $externalId = null,
  ): SocialToken {
    $accessToken = (string) ($data["access_token"] ?? "");
    if ($accessToken === "") {
      throw new SocialAuthException("LinkedIn no devolvió un access_token válido.", $this->name());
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
      externalAccountId: $externalId,
    );
  }
}
