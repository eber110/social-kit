<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

use DateTimeImmutable;
use Eber110\SocialKit\Dto\SocialToken;

/**
 * Contrato de persistencia de cuentas y tokens sociales por cuenta lógica.
 */
interface TokenStoreInterface
{
  public function save(string $accountId, SocialToken $token): void;

  public function find(string $accountId): ?SocialToken;

  public function delete(string $accountId): void;

  /**
   * Devuelve un mapa accountId => SocialToken de credenciales que expiran antes del umbral.
   *
   * @return array<string, SocialToken>
   */
  public function listExpiringBefore(DateTimeImmutable $threshold): array;
}
