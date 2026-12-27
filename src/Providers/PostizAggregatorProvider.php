<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor puente opcional para Postiz (cloud o self-hosted — Public API v1).
 *
 * Permite delegar la publicación multired y la programación a una instancia propia de Postiz
 * (open source) o Postiz Cloud usando una única API Key (`Authorization: <apiKey>`), evitando
 * gestionar múltiples App Reviews cuando el proyecto prefiere un agregador externo o self-hosted.
 */
final class PostizAggregatorProvider extends AbstractProvider
{
  private const DEFAULT_BASE_URL = "https://api.postiz.com/public/v1";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly string $baseUrl = self::DEFAULT_BASE_URL,
    private readonly ?string $defaultApiKey = null,
    private readonly string $providerAlias = "postiz",
  ) {
  }

  public function name(): string
  {
    return $this->providerAlias;
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: false,
      canReadFeed: true,
      canReadFollowers: false,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: true,
      canPublishCarousel: true,
      maxChars: 5000,
      maxMedia: 10,
      supportsNativeSchedule: true,
      notes: "Driver puente opcional para Postiz Cloud o self-hosted (Public API v1). Toda URL base pasa por UrlGuard anti-SSRF.",
    );
  }

  public function allowedDomains(): array
  {
    $host = parse_url($this->baseUrl, PHP_URL_HOST);

    return is_string($host) && $host !== "" ? [$host] : [];
  }

  /**
   * Lista los canales/cuentas ya conectados dentro de la instancia de Postiz para obtener sus `integrationId`.
   *
   * @return list<array{id: string, name: string, identifier: string, picture: ?string}>
   */
  public function listIntegrations(?SocialToken $token = null): array
  {
    $apiKey = $this->resolveApiKey($token);
    $data = $this->transport->getJson(
      rtrim($this->baseUrl, "/") . "/integrations",
      ["Authorization" => $apiKey],
      [],
      $this->name(),
    );

    $integrations = [];
    foreach ($data as $item) {
      if (!is_array($item) || !isset($item["id"])) {
        continue;
      }

      $integrations[] = [
        "id" => (string) $item["id"],
        "name" => (string) ($item["name"] ?? ""),
        "identifier" => (string) ($item["identifier"] ?? ""),
        "picture" => isset($item["picture"]) ? (string) $item["picture"] : null,
      ];
    }

    return $integrations;
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $apiKey = $this->resolveApiKey($token);
    $safeLimit = max(1, min(100, $limit));
    $now = new DateTimeImmutable();
    $start = $now->modify("-30 days")->format(DateTimeImmutable::ATOM);
    $end = $now->modify("+30 days")->format(DateTimeImmutable::ATOM);

    $url = rtrim($this->baseUrl, "/") . "/posts?" . http_build_query([
      "startDate" => $start,
      "endDate" => $end,
    ], "", "&", PHP_QUERY_RFC3986);

    $resp = $this->transport->getJson($url, ["Authorization" => $apiKey], [], $this->name());
    $items = isset($resp["posts"]) && is_array($resp["posts"]) ? $resp["posts"] : $resp;
    $posts = [];

    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $integrationId = (string) ($item["integration"]["id"] ?? "");
      if ($target !== "" && $target !== "*" && $integrationId !== "" && $integrationId !== $target) {
        continue;
      }

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($item["id"] ?? ""),
        authorHandle: (string) ($item["integration"]["name"] ?? $integrationId),
        text: (string) ($item["content"] ?? ""),
        permalink: isset($item["releaseURL"]) ? (string) $item["releaseURL"] : null,
        publishedAt: SafeXmlParser::parseDate(isset($item["publishDate"]) ? (string) $item["publishDate"] : null),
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
    $apiKey = $this->resolveApiKey($token);
    $integrationIds = $this->resolveIntegrationIds($payload, $token);

    if ($integrationIds === []) {
      throw new SocialCapabilityException(
        "PostizAggregatorProvider requiere al menos un integrationId en extraOptions['integrationIds'] o SocialToken::externalAccountId.",
        $this->name(),
      );
    }

    $images = [];
    foreach ($payload->media as $item) {
      $images[] = ["id" => md5($item->url), "path" => $item->url];
    }

    $postsPayload = [];
    foreach ($integrationIds as $integrationId) {
      $postsPayload[] = [
        "integration" => ["id" => $integrationId],
        "value" => [[
          "content" => $payload->text,
          "image" => $images,
        ]],
        "settings" => is_array($payload->extraOptions["settings"] ?? null)
          ? $payload->extraOptions["settings"]
          : [],
      ];
    }

    $isScheduled = $payload->scheduledAt !== null;
    $body = [
      "type" => $isScheduled ? "schedule" : "now",
      "date" => ($payload->scheduledAt ?? new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
      "shortLink" => (bool) ($payload->extraOptions["shortLink"] ?? false),
      "tags" => [],
      "posts" => $postsPayload,
    ];

    $resp = $this->transport->postJson(
      rtrim($this->baseUrl, "/") . "/posts",
      $body,
      ["Authorization" => $apiKey],
      [],
      $this->name(),
    );

    $firstId = null;
    if (isset($resp[0]["postId"])) {
      $firstId = (string) $resp[0]["postId"];
    } elseif (isset($resp["id"])) {
      $firstId = (string) $resp["id"];
    }

    return new PublishResult(
      network: $this->name(),
      status: $isScheduled ? PublishResult::STATUS_SCHEDULED : PublishResult::STATUS_PUBLISHED,
      externalPostId: $firstId,
      raw: $resp,
    );
  }

  /**
   * @return list<string>
   */
  private function resolveIntegrationIds(PublishPayload $payload, SocialToken $token): array
  {
    if (isset($payload->extraOptions["integrationIds"]) && is_array($payload->extraOptions["integrationIds"])) {
      return array_values(array_filter(array_map("strval", $payload->extraOptions["integrationIds"])));
    }

    if ($token->externalAccountId !== null && trim($token->externalAccountId) !== "") {
      return [trim($token->externalAccountId)];
    }

    return [];
  }

  private function resolveApiKey(?SocialToken $token): string
  {
    $raw = $token !== null && trim($token->accessToken) !== ""
      ? trim($token->accessToken)
      : trim((string) ($this->defaultApiKey ?? ""));

    if ($raw === "") {
      throw new SocialAuthException("Se requiere una API Key de Postiz para operar con PostizAggregatorProvider.", $this->name());
    }

    return $raw;
  }
}
