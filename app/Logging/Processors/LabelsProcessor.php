<?php

declare(strict_types=1);

namespace App\Logging\Processors;

use App\Logging\LogContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class LabelsProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $labels = LogContext::current();
        if ($labels === []) {
            return $record;
        }

        $extra = $record->extra;
        $extra['labels'] = is_array($extra['labels'] ?? null)
            ? array_merge($labels, $extra['labels'])
            : $labels;

        return $record->with(extra: $extra);
    }
}
