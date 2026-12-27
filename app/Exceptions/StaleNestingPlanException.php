<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * What was waiting to be nested - or the steel on the rack, or the settings - changed between the
 * plan being shown and "Start quoting" being pressed. Thrown before anything is written.
 */
class StaleNestingPlanException extends RuntimeException
{
}
