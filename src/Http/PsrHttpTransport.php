<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Http;

use Eber110\SocialKit\Contracts\UrlGuardInterface;
use Eber110\SocialKit\Dto\RateLimitInfo;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Exceptions\SocialRateLimitException;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Transporte HTTP basado en PSR-18 y PSR-17 con protección SSRF, manejo de rate-limits y decodificación JSON.
 */
final class PsrHttpTransport
{
  private readonly UrlGuardInterface $urlGuard;
  private ?RateLimitInfo $lastRateLimit = null;

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly RequestFactoryInterface $requestFactory,
    private readonly StreamFactoryInterface $streamFactory,
    ?UrlGuardInterface $urlGuard = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly string $userAgent = "eber110-social-kit/0.1 (+https://github.com/eber110/social-kit)",
  ) {
    $this->urlGuard = $urlGuard ?? new DefaultUrlGuard();
  }

  public function lastRateLimit(): ?RateLimitInfo
  {
    return $this->lastRateLimit;
  }

  /**
   * Ejecuta una petición HTTP GET validada y devuelve el cuerpo sin procesar (útil para RSS/Atom/XML).
   *
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   */
  public function getRaw(
    string $url,
    array $headers = [],
    array $allowedDomains = [],
    ?string $network = null,
  ): string {
    $response = $this->send("GET", $url, $headers, null, $allowedDomains, $network);

    return (string) $response->getBody();
  }

  /**
   * Ejecuta una petición GET y decodifica la respuesta JSON como array asociativo.
   *
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   * @return array<string, mixed>
   */
  public function getJson(
    string $url,
    array $headers = [],
    array $allowedDomains = [],
    ?string $network = null,
  ): array {
    $headers = array_merge(["Accept" => "application/json"], $headers);
    $response = $this->send("GET", $url, $headers, null, $allowedDomains, $network);

    return $this->decodeJson($response, $network);
  }

  /**
   * Ejecuta una petición POST con cuerpo JSON y decodifica la respuesta JSON.
   *
   * @param array<string, mixed> $payload
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   * @return array<string, mixed>
   */
  public function postJson(
    string $url,
    array $payload,
    array $headers = [],
    array $allowedDomains = [],
    ?string $network = null,
  ): array {
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false) {
      throw new SocialException("No se pudo codificar el cuerpo JSON de la petición.", $network);
    }

    $headers = array_merge([
      "Accept" => "application/json",
      "Content-Type" => "application/json",
    ], $headers);

    $response = $this->send("POST", $url, $headers, $body, $allowedDomains, $network);

    return $this->decodeJson($response, $network);
  }

  /**
   * Ejecuta una petición POST application/x-www-form-urlencoded (estándar OAuth 2.0) y decodifica JSON.
   *
   * @param array<string, string|int|float|bool|null> $formParams
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   * @return array<string, mixed>
   */
  public function postForm(
    string $url,
    array $formParams,
    array $headers = [],
    array $allowedDomains = [],
    ?string $network = null,
  ): array {
    $filtered = array_filter($formParams, static fn (mixed $v): bool => $v !== null);
    $body = http_build_query($filtered, "", "&", PHP_QUERY_RFC3986);

    $headers = array_merge([
      "Accept" => "application/json",
      "Content-Type" => "application/x-www-form-urlencoded",
    ], $headers);

    $response = $this->send("POST", $url, $headers, $body, $allowedDomains, $network);

    return $this->decodeJson($response, $network);
  }

  /**
   * Ejecuta una petición PSR-18 validando la URL con UrlGuard y clasificando errores HTTP.
   *
   * @param array<string, string> $headers
   * @param list<string> $allowedDomains
   */
  public function send(
    string $method,
    string $url,
    array $headers = [],
    ?string $body = null,
    array $allowedDomains = [],
    ?string $network = null,
    bool $requireHttps = true,
  ): ResponseInterface {
    $this->urlGuard->assertSafeUrl($url, $allowedDomains, $requireHttps);

    $request = $this->requestFactory->createRequest(strtoupper($method), $url)
      ->withHeader("User-Agent", $this->userAgent);

    foreach ($headers as $name => $value) {
      $request = $request->withHeader($name, $value);
    }

    if ($body !== null) {
      $request = $request->withBody($this->streamFactory->createStream($body));
    }

    try {
      $response = $this->httpClient->sendRequest($request);
    } catch (ClientExceptionInterface $e) {
      $this->logger?->error("Error de red PSR-18 en SocialKit: {message}", [
        "network" => $network,
        "url" => $url,
        "message" => $e->getMessage(),
      ]);

      throw new SocialException(
        "Error de red al comunicarse con la API externa: " . $e->getMessage(),
        $network,
        ["url" => $url],
        0,
        $e,
      );
    }

    $this->lastRateLimit = RateLimitInfo::fromHeaders($response->getHeaders());
    $status = $response->getStatusCode();

    if ($status === 429) {
      $retryAfterHeader = $response->getHeaderLine("Retry-After");
      $retryAfter = ctype_digit($retryAfterHeader) ? (int) $retryAfterHeader : null;

      throw new SocialRateLimitException(
        "Límite de frecuencia alcanzado (HTTP 429) al consultar la API externa.",
        $network,
        $retryAfter,
        $this->lastRateLimit,
      );
    }

    if ($status === 401 || $status === 403) {
      throw new SocialAuthException(
        "Autenticación o permisos rechazados por la API externa (HTTP {$status}).",
        $network,
        ["status" => $status],
        $status,
      );
    }

    if ($status >= 400) {
      $snippet = substr(trim((string) $response->getBody()), 0, 240);
      throw new SocialException(
        "La API externa respondió con error HTTP {$status}.",
        $network,
        ["status" => $status, "snippet" => $snippet],
        $status,
      );
    }

    return $response;
  }

  /**
   * @return array<string, mixed>
   */
  private function decodeJson(ResponseInterface $response, ?string $network): array
  {
    $raw = trim((string) $response->getBody());
    if ($raw === "") {
      return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
      throw new SocialException(
        "La respuesta de la API externa no es un objeto JSON válido.",
        $network,
        ["jsonError" => json_last_error_msg()],
      );
    }

    return $decoded;
  }
}
