<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Exceptions;

/**
 * Error emitido cuando una operación supera el presupuesto configurado (ej. APIs Pay-Per-Use).
 */
final class SocialBudgetException extends SocialException
{
}
