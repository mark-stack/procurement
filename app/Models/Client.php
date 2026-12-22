<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who a project is for, shared by every project manager of the business.
 */
class Client extends Model
{
    public const MAX_NAME_CHARACTERS = 120;

    protected $guarded = [];

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * The business's client of this name, made if it has none.
     *
     * Matched ignoring case and surrounding space, so "acme steel" typed by one manager finds the
     * "Acme Steel" another one made - which is the whole reason clients are kept at all. The spelling
     * of whoever typed it first is the one that is kept.
     */
    public static function findOrCreateFor(Business $business, ?string $name): ?self
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        return static::query()
            ->where('business_id', $business->id)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->first()
            ?? static::create(['business_id' => $business->id, 'name' => $name]);
    }
}
