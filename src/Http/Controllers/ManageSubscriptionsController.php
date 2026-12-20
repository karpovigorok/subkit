<?php

namespace SubKit\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Http\Controllers\Concerns\DescribesPlanChange;
use SubKit\Services\SubscriptionService;

class ManageSubscriptionsController extends Controller
{
    use DescribesPlanChange;

    public function __construct(
        private readonly SubscriptionService $service,
    ) {}

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_CANCEL);

        $this->service->cancel($id, $request->boolean('immediately', false));

        return redirect()->back();
    }

    public function resume(Request $request, int $id): RedirectResponse
    {
        $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_RESUME);

        $this->service->resume($id);

        return redirect()->back();
    }

    public function changePlan(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['plan_code' => ['required', 'string']]);

        $subscription = $this->service->findAuthorizedSubscription($request, $id, SubscriptionService::ABILITY_CHANGE_PLAN);

        try {
            $result = $this->service->changePlan($subscription, $data['plan_code']);
        } catch (PlanChangeException $e) {
            return redirect()->back()->withErrors(['plan' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', $this->planChangeMessage($result));
    }
}
