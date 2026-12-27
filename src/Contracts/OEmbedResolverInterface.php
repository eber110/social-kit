<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Contracts;

use Eber110\SocialKit\Dto\OEmbedResult;

/**
 * Contrato para resolvedores de tarjetas oEmbed oficiales a partir de URLs públicas.
 */
interface OEmbedResolverInterface
{
  public function supportsUrl(string $url): bool;

  public function resolve(string $url): OEmbedResult;
}
