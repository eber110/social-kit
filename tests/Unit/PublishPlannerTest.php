<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\ScheduledPost;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialRateLimitException;
use Eber110\SocialKit\Providers\AbstractProvider;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\SocialClient;
use Eber110\SocialKit\Tests\Support\ArraySimpleCache;
use Eber110\SocialKit\Tests\Support\FrozenClock;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas deterministas del planificador PublishPlanner (cola, backoff, polling asíncrono y refresh proactivo).
 */
final class PublishPlannerTest extends TestCase
{
  private function createClient(FrozenClock $clock): SocialClient
  {
    $factory = new Psr17Factory();

    return new SocialClient(
      httpClient: new MockPsrHttpClient(),
      requestFactory: $factory,
      streamFactory: $factory,
      cache: new ArraySimpleCache($clock),
      clock: $clock,
      urlGuard: new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]),
    );
  }

  public function testProcesaColaConExitoPollingAsincronoYBackoffPorRateLimit(): void
  {
    $clock = new FrozenClock("2026-12-27T12:00:00+00:00");
    $client = $this->createClient($clock);

    $asyncProvider = new class extends AbstractProvider {
      public int $pollCalls = 0;

      public function name(): string
      {
        return "instagram";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canPublishText: true, requiresAsyncPoll: true);
      }

      public function publish(PublishPayload $payload, SocialToken $token): PublishResult
      {
        return new PublishResult(
          network: "instagram",
          status: PublishResult::STATUS_PENDING_PROCESSING,
          containerId: "ig_cont_55",
        );
      }

      public function checkPublishStatus(string $containerId, SocialToken $token): PublishResult
      {
        $this->pollCalls++;
        if ($this->pollCalls === 1) {
          return new PublishResult("instagram", PublishResult::STATUS_PENDING_PROCESSING, containerId: $containerId);
        }

        return new PublishResult("instagram", PublishResult::STATUS_PUBLISHED, externalPostId: "ig_post_99", containerId: $containerId);
      }
    };

    $flakyProvider = new class extends AbstractProvider {
      public int $calls = 0;

      public function name(): string
      {
        return "bluesky";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canPublishText: true);
      }

      public function publish(PublishPayload $payload, SocialToken $token): PublishResult
      {
        $this->calls++;
        if ($this->calls === 1) {
          throw new SocialRateLimitException("Rate limit temporal", "bluesky", retryAfterSeconds: 120);
        }

        return new PublishResult("bluesky", PublishResult::STATUS_PUBLISHED, externalPostId: "bsky_ok_1");
      }
    };

    $client->registerProvider($asyncProvider)->registerProvider($flakyProvider);
    $client->connectToken("instagram", "acc-ig", new SocialToken("instagram", "tok_ig"));
    $client->connectToken("bluesky", "acc-bsky", new SocialToken("bluesky", "tok_bsky"));

    $planner = $client->planner(maxAttempts: 3, baseBackoffSeconds: 60);

    $dueAt = new DateTimeImmutable("2026-12-27T11:55:00+00:00");
    $planner->schedule("instagram", "acc-ig", new PublishPayload(text: "Reel"), $dueAt, id: "job-ig");
    $planner->schedule("bluesky", "acc-bsky", new PublishPayload(text: "Hola"), $dueAt, id: "job-bsky");

    // 1. Primera corrida: IG pasa a processing, Bluesky se re-encola +120s por Retry-After
    $summary1 = $planner->processDue();
    self::assertSame(2, $summary1["processed"]);
    self::assertSame(1, $summary1["processing"]);
    self::assertSame(1, $summary1["requeued"]);

    $igJob = $client->scheduleStore()->find("job-ig");
    self::assertSame(ScheduledPost::STATUS_PROCESSING, $igJob?->status);
    self::assertSame("ig_cont_55", $igJob?->containerId);

    $bskyJob = $client->scheduleStore()->find("job-bsky");
    self::assertSame(ScheduledPost::STATUS_PENDING, $bskyJob?->status);
    self::assertSame("2026-12-27T12:02:00+00:00", $bskyJob?->publishAt->format(DateTimeImmutable::ATOM));

    // 2. Polling asíncrono de IG: 1er poll sigue en proceso, 2do poll confirma publicación
    $afterPoll1 = $planner->pollPending("job-ig");
    self::assertSame(ScheduledPost::STATUS_PROCESSING, $afterPoll1->status);

    $afterPoll2 = $planner->pollPending("job-ig");
    self::assertSame(ScheduledPost::STATUS_PUBLISHED, $afterPoll2->status);
    self::assertSame("ig_post_99", $afterPoll2->externalPostId);

    // 3. Avanzamos el reloj 120s y Bluesky se publica con éxito en su 2do intento
    $clock->advance(120);
    $summary2 = $planner->processDue();
    self::assertSame(1, $summary2["processed"]);
    self::assertSame(1, $summary2["published"]);
    self::assertSame("bsky_ok_1", $client->scheduleStore()->find("job-bsky")?->externalPostId);
  }

  public function testRefreshProactivoDeTokensPorExpirar(): void
  {
    $clock = new FrozenClock("2026-12-27T12:00:00+00:00");
    $client = $this->createClient($clock);

    $provider = new class extends AbstractProvider {
      public function name(): string
      {
        return "threads";
      }

      public function capabilities(): ProviderCapabilities
      {
        return new ProviderCapabilities(canPublishText: true);
      }

      public function refreshToken(SocialToken $token): SocialToken
      {
        return new SocialToken(
          network: "threads",
          accessToken: "renewed_" . $token->accessToken,
          refreshToken: "renewed_" . $token->accessToken,
          expiresAt: new DateTimeImmutable("2027-02-25T12:00:00+00:00"),
        );
      }
    };

    $client->registerProvider($provider);

    // Cuenta próxima a vencer (en 2 horas, dentro del leeway de 24h)
    $client->connectToken("threads", "expiring-1", new SocialToken(
      network: "threads",
      accessToken: "old_tok",
      refreshToken: "old_tok",
      expiresAt: new DateTimeImmutable("2026-12-27T14:00:00+00:00"),
    ));

    // Cuenta saludable (vence en 30 días)
    $client->connectToken("threads", "healthy-2", new SocialToken(
      network: "threads",
      accessToken: "fresh_tok",
      refreshToken: "fresh_tok",
      expiresAt: new DateTimeImmutable("2027-01-26T12:00:00+00:00"),
    ));

    $report = $client->planner()->refreshExpiringTokens([
      ["network" => "threads", "accountId" => "expiring-1"],
      ["network" => "threads", "accountId" => "healthy-2"],
    ], leewaySeconds: 86400);

    self::assertSame(["expiring-1"], $report["refreshed"]);
    self::assertSame(["healthy-2"], $report["skipped"]);
    self::assertSame([], $report["failed"]);
    self::assertSame("renewed_old_tok", $client->tokenStore()->find("expiring-1")?->accessToken);
  }
}
