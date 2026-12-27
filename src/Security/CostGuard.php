<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Security;

use Eber110\SocialKit\Exceptions\SocialBudgetException;

/**
 * Control de presupuesto para APIs con cobro por llamada (como X API v2 Pay-Per-Use).
 */
final class CostGuard
{
  /** @var array<string, float> */
  private array $spentByNetwork = [];

  /**
   * @param array<string, float> $maxUsdByNetwork Presupuesto máximo en USD por red (ej. ["x" => 5.0]).
   */
  public function __construct(
    private readonly array $maxUsdByNetwork = [],
  ) {
  }

  /**
   * Verifica que el costo estimado no exceda el presupuesto configurado para la red.
   *
   * @throws SocialBudgetException Si el gasto proyectado supera el límite.
   */
  public function assertWithinBudget(string $network, float $estimatedUsd): void
  {
    $key = strtolower(trim($network));
    if (!isset($this->maxUsdByNetwork[$key])) {
      return;
    }

    $limit = $this->maxUsdByNetwork[$key];
    $current = $this->spentByNetwork[$key] ?? 0.0;
    $projected = $current + max(0.0, $estimatedUsd);

    if ($projected > $limit + 1e-9) {
      throw new SocialBudgetException(
        sprintf(
          "Presupuesto superado para \"%s\": estimado \$%.4f USD (acumulado \$%.4f / límite \$%.4f USD).",
          $key,
          $estimatedUsd,
          $current,
          $limit,
        ),
        $key,
        [
          "estimatedUsd" => $estimatedUsd,
          "spentUsd" => $current,
          "limitUsd" => $limit,
        ],
      );
    }
  }

  /**
   * Registra gasto efectivo tras completar una llamada de pago.
   */
  public function record(string $network, float $costUsd): void
  {
    $key = strtolower(trim($network));
    $this->spentByNetwork[$key] = ($this->spentByNetwork[$key] ?? 0.0) + max(0.0, $costUsd);
  }

  public function spent(string $network): float
  {
    return $this->spentByNetwork[strtolower(trim($network))] ?? 0.0;
  }

  public function remaining(string $network): ?float
  {
    $key = strtolower(trim($network));
    if (!isset($this->maxUsdByNetwork[$key])) {
      return null;
    }

    return max(0.0, $this->maxUsdByNetwork[$key] - $this->spent($key));
  }
}
