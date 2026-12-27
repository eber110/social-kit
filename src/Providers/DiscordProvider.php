<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;

/**
 * Proveedor oficial de Discord (Webhooks y REST API v10 para Bots).
 *
 * Soporta dos modos sin fricción:
 * 1. **Webhook URL:** pasar la URL oficial `https://discord.com/api/webhooks/{id}/{token}` en `SocialToken::accessToken`.
 * 2. **Bot Token:** pasar el token de bot en `SocialToken::accessToken` y el `channelId` en `externalAccountId` o `extraOptions["channelId"]`.
 */
final class DiscordProvider extends AbstractProvider
{
  private const API_ORIGIN = "https://discord.com/api/v10";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $defaultBotToken = null,
    private readonly ?string $defaultChannelId = null,
  ) {
  }

  public function name(): string
  {
    return "discord";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: false,
      canReadFollowers: true,
      canReadPublicWithoutAuth: false,
      canOEmbed: false,
      canPublishText: true,
      canPublishImage: true,
      canPublishVideo: false,
      canPublishCarousel: true,
      maxChars: 2000,
      maxMedia: 10,
      notes: "Discord REST API v10 (Bot Token) y Webhooks oficiales con embeds ricos.",
    );
  }

  public function allowedDomains(): array
  {
    return ["discord.com", "discordapp.com"];
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $botToken = $this->resolveBotToken($token);
    $guildId = trim($target !== "" ? $target : (string) ($token?->externalAccountId ?? ""));
    if ($guildId === "") {
      throw new SocialException("Se requiere un guildId de Discord para consultar el perfil del servidor.", $this->name());
    }

    $data = $this->transport->getJson(
      self::API_ORIGIN . "/guilds/" . rawurlencode($guildId) . "?with_counts=true",
      ["Authorization" => "Bot " . $botToken],
      ["discord.com"],
      $this->name(),
    );

    $id = (string) ($data["id"] ?? $guildId);
    $icon = isset($data["icon"]) && is_string($data["icon"]) && $data["icon"] !== ""
      ? "https://cdn.discordapp.com/icons/{$id}/{$data['icon']}.png"
      : null;

    return new SocialProfile(
      network: $this->name(),
      id: $id,
      username: $id,
      displayName: (string) ($data["name"] ?? $id),
      bio: isset($data["description"]) && trim((string) $data["description"]) !== ""
        ? (string) $data["description"]
        : null,
      avatarUrl: $icon,
      profileUrl: null,
      followersCount: isset($data["approximate_member_count"]) ? (int) $data["approximate_member_count"] : null,
      raw: $data,
    );
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $body = $this->buildMessageBody($payload);
    $isWebhook = ($token->meta["mode"] ?? null) === "webhook"
      || str_starts_with(trim($token->accessToken), "https://discord.com/api/webhooks/")
      || str_starts_with(trim($token->accessToken), "https://discordapp.com/api/webhooks/");

    if ($isWebhook) {
      $webhookUrl = trim($token->accessToken);
      $separator = str_contains($webhookUrl, "?") ? "&" : "?";
      $targetUrl = $webhookUrl . $separator . "wait=true";

      if (isset($payload->extraOptions["username"]) && is_string($payload->extraOptions["username"])) {
        $body["username"] = $payload->extraOptions["username"];
      }
      if (isset($payload->extraOptions["avatarUrl"]) && is_string($payload->extraOptions["avatarUrl"])) {
        $body["avatar_url"] = $payload->extraOptions["avatarUrl"];
      }

      $data = $this->transport->postJson($targetUrl, $body, [], $this->allowedDomains(), $this->name());

      return $this->mapMessageResult($data);
    }

    $botToken = $this->resolveBotToken($token);
    $channelId = trim((string) ($payload->extraOptions["channelId"] ?? $token->externalAccountId ?? $this->defaultChannelId ?? ""));
    if ($channelId === "") {
      throw new SocialException("Se requiere channelId para publicar con Bot Token en Discord.", $this->name());
    }

    $data = $this->transport->postJson(
      self::API_ORIGIN . "/channels/" . rawurlencode($channelId) . "/messages",
      $body,
      ["Authorization" => "Bot " . $botToken],
      ["discord.com"],
      $this->name(),
    );

    return $this->mapMessageResult($data);
  }

  /**
   * @return array<string, mixed>
   */
  private function buildMessageBody(PublishPayload $payload): array
  {
    $body = [];
    if (trim($payload->text) !== "") {
      $body["content"] = $payload->text;
    }

    $embeds = [];
    if ($payload->title !== null || $payload->linkUrl !== null || $payload->media !== []) {
      $primaryEmbed = [];
      if ($payload->title !== null && trim($payload->title) !== "") {
        $primaryEmbed["title"] = trim($payload->title);
      }
      if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "") {
        $primaryEmbed["url"] = trim($payload->linkUrl);
      }
      if (isset($payload->extraOptions["embedColor"]) && is_int($payload->extraOptions["embedColor"])) {
        $primaryEmbed["color"] = $payload->extraOptions["embedColor"];
      }

      foreach (array_slice($payload->media, 0, 10) as $index => $item) {
        if ($index === 0) {
          $primaryEmbed["image"] = ["url" => $item->url];
        } else {
          $embeds[] = [
            "url" => $payload->linkUrl ?? $item->url,
            "image" => ["url" => $item->url],
          ];
        }
      }

      if ($primaryEmbed !== []) {
        array_unshift($embeds, $primaryEmbed);
      }
    }

    if ($embeds !== []) {
      $body["embeds"] = $embeds;
    }

    return $body;
  }

  /**
   * @param array<string, mixed> $data
   */
  private function mapMessageResult(array $data): PublishResult
  {
    $messageId = isset($data["id"]) ? (string) $data["id"] : null;
    $channelId = isset($data["channel_id"]) ? (string) $data["channel_id"] : null;
    $guildId = isset($data["guild_id"]) ? (string) $data["guild_id"] : null;
    $permalink = ($guildId !== null && $channelId !== null && $messageId !== null)
      ? "https://discord.com/channels/{$guildId}/{$channelId}/{$messageId}"
      : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $messageId,
      permalink: $permalink,
      raw: $data,
    );
  }

  private function resolveBotToken(?SocialToken $token): string
  {
    $raw = $token !== null && trim($token->accessToken) !== ""
      ? trim($token->accessToken)
      : trim((string) ($this->defaultBotToken ?? ""));

    if ($raw === "") {
      throw new SocialAuthException("Se requiere un Bot Token de Discord para esta operación.", $this->name());
    }

    return $raw;
  }
}
