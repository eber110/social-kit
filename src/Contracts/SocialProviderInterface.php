<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

/**
 * Contrato base para los proveedores de redes sociales de SocialKit.
 */
interface SocialProviderInterface
{
  /**
   * Identificador canónico en minúsculas de la red o fuente (ej. "bluesky", "youtube", "rss").
   */
  public function name(): string;
}
