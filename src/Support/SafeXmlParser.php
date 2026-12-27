<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Support;

use DateTimeImmutable;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Exceptions\SocialSecurityException;
use SimpleXMLElement;
use Throwable;

/**
 * Utilidades seguras de parseo XML (anti-XXE / anti-Billion Laughs) y limpieza de texto HTML.
 */
final class SafeXmlParser
{
  public const DEFAULT_MAX_BYTES = 2_097_152; // 2 MiB

  /**
   * Parsea un documento XML/RSS/Atom rechazando DOCTYPE, entidades externas y payloads excesivos.
   */
  public static function parse(
    string $xml,
    ?string $network = null,
    int $maxBytes = self::DEFAULT_MAX_BYTES,
  ): SimpleXMLElement {
    $length = strlen($xml);
    if ($length === 0) {
      throw new SocialException("El documento XML recibido está vacío.", $network);
    }

    if ($length > $maxBytes) {
      throw new SocialSecurityException(
        "El documento XML excede el tamaño máximo permitido ({$maxBytes} bytes).",
        $network,
      );
    }

    // Bloquea explícitamente declaraciones DOCTYPE / ENTITY para prevenir XXE y Billion Laughs.
    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml) === 1) {
      throw new SocialSecurityException(
        "Documento XML rechazado por contener declaraciones DOCTYPE o ENTITY no permitidas.",
        $network,
      );
    }

    $previousState = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
      $element = simplexml_load_string(
        $xml,
        SimpleXMLElement::class,
        LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT,
      );

      if (!$element instanceof SimpleXMLElement) {
        $errors = libxml_get_errors();
        $firstMessage = $errors !== [] ? trim($errors[0]->message) : "XML mal formado";
        throw new SocialException("No se pudo parsear el feed XML: {$firstMessage}.", $network);
      }

      return $element;
    } finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previousState);
    }
  }

  /**
   * Convierte HTML ligero de publicaciones (Mastodon, RSS) en texto plano legible.
   */
  public static function htmlToPlainText(?string $html): string
  {
    if ($html === null || trim($html) === "") {
      return "";
    }

    $withBreaks = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
    $withBreaks = preg_replace('/<\/\s*(p|div|li|h[1-6])\s*>/i', "\n\n", $withBreaks) ?? $withBreaks;
    $stripped = strip_tags($withBreaks);
    $decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, "UTF-8");
    $normalized = preg_replace("/[ \t]+/", " ", $decoded) ?? $decoded;
    $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized) ?? $normalized;

    return trim($normalized);
  }

  /**
   * Intenta parsear una fecha ISO-8601 o RFC-2822 sin lanzar excepciones en formatos ausentes.
   */
  public static function parseDate(?string $value): ?DateTimeImmutable
  {
    if ($value === null) {
      return null;
    }

    $trimmed = trim($value);
    if ($trimmed === "") {
      return null;
    }

    try {
      return new DateTimeImmutable($trimmed);
    } catch (Throwable) {
      return null;
    }
  }
}
