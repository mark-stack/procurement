<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one detected table of one upload did. See the migration for why it exists.
 */
class ImportRun extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The share of the rows it read that this run kept, or null for a run that read none.
     */
    public function keptRatio(): ?float
    {
        return $this->rows_seen > 0 ? $this->rows_imported / $this->rows_seen : null;
    }

    /**
     * Whether this template kept far less of this file than it usually keeps.
     *
     * A drifted template - a column inserted, a heading renamed to something still close enough to
     * detect - does not fail. It reads, it imports, and it imports less, so the only evidence is
     * in the comparison. Half the template's median is a deliberately blunt line: it is for the
     * export that changed, not for a file that happened to hold more footers than usual. Needs
     * three earlier runs to have a median worth comparing against, and a run of at least five rows
     * to be worth judging.
     */
    public function hasDrifted(): bool
    {
        $ratio = $this->keptRatio();

        if ($this->template_id === null || $ratio === null || $this->rows_seen < 5) {
            return false;
        }

        $earlier = static::query()
            ->where('template_id', $this->template_id)
            ->where('id', '<', $this->id)
            ->where('rows_seen', '>', 0)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (self $run) => $run->keptRatio())
            ->sort()
            ->values();

        if ($earlier->count() < 3) {
            return false;
        }

        $median = $earlier[intdiv($earlier->count(), 2)];

        return $ratio < $median * 0.5;
    }
}
