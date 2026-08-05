<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A turn hit a reliability bound (ADR-0024 §4): the step ceiling or the
 * wall clock. Always surfaces user-legibly — a bounded failure beats a
 * silent hang or a runaway loop.
 */
final class TurnLimitExceededException extends \RuntimeException {}
