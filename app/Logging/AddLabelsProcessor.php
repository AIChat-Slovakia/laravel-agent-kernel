<?php

declare(strict_types=1);

namespace App\Logging;

use App\Logging\Processors\LabelsProcessor;
use Illuminate\Log\Logger;
use Monolog\Logger as MonologLogger;

/**
 * Laravel "tap" class — referenced via 'tap' on a logging channel in
 * config/logging.php. Pushes LabelsProcessor onto the channel's underlying
 * Monolog logger so every record emitted through the channel is decorated
 * with the current LogContext labels.
 */
final class AddLabelsProcessor
{
    public function __invoke(Logger $logger): void
    {
        /** @var MonologLogger $monolog */
        $monolog = $logger->getLogger();
        $monolog->pushProcessor(new LabelsProcessor);
    }
}
