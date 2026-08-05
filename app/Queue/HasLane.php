<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * A queued job declares its Lane through this interface (ADR-0041 §B).
 *
 * lane() is a method, not a static property, so a lane can depend on job state
 * (e.g. an agent turn is Interactive when user-triggered, Agents when
 * cron-scheduled). A ShouldQueue job that does not implement this is a defect,
 * fail-loud in the CI arch-test — never a job that silently runs on `default`.
 */
interface HasLane
{
    public function lane(): Lane;
}
