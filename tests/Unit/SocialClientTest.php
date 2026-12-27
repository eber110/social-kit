<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use DateTimeImmutable;
use Eber110\SocialKit\Contracts\OEmbedResolverInterface;
use Eber110\SocialKit\Dto\OEmbedResult;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Providers\AbstractProvider;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\SocialClient;
use Eber110\SocialKit\Tests\Support\ArraySimpleCache;
use Eber110\SocialKit\Tests\Support\FrozenClock;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pruebas integrales de la fachada ergonómica SocialClient (enfoque público y personal/equipo).
 */
final class SocialClientTest extends TestCase
{
  private function buildClient(?FrozenClock $clock = null): SocialClient
  {
    $clock ??= new FrozenClock("2026-12-27T12:00:00+00:00");
    $factory = new Psr17Factory();
    $guard = new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]);

    return new SocialClient(
      httpClient: new MockPsrHttpClient(),
      requestFactory: $factory,
      streamFactory: $factory,
      cache: new ArraySimpleCache($clock),
      clock: $clock,
      urlGuard: $guard,
    );
  }

  public function testRegistraProveedoresYResuelvePerfilFeedOEmbedYAggregateFeed(): void
  {
    $client = $this->buildClient();

    $bluesky = new class extends AbstractProvider {
      public function name(): string
      {
        return "Bluesky";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(
          canReadProfile: true,
          canReadFeed: true,
          canReadPublicWithoutAuth: true,
          canPublishText: true,
          maxChars: 300,
        );
      }

      public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
      {
        return new SocialProfile("bluesky", "did:plc:1", $target, "Eber", followersCount: 150);
      }

      public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
      {
        return [
          new SocialPost("bluesky", "b1", $target, "Post antiguo", publishedAt: new DateTimeImmutable("2026-12-26T10:00:00+00:00")),
          new SocialPost("bluesky", "b2", $target, "Post nuevo", publishedAt: new DateTimeImmutable("2026-12-27T11:00:00+00:00")),
        ];
      }
    };

    $youtube = new class extends AbstractProvider {
      public function name(): string
      {
        return "youtube";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canReadFeed: true, canReadPublicWithoutAuth: true);
      }

      public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
      {
        return [
          new SocialPost("youtube", "y1", $target, "Video intermedio", publishedAt: new DateTimeImmutable("2026-12-27T08:00:00+00:00")),
        ];
      }
    };

    $failingNetwork = new class extends AbstractProvider {
      public function name(): string
      {
        return "rss";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canReadFeed: true, canReadPublicWithoutAuth: true);
      }

      public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
      {
        throw new RuntimeException("Feed RSS caído");
      }
    };

    $oembedResolver = new class implements OEmbedResolverInterface {
      public function supportsUrl(string $url): bool
      {
        return str_contains($url, "youtube.com");
      }

      public function resolve(string $url): OEmbedResult
      {
        return new OEmbedResult("youtube", $url, "<iframe>video</iframe>", "Mi Video");
      }
    };

    $client->registerProvider($bluesky)
      ->registerProvider($youtube)
      ->registerProvider($failingNetwork)
      ->registerOEmbedResolver($oembedResolver);

    self::assertTrue($client->hasProvider("BLUESKY"));
    self::assertSame(["bluesky", "youtube", "rss"], $client->registeredProviders());

    $profile = $client->profile("bluesky", "eber.bsky.social");
    self::assertSame(150, $profile->followersCount);

    $embed = $client->oembed("https://www.youtube.com/watch?v=dQw4w9WgXcQ");
    self::assertSame("<iframe>video</iframe>", $embed->html);

    // aggregateFeed combina bluesky + youtube y aísla el error de rss
    $muro = $client->aggregateFeed([
      ["network" => "bluesky", "handle" => "eber.bsky.social"],
      ["network" => "youtube", "target" => "UC123"],
      ["network" => "rss", "url" => "https://example.com/feed.xml"],
    ], limit: 10);

    self::assertCount(3, $muro);
    self::assertSame(["b2", "y1", "b1"], array_map(static fn (SocialPost $p): string => $p->id, $muro));
  }

  public function testOAuthStatePkcePublishConAutoRefreshYSchedule(): void
  {
    $clock = new FrozenClock("2026-12-27T12:00:00+00:00");
    $client = $this->buildClient($clock);

    $threads = new class extends AbstractProvider {
      public int $refreshCalls = 0;
      public ?string $lastPublishedToken = null;

      public function name(): string
      {
        return "threads";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(
          canPublishText: true,
          canPublishImage: true,
          maxChars: 500,
          maxMedia: 1,
        );
      }

      public function getAuthorizationUrl(
        string $redirectUri,
        string $state,
        array $scopes = [],
        ?string $codeChallenge = null,
      ): string {
        return "https://threads.net/oauth/authorize?" . http_build_query([
          "redirect_uri" => $redirectUri,
          "state" => $state,
          "code_challenge" => $codeChallenge,
        ]);
      }

      public function exchangeAuthorizationCode(
        string $code,
        string $redirectUri,
        ?string $codeVerifier = null,
      ): SocialToken {
        return new SocialToken(
          network: "threads",
          accessToken: "initial_access_{$code}",
          refreshToken: "refresh_1",
          expiresAt: new DateTimeImmutable("2026-12-27T12:05:00+00:00"),
        );
      }

      public function refreshToken(SocialToken $token): SocialToken
      {
        $this->refreshCalls++;

        return new SocialToken(
          network: "threads",
          accessToken: "refreshed_access_token",
          refreshToken: "refresh_2",
          expiresAt: new DateTimeImmutable("2026-12-27T18:00:00+00:00"),
        );
      }

      public function publish(PublishPayload $payload, SocialToken $token): PublishResult
      {
        $this->lastPublishedToken = $token->accessToken;

        return new PublishResult(
          network: "threads",
          status: PublishResult::STATUS_PUBLISHED,
          externalPostId: "th_999",
        );
      }
    };

    $client->registerProvider($threads);

    // 1. Flujo OAuth con PKCE + state
    $auth = $client->authUrl("threads", "https://miapp.cl/cb", ["threads_content_publish"]);
    self::assertStringContainsString("code_challenge=", $auth["url"]);
    self::assertNotNull($auth["codeVerifier"]);

    // State inválido debe fallar
    try {
      $client->connectCallback("threads", "team-1", "code123", "https://miapp.cl/cb", $auth["codeVerifier"], $auth["state"], "bad-state");
      self::fail("Se esperaba SocialAuthException por state inválido.");
    } catch (SocialAuthException) {
      $this->addToAssertionCount(1);
    }

    // State válido persiste token
    $saved = $client->connectCallback("threads", "team-1", "code123", "https://miapp.cl/cb", $auth["codeVerifier"], $auth["state"], $auth["state"]);
    self::assertSame("initial_access_code123", $saved->accessToken);

    // 2. Validación previa de capacidades (rechaza carrusel de 2 imágenes cuando maxMedia=1)
    $invalidPayload = new PublishPayload(
      text: "Hola",
      media: [
        SocialMediaItem::image("https://miapp.cl/a.jpg"),
        SocialMediaItem::image("https://miapp.cl/b.jpg"),
      ],
    );
    $validation = $client->validatePayload("threads", $invalidPayload);
    self::assertFalse($validation["valid"]);
    self::assertNotEmpty($validation["errors"]);

    // 3. Avanzamos el reloj para forzar expiración y verificar auto-refresh antes de publicar
    $clock->advance(360);

    $payload = new PublishPayload(text: "Lanzamiento SocialKit");
    $result = $client->publish("threads", "team-1", $payload);

    self::assertTrue($result->isSuccess());
    self::assertSame("th_999", $result->externalPostId);
    self::assertSame(1, $threads->refreshCalls);
    self::assertSame("refreshed_access_token", $threads->lastPublishedToken);
    self::assertSame("refreshed_access_token", $client->tokenStore()->find("team-1")?->accessToken);

    // 4. Programación de publicaciones en ScheduleStoreInterface
    $dueAt = new DateTimeImmutable("2026-12-27T14:00:00+00:00");
    $scheduled = $client->schedule("threads", "team-1", $payload, $dueAt, id: "job-1");
    self::assertSame("job-1", $scheduled->id);
    self::assertCount(0, $client->scheduleStore()->findDue(new DateTimeImmutable("2026-12-27T13:00:00+00:00")));
    self::assertCount(1, $client->scheduleStore()->findDue(new DateTimeImmutable("2026-12-27T14:00:00+00:00")));
  }

  public function testLanzaExcepcionSiProveedorNoRegistradoOAccionNoSoportada(): void
  {
    $client = $this->buildClient();

    $onlyRead = new class extends AbstractProvider {
      public function name(): string
      {
        return "readonly";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canReadFeed: true, canPublishText: false);
      }
    };
    $client->registerProvider($onlyRead);

    try {
      $client->publish("readonly", "acc-1", new PublishPayload(text: "Intento"));
      self::fail("Se esperaba SocialCapabilityException.");
    } catch (SocialCapabilityException) {
      $this->addToAssertionCount(1);
    }

    $this->expectException(InvalidArgumentException::class);
    $client->provider("inexistente");
  }
}
