<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Providers\BlueskyProvider;
use Eber110\SocialKit\Providers\DiscordProvider;
use Eber110\SocialKit\Providers\FacebookPageProvider;
use Eber110\SocialKit\Providers\InstagramProvider;
use Eber110\SocialKit\Providers\LinkedInProvider;
use Eber110\SocialKit\Providers\MastodonProvider;
use Eber110\SocialKit\Providers\TelegramProvider;
use Eber110\SocialKit\Providers\ThreadsProvider;
use Eber110\SocialKit\Providers\YouTubeProvider;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas unitarias 100% offline para los 9 proveedores de OAuth y publicación del Bloque 2A.
 */
final class PublishingProvidersTest extends TestCase
{
  /**
   * @return array{0: MockPsrHttpClient, 1: PsrHttpTransport}
   */
  private function buildTransport(): array
  {
    $http = new MockPsrHttpClient();
    $factory = new Psr17Factory();
    $guard = new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]);

    $transport = new PsrHttpTransport($http, $factory, $factory, $guard);

    return [$http, $transport];
  }

  /**
   * @param array<string, mixed> $payload
   * @param array<string, string> $headers
   */
  private function jsonResponse(array $payload, int $status = 200, array $headers = []): Response
  {
    return new Response(
      $status,
      array_merge(["Content-Type" => "application/json"], $headers),
      (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    );
  }

  public function testBlueskyPublishConFacetsUtf8UploadBlobYRefresh(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new BlueskyProvider($transport);

    $token = new SocialToken(
      network: "bluesky",
      accessToken: "jwt_access",
      refreshToken: "jwt_refresh",
      externalAccountId: "did:plc:eber110",
      accountHandle: "eber.bsky.social",
      meta: ["pds" => "https://bsky.social"],
    );

    // 1. uploadBlob + createRecord
    $http->push($this->jsonResponse([
      "blob" => ['$type' => "blob", "ref" => ['$link' => "bafk123"], "mimeType" => "image/jpeg", "size" => 4],
    ]));
    $http->push($this->jsonResponse([
      "uri" => "at://did:plc:eber110/app.bsky.feed.post/3kxyz999",
      "cid" => "bafyreipub1",
    ]));

    $text = "Lanzamiento en español: https://packagist.org #Programación";
    $payload = new PublishPayload(
      text: $text,
      media: [SocialMediaItem::image("https://miapp.cl/cover.jpg", altText: "Portada")],
      extraOptions: [
        "mediaBlobs" => [[
          "bytes" => "JPEG",
          "mimeType" => "image/jpeg",
          "alt" => "Portada",
        ]],
      ],
    );

    $result = $provider->publish($payload, $token);
    self::assertTrue($result->isSuccess());
    self::assertSame("https://bsky.app/profile/eber.bsky.social/post/3kxyz999", $result->permalink);

    // Verificamos que los offsets UTF-8 de facets sean exactos en bytes (ñ ocupa 2 bytes)
    $createBody = json_decode((string) $http->requests()[1]->getBody(), true);
    $facets = $createBody["record"]["facets"] ?? [];
    self::assertCount(2, $facets);
    $tagSlice = substr($text, $facets[1]["index"]["byteStart"], $facets[1]["index"]["byteEnd"] - $facets[1]["index"]["byteStart"]);
    self::assertSame("#Programación", $tagSlice);

    // 2. refreshSession
    $http->push($this->jsonResponse([
      "accessJwt" => "jwt_new_access",
      "refreshJwt" => "jwt_new_refresh",
      "did" => "did:plc:eber110",
      "handle" => "eber.bsky.social",
    ]));
    $refreshed = $provider->refreshToken($token);
    self::assertSame("jwt_new_access", $refreshed->accessToken);
  }

  public function testMastodonRegistroDinamicoOAuthYPublicacionProgramada(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new MastodonProvider($transport, defaultInstance: "fosstodon.org", clientId: "cid", clientSecret: "csec");

    $http->push($this->jsonResponse(["client_id" => "dyn_id", "client_secret" => "dyn_sec"]));
    $app = $provider->registerApplication("fosstodon.org", "SocialKit", "https://miapp.cl/cb");
    self::assertSame("dyn_id", $app["clientId"]);

    $authUrl = $provider->getAuthorizationUrl("https://miapp.cl/cb", "st123", ["write:statuses"], "chal123");
    self::assertStringContainsString("https://fosstodon.org/oauth/authorize", $authUrl);
    self::assertStringContainsString("code_challenge=chal123", $authUrl);

    $http->push($this->jsonResponse(["access_token" => "masto_tok", "scope" => "read write"]));
    $token = $provider->exchangeAuthorizationCode("code1", "https://miapp.cl/cb", "verif1");
    self::assertSame("fosstodon.org", $token->meta["instance"]);

    $http->push($this->jsonResponse([
      "id" => "sched_55",
      "scheduled_at" => "2026-12-28T10:00:00Z",
    ]));

    $scheduledPayload = new PublishPayload(
      text: "Post programado nativamente en Mastodon",
      scheduledAt: new DateTimeImmutable("2026-12-28T10:00:00+00:00"),
    );

    $result = $provider->publish($scheduledPayload, $token);
    self::assertSame(PublishResult::STATUS_SCHEDULED, $result->status);
    self::assertSame("sched_55", $result->externalPostId);
    self::assertNotSame("", $http->requests()[2]->getHeaderLine("Idempotency-Key"));
  }

  public function testYouTubeOAuthYResumableUpload(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new YouTubeProvider($transport, clientId: "yt_cid", clientSecret: "yt_csec");

    $authUrl = $provider->getAuthorizationUrl("https://miapp.cl/cb", "st_yt", [], "chal_yt");
    self::assertStringContainsString("accounts.google.com/o/oauth2/v2/auth", $authUrl);

    $http->push($this->jsonResponse([
      "access_token" => "yt_acc",
      "refresh_token" => "yt_ref",
      "expires_in" => 3600,
    ]));
    $token = $provider->exchangeAuthorizationCode("code_yt", "https://miapp.cl/cb", "ver_yt");
    self::assertSame("yt_acc", $token->accessToken);

    // 1. Init Resumable Upload -> Location header, 2. PUT bytes -> video creado
    $http->push(new Response(200, ["Location" => "https://www.googleapis.com/upload/youtube/v3/videos?upload_id=abc123"]));
    $http->push($this->jsonResponse(["id" => "vid_98765"]));

    $payload = new PublishPayload(
      text: "Descripción de mi Short #Shorts",
      title: "Mi Short PHP",
      media: [SocialMediaItem::video("https://miapp.cl/short.mp4")],
      scheduledAt: new DateTimeImmutable("2026-12-29T18:00:00+00:00"),
      extraOptions: ["videoBytes" => "MP4BYTES", "tags" => ["php", "psr"]],
    );

    $res = $provider->publish($payload, $token);
    self::assertSame(PublishResult::STATUS_SCHEDULED, $res->status);
    self::assertSame("https://www.youtube.com/watch?v=vid_98765", $res->permalink);

    // Verificar que al programar YouTube fuerza privacyStatus=private
    $initMeta = json_decode((string) $http->requests()[1]->getBody(), true);
    self::assertSame("private", $initMeta["status"]["privacyStatus"]);
  }

  public function testInstagramLoginOAuthPerfilFeedYPublicacion2Pasos(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new InstagramProvider($transport, appId: "ig_app", appSecret: "ig_sec");

    $authUrl = $provider->getAuthorizationUrl("https://miapp.cl/ig/cb", "st_ig");
    self::assertStringContainsString("instagram.com/oauth/authorize", $authUrl);

    // Short-lived -> Long-lived automático
    $http->push($this->jsonResponse(["access_token" => "short_ig", "user_id" => "1784140001"]));
    $http->push($this->jsonResponse(["access_token" => "long_ig_60d", "expires_in" => 5184000]));
    $token = $provider->exchangeAuthorizationCode("code_ig", "https://miapp.cl/ig/cb");
    self::assertSame("long_ig_60d", $token->accessToken);
    self::assertSame("1784140001", $token->externalAccountId);

    // Perfil y Feed
    $http->push($this->jsonResponse([
      "id" => "1784140001",
      "username" => "mi_tienda",
      "name" => "Mi Tienda",
      "followers_count" => 4800,
      "media_count" => 120,
    ]));
    $profile = $provider->getProfile("me", $token);
    self::assertSame(4800, $profile->followersCount);

    // Reel asíncrono: publish -> PENDING_PROCESSING -> checkPublishStatus(FINISHED) -> media_publish
    $http->push($this->jsonResponse(["id" => "cont_reel_1"]));
    $pending = $provider->publish(new PublishPayload(
      text: "Nuevo Reel",
      media: [SocialMediaItem::video("https://miapp.cl/reel.mp4")],
    ), $token);
    self::assertSame(PublishResult::STATUS_PENDING_PROCESSING, $pending->status);
    self::assertSame("cont_reel_1", $pending->containerId);

    $http->push($this->jsonResponse(["id" => "cont_reel_1", "status_code" => "FINISHED"]));
    $http->push($this->jsonResponse(["id" => "ig_published_777"]));
    $final = $provider->checkPublishStatus("cont_reel_1", $token);
    self::assertSame(PublishResult::STATUS_PUBLISHED, $final->status);
    self::assertSame("ig_published_777", $final->externalPostId);
  }

  public function testThreadsOAuthPerfilInsightsYPublicacionTexto(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new ThreadsProvider($transport, appId: "th_app", appSecret: "th_sec");

    $http->push($this->jsonResponse(["access_token" => "short_th", "user_id" => "99001"]));
    $http->push($this->jsonResponse(["access_token" => "long_th_60d", "expires_in" => 5184000]));
    $token = $provider->exchangeAuthorizationCode("code_th", "https://miapp.cl/th/cb");
    self::assertSame("long_th_60d", $token->accessToken);

    // Perfil + insights seguidores
    $http->push($this->jsonResponse([
      "id" => "99001",
      "username" => "eber_th",
      "name" => "Eber",
      "threads_biography" => "PHP Dev",
    ]));
    $http->push($this->jsonResponse(["data" => [["total_value" => ["value" => 650]]]]));

    $profile = $provider->getProfile("me", $token);
    self::assertSame(650, $profile->followersCount);

    // Publicación texto 2 pasos
    $http->push($this->jsonResponse(["id" => "th_cont_1"]));
    $http->push($this->jsonResponse(["id" => "th_post_1"]));
    $res = $provider->publish(new PublishPayload(text: "Hola desde SocialKit"), $token);
    self::assertSame(PublishResult::STATUS_PUBLISHED, $res->status);
    self::assertSame("th_post_1", $res->externalPostId);
  }

  public function testFacebookPagesSoloPaginasYPublicacionProgramada(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new FacebookPageProvider($transport, appId: "fb_app", appSecret: "fb_sec");

    $userToken = new SocialToken("facebook", "user_tok");
    $http->push($this->jsonResponse([
      "data" => [[
        "id" => "10203040",
        "name" => "Mi Marca Oficial",
        "access_token" => "page_tok_abc",
        "category" => "Software",
      ]],
    ]));

    $pages = $provider->listManagedPages($userToken);
    self::assertCount(1, $pages);
    $pageToken = $pages[0];
    self::assertSame("10203040", $pageToken->externalAccountId);

    $http->push($this->jsonResponse(["id" => "10203040_999"]));
    $res = $provider->publish(new PublishPayload(
      text: "Lanzamiento de producto",
      linkUrl: "https://miapp.cl/producto",
      scheduledAt: new DateTimeImmutable("2026-12-30T15:00:00+00:00"),
    ), $pageToken);
    self::assertSame(PublishResult::STATUS_SCHEDULED, $res->status);
    self::assertSame("10203040_999", $res->externalPostId);

    // Rechazo explícito de perfiles personales ("me")
    $this->expectException(SocialCapabilityException::class);
    $provider->getProfile("me", $userToken);
  }

  public function testLinkedInOidcRestPostsYRechazoFeedPersonal(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new LinkedInProvider($transport, clientId: "li_cid", clientSecret: "li_csec");

    $token = new SocialToken("linkedin", "li_tok", externalAccountId: "abcPersonId");

    $http->push($this->jsonResponse([
      "sub" => "abcPersonId",
      "name" => "Eber Developer",
      "email" => "eber@example.com",
      "picture" => "https://media.licdn.com/pic.jpg",
    ]));
    $profile = $provider->getProfile("me", $token);
    self::assertSame("urn:li:person:abcPersonId", $profile->id);

    // Publicar extrayendo URN desde header x-restli-id (HTTP 201 sin cuerpo)
    $http->push(new Response(201, ["x-restli-id" => "urn:li:share:777888999"], ""));
    $res = $provider->publish(new PublishPayload(
      text: "Nuevo paquete open source en Packagist",
      linkUrl: "https://packagist.org/packages/eber110/social-kit",
      title: "eber110/social-kit",
    ), $token);

    self::assertSame(PublishResult::STATUS_PUBLISHED, $res->status);
    self::assertSame("urn:li:share:777888999", $res->externalPostId);
    self::assertSame("2.0.0", $http->requests()[1]->getHeaderLine("X-Restli-Protocol-Version"));

    // Lectura de feed personal bloqueada explícitamente
    $this->expectException(SocialCapabilityException::class);
    $provider->getFeed("me", 5, $token);
  }

  public function testTelegramYDiscordPublicacionYPerfil(): void
  {
    [$http, $transport] = $this->buildTransport();

    // Telegram
    $telegram = new TelegramProvider($transport);
    $tgToken = new SocialToken("telegram", "123456:BOT_SECRET", externalAccountId: "@mi_canal");

    $http->push($this->jsonResponse(["ok" => true, "result" => ["id" => -100123, "title" => "Canal Dev", "username" => "mi_canal"]]));
    $http->push($this->jsonResponse(["ok" => true, "result" => 2300]));
    $tgProfile = $telegram->getProfile("@mi_canal", $tgToken);
    self::assertSame(2300, $tgProfile->followersCount);
    self::assertSame("https://t.me/mi_canal", $tgProfile->profileUrl);

    $http->push($this->jsonResponse(["ok" => true, "result" => [["message_id" => 501], ["message_id" => 502]]]));
    $tgAlbum = $telegram->publish(new PublishPayload(
      text: "Galería de lanzamiento",
      media: [
        SocialMediaItem::image("https://miapp.cl/1.jpg"),
        SocialMediaItem::image("https://miapp.cl/2.jpg"),
      ],
    ), $tgToken);
    self::assertSame("501", $tgAlbum->externalPostId);
    self::assertSame("https://t.me/mi_canal/501", $tgAlbum->permalink);

    // Discord Webhook con embed rico
    $discord = new DiscordProvider($transport);
    $webhookToken = new SocialToken(
      network: "discord",
      accessToken: "https://discord.com/api/webhooks/111/secret_token",
      meta: ["mode" => "webhook"],
    );

    $http->push($this->jsonResponse([
      "id" => "msg_900",
      "channel_id" => "chan_1",
      "guild_id" => "guild_1",
    ]));
    $dcResult = $discord->publish(new PublishPayload(
      text: "¡Nueva versión disponible!",
      title: "SocialKit v0.2.0",
      linkUrl: "https://github.com/eber110/social-kit",
      media: [SocialMediaItem::image("https://miapp.cl/banner.png")],
    ), $webhookToken);

    self::assertSame("msg_900", $dcResult->externalPostId);
    self::assertSame("https://discord.com/channels/guild_1/chan_1/msg_900", $dcResult->permalink);

    // Discord Bot getProfile (guild)
    $botToken = new SocialToken("discord", "bot_secret_xyz", externalAccountId: "guild_1");
    $http->push($this->jsonResponse([
      "id" => "guild_1",
      "name" => "Comunidad Eber",
      "approximate_member_count" => 940,
      "icon" => "abcicon",
    ]));
    $dcProfile = $discord->getProfile("guild_1", $botToken);
    self::assertSame(940, $dcProfile->followersCount);
  }

  public function testInstagramUnifiedLoginOAuthSuatPerfilFeedCarruselStoriesYNoRefresh(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new InstagramProvider(
      transport: $transport,
      appId: "1149435164588354",
      appSecret: "meta_secret_test",
      configId: "9988776655",
    );

    self::assertTrue($provider->isUnifiedLogin());

    // 1. URL OAuth usa facebook.com/v27.0/dialog/oauth + config_id (sin scope dinámico)
    $authUrl = $provider->getAuthorizationUrl(
      redirectUri: "https://clikhub.app/oauth/instagram/callback",
      state: "st_unified",
      scopes: ["instagram_basic"],
      codeChallenge: "chal_unified",
    );
    self::assertStringStartsWith("https://www.facebook.com/v27.0/dialog/oauth?", $authUrl);
    self::assertStringContainsString("client_id=1149435164588354", $authUrl);
    self::assertStringContainsString("config_id=9988776655", $authUrl);
    self::assertStringContainsString("code_challenge=chal_unified", $authUrl);
    self::assertStringNotContainsString("scope=", $authUrl);

    // 2. Intercambio code -> SUAT sin caducidad + descubrimiento /me/assigned_instagram_accounts
    $http->push($this->jsonResponse(["access_token" => "suat_tok_123", "token_type" => "bearer"]));
    $http->push($this->jsonResponse([
      "data" => [
        ["id" => "1784149999", "username" => "clikhub_oficial"],
      ],
    ]));

    $token = $provider->exchangeAuthorizationCode("code_uni", "https://clikhub.app/oauth/instagram/callback");
    self::assertSame("suat_tok_123", $token->accessToken);
    self::assertNull($token->expiresAt);
    self::assertSame("1784149999", $token->externalAccountId);
    self::assertSame("clikhub_oficial", $token->accountHandle);
    self::assertSame("unified", $token->meta["auth_mode"] ?? null);
    self::assertStringContainsString("graph.facebook.com/v27.0/oauth/access_token", (string) $http->requests()[0]->getUri());
    self::assertStringContainsString("graph.facebook.com/v27.0/me/assigned_instagram_accounts", (string) $http->requests()[1]->getUri());

    // 3. refreshToken sobre SUAT sin expiración devuelve el token intacto sin llamar a la red
    $countBeforeRefresh = count($http->requests());
    $sameToken = $provider->refreshToken($token);
    self::assertSame("suat_tok_123", $sameToken->accessToken);
    self::assertCount($countBeforeRefresh, $http->requests());

    // 4. Perfil usa /{ig-user-id} en graph.facebook.com (nunca /me)
    $http->push($this->jsonResponse([
      "id" => "1784149999",
      "username" => "clikhub_oficial",
      "name" => "Clikhub",
      "biography" => "Perfiles y enlaces",
      "followers_count" => 12400,
      "follows_count" => 180,
      "media_count" => 54,
      "profile_picture_url" => "https://scontent.cdninstagram.com/avatar.jpg",
    ]));
    $profile = $provider->getProfile("me", $token);
    self::assertSame(12400, $profile->followersCount);
    self::assertStringContainsString("graph.facebook.com/v27.0/1784149999", (string) $http->requests()[2]->getUri());

    // 5. Feed con álbum carrusel (children) + Stories activas 24h
    $http->push($this->jsonResponse([
      "data" => [
        [
          "id" => "m_carousel",
          "caption" => "Carrusel",
          "media_type" => "CAROUSEL_ALBUM",
          "permalink" => "https://www.instagram.com/p/abc/",
          "timestamp" => "2027-01-01T12:00:00+0000",
          "like_count" => 42,
          "children" => [
            "data" => [
              ["id" => "c1", "media_type" => "IMAGE", "media_url" => "https://scontent.cdninstagram.com/1.jpg"],
              ["id" => "c2", "media_type" => "VIDEO", "media_url" => "https://scontent.cdninstagram.com/2.mp4", "thumbnail_url" => "https://scontent.cdninstagram.com/2.jpg"],
            ],
          ],
        ],
      ],
    ]));
    $feed = $provider->getFeed("me", 9, $token);
    self::assertCount(1, $feed);
    self::assertCount(2, $feed[0]->media);
    self::assertSame("video", $feed[0]->media[1]->type);
    self::assertStringContainsString("graph.facebook.com/v27.0/1784149999/media", (string) $http->requests()[3]->getUri());

    $http->push($this->jsonResponse([
      "data" => [
        [
          "id" => "st_1",
          "media_type" => "IMAGE",
          "media_url" => "https://scontent.cdninstagram.com/story.jpg",
          "permalink" => "https://www.instagram.com/stories/clikhub_oficial/1/",
          "timestamp" => "2027-01-01T13:00:00+0000",
        ],
      ],
    ]));
    $stories = $provider->getStories("me", $token);
    self::assertCount(1, $stories);
    self::assertSame("st_1", $stories[0]->id);
    self::assertStringContainsString("graph.facebook.com/v27.0/1784149999/stories", (string) $http->requests()[4]->getUri());

    // 6. Error claro si Meta no asigna ninguna cuenta profesional
    $http->push($this->jsonResponse(["access_token" => "suat_empty"]));
    $http->push($this->jsonResponse(["data" => []]));
    $this->expectException(\Eber110\SocialKit\Exceptions\SocialAuthException::class);
    $provider->exchangeAuthorizationCode("code_empty", "https://clikhub.app/oauth/instagram/callback");
  }
}
