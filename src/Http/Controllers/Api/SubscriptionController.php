<?php

namespace SubKit\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SubKit\Exceptions\PlanChangeException;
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
