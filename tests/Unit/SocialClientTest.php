<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use Eber110\SocialKit\Contracts\SocialProviderInterface;
use Eber110\SocialKit\SocialClient;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Pruebas base de inicialización y registro de proveedores de SocialClient.
 */
final class SocialClientTest extends TestCase
{
  public function testRegistraYRecuperaProveedoresNormalizandoNombre(): void
  {
    $factory = new Psr17Factory();
    $httpClient = new class implements ClientInterface {
      public function sendRequest(RequestInterface $request): ResponseInterface
      {
        return new Response(200, [], "{}");
      }
    };

    $client = new SocialClient(
      httpClient: $httpClient,
      requestFactory: $factory,
      streamFactory: $factory,
    );

    $provider = new class implements SocialProviderInterface {
      public function name(): string
      {
        return " Bluesky ";
      }
    };

    $client->registerProvider($provider);

    self::assertTrue($client->hasProvider("bluesky"));
    self::assertTrue($client->hasProvider("BLUESKY"));
    self::assertSame($provider, $client->provider("bluesky"));
    self::assertSame(["bluesky"], $client->registeredProviders());
    self::assertSame($httpClient, $client->httpClient());
  }

  public function testLanzaExcepcionSiProveedorNoEstaRegistrado(): void
  {
    $factory = new Psr17Factory();
    $httpClient = new class implements ClientInterface {
      public function sendRequest(RequestInterface $request): ResponseInterface
      {
        return new Response(200);
      }
    };

    $client = new SocialClient($httpClient, $factory, $factory);

    $this->expectException(InvalidArgumentException::class);
    $client->provider("instagram");
  }
}
