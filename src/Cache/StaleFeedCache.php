<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Cache;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Capa de caché PSR-16 con respaldo automático stale-on-error para proteger cuotas y disponibilidad.
 */
final class StaleFeedCache
{
  private const STALE_SUFFIX = ".stale";

  public function __construct(
    private readonly ?CacheInterface $cache = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly int $staleMultiplier = 12,
  ) {
  }

  /**
   * Obtiene un dato cacheado o ejecuta $fetcher; si $fetcher falla y existe respaldo stale, lo devuelve.
   *
   * @template T
   * @param callable(): T $fetcher
   * @return T
   */
  public function remember(
    string $key,
    int $ttlSeconds,
    callable $fetcher,
    bool $staleOnError = true,
  ): mixed {
    if ($this->cache === null || $ttlSeconds <= 0) {
      return $fetcher();
    }

    $safeKey = $this->sanitizeKey($key);
    $staleKey = $safeKey . self::STALE_SUFFIX;

    try {
      if ($this->cache->has($safeKey)) {
        return $this->cache->get($safeKey);
      }
    } catch (Throwable $e) {
      $this->logger?->warning("Error leyendo caché fresca en SocialKit: {message}", [
        "key" => $safeKey,
        "message" => $e->getMessage(),
      ]);
    }

    try {
      $value = $fetcher();
      $this->storeBoth($safeKey, $staleKey, $value, $ttlSeconds);
      return $value;
    } catch (Throwable $fetchError) {
      if ($staleOnError) {
        try {
          if ($this->cache->has($staleKey)) {
            $this->logger?->warning("Usando caché stale tras error externo en SocialKit: {message}", [
              "key" => $safeKey,
              "message" => $fetchError->getMessage(),
            ]);
            return $this->cache->get($staleKey);
          }
        } catch (Throwable $cacheError) {
          $this->logger?->warning("Error leyendo caché stale en SocialKit: {message}", [
            "key" => $staleKey,
            "message" => $cacheError->getMessage(),
          ]);
        }
      }

      throw $fetchError;
    }
  }

  /**
   * Elimina tanto la clave fresca como su respaldo stale.
   */
  public function forget(string $key): void
  {
    if ($this->cache === null) {
      return;
    }

    $safeKey = $this->sanitizeKey($key);
    $this->cache->delete($safeKey);
    $this->cache->delete($safeKey . self::STALE_SUFFIX);
  }

  private function storeBoth(string $safeKey, string $staleKey, mixed $value, int $ttlSeconds): void
  {
    if ($this->cache === null) {
      return;
    }

    $staleTtl = max($ttlSeconds * max(2, $this->staleMultiplier), $ttlSeconds + 3600);

    try {
      $this->cache->set($safeKey, $value, $ttlSeconds);
      $this->cache->set($staleKey, $value, $staleTtl);
    } catch (Throwable $e) {
      $this->logger?->warning("No se pudo escribir en caché PSR-16: {message}", [
        "key" => $safeKey,
        "message" => $e->getMessage(),
      ]);
    }
  }

  /**
   * Genera una clave 100% válida para PSR-16 (sin caracteres reservados {}()/\@:).
   */
  private function sanitizeKey(string $key): string
  {
    return "socialkit." . hash("sha256", $key);
  }
}
