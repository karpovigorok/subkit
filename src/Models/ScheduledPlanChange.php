<?php

namespace SubKit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $subscription_id
 * @property int $plan_id
 * @property Carbon|null $effective_at
 * @property-read Plan $plan
 */
class ScheduledPlanChange extends Model
{
    protected $table = 'subkit_scheduled_plan_changes';

    protected $fillable = ['subscription_id', 'plan_id', 'effective_at'];

    protected function casts(): array
    {
        return ['effective_at' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
