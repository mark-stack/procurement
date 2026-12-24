<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One re-run of a template's sample after a fix. See TemplateReverification.
 */
class TemplateReviewRound extends Model
{
    protected $guarded = [];

    /** A round is clean when every unit was judged and none is incorrect */
    public function passed(): bool
    {
        return $this->incorrect === 0 && $this->unjudged === 0 && $this->error === null && $this->units > 0;
    }
}
