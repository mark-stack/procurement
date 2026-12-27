<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RawMaterialQuote extends Model
{
    protected $guarded = [];

    /**
     * Relationships
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The upload this line came off, where it is known.
     *
     * Null for every row imported before uploads started being kept, and for the example lists, which
     * come from an array rather than a spreadsheet.
     *
     * @return BelongsTo<MaterialListFile, $this>
     */
    public function materialListFile(): BelongsTo
    {
        return $this->belongsTo(MaterialListFile::class);
    }

    /** @return HasOne<Piece, $this> */
    public function piece(): HasOne
    {
        return $this->hasOne(Piece::class);
    }

    /**
     * Scopes
     */
    public function scopeOwnedBy(Builder $query, Business $business): Builder
    {
        /**
         * The bulk endpoints address these rows by id in a request body rather
         * than through a bound route parameter, so there is no model for a Gate
         * to check - ownership has to be part of the query itself.
         */
        return $query->whereHas(
            'project.user',
            fn (Builder $user) => $user->where('business_id', $business->id)
        );
    }

    public function scopeOwnedByUser(Builder $query, User $user): Builder
    {
        /**
         * Narrower than ownedBy(), for the endpoints that change a material list rather than read
         * one: clarifying a partial price book match, saving a custom product, deleting rows.
         *
         * The Bill of Materials modal is openable on any colleague's project - the Nesting column
         * is shared - and it hides the upload dropzone and the row-delete checkboxes on somebody
         * else's project. It did not hide the clarification and custom-product forms, and these
         * endpoints scoped only to the business, so the one thing a colleague could not do to your
         * BOM was add to it, while committing product choices and deleting rows outright - the
         * half that does not come back - went through.
         *
         * "Yours" is the project's manager or whoever uploaded the list for them, which is the same
         * answer PrerequisiteConditions::uploadMaterials gives - the modal draws these forms from
         * that flag, so anything narrower here would draw a form that can only answer 403. A
         * clarification is part of the import, and the import belongs to whoever has the spreadsheet.
         * See Project::isManagedBy.
         */
        return $query->whereHas(
            'project',
            function (Builder $project) use ($user): void {
                /** @var Builder<Project> $project */
                $project->managedBy($user->id);
            }
        );
    }

    /**
     * Whether this row's piece sits on a batch somebody has marked bought, delivered or cut.
     *
     * status() only sees a sent quote or a sent order, and a batch bought off the application has
     * neither - so without this a row on a delivered, cut batch read as deletable, and deleting it
     * cascaded away the cuts recorded against its piece.
     */
    public function onCommittedBatch(): bool
    {
        $batch = $this->piece?->batch;

        return $batch !== null && $batch->isCommittedByMarks();
    }

    /**
     * Whether this row may no longer be changed or taken off the job: its project is finished, its
     * steel is on a batch, or somebody has quoted, ordered, bought, delivered or cut it.
     *
     * The one answer the row-changing endpoints share. The bulk delete had its own copy of the
     * quoted/committed half and the clarification and custom-product forms had none, so a row the
     * delete refused could still be rewritten or deleted through them.
     */
    public function isLocked(): bool
    {
        return (bool) $this->project?->done
            || $this->piece?->batch_id !== null
            || $this->status() !== null
            || $this->onCommittedBatch();
    }

    /**
     * Strings
     */
    public function status(): ?string
    {
        $piece = $this->piece;
        $orderedOrder = false;
        $sentQuotes = false;

        if ($piece) {
            //order_sent is cast to bool on the model, so the old "=== 1" would never have matched again
            $orderedOrder = $piece->order ? $piece->order->order_sent : null;

            /**
             * Read through the relation rather than re-querying it: callers listing a
             * whole BOM eager-load piece.quotes, and a query here would defeat that.
             */
            $sentQuotes = $piece->quotes->contains(fn (Quote $quote) => $quote->quote_sent);
        }

        $status = null;
        if ($sentQuotes) {
            $status = 'QUOTED';
        }
        if ($orderedOrder) {
            $status = 'ORDERED';
        }

        return $status;
    }
}
