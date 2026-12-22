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
    public function __construct(public readonly int $rows, public readonly int $limit, public readonly ?string $because = null)
    {
        parent::__construct($because ?? "The sheet has {$rows} rows and the limit is {$limit}.");
    }

    /** What goes in the brackets after the file's name: the numbers a customer can act on */
    public function figures(): string
    {
        return $this->because ?? $this->rows.' rows; the limit is '.$this->limit;
    }
}
