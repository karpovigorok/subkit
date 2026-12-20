<?php

namespace SubKit\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A plan change that cannot be carried out. The message is safe to show to the subscriber.
 */
class PlanChangeException extends RuntimeException
{
    public static function unavailablePlan(string $planCode): self
    {
        return new self("Plan [{$planCode}] is not available.");
    }

    public static function unknownCurrentPlan(): self
    {
        return new self('The current subscription does not match any plan.');
    }

    public static function differentGroup(string $planCode): self
    {
        return new self("Plan [{$planCode}] belongs to a different plan group; it cannot replace the current subscription.");
    }

    public static function noProviderPrice(string $planCode, string $provider): self
    {
        return new self("Plan [{$planCode}] has no price for provider [{$provider}].");
    }

    /** A local ($0, demo) subscription has no payment method to charge, so the subscriber must check out. */
    public static function needsCheckout(): self
    {
        return new self('A free plan has no payment method: pay for the new plan through checkout instead.');
    }

    public static function paymentFailed(?Throwable $previous = null): self
    {
        return new self('The payment for the plan change failed. The plan was not changed; update the payment method and try again.', 0, $previous);
    }
}
