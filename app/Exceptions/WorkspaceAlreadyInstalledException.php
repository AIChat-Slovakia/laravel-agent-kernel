<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class WorkspaceAlreadyInstalledException extends RuntimeException
{
    public function __construct(
        string $message = 'Selzee is already installed in this workspace. Ask the workspace owner to uninstall or add to a different workspace.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
