<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Planner;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\PublishResult;
use Eber110\SocialKit\Dto\ScheduledPost;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialBudgetException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialRateLimitException;
use Eber110\SocialKit\SocialClient;
use InvalidArgumentException;
use Throwable;

/**
 * Planificador de publicaciones programadas con backoff exponencial, polling asíncrono y refresh proactivo.
 *
 * Diseñado para ejecutarse desde cron, colas o comandos CLI (`social:publish-due`) de forma idempotente.
 */
final class PublishPlanner
{
  public function __construct(
    private readonly SocialClient $client,
    private readonly int $maxAttempts = 3,
    private readonly int $baseBackoffSeconds = 60,
  ) {
  }

  /**
   * Valida y agenda una nueva publicación en la cola configurada en SocialClient.
   */
  public function schedule(
    string $network,
    string $accountId,
    PublishPayload $payload,
    DateTimeImmutable $publishAt,
    ?string $id = null,
  ): ScheduledPost {
    return $this->client->schedule($network, $accountId, $payload, $publishAt, $id);
  }

  /**
   * Procesa todas las publicaciones pendientes vencidas hasta `$now`.
   *
   * @return array{
   *   processed: int,
   *   published: int,
   *   processing: int,
   *   requeued: int,
   *   failed: int,
   *   results: list<ScheduledPost>
   * }
   */
  public function processDue(?DateTimeImmutable $now = null, int $limit = 20): array
  {
    $referenceNow = $now ?? $this->client->clock()?->now() ?? new DateTimeImmutable();
    $store = $this->client->scheduleStore();
    $dueItems = $store->findDue($referenceNow, max(1, $limit));

    $summary = [
      "processed" => 0,
      "published" => 0,
      "processing" => 0,
      "requeued" => 0,
      "failed" => 0,
      "results" => [],
    ];

    foreach ($dueItems as $item) {
      $summary["processed"]++;
      $attempt = $item->attempts + 1;

      // Marca en procesamiento antes de invocar red externa (idempotencia básica ante concurrencia).
      $inFlight = $item->withUpdate(ScheduledPost::STATUS_PROCESSING, attempts: $attempt, lastError: null);
      $store->save($inFlight);

      try {
        $result = $this->client->publish($item->network, $item->accountId, $item->payload);

        if ($result->status === PublishResult::STATUS_PENDING_PROCESSING) {
          $updated = $inFlight->withUpdate(
            status: ScheduledPost::STATUS_PROCESSING,
            attempts: $attempt,
            lastError: null,
            externalPostId: $result->externalPostId,
            containerId: $result->containerId,
          );
          $store->save($updated);
          $summary["processing"]++;
          $summary["results"][] = $updated;
          continue;
        }

        if ($result->isSuccess()) {
          $updated = $inFlight->withUpdate(
            status: ScheduledPost::STATUS_PUBLISHED,
            attempts: $attempt,
            lastError: null,
            externalPostId: $result->externalPostId,
            containerId: $result->containerId,
          );
          $store->save($updated);
          $summary["published"]++;
          $summary["results"][] = $updated;
          continue;
        }

        $updated = $inFlight->withUpdate(
          status: ScheduledPost::STATUS_FAILED,
          attempts: $attempt,
          lastError: $result->error ?? "El proveedor devolvió estado fallido.",
          containerId: $result->containerId,
        );
        $store->save($updated);
        $summary["failed"]++;
        $summary["results"][] = $updated;
      } catch (Throwable $e) {
        $isNonRetryable = $e instanceof SocialCapabilityException
          || $e instanceof SocialAuthException
          || $e instanceof SocialBudgetException
          || $e instanceof InvalidArgumentException;

        if (!$isNonRetryable && $attempt < max(1, $this->maxAttempts)) {
          $delaySeconds = $this->calculateBackoffSeconds($e, $attempt);
          $nextTry = $referenceNow->modify("+{$delaySeconds} seconds");

          $requeued = $inFlight->withUpdate(
            status: ScheduledPost::STATUS_PENDING,
            attempts: $attempt,
            lastError: $e->getMessage(),
            publishAt: $nextTry,
          );
          $store->save($requeued);
          $summary["requeued"]++;
          $summary["results"][] = $requeued;
          continue;
        }

        $failed = $inFlight->withUpdate(
          status: ScheduledPost::STATUS_FAILED,
          attempts: $attempt,
          lastError: $e->getMessage(),
        );
        $store->save($failed);
        $summary["failed"]++;
        $summary["results"][] = $failed;
      }
    }

    return $summary;
  }

