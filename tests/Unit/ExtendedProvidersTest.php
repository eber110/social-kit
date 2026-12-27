<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialBudgetException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialSecurityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Providers\DribbbleProvider;
use Eber110\SocialKit\Providers\PinterestProvider;
use Eber110\SocialKit\Providers\PostizAggregatorProvider;
use Eber110\SocialKit\Providers\RedditProvider;
use Eber110\SocialKit\Providers\TikTokProvider;
use Eber110\SocialKit\Providers\TumblrProvider;
use Eber110\SocialKit\Providers\VimeoProvider;
use Eber110\SocialKit\Providers\XProvider;
use Eber110\SocialKit\Security\CostGuard;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas unitarias 100% offline para los 8 proveedores del Bloque 2B (v1.0.0).
 */
final class ExtendedProvidersTest extends TestCase
{
  /**
   * @return array{0: MockPsrHttpClient, 1: PsrHttpTransport}
   */
  private function buildTransport(): array
  {
    $http = new MockPsrHttpClient();
    $factory = new Psr17Factory();
    $guard = new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]);

    return [$http, new PsrHttpTransport($http, $factory, $factory, $guard)];
  }

  /**
   * @param array<string, mixed> $payload
   */
  private function jsonResponse(array $payload, int $status = 200): Response
  {
    return new Response(
      $status,
      ["Content-Type" => "application/json"],
      (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    );
  }

  public function testPinterestBoardsPerfilFeedYPublish(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new PinterestProvider($transport, clientId: "pin_id", clientSecret: "pin_sec", sandbox: true);

    $http->push($this->jsonResponse([
      "access_token" => "pin_tok",
      "refresh_token" => "pin_ref",
      "expires_in" => 2592000,
    ]));
    $token = $provider->exchangeAuthorizationCode("code_pin", "https://miapp.cl/pin/cb");
    self::assertTrue($token->meta["sandbox"]);
    self::assertStringStartsWith("Basic ", $http->requests()[0]->getHeaderLine("Authorization"));

    $http->push($this->jsonResponse([
      "items" => [["id" => "board_42", "name" => "Catálogo", "privacy" => "PUBLIC"]],
    ]));
    $boards = $provider->listBoards($token);
    self::assertSame("board_42", $boards[0]["id"]);

    $http->push($this->jsonResponse([
      "id" => "pin_user",
      "username" => "eber_design",
      "business_name" => "Eber Studio",
      "follower_count" => 890,
      "pin_count" => 65,
    ]));
    $profile = $provider->getProfile("me", $token);
    self::assertSame(890, $profile->followersCount);

    $http->push($this->jsonResponse(["id" => "pin_9001"]));
    $res = $provider->publish(new PublishPayload(
      text: "Nuevo producto",
      title: "Lámpara nórdica",
      linkUrl: "https://tienda.cl/lampara",
      boardId: "board_42",
      media: [SocialMediaItem::image("https://tienda.cl/img.jpg", altText: "Lámpara")],
    ), $token);

    self::assertSame(PublishResult::STATUS_PUBLISHED, $res->status);
    self::assertSame("https://www.pinterest.com/pin/pin_9001/", $res->permalink);

    $this->expectException(SocialCapabilityException::class);
    $provider->publish(new PublishPayload(text: "Sin tablero", media: [SocialMediaItem::image("https://tienda.cl/img.jpg")]), $token);
  }

  public function testTikTokInboxDraftDirectPostYPolling(): void
  {
    [$http, $transport] = $this->buildTransport();
    $provider = new TikTokProvider($transport, clientKey: "tt_key", clientSecret: "tt_sec");

    $token = new SocialToken("tiktok", "tt_acc", externalAccountId: "open_123");

    // Perfil
    $http->push($this->jsonResponse([
      "data" => [
        "user" => [
          "open_id" => "open_123",
          "display_name" => "EberTikTok",
          "follower_count" => 12400,
          "video_count" => 38,
          "is_verified" => true,
        ],
      ],
      "error" => ["code" => "ok"],
    ]));
    $profile = $provider->getProfile("me", $token);
    self::assertTrue($profile->verified);
    self::assertSame(12400, $profile->followersCount);

    // 1. Modo inbox_draft (sin auditoría Direct Post)
    $http->push($this->jsonResponse([
      "data" => ["publish_id" => "pub_inbox_1"],
      "error" => ["code" => "ok"],
    ]));
    $draft = $provider->publish(new PublishPayload(
      text: "Clip rápido",
      media: [SocialMediaItem::video("https://miapp.cl/clip.mp4")],
    ), $token);
    self::assertSame(PublishResult::STATUS_DRAFT_INBOX, $draft->status);
    self::assertSame("pub_inbox_1", $draft->containerId);

    // 2. Modo direct_post: creator_info/query + video/init + status/fetch
    $http->push($this->jsonResponse([
      "data" => ["privacy_level_options" => ["PUBLIC_TO_EVERYONE", "SELF_ONLY"]],
      "error" => ["code" => "ok"],
    ]));
    $http->push($this->jsonResponse([
      "data" => ["publish_id" => "pub_direct_2"],
      "error" => ["code" => "ok"],
    ]));
    $direct = $provider->publish(new PublishPayload(
      text: "Lanzamiento oficial",
      media: [SocialMediaItem::video("https://miapp.cl/lanzamiento.mp4")],
      extraOptions: ["postMode" => "direct_post"],
    ), $token);
    self::assertSame(PublishResult::STATUS_PENDING_PROCESSING, $direct->status);

    $http->push($this->jsonResponse([
      "data" => ["status" => "PUBLISH_COMPLETE", "publicaly_available_post_id" => ["74500001"]],
      "error" => ["code" => "ok"],
    ]));
    $done = $provider->checkPublishStatus("pub_direct_2", $token);
    self::assertSame(PublishResult::STATUS_PUBLISHED, $done->status);
    self::assertSame("74500001", $done->externalPostId);
  }

  public function testXProviderConCostGuardYProteccionLinkTax(): void
  {
    [$http, $transport] = $this->buildTransport();
    $guard = new CostGuard(["x" => 0.25]);
    $provider = new XProvider($transport, costGuard: $guard, clientId: "x_cid", allowLinkTax: false);

    // Exige PKCE obligatoriamente
    try {
      $provider->getAuthorizationUrl("https://miapp.cl/x/cb", "st_x");
      self::fail("Se esperaba SocialAuthException sin codeChallenge.");
    } catch (SocialAuthException) {
      $this->addToAssertionCount(1);
    }

    $token = new SocialToken("x", "x_tok", externalAccountId: "445566", accountHandle: "eber110");

    // 1. Perfil ($0.010)
    $http->push($this->jsonResponse([
      "data" => [
        "id" => "445566",
        "name" => "Eber",
        "username" => "eber110",
        "public_metrics" => ["followers_count" => 310, "following_count" => 90, "tweet_count" => 120],
      ],
    ]));
    $profile = $provider->getProfile("eber110", $token);
    self::assertSame(310, $profile->followersCount);
    self::assertEqualsWithDelta(0.010, $guard->spent("x"), 0.0001);

    // 2. Post normal sin enlace ($0.015)
    $http->push($this->jsonResponse(["data" => ["id" => "tw_1001"]]));
    $post = $provider->publish(new PublishPayload(text: "Hola comunidad PHP"), $token);
    self::assertSame("tw_1001", $post->externalPostId);
    self::assertEqualsWithDelta(0.015, $post->costEstimateUsd, 0.0001);

    // 3. Post con enlace SIN confirmación -> bloqueado por link tax guard
    try {
      $provider->publish(new PublishPayload(text: "Mira https://packagist.org"), $token);
      self::fail("Se esperaba SocialBudgetException por link tax no autorizado.");
    } catch (SocialBudgetException) {
      $this->addToAssertionCount(1);
    }

    // 4. Post con enlace CON confirmación ($0.200 -> total acumulado $0.225 <= $0.25)
    $http->push($this->jsonResponse(["data" => ["id" => "tw_1002"]]));
    $linkPost = $provider->publish(new PublishPayload(
      text: "Lanzamiento",
      linkUrl: "https://packagist.org/packages/eber110/social-kit",
      extraOptions: ["confirmLinkTax" => true],
    ), $token);
    self::assertEqualsWithDelta(0.200, $linkPost->costEstimateUsd, 0.0001);
    self::assertEqualsWithDelta(0.225, $guard->spent("x"), 0.0001);

    // 5. Nuevo intento que supera $0.25 -> bloqueado por CostGuard
    $this->expectException(SocialBudgetException::class);
    $provider->publish(new PublishPayload(text: "Otro con link", linkUrl: "https://example.com", extraOptions: ["confirmLinkTax" => true]), $token);
  }

  public function testTumblrRedditDribbbleYVimeo(): void
  {
    [$http, $transport] = $this->buildTransport();

    // Tumblr (lectura pública con apiKey + publicación NPF)
    $tumblr = new TumblrProvider($transport, apiKey: "tb_key");
    $http->push($this->jsonResponse([
      "response" => [
        "blog" => ["uuid" => "t:abc", "name" => "eberart", "title" => "Eber Art", "followers" => 420, "posts" => 30],
      ],
    ]));
    $tbProfile = $tumblr->getProfile("eberart");
    self::assertSame(420, $tbProfile->followersCount);

    $http->push($this->jsonResponse(["response" => ["id_string" => "7001"]]));
    $tbPub = $tumblr->publish(
      new PublishPayload(
        text: "Ilustración nueva",
        media: [SocialMediaItem::image("https://miapp.cl/art.png")],
        scheduledAt: new DateTimeImmutable("2026-12-30T10:00:00+00:00"),
      ),
      new SocialToken("tumblr", "tb_tok", externalAccountId: "eberart"),
    );
    self::assertSame(PublishResult::STATUS_SCHEDULED, $tbPub->status);

    // Reddit (con User-Agent obligatorio)
    $reddit = new RedditProvider($transport, clientId: "rd_id", clientSecret: "rd_sec", appUserAgent: "php:miapp:1.0 (by /u/eber)");
    $rdToken = new SocialToken("reddit", "rd_tok");
    $http->push($this->jsonResponse([
      "data" => [
        "children" => [[
          "data" => ["name" => "t3_abc", "title" => "SocialKit v1.0", "selftext" => "Detalles", "author" => "eber", "permalink" => "/r/PHP/comments/abc", "ups" => 95, "num_comments" => 12, "created_utc" => 1798400000],
        ]],
      ],
    ]));
    $rdPosts = $reddit->getFeed("r/PHP", 5, $rdToken);
    self::assertCount(1, $rdPosts);
    self::assertSame(95, $rdPosts[0]->likesCount);
    self::assertSame("php:miapp:1.0 (by /u/eber)", $http->requests()[2]->getHeaderLine("User-Agent"));

    $http->push($this->jsonResponse(["json" => ["errors" => [], "data" => ["name" => "t3_new", "url" => "https://www.reddit.com/r/PHP/comments/new"]]]));
    $rdPub = $reddit->publish(new PublishPayload(title: "Release", linkUrl: "https://github.com/eber110/social-kit", boardId: "r/PHP"), $rdToken);
    self::assertSame("t3_new", $rdPub->externalPostId);

    // Dribbble
    $dribbble = new DribbbleProvider($transport);
    $drToken = new SocialToken("dribbble", "dr_tok", accountHandle: "eber_ui");
    $http->push($this->jsonResponse([
      [
        "id" => 505,
        "title" => "Dashboard Minimalista",
        "description" => "<p>Diseño limpio</p>",
        "html_url" => "https://dribbble.com/shots/505",
        "published_at" => "2026-12-27T10:00:00Z",
        "images" => ["hidpi" => "https://cdn.dribbble.com/505.png"],
        "width" => 1600,
        "height" => 1200,
      ],
    ]));
    $shots = $dribbble->getFeed("me", 3, $drToken);
    self::assertCount(1, $shots);
    self::assertSame("https://cdn.dribbble.com/505.png", $shots[0]->media[0]->url);

    // Vimeo
    $vimeo = new VimeoProvider($transport, defaultAccessToken: "vm_tok");
    $http->push($this->jsonResponse([
      "data" => [[
        "uri" => "/videos/889900",
        "name" => "Reel 2026",
        "description" => "Showreel",
        "link" => "https://vimeo.com/889900",
        "duration" => 95,
        "created_time" => "2026-12-27T11:00:00+00:00",
        "stats" => ["plays" => 610],
        "pictures" => ["sizes" => [["link" => "https://i.vimeocdn.com/video/889900.jpg"]]],
        "metadata" => ["connections" => ["likes" => ["total" => 40], "comments" => ["total" => 5]]],
      ]],
    ]));
    $vmVideos = $vimeo->getFeed("me", 5);
    self::assertCount(1, $vmVideos);
    self::assertSame(95, $vmVideos[0]->media[0]->durationSeconds);
    self::assertSame(610, $vmVideos[0]->viewsCount);
  }

  public function testPostizAggregatorYBloqueoSsrfEnInstanciaLocal(): void
  {
    [$http, $transport] = $this->buildTransport();
    $postiz = new PostizAggregatorProvider($transport, baseUrl: "https://postiz.miempresa.cl/public/v1", defaultApiKey: "pz_secret");

    $http->push($this->jsonResponse([
      ["id" => "int_ig", "name" => "Instagram Tienda", "identifier" => "instagram"],
      ["id" => "int_x", "name" => "X Tienda", "identifier" => "x"],
    ]));
    $integrations = $postiz->listIntegrations();
    self::assertCount(2, $integrations);

    $http->push($this->jsonResponse([["postId" => "pz_post_1"]]));
    $res = $postiz->publish(
      new PublishPayload(
        text: "Campaña multired desde Postiz",
        media: [SocialMediaItem::image("https://miempresa.cl/promo.jpg")],
        scheduledAt: new DateTimeImmutable("2026-12-31T12:00:00+00:00"),
        extraOptions: ["integrationIds" => ["int_ig", "int_x"]],
      ),
      new SocialToken("postiz", "pz_secret"),
    );

    self::assertSame(PublishResult::STATUS_SCHEDULED, $res->status);
    self::assertSame("pz_post_1", $res->externalPostId);

    // Protección SSRF en instancia self-hosted maliciosa
    $evilPostiz = new PostizAggregatorProvider($transport, baseUrl: "https://127.0.0.1/public/v1", defaultApiKey: "x");
    $this->expectException(SocialSecurityException::class);
    $evilPostiz->listIntegrations();
  }
}
