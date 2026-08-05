<?php

declare(strict_types=1);

namespace App\Services\Agent\Admission;

/**
 * The result of TurnAdmission::admit() (ADR-0041 §C, ENG-816): either the turn
 * is Admitted holding a Permit for its two band slots, or it must Wait with a
 * reason. This sealed pair is the single test surface for the whole admission
 * policy — per-agent serialization, band priority, and the reserved floors all
 * resolve to Admitted | Wait.
 */
interface AdmissionResult {}
