<?php

namespace SubKit\Services;

use Carbon\CarbonInterface;
use SubKit\Models\Plan;

final readonly class PlanChangeResult
{
    /** The new plan is active now (upgrade, prorated and invoiced). */
    public const CHANGED = 'changed';

    /** The new plan starts at the end of the paid period (downgrade). */
    public const SCHEDULED = 'scheduled';

    /** The requested plan is already the current one (a scheduled change, if any, was cancelled). */
    public const UNCHANGED = 'unchanged';

    public const UPGRADE = 'upgrade';

    public const DOWNGRADE = 'downgrade';

    public function __construct(
        public string $status,
        public Plan $plan,
        public ?string $direction = null,
        public ?CarbonInterface $effectiveAt = null,
    ) {}
}
