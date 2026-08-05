<?php

declare(strict_types=1);

namespace App\Services\Agent\Exceptions;

use RuntimeException;

/**
 * Raised when a migration/rollback is attempted on an employee that is not on
 * the VM runtime (already migrated, or never a VM agent). Guards against
 * double-migrating or corrupting a laravel-cohort agent (ENG-630).
 */
final class NotVmRuntimeException extends RuntimeException {}
