<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Contracts\OEmbedResolverInterface;
use Eber110\SocialKit\Dto\OEmbedResult;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;

/**
 * Resolvedor oficial de oEmbed con lista blanca estricta de plataformas soportadas.
 *
 * Plataformas incluidas: YouTube, TikTok, X/Twitter, Bluesky, Vimeo e Instagram
 * (Instagram requiere configurar un `$metaAccessToken` válido de app Meta).
 */
final class OEmbedProvider implements OEmbedResolverInterface
{
  /**
   * @var array<string, array{network: string, endpoint: string, allowedDomain: string, extraParams: array<string, string>, requiresMetaToken?: bool}>
   */
  private const HOST_MAP = [
    "youtube.com" => [
      "network" => "youtube",
      "endpoint" => "https://www.youtube.com/oembed",
      "allowedDomain" => "www.youtube.com",
      "extraParams" => ["format" => "json"],
    ],
    "www.youtube.com" => [
      "network" => "youtube",
      "endpoint" => "https://www.youtube.com/oembed",
      "allowedDomain" => "www.youtube.com",
      "extraParams" => ["format" => "json"],
    ],
    "m.youtube.com" => [
      "network" => "youtube",
      "endpoint" => "https://www.youtube.com/oembed",
      "allowedDomain" => "www.youtube.com",
      "extraParams" => ["format" => "json"],
    ],
    "youtu.be" => [
      "network" => "youtube",
      "endpoint" => "https://www.youtube.com/oembed",
      "allowedDomain" => "www.youtube.com",
      "extraParams" => ["format" => "json"],
    ],
    "tiktok.com" => [
      "network" => "tiktok",
      "endpoint" => "https://www.tiktok.com/oembed",
      "allowedDomain" => "www.tiktok.com",
      "extraParams" => [],
    ],
    "www.tiktok.com" => [
      "network" => "tiktok",
      "endpoint" => "https://www.tiktok.com/oembed",
      "allowedDomain" => "www.tiktok.com",
      "extraParams" => [],
    ],
    "vm.tiktok.com" => [
      "network" => "tiktok",
      "endpoint" => "https://www.tiktok.com/oembed",
      "allowedDomain" => "www.tiktok.com",
      "extraParams" => [],
    ],
    "m.tiktok.com" => [
      "network" => "tiktok",
      "endpoint" => "https://www.tiktok.com/oembed",
      "allowedDomain" => "www.tiktok.com",
      "extraParams" => [],
    ],
    "x.com" => [
      "network" => "x",
      "endpoint" => "https://publish.twitter.com/oembed",
      "allowedDomain" => "publish.twitter.com",
      "extraParams" => [],
    ],
    "www.x.com" => [
      "network" => "x",
      "endpoint" => "https://publish.twitter.com/oembed",
      "allowedDomain" => "publish.twitter.com",
      "extraParams" => [],
    ],
    "twitter.com" => [
      "network" => "x",
      "endpoint" => "https://publish.twitter.com/oembed",
      "allowedDomain" => "publish.twitter.com",
      "extraParams" => [],
    ],
    "www.twitter.com" => [
      "network" => "x",
      "endpoint" => "https://publish.twitter.com/oembed",
      "allowedDomain" => "publish.twitter.com",
      "extraParams" => [],
    ],
    "mobile.twitter.com" => [
      "network" => "x",
      "endpoint" => "https://publish.twitter.com/oembed",
      "allowedDomain" => "publish.twitter.com",
      "extraParams" => [],
    ],
    "bsky.app" => [
      "network" => "bluesky",
      "endpoint" => "https://embed.bsky.app/oembed",
      "allowedDomain" => "embed.bsky.app",
      "extraParams" => [],
    ],
    "www.bsky.app" => [
      "network" => "bluesky",
      "endpoint" => "https://embed.bsky.app/oembed",
      "allowedDomain" => "embed.bsky.app",
      "extraParams" => [],
    ],
    "vimeo.com" => [
      "network" => "vimeo",
      "endpoint" => "https://vimeo.com/api/oembed.json",
      "allowedDomain" => "vimeo.com",
      "extraParams" => [],
    ],
    "www.vimeo.com" => [
      "network" => "vimeo",
      "endpoint" => "https://vimeo.com/api/oembed.json",
      "allowedDomain" => "vimeo.com",
      "extraParams" => [],
    ],
    "player.vimeo.com" => [
      "network" => "vimeo",
      "endpoint" => "https://vimeo.com/api/oembed.json",
      "allowedDomain" => "vimeo.com",
      "extraParams" => [],
    ],
    "instagram.com" => [
      "network" => "instagram",
      "endpoint" => "https://graph.facebook.com/v21.0/instagram_oembed",
      "allowedDomain" => "graph.facebook.com",
      "extraParams" => [],
      "requiresMetaToken" => true,
    ],
    "www.instagram.com" => [
      "network" => "instagram",
      "endpoint" => "https://graph.facebook.com/v21.0/instagram_oembed",
      "allowedDomain" => "graph.facebook.com",
      "extraParams" => [],
      "requiresMetaToken" => true,
    ],
  ];

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $metaAccessToken = null,
    private readonly ?int $maxWidth = null,
    private readonly bool $omitScript = false,
  ) {
  }

  public function supportsUrl(string $url): bool
  {
    return $this->matchHostConfig($url) !== null;
  }

  public function resolve(string $url): OEmbedResult
  {
    $config = $this->matchHostConfig($url);
    if ($config === null) {
      throw new SocialCapabilityException("La URL proporcionada no corresponde a una plataforma oEmbed soportada.");
    }

    $network = $config["network"];
    $params = array_merge($config["extraParams"], ["url" => $url]);

    if ($this->maxWidth !== null && $this->maxWidth > 0) {
      $params["maxwidth"] = (string) $this->maxWidth;
    }

    if ($this->omitScript && in_array($network, ["x", "instagram"], true)) {
      $params["omit_script"] = "true";
    }

    if (($config["requiresMetaToken"] ?? false) === true) {
      if ($this->metaAccessToken === null || trim($this->metaAccessToken) === "") {
        throw new SocialAuthException(
          "Instagram oEmbed requiere configurar un metaAccessToken (App Token o Client Token de Meta).",
          $network,
        );
      }

      $params["access_token"] = $this->metaAccessToken;
    }

    $endpointUrl = $config["endpoint"] . "?" . http_build_query($params, "", "&", PHP_QUERY_RFC3986);
    $data = $this->transport->getJson($endpointUrl, [], [$config["allowedDomain"]], $network);

    $html = (string) ($data["html"] ?? "");
    if ($html === "") {
      throw new SocialException("El endpoint oEmbed no devolvió marcado HTML válido.", $network);
    }

    return new OEmbedResult(
      network: $network,
      url: $url,
      html: $html,
      title: isset($data["title"]) ? (string) $data["title"] : null,
      authorName: isset($data["author_name"]) ? (string) $data["author_name"] : null,
      authorUrl: isset($data["author_url"]) ? (string) $data["author_url"] : null,
      thumbnailUrl: isset($data["thumbnail_url"]) ? (string) $data["thumbnail_url"] : null,
      width: isset($data["width"]) && is_numeric($data["width"]) ? (int) $data["width"] : null,
      height: isset($data["height"]) && is_numeric($data["height"]) ? (int) $data["height"] : null,
      providerName: isset($data["provider_name"]) ? (string) $data["provider_name"] : ucfirst($network),
      raw: $data,
    );
  }

  /**
   * Lista los nombres canónicos de plataformas soportadas por este resolvedor oEmbed.
   *
   * @return list<string>
   */
  public function supportedNetworks(): array
  {
    $networks = [];
    foreach (self::HOST_MAP as $config) {
      $networks[$config["network"]] = true;
    }

    return array_keys($networks);
  }

  /**
   * @return array{network: string, endpoint: string, allowedDomain: string, extraParams: array<string, string>, requiresMetaToken?: bool}|null
   */
  private function matchHostConfig(string $url): ?array
  {
    $parts = parse_url(trim($url));
    if (!is_array($parts) || !isset($parts["scheme"], $parts["host"])) {
      return null;
    }

    $scheme = strtolower((string) $parts["scheme"]);
    if ($scheme !== "https") {
      return null;
    }

    $host = strtolower(trim((string) $parts["host"]));

    return self::HOST_MAP[$host] ?? null;
  }
}
