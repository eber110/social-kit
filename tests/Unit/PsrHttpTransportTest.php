<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialRateLimitException;
use Eber110\SocialKit\Exceptions\SocialSecurityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas del transporte PSR-18/PSR-17 con rate limits, manejo de errores y bloqueo SSRF.
 */
final class PsrHttpTransportTest extends TestCase
{
  private function buildGuard(): DefaultUrlGuard
  {
    return new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]);
  }

  public function testGetJsonYPostFormExtraenRateLimit(): void
  {
    $factory = new Psr17Factory();
    $mock = new MockPsrHttpClient([
      new Response(200, [
        "Content-Type" => "application/json",
        "X-RateLimit-Limit" => "300",
        "X-RateLimit-Remaining" => "299",
        "X-RateLimit-Reset" => "1800000000",
      ], '{"handle":"eber.bsky.social"}'),
      new Response(200, ["Content-Type" => "application/json"], '{"access_token":"tok_1"}'),
    ]);

    $transport = new PsrHttpTransport($mock, $factory, $factory, $this->buildGuard());

    $profile = $transport->getJson("https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile", [], ["bsky.app"], "bluesky");
    self::assertSame("eber.bsky.social", $profile["handle"]);
    self::assertSame(300, $transport->lastRateLimit()?->limit);
    self::assertSame(299, $transport->lastRateLimit()?->remaining);

    $tokenResp = $transport->postForm(
      "https://api.instagram.com/oauth/access_token",
      ["grant_type" => "authorization_code", "code" => "abc"],
      [],
      ["instagram.com"],
      "instagram",
    );
    self::assertSame("tok_1", $tokenResp["access_token"]);

    $requests = $mock->requests();
    self::assertCount(2, $requests);
    self::assertSame("application/x-www-form-urlencoded", $requests[1]->getHeaderLine("Content-Type"));
    self::assertStringContainsString("grant_type=authorization_code&code=abc", (string) $requests[1]->getBody());
  }

  public function testHttp429LanzaRateLimitExceptionConRetryAfter(): void
  {
    $factory = new Psr17Factory();
    $mock = new MockPsrHttpClient([
      new Response(429, ["Retry-After" => "45", "X-RateLimit-Remaining" => "0"], '{"error":"rate_limited"}'),
    ]);

    $transport = new PsrHttpTransport($mock, $factory, $factory, $this->buildGuard());

    try {
      $transport->getJson("https://public.api.bsky.app/feed", [], ["bsky.app"], "bluesky");
      self::fail("Se esperaba SocialRateLimitException.");
    } catch (SocialRateLimitException $e) {
      self::assertSame("bluesky", $e->network());
      self::assertSame(45, $e->retryAfterSeconds());
      self::assertSame(0, $e->rateLimit()?->remaining);
    }
  }

  public function testHttp401LanzaSocialAuthException(): void
  {
    $factory = new Psr17Factory();
    $mock = new MockPsrHttpClient([
      new Response(401, [], '{"error":"invalid_token"}'),
    ]);

    $transport = new PsrHttpTransport($mock, $factory, $factory, $this->buildGuard());

    $this->expectException(SocialAuthException::class);
    $transport->getJson("https://graph.instagram.com/me", [], ["instagram.com"], "instagram");
  }

  public function testUrlBloqueadaNuncaInvocaClientePsr18(): void
  {
    $factory = new Psr17Factory();
    $mock = new MockPsrHttpClient();
    $transport = new PsrHttpTransport($mock, $factory, $factory, new DefaultUrlGuard());

    try {
      $transport->getJson("http://127.0.0.1:8080/internal", [], [], "rss");
      self::fail("Se esperaba SocialSecurityException.");
    } catch (SocialSecurityException) {
      self::assertCount(0, $mock->requests());
    }
  }
}
