<?php

namespace SubKit\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use SubKit\Enums\SubscriptionInterval;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property SubscriptionInterval $interval
 * @property int|null $trial_days
 * @property int|null $price
 * @property bool $is_active
 * @property bool $is_private
 * @property bool $can_cancel
 * @property int $version
 * @property array|null $metadata
 * @property-read string $formatted_price
 */
class Plan extends Model
{
    protected $table = 'subkit_plans';

    protected $fillable = [
        'code',
        'group',
        'tier',
        'name',
        'description',
        'interval',
        'trial_days',
        'price',
        'is_active',
        'is_private',
        'can_cancel',
        'version',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'interval' => SubscriptionInterval::class,
            'tier' => 'integer',
            'trial_days' => 'integer',
            'price' => 'integer',
            'is_active' => 'boolean',
            'is_private' => 'boolean',
            'can_cancel' => 'boolean',
            'version' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * Display price formatted with the configured currency symbol.
     * Returns "Free" when price is null or zero.
     * Example: 999 → "$9.99"
     */
    protected function formattedPrice(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if (empty($this->price)) {
                    return 'Free';
                }

                $symbol = config('subkit.currency.symbol', '$');

                return $symbol.number_format($this->price / 100, 2);
            },
        );
    }

    /**
     * Order two plans of the same group: negative when this plan is below $other (switching to
     * $other is an upgrade), positive when above (a downgrade), 0 when equal. Compares `tier`
     * first, then the monthly equivalent of the price (yearly / 12).
     */
    public function compareTo(Plan $other): int
    {
        return $this->tier <=> $other->tier
            ?: $this->monthlyPrice() <=> $other->monthlyPrice();
    }

    private function monthlyPrice(): float
    {
        $price = (int) $this->price;

        return $this->interval === SubscriptionInterval::Yearly ? $price / 12 : (float) $price;
    }

    protected static function booted(): void
    {
        static::deleting(function (Plan $plan): void {
            $plan->limits()->delete();
            $plan->assignments()->delete();
        });
    }

    public function providerPrices(): HasMany
    {
        return $this->hasMany(PlanProviderPrice::class);
    }

    public function providerPrice(string $provider): ?PlanProviderPrice
    {
        return $this->providerPrices()
            ->where('provider', $provider)
            ->whereNotNull('provider_price_id')
            ->where('provider_price_id', '!=', '')
            ->first();
    }

    public function planSets(): BelongsToMany
    {
        return $this->belongsToMany(PlanSet::class, 'subkit_plan_set_items')
            ->withPivot('sort_order', 'is_highlighted');
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'subkit_feature_plan')
            ->withPivot('value', 'is_highlighted', 'sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PlanAssignment::class);
    }

    public function limits(): HasMany
    {
        return $this->hasMany(PlanLimit::class);
    }

    public function scopePublic(Builder $query): void
    {
        $query->where('is_private', false);
    }

    /**
     * Plans the billable may subscribe to: every public plan, and the private plans assigned to it
     * (by class or morph alias, whichever the assignment was stored with).
     */
    public function scopeAvailableTo(Builder $query, Model $billable): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('is_private', false)
            ->orWhereHas('assignments', fn (Builder $a) => $a
                ->whereIn('assignable_type', array_unique([$billable::class, $billable->getMorphClass()]))
                ->where('assignable_id', $billable->getKey())));
    }

    public function getLimit(string $key, mixed $default = null): mixed
    {
        $limit = $this->limits->firstWhere('key', $key);

        return $limit ? $limit->casted_value : $default;
    }
}
