<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Models\Plan;
use SubKit\Models\PlanAssignment;
use SubKit\Models\PlanProviderPrice;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

/** A private plan can only be taken by the billables it is assigned to, whatever the entry point. */
class PrivatePlanAvailabilityTest extends TestCase
{
    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new class extends FakeProvider
        {
            public function name(): string
            {
                return 'stripe';
            }
        };
        app(ProviderRegistry::class)->register($this->provider);

        $this->plan('starter', 1000, 1);
        $this->plan('custom', 3000, 2, private: true);
    }

    private function plan(string $code, int $price, int $tier, bool $private = false): void
    {
        $plan = Plan::create([
            'code' => $code, 'name' => $code, 'interval' => 'monthly', 'price' => $price,
            'tier' => $tier, 'is_active' => true, 'is_private' => $private, 'version' => 1,
        ]);
        PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);
    }

    private function assign(User $user, string $code): void
    {
        PlanAssignment::create([
            'plan_id' => Plan::where('code', $code)->value('id'),
            'assignable_type' => User::class, 'assignable_id' => $user->id,
        ]);
    }

    private function subscribed(User $user): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_'.uniqid(),
            'stripe_status' => 'active', 'stripe_price' => 'price_starter',
        ]);
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    public function test_checkout_refuses_a_private_plan_that_is_not_assigned(): void
    {
        $this->expectException(ModelNotFoundException::class);

        try {
            $this->service()->checkout('custom', User::factory()->create(), 'https://x.test/ok', 'https://x.test/no', 'stripe');
        } finally {
            $this->assertNull($this->provider->subscriptionCall);
        }
    }

    public function test_checkout_refuses_a_private_plan_assigned_to_someone_else(): void
    {
        $this->assign(User::factory()->create(), 'custom');

        $this->expectException(ModelNotFoundException::class);

        $this->service()->checkout('custom', User::factory()->create(), 'https://x.test/ok', 'https://x.test/no', 'stripe');
    }

    public function test_checkout_allows_an_assigned_private_plan(): void
    {
        $user = User::factory()->create();
        $this->assign($user, 'custom');

        $this->service()->checkout('custom', $user, 'https://x.test/ok', 'https://x.test/no', 'stripe');

        $this->assertSame('price_custom', $this->provider->subscriptionCall['priceId']);
    }

    public function test_change_plan_refuses_a_private_plan_that_is_not_assigned(): void
    {
        $subscription = $this->subscribed(User::factory()->create());

        $this->expectException(PlanChangeException::class);

        try {
            $this->service()->changePlan($subscription, 'custom');
        } finally {
            $this->assertSame([], $this->provider->changeCalls);
        }
    }

    public function test_preview_refuses_a_private_plan_that_is_not_assigned(): void
    {
        $subscription = $this->subscribed(User::factory()->create());

        $this->expectException(PlanChangeException::class);

        $this->service()->previewPlanChange($subscription, 'custom');
    }

    public function test_change_plan_allows_an_assigned_private_plan_and_lists_it(): void
    {
        $user = User::factory()->create();
        $subscription = $this->subscribed($user);
        $this->assign($user, 'custom');

        $this->assertSame(['custom'], $this->service()->availablePlanChanges($subscription)['upgrades']->pluck('code')->all());

        $this->service()->changePlan($subscription, 'custom');

        $this->assertSame('price_custom', $this->provider->changeCalls[0]['priceId']);
    }

    public function test_available_plan_changes_hide_unassigned_private_plans(): void
    {
        $subscription = $this->subscribed(User::factory()->create());

        $this->assertSame([], $this->service()->availablePlanChanges($subscription)['upgrades']->pluck('code')->all());
    }
}
