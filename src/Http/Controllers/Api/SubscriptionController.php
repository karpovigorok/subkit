<?php

namespace SubKit\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Models\Plan;
use SubKit\Services\LocalSubscriptions;
use SubKit\Services\SubscriptionService;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $service,
    ) {}

    public function forUser(Request $request): JsonResponse
    {
        $request->validate(['company_id' => ['nullable', 'string']]);

        return response()->json(
            $this->service->forUser(
                $this->service->resolveBillable($request, $request->input('company_id'), SubscriptionService::ABILITY_VIEW)
            )
        );
    }

    /**
     * The subscription that counts for a plan group, with its plan, a pending downgrade and the plans
     * it can move to. `requires_checkout` is true for a local (demo) subscription: it moves to a paid
     * plan through checkout, not change-plan.
     */
    public function current(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['nullable', 'string'], 'group' => ['nullable', 'string', 'max:50']]);

        $billable = $this->service->resolveBillable($request, $data['company_id'] ?? null, SubscriptionService::ABILITY_VIEW);
        $subscription = $this->service->currentSubscription($billable, $data['group'] ?? 'default');

        if ($subscription === null) {
            return response()->json(['subscription' => null, 'plan' => null, 'pending_plan' => null, 'requires_checkout' => false, 'upgrades' => [], 'downgrades' => []]);
        }

        $pending = $this->service->scheduledPlanChange($subscription);
        $changes = $this->service->availablePlanChanges($subscription);
        $summary = fn (Plan $plan) => [
            'code' => $plan->code, 'name' => $plan->name, 'group' => $plan->group, 'tier' => $plan->tier,
            'price' => $plan->price, 'interval' => $plan->interval->value,
        ];
        $plan = $this->service->currentPlan($billable, $subscription->type);

        return response()->json([
            'subscription' => $subscription,
            'plan' => $plan ? $summary($plan) : null,
            'pending_plan' => $pending ? $summary($pending->plan) + ['effective_at' => $pending->effective_at?->toIso8601String()] : null,
            'requires_checkout' => LocalSubscriptions::isLocal($subscription),
            'upgrades' => $changes['upgrades']->map($summary)->all(),
            'downgrades' => $changes['downgrades']->map($summary)->all(),
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_CANCEL);

        $this->service->cancel($id, $request->boolean('immediately', false));

        return response()->json(['message' => 'Cancellation queued.']);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_RESUME);

        $this->service->resume($id);

        return response()->json(['message' => 'Subscription resumed.']);
    }

    public function changePlan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['plan_code' => ['required', 'string']]);

        $subscription = $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_CHANGE_PLAN);

        try {
            $result = $this->service->changePlan($subscription, $data['plan_code']);
        } catch (PlanChangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'status' => $result->status,
            'direction' => $result->direction,
            'plan_code' => $result->plan->code,
            'effective_at' => $result->effectiveAt?->toIso8601String(),
        ]);
    }

    public function previewPlanChange(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['plan_code' => ['required', 'string']]);

        $subscription = $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_CHANGE_PLAN);

        try {
            $preview = $this->service->previewPlanChange($subscription, $data['plan_code']);
        } catch (PlanChangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'amount_due' => $preview->amountDue,
            'currency' => $preview->currency,
            'immediate' => $preview->immediate,
            'effective_at' => $preview->effectiveAt?->toIso8601String(),
        ]);
    }
}
