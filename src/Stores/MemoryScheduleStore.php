<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Stores;

use DateTimeImmutable;
use Eber110\SocialKit\Contracts\ScheduleStoreInterface;
use Eber110\SocialKit\Dto\ScheduledPost;

/**
 * Almacén en memoria para la cola del planificador de publicaciones.
 */
final class MemoryScheduleStore implements ScheduleStoreInterface
{
  /** @var array<string, ScheduledPost> */
  private array $posts = [];

  public function save(ScheduledPost $post): void
  {
    $this->posts[$post->id] = $post;
  }

  public function find(string $id): ?ScheduledPost
  {
    return $this->posts[$id] ?? null;
  }

  public function findDue(DateTimeImmutable $now, int $limit = 20): array
  {
    $due = [];
    foreach ($this->posts as $post) {
      if ($post->status === ScheduledPost::STATUS_PENDING && $post->publishAt <= $now) {
        $due[] = $post;
      }
    }

    usort(
      $due,
      static fn (ScheduledPost $a, ScheduledPost $b): int => $a->publishAt->getTimestamp() <=> $b->publishAt->getTimestamp(),
    );

    return array_slice($due, 0, max(1, $limit));
  }
}
