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
 * Proveedor oficial de Telegram (Bot API — `api.telegram.org`).
 *
 * Cero fricción para canales de difusión y comunidades: permite consultar información y miembros
 * de un canal (`getChat`, `getChatMemberCount`) y publicar texto, fotos, videos y álbumes (`sendMediaGroup`).
 */
final class TelegramProvider extends AbstractProvider
{
  private const API_ORIGIN = "https://api.telegram.org";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $defaultBotToken = null,
    private readonly ?string $defaultChatId = null,
  ) {
  }

  public function name(): string
  {
    return "telegram";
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
      canPublishVideo: true,
      canPublishCarousel: true,
      maxChars: 4096,
      maxMedia: 10,
      notes: "Telegram Bot API oficial sin App Review. Soporta canales/grupos con texto, fotos, videos y álbumes (hasta 10 medios).",
    );
  }

  public function allowedDomains(): array
  {
    return ["api.telegram.org"];
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $botToken = $this->resolveBotToken($token);
    $chatId = trim($target !== "" ? $target : (string) ($token?->externalAccountId ?? $this->defaultChatId ?? ""));

    if ($chatId === "") {
      throw new SocialException("Se requiere un chat_id o @canal de Telegram para consultar el perfil.", $this->name());
    }

    $chatResp = $this->callBot($botToken, "getChat", ["chat_id" => $chatId]);
    $chat = isset($chatResp["result"]) && is_array($chatResp["result"]) ? $chatResp["result"] : [];

    $membersCount = null;
    try {
      $countResp = $this->callBot($botToken, "getChatMemberCount", ["chat_id" => $chatId]);
      if (isset($countResp["result"]) && is_numeric($countResp["result"])) {
        $membersCount = (int) $countResp["result"];
      }
    } catch (SocialException) {
      $membersCount = null;
    }

    $username = isset($chat["username"]) ? (string) $chat["username"] : ltrim($chatId, "@");
    $title = (string) ($chat["title"] ?? $username);

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($chat["id"] ?? $chatId),
      username: $username,
      displayName: $title,
      bio: isset($chat["description"]) && trim((string) $chat["description"]) !== ""
        ? (string) $chat["description"]
        : null,
      avatarUrl: null,
      profileUrl: isset($chat["username"]) && (string) $chat["username"] !== ""
        ? ("https://t.me/" . rawurlencode((string) $chat["username"]))
        : null,
      followersCount: $membersCount,
      raw: $chat,
    );
  }

  public function publish(PublishPayload $payload, SocialToken $token): PublishResult
  {
    $botToken = $this->resolveBotToken($token);
    $chatId = trim((string) ($payload->extraOptions["chatId"] ?? $token->externalAccountId ?? $this->defaultChatId ?? ""));

    if ($chatId === "") {
      throw new SocialException("Se requiere chatId (en extraOptions, externalAccountId o defaultChatId) para publicar en Telegram.", $this->name());
    }

    $parseMode = isset($payload->extraOptions["parseMode"]) && is_string($payload->extraOptions["parseMode"])
      ? $payload->extraOptions["parseMode"]
      : null;

    $text = $this->composeText($payload);
    $mediaCount = count($payload->media);

    if ($mediaCount === 0) {
      $params = ["chat_id" => $chatId, "text" => $text];
      if ($parseMode !== null) {
        $params["parse_mode"] = $parseMode;
      }
      if (($payload->extraOptions["disablePreview"] ?? false) === true) {
        $params["disable_web_page_preview"] = true;
      }

      $resp = $this->callBot($botToken, "sendMessage", $params);
      return $this->mapMessageResult($resp, $chatId);
    }

    if ($mediaCount === 1) {
      $item = $payload->media[0];
      $isVideo = $item->type === "video";
      $method = $isVideo ? "sendVideo" : "sendPhoto";
      $field = $isVideo ? "video" : "photo";

      $params = [
        "chat_id" => $chatId,
        $field => $item->url,
        "caption" => $text,
      ];
      if ($parseMode !== null) {
        $params["parse_mode"] = $parseMode;
      }

      $resp = $this->callBot($botToken, $method, $params);
      return $this->mapMessageResult($resp, $chatId);
    }

    $album = [];
    foreach (array_slice($payload->media, 0, 10) as $index => $item) {
      $entry = [
        "type" => $item->type === "video" ? "video" : "photo",
        "media" => $item->url,
      ];
      if ($index === 0 && $text !== "") {
        $entry["caption"] = $text;
        if ($parseMode !== null) {
          $entry["parse_mode"] = $parseMode;
        }
      }
      $album[] = $entry;
    }

    $resp = $this->callBot($botToken, "sendMediaGroup", [
      "chat_id" => $chatId,
      "media" => $album,
    ]);

    $firstMessage = isset($resp["result"][0]) && is_array($resp["result"][0]) ? $resp["result"][0] : [];
    $messageId = isset($firstMessage["message_id"]) ? (string) $firstMessage["message_id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $messageId,
      permalink: $this->buildPermalink($chatId, $messageId),
      raw: $resp,
    );
  }

  /**
   * @param array<string, mixed> $params
   * @return array<string, mixed>
   */
  private function callBot(string $botToken, string $method, array $params): array
  {
    $url = self::API_ORIGIN . "/bot{$botToken}/{$method}";
    $data = $this->transport->postJson($url, $params, [], ["api.telegram.org"], $this->name());

    if (($data["ok"] ?? true) === false) {
      throw new SocialException(
        "Telegram Bot API rechazó la operación: " . (string) ($data["description"] ?? "error desconocido"),
        $this->name(),
        $data,
      );
    }

    return $data;
  }

  /**
   * @param array<string, mixed> $resp
   */
  private function mapMessageResult(array $resp, string $chatId): PublishResult
  {
    $result = isset($resp["result"]) && is_array($resp["result"]) ? $resp["result"] : [];
    $messageId = isset($result["message_id"]) ? (string) $result["message_id"] : null;

    return new PublishResult(
      network: $this->name(),
      status: PublishResult::STATUS_PUBLISHED,
      externalPostId: $messageId,
      permalink: $this->buildPermalink($chatId, $messageId),
      raw: $resp,
    );
  }

  private function buildPermalink(string $chatId, ?string $messageId): ?string
  {
    if ($messageId === null || !str_starts_with($chatId, "@")) {
      return null;
    }

    return "https://t.me/" . rawurlencode(ltrim($chatId, "@")) . "/" . rawurlencode($messageId);
  }

  private function composeText(PublishPayload $payload): string
  {
    $text = trim($payload->text);
    if ($payload->linkUrl !== null && trim($payload->linkUrl) !== "" && !str_contains($text, trim($payload->linkUrl))) {
      $text = $text !== "" ? ($text . "\n" . trim($payload->linkUrl)) : trim($payload->linkUrl);
    }

    return $text;
  }

  private function resolveBotToken(?SocialToken $token): string
  {
    $raw = $token !== null && trim($token->accessToken) !== ""
      ? trim($token->accessToken)
      : trim((string) ($this->defaultBotToken ?? ""));

    if ($raw === "") {
      throw new SocialAuthException("Se requiere un Bot Token de Telegram para operar con este proveedor.", $this->name());
    }

    return $raw;
  }
}
