<?php

namespace App\Services;

use RuntimeException;

/**
 * A spreadsheet with more rows than the importer will read.
 *
 * Not a corrupt file, so it is not reported as one: the customer is told the number, which is the
 * only thing that lets them do something about it.
 */
class SheetTooLargeException extends RuntimeException
{
    public function __construct(public readonly int $rows, public readonly int $limit)
    {
        parent::__construct("The sheet has {$rows} rows and the limit is {$limit}.");
    }
}
