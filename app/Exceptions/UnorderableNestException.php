<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A nest that must not become a batch, for a reason the person pressing "Close batch & start quoting" can
 * act on. Thrown inside the StartQuoting transaction so everything written so far rolls back, and
 * caught by PressStartQuoting, which shows the message as the refusal.
 */
class UnorderableNestException extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $tooLongRows  The material rows whose cuts no stock length can hold
     *                                           (see Batch::unmadeCutRows), so the refusal can list them
     *                                           and offer to take them off the list
     */
    public function __construct(string $message = '', public readonly array $tooLongRows = [])
    {
        parent::__construct($message);
    }
}
