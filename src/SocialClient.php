<?php

declare(strict_types=1);

namespace Eber110\SocialKit;

use Eber110\SocialKit\Contracts\SocialProviderInterface;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Fachada principal PSR-friendly de eber110/social-kit.
 *
 * Orquesta proveedores de redes sociales usando únicamente estándares PHP-FIG
 * (PSR-18, PSR-17, PSR-16, PSR-3 y PSR-20) sin acoplarse a ningún framework.
 */
final class SocialClient
{
  public const VERSION = "0.1.0-dev";

  /** @var array<string, SocialProviderInterface> */
  private array $providers = [];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly RequestFactoryInterface $requestFactory,
    private readonly StreamFactoryInterface $streamFactory,
    private readonly ?CacheInterface $cache = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly ?ClockInterface $clock = null,
  ) {
  }

  /**
   * Registra un proveedor de red social en el cliente.
   */
  public function registerProvider(SocialProviderInterface $provider): self
  {
    $key = $this->normalizeNetworkName($provider->name());
    $this->providers[$key] = $provider;

    return $this;
  }

  /**
   * Indica si un proveedor está registrado por su identificador canónico.
   */
  public function hasProvider(string $network): bool
  {
    return isset($this->providers[$this->normalizeNetworkName($network)]);
  }

  /**
   * Obtiene un proveedor registrado o lanza InvalidArgumentException si no existe.
   */
  public function provider(string $network): SocialProviderInterface
  {
    $key = $this->normalizeNetworkName($network);

    if (!isset($this->providers[$key])) {
      throw new InvalidArgumentException("El proveedor social \"{$key}\" no está registrado en SocialClient.");
    }

    return $this->providers[$key];
  }

  /**
   * Lista los nombres canónicos de los proveedores registrados.
   *
   * @return list<string>
   */
  public function registeredProviders(): array
  {
    return array_keys($this->providers);
  }

  public function httpClient(): ClientInterface
  {
    return $this->httpClient;
  }

  public function requestFactory(): RequestFactoryInterface
  {
    return $this->requestFactory;
  }

  public function streamFactory(): StreamFactoryInterface
  {
    return $this->streamFactory;
  }

  public function cache(): ?CacheInterface
  {
    return $this->cache;
  }

  public function logger(): ?LoggerInterface
  {
    return $this->logger;
  }

  public function clock(): ?ClockInterface
  {
    return $this->clock;
  }

  private function normalizeNetworkName(string $network): string
  {
    $normalized = strtolower(trim($network));

    if ($normalized === "") {
      throw new InvalidArgumentException("El identificador de red social no puede estar vacío.");
    }

    return $normalized;
  }
}
