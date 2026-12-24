<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An admin's verdict on one row of the sheet a template was first used on: did the importer match
 * it to the right catalogue product. Incorrect ones are the to-do list for changing the code.
 */
class TemplateRowReview extends Model
{
    public const CORRECT = 'correct';

    public const INCORRECT = 'incorrect';

    protected $guarded = [];
}
