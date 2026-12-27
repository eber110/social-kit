<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Exceptions;

/**
 * Error de seguridad emitido ante intentos SSRF, esquemas no HTTPS o hosts no permitidos.
 */
final class SocialSecurityException extends SocialException
{
}
