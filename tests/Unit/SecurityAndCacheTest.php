<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use DateTimeImmutable;
use Eber110\SocialKit\Cache\StaleFeedCache;
use Eber110\SocialKit\Contracts\TokenCipherInterface;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialBudgetException;
use Eber110\SocialKit\Exceptions\SocialSecurityException;
use Eber110\SocialKit\Security\CostGuard;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\Security\OAuthPkceHelper;
use Eber110\SocialKit\Stores\MemoryTokenStore;
use Eber110\SocialKit\Tests\Support\ArraySimpleCache;
use Eber110\SocialKit\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pruebas unitarias de seguridad (SSRF, PKCE, cifrado en reposo, CostGuard) y caché stale-on-error.
 */
final class SecurityAndCacheTest extends TestCase
{
  public function testUrlGuardBloqueaSsrfYPermiteHttpsPublicoEnAllowlist(): void
  {
    $guard = new DefaultUrlGuard(static fn (string $host): array => match ($host) {
      "public.api.bsky.app", "sub.bsky.app" => ["93.184.216.34"],
      "evil.example.com" => ["127.0.0.1"],
      "metadata.example.com" => ["169.254.169.254"],
      "private.example.com" => ["10.0.0.15"],
      default => [],
    });

    $guard->assertSafeUrl("https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile", ["bsky.app"]);
    $guard->assertSafeUrl("https://sub.bsky.app/feed", ["bsky.app"]);
    self::assertTrue(true);

    $blockedUrls = [
      ["http://public.api.bsky.app/feed", ["bsky.app"]],
      ["https://localhost/api", []],
      ["https://127.0.0.1/api", []],
      ["https://169.254.169.254/latest/meta-data/", []],
      ["https://user:pass@public.api.bsky.app/feed", ["bsky.app"]],
      ["https://evil.example.com/feed", []],
      ["https://metadata.example.com/feed", []],
      ["https://private.example.com/feed", []],
      ["https://public.api.bsky.app/feed", ["instagram.com"]],
    ];

    foreach ($blockedUrls as [$url, $allowlist]) {
      try {
        $guard->assertSafeUrl($url, $allowlist);
        self::fail("Se esperaba SocialSecurityException para {$url}");
      } catch (SocialSecurityException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  public function testOAuthPkceCumpleRfc7636YValidaState(): void
  {
    // Vector de prueba oficial RFC 7636 Appendix B
    $verifier = "dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk";
    $expectedChallenge = "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM";

    self::assertSame($expectedChallenge, OAuthPkceHelper::generateCodeChallengeS256($verifier));

    $state = OAuthPkceHelper::generateState();
    self::assertGreaterThanOrEqual(40, strlen($state));
    self::assertTrue(OAuthPkceHelper::verifyState($state, $state));
    self::assertFalse(OAuthPkceHelper::verifyState($state, $state . "x"));
    self::assertFalse(OAuthPkceHelper::verifyState($state, null));
  }

  public function testStaleFeedCacheDevuelveRespaldoStaleCuandoFallaApiExterna(): void
  {
    $clock = new FrozenClock("2026-12-27T12:00:00+00:00");
    $psrCache = new ArraySimpleCache($clock);
    $staleCache = new StaleFeedCache($psrCache);

    $calls = 0;
    $first = $staleCache->remember("feed:bluesky:eber", 60, static function () use (&$calls): array {
      $calls++;
      return ["post-1", "post-2"];
    });

    self::assertSame(["post-1", "post-2"], $first);
    self::assertSame(1, $calls);

    // Hit de caché fresca antes de expirar
    $second = $staleCache->remember("feed:bluesky:eber", 60, static function () use (&$calls): array {
      $calls++;
      return ["post-3"];
    });
    self::assertSame(["post-1", "post-2"], $second);
    self::assertSame(1, $calls);

    // Expira la entrada fresca (60s), pero sigue viva la entrada stale (720s+)
    $clock->advance(120);

    $fallback = $staleCache->remember("feed:bluesky:eber", 60, static function (): array {
      throw new RuntimeException("API temporalmente caída");
    }, staleOnError: true);

    self::assertSame(["post-1", "post-2"], $fallback);

    // Si staleOnError=false debe propagar la excepción
    $this->expectException(RuntimeException::class);
    $staleCache->remember("feed:bluesky:eber", 60, static function (): array {
      throw new RuntimeException("API caída sin stale");
    }, staleOnError: false);
  }

  public function testCostGuardBloqueaPresupuestoSuperado(): void
  {
    $guard = new CostGuard(["x" => 0.25]);

    $guard->assertWithinBudget("x", 0.20);
    $guard->record("x", 0.20);
    self::assertEqualsWithDelta(0.20, $guard->spent("x"), 0.0001);
    self::assertEqualsWithDelta(0.05, (float) $guard->remaining("x"), 0.0001);

    $this->expectException(SocialBudgetException::class);
    $guard->assertWithinBudget("x", 0.10);
  }

  public function testMemoryTokenStoreCifraTokensYDebugInfoRedactaSecretos(): void
  {
    $cipher = new class implements TokenCipherInterface {
      public function encrypt(string $plaintext): string
      {
        return "ENC:" . base64_encode($plaintext);
      }

      public function decrypt(string $ciphertext): string
      {
        return (string) base64_decode(substr($ciphertext, 4), true);
      }
    };

    $store = new MemoryTokenStore($cipher);
    $token = new SocialToken(
      network: "instagram",
      accessToken: "secret-access-token-123",
      refreshToken: "secret-refresh-token-456",
      expiresAt: new DateTimeImmutable("2026-12-27T13:00:00+00:00"),
    );

    $store->save("acc-1", $token);

    $raw = $store->rawEncrypted("acc-1");
    self::assertNotNull($raw);
    self::assertStringStartsWith("ENC:", $raw->accessToken);
    self::assertNotSame("secret-access-token-123", $raw->accessToken);

    $loaded = $store->find("acc-1");
    self::assertNotNull($loaded);
    self::assertSame("secret-access-token-123", $loaded->accessToken);
    self::assertSame("secret-refresh-token-456", $loaded->refreshToken);

    $debug = $loaded->__debugInfo();
    self::assertSame("[REDACTED]", $debug["accessToken"]);
    self::assertSame("[REDACTED]", $debug["refreshToken"]);

    $expiring = $store->listExpiringBefore(new DateTimeImmutable("2026-12-27T14:00:00+00:00"));
    self::assertArrayHasKey("acc-1", $expiring);
  }
}
