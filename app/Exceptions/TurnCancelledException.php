<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The user requested a stop mid-turn (ENG-596): thrown from ChatTurnRunner's
 * loop checkpoints to unwind the producer stream — the producer contract
 * stops streaming when $onEvent throws, so no further tool executes.
 */
final class TurnCancelledException extends \RuntimeException {}
