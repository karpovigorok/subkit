<?php

namespace SubKit\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Exceptions\PlanChangeRequiredException;
use SubKit\Http\Controllers\Concerns\DescribesPlanChange;
use SubKit\Services\SubscriptionService;

class CheckoutRedirectController extends Controller
{
    use DescribesPlanChange;

    public function __construct(
        private readonly SubscriptionService $service,
    ) {}

    /**
     * Create a checkout session and redirect the user to the provider's hosted page.
     * Called by the pricing table form submission.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'plan_code' => ['required', 'string'],
            'company_id' => ['nullable', 'string'],
            'success_url' => ['required', 'string'],
            'cancel_url' => ['required', 'string'],
            'provider' => ['sometimes', 'string'],
            'confirm_change' => ['sometimes', 'boolean'],
        ]);

        // company_id only NAMES a billable; whether this user may act for it is decided server-side
        // (the request's billable by default, or the host's SubKit::authorizeBillableUsing() rule).
        $billable = $this->service->resolveBillable($request, $data['company_id'] ?? null, SubscriptionService::ABILITY_CHECKOUT);

        try {
            $result = $this->service->checkout(
                planCode: $data['plan_code'],
                userId: $billable,
                successUrl: $data['success_url'],
                cancelUrl: $data['cancel_url'],
                provider: $data['provider'] ?? 'stripe',
            );
        } catch (PlanChangeRequiredException $e) {
            return $this->changePlanInstead($request, $e, $data);
        }

        if ($result->directlySubscribed) {
            return redirect($result->url)->with('success', __('subkit::messages.subscribed_instantly'));
        }

        return redirect()->away($result->url);
    }

    /**
     * The billable already pays for a plan of this group: a second subscription is never created.
     * Without `confirm_change` the user is sent back (the flash `subkit_plan_change` names the
     * subscription and plan, so a confirm button can post the same form with `confirm_change=1`);
     * with it, the plan of the existing subscription is changed.
     *
     * @param  array<string, mixed>  $data
     */
    private function changePlanInstead(Request $request, PlanChangeRequiredException $e, array $data): RedirectResponse
    {
        if (! $request->boolean('confirm_change')) {
            return redirect()->back()
                ->withErrors(['plan' => __('subkit::messages.plan_change_required')])
                ->with('subkit_plan_change', ['subscription_id' => $e->subscription->id, 'plan_code' => $e->planCode]);
        }

        $this->service->findAuthorizedSubscription($request, $e->subscription->id, SubscriptionService::ABILITY_CHANGE_PLAN);

        try {
            $change = $this->service->changePlan($e->subscription, $e->planCode, $data['provider'] ?? 'stripe');
        } catch (PlanChangeException $failure) {
            return redirect()->back()->withErrors(['plan' => $failure->getMessage()]);
        }

        return redirect($data['success_url'])->with('success', $this->planChangeMessage($change));
    }
}
