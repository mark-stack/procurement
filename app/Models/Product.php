<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use App\Services\ProductRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * @property \Illuminate\Support\Carbon|null $proposed_at
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 */
class Product extends Model
{
    /** @use HasFactory<\Database\Factories\ProductFactory> */
    use HasFactory, RecordsChanges;

    protected $guarded = [];

    /**
     * The master catalogue belongs to the platform, not to a business.
     *
     * The trait's default would file an edit under the admin's own business, which would read as that
     * business having changed a row every business is matched against. Null says what is true: this
     * is a platform-level change, and the user_id on the log row is who made it.
     *
     * Note what this does not cover. MaterialsJsonImport merges the catalogue with a query-builder
     * update, which fires no model events - by design, it is one bulk statement for eleven hundred
     * rows and it writes its own report. What lands here is the admin form, one row at a time, which
     * is the path a person actually changes a product through.
     */
    protected function changeLogBusinessId(): ?int
    {
        return null;
    }

    protected static function booted(): void
    {
        //Every length is millimetres; see ProductRules::millimetresOnly. A row that says otherwise is not saved
        static::saving(function (Product $product): void {
            if ($product->nominal_units !== null) {
                ProductRules::millimetresOnly($product->nominal_units instanceof \BackedEnum ? $product->nominal_units->value : (string) $product->nominal_units);
            }
        });

        /*
         * A sign-off is of the row as it was read. Change what it says about mass or description and
         * the sign-off no longer describes it, so the row goes back to awaiting review (only rows a
         * customer's upload proposed have one to lose) and an acceptance of a trust flag lapses.
         * The change log still holds who signed what and when. A save that sets the sign-off itself
         * - the approve action - is left alone.
         */
        static::updating(function (Product $product): void {
            $content = $product->isDirty(['kg_per_m', 'description']);

            if (! $content) {
                return;
            }

            if ($product->proposed_at !== null && $product->reviewed_at !== null && ! $product->isDirty(['reviewed_at', 'reviewed_by'])) {
                $product->reviewed_at = null;
                $product->reviewed_by = null;
            }

            if (trim((string) $product->getOriginal('accepted_reason')) !== '' && ! $product->isDirty('accepted_reason')) {
                $product->accepted_reason = null;
            }
        });
    }

    /**
     * The import used to write the spreadsheet's literal "TRUE"/"FALSE" text into
     * certificates, which every consumer then read as a boolean. Casting here keeps the
     * column and the code that queries it talking about the same type.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'certificates' => 'boolean',
            'deprecated' => 'boolean',
            'proposed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'wall' => 'float',
            'kg_per_m' => 'float',
        ];
    }

    /**
     * Relationships
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function quotes(): BelongsToMany
    {
        return $this->belongsToMany(Quote::class);
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class);
    }

    public function keywords(): HasMany
    {
        return $this->hasMany(Keyword::class);
    }

    //Local scopes
    public function scopePlatformCreated(Builder $query): void
    {
        $query->whereNull('business_id');
    }

    /**
     * Rows a customer's upload added that no person has signed off yet.
     *
     * Both halves: a row nobody proposed is hand-authored and has no review date either, and a
     * proposed row that has been read is no different from any other. See CatalogueProposer.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeAwaitingReview(Builder $query): void
    {
        $query->whereNotNull('proposed_at')->whereNull('reviewed_at');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('deprecated', false);
    }

    public function scopeAvailableFor(Builder $query, User $user): void
    {
        /**
         * 1) Not deprecated
         * 2) Not someone else's (yours or platform's)
         */
        $query->availableForBusiness($user->business);
    }

    public function scopeAvailableForBusiness(Builder $query, Business $business): void
    {
        /**
         * Same question as availableFor(), asked with the business rather than one of its users.
         *
         * Nesting works from a Business (it nests across every user's projects), and used to reach for
         * products with active() alone - so the purchasable stock lengths a nest was built from could
         * come from another business's private products.
         */
        $query->where('deprecated', false)
            ->where(function ($q) use ($business) {
                $q->whereNull('business_id')
                    ->orWhere('business_id', $business->id);
            });
    }

    //Collections
    public function pieces(): Collection
    {
        return Piece::query()
            ->where('product_category', $this->product_category)
            ->where('material', $this->material)
            ->where('grade', $this->grade)
            ->where('surface', $this->surface)
            ->where('nominal_units', $this->nominal_units)
            ->where('nominal_length', $this->nominal_length)
            ->where('nominal_width', $this->nominal_width)
            ->where('nominal_height', $this->nominal_height)
            ->get();
    }

    public function usersOrderedThisProduct(): Collection
    {
        $usersOrderedThisProduct = [];

        foreach ($this->orders as $order) {
            $usersOrderedThisProduct[] = $order->user;
        }

        return collect($usersOrderedThisProduct);
    }

    public function projectsOrderedThisProduct(): Collection
    {
        $projectsOrderedThisProduct = [];

        foreach ($this->orders as $order) {
            $projectsOrderedThisProduct[] = $order->project;
        }

        return collect($projectsOrderedThisProduct);
    }
}