  /**
   * Consulta el estado de una publicación en procesamiento asíncrono (contenedores de video/Reels).
   */
  public function pollPending(string $scheduledId): ScheduledPost
  {
    $store = $this->client->scheduleStore();
    $post = $store->find($scheduledId);

    if ($post === null) {
      throw new InvalidArgumentException("No existe ninguna publicación programada con ID \"{$scheduledId}\".");
    }

    if ($post->status !== ScheduledPost::STATUS_PROCESSING || $post->containerId === null || $post->containerId === "") {
      return $post;
    }

    $result = $this->client->checkPublishStatus($post->network, $post->accountId, $post->containerId);

    if ($result->status === PublishResult::STATUS_PUBLISHED) {
      $updated = $post->withUpdate(
        status: ScheduledPost::STATUS_PUBLISHED,
        lastError: null,
        externalPostId: $result->externalPostId,
      );
      $store->save($updated);
      return $updated;
    }

    if ($result->status === PublishResult::STATUS_FAILED) {
      $updated = $post->withUpdate(
        status: ScheduledPost::STATUS_FAILED,
        lastError: $result->error ?? "Fallo en procesamiento asíncrono remoto.",
      );
      $store->save($updated);
      return $updated;
    }

    return $post;
  }

  /**
   * Refresca proactivamente tokens próximos a expirar para evitar fallos en tareas programadas.
   *
   * @param list<array{network: string, accountId: string}> $accounts
   * @return array{refreshed: list<string>, skipped: list<string>, failed: array<string, string>}
   */
  public function refreshExpiringTokens(
    array $accounts,
    int $leewaySeconds = 86400,
    ?DateTimeImmutable $now = null,
  ): array {
    $referenceNow = $now ?? $this->client->clock()?->now() ?? new DateTimeImmutable();
    $tokenStore = $this->client->tokenStore();

    $report = [
      "refreshed" => [],
      "skipped" => [],
      "failed" => [],
    ];

    foreach ($accounts as $entry) {
      $network = (string) ($entry["network"] ?? "");
      $accountId = (string) ($entry["accountId"] ?? "");
      if ($network === "" || $accountId === "") {
        continue;
      }

      $token = $tokenStore->find($accountId);
      if ($token === null || $token->refreshToken === null || $token->refreshToken === "") {
        $report["skipped"][] = $accountId;
        continue;
      }

      if (!$token->isExpired($referenceNow, max(0, $leewaySeconds))) {
        $report["skipped"][] = $accountId;
        continue;
      }

      try {
        $provider = $this->client->provider($network);
        $newToken = $provider->refreshToken($token);
        $tokenStore->save($accountId, $newToken);
        $report["refreshed"][] = $accountId;
      } catch (Throwable $e) {
        $report["failed"][$accountId] = $e->getMessage();
      }
    }

    return $report;
  }

  private function calculateBackoffSeconds(Throwable $exception, int $attempt): int
  {
    if ($exception instanceof SocialRateLimitException) {
      $retryAfter = $exception->retryAfterSeconds();
      if ($retryAfter !== null && $retryAfter > 0) {
        return $retryAfter;
      }
    }

    $multiplier = 1 << max(0, $attempt - 1);

    return max(1, $this->baseBackoffSeconds * $multiplier);
  }
}
