<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Cliente PSR-18 mockeable para pruebas unitarias 100% offline.
 */
final class MockPsrHttpClient implements ClientInterface
{
  /** @var list<ResponseInterface|Throwable> */
  private array $queue = [];

  /** @var list<RequestInterface> */
  private array $recordedRequests = [];

  /**
   * @param list<ResponseInterface|Throwable> $queue
   */
  public function __construct(array $queue = [])
  {
    $this->queue = $queue;
  }

  public function push(ResponseInterface|Throwable $item): self
  {
    $this->queue[] = $item;

    return $this;
  }

  public function sendRequest(RequestInterface $request): ResponseInterface
  {
    $this->recordedRequests[] = $request;

    if ($this->queue === []) {
      throw new RuntimeException("MockPsrHttpClient no tiene respuestas en cola.");
    }

    $next = array_shift($this->queue);
    if ($next instanceof Throwable) {
      throw $next;
    }

    return $next;
  }

  /**
   * @return list<RequestInterface>
   */
  public function requests(): array
  {
    return $this->recordedRequests;
  }
}
