<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\ScheduledPost;

/**
 * Contrato de persistencia para la cola del planificador de publicaciones.
 */
interface ScheduleStoreInterface
{
  public function save(ScheduledPost $post): void;

  public function find(string $id): ?ScheduledPost;

  /**
   * Obtiene publicaciones pendientes cuya fecha programada es menor o igual a $now.
   *
   * @return list<ScheduledPost>
   */
  public function findDue(DateTimeImmutable $now, int $limit = 20): array;
}
