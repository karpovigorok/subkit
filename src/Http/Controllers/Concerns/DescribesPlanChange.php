<?php

namespace SubKit\Http\Controllers\Concerns;

use SubKit\Services\PlanChangeResult;

trait DescribesPlanChange
{
    /** The user-facing sentence for a finished plan change. */
    private function planChangeMessage(PlanChangeResult $result): string
    {
        return match ($result->status) {
            PlanChangeResult::SCHEDULED => __('subkit::messages.plan_change_scheduled', [
                'plan' => $result->plan->name,
                'date' => $result->effectiveAt?->translatedFormat('M j, Y') ?? '',
            ]),
            PlanChangeResult::UNCHANGED => __('subkit::messages.plan_unchanged', ['plan' => $result->plan->name]),
            default => __('subkit::messages.plan_changed', ['plan' => $result->plan->name]),
        };
    }
}
