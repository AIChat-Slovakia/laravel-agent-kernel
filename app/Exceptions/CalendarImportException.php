<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A calendar upload was rejected. The message is user-facing: the onboarding
 * step shows it verbatim ("File has 900 rows (max 500). Trim it and re-upload.").
 */
final class CalendarImportException extends RuntimeException {}
