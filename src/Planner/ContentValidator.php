<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Planner;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;

/**
 * Valida un PublishPayload contra la matriz ProviderCapabilities antes de consumir cuota o API externa.
 */
final class ContentValidator
{
  /**
   * Devuelve una lista estructurada de errores bloqueantes y advertencias informativas.
   *
   * @return array{valid: bool, errors: list<string>, warnings: list<string>}
   */
  public function validate(
    string $network,
    ProviderCapabilities $capabilities,
    PublishPayload $payload,
  ): array {
    $errors = [];
    $warnings = [];

    $hasText = trim($payload->text) !== "";
    $mediaCount = count($payload->media);

    if (!$hasText && $mediaCount === 0 && ($payload->linkUrl === null || trim($payload->linkUrl) === "")) {
      $errors[] = "El contenido a publicar está vacío (requiere texto, media o enlace).";
    }

    if ($mediaCount === 0 && !$capabilities->canPublishText) {
      $errors[] = "El proveedor \"{$network}\" no permite publicaciones de solo texto (requiere imagen o video).";
    }

    if ($capabilities->maxChars !== null && $payload->characterCount() > $capabilities->maxChars) {
      $errors[] = sprintf(
        "El texto excede el máximo permitido por \"%s\" (%d/%d caracteres).",
        $network,
        $payload->characterCount(),
        $capabilities->maxChars,
      );
    }

    if ($capabilities->maxMedia !== null && $mediaCount > $capabilities->maxMedia) {
      $errors[] = sprintf(
        "La cantidad de archivos multimedia excede el máximo de \"%s\" (%d/%d).",
        $network,
        $mediaCount,
        $capabilities->maxMedia,
      );
    }

    if ($mediaCount > 1 && !$capabilities->canPublishCarousel) {
      $errors[] = "El proveedor \"{$network}\" no soporta publicaciones con múltiples archivos (carrusel).";
    }

    foreach ($payload->media as $item) {
      if ($item->type === "image" && !$capabilities->canPublishImage) {
        $errors[] = "El proveedor \"{$network}\" no soporta publicación de imágenes.";
      } elseif ($item->type === "video" && !$capabilities->canPublishVideo) {
        $errors[] = "El proveedor \"{$network}\" no soporta publicación de videos.";
      }
    }

    if ($capabilities->requiresAsyncPoll && $mediaCount > 0) {
      $warnings[] = "La publicación en \"{$network}\" procesa media de forma asíncrona (requiere polling de estado).";
    }

    if ($capabilities->hasPerCallCost) {
      $warnings[] = "El proveedor \"{$network}\" aplica cobro por llamada (Pay-Per-Use).";
      if ($payload->hasLinks()) {
        $warnings[] = "El contenido incluye enlaces: verifica posibles recargos por enlace en \"{$network}\".";
      }
    }

    return [
      "valid" => $errors === [],
      "errors" => array_values(array_unique($errors)),
      "warnings" => array_values(array_unique($warnings)),
    ];
  }

  /**
   * Lanza SocialCapabilityException si el payload contiene errores bloqueantes.
   */
  public function assertValid(
    string $network,
    ProviderCapabilities $capabilities,
    PublishPayload $payload,
  ): void {
    $result = $this->validate($network, $capabilities, $payload);
    if (!$result["valid"]) {
      throw new SocialCapabilityException(
        implode(" ", $result["errors"]),
        $network,
        ["errors" => $result["errors"], "warnings" => $result["warnings"]],
      );
    }
  }
}
