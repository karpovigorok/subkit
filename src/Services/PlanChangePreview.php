<?php

namespace SubKit\Services;

use Carbon\CarbonInterface;

/**
 * What a plan change costs: $amountDue (minor units, in $currency) is charged right away for an
 * upgrade and is 0 for a downgrade, which starts at $effectiveAt without any charge.
 */
final readonly class PlanChangePreview
{
    public function __construct(
        public int $amountDue,
        public string $currency,
        public ?CarbonInterface $effectiveAt = null,
        public bool $immediate = true,
    ) {}
}
