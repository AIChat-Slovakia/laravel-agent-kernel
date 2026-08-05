<?php

declare(strict_types=1);

namespace App\Services\Agent\Exceptions;

use RuntimeException;

/**
 * Raised when a rollback is attempted after the VM's 14-day retention window
 * has passed (or was never set). Rollback = "flip the flag + restart the VM" is
 * only valid while the stopped VM still exists (ENG-630, ADR-0024 §34).
 */
final class RetentionWindowExpiredException extends RuntimeException {}
