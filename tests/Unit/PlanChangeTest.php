<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Exceptions\PlanChangeRequiredException;
use SubKit\Models\Plan;
use SubKit\Models\PlanProviderPrice;
use SubKit\Services\PlanChangeResult;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

class PlanChangeTest extends TestCase
{
    private FakeProvider $provider;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The service resolves the adapter named 'stripe'.
        $this->provider = new class extends FakeProvider
        {
            public function name(): string
            {
                return 'stripe';
            }
        };
        app(ProviderRegistry::class)->register($this->provider);
    }

    private function plan(string $code, int $price, int $tier, string $group = 'default', bool $active = true, bool $withPrice = true): Plan
    {
        $plan = Plan::create([
            'code' => $code, 'name' => $code, 'interval' => 'monthly', 'price' => $price,
            'tier' => $tier, 'group' => $group, 'is_active' => $active, 'version' => 1,
        ]);

        if ($withPrice) {
            PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);
        }

        return $plan;
    }

    private function subscribed(User $user, string $planCode, string $group = 'default', string $status = 'active'): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => $group, 'stripe_id' => 'sub_'.$planCode.uniqid(),
            'stripe_status' => $status, 'stripe_price' => 'price_'.$planCode,
        ]);
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    public function test_upgrade_switches_now_with_an_immediate_provider_change(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $result = $this->service()->changePlan($sub, 'pro');

        $this->assertSame(PlanChangeResult::CHANGED, $result->status);
        $this->assertSame(PlanChangeResult::UPGRADE, $result->direction);
        $this->assertSame('pro', $result->plan->code);
        $this->assertCount(1, $this->provider->changeCalls);
        $this->assertSame('price_pro', $this->provider->changeCalls[0]['priceId']);
        $this->assertSame([], $this->provider->scheduleCalls);
    }

    public function test_downgrade_is_scheduled_for_the_end_of_the_period(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'pro');

        $result = $this->service()->changePlan($sub, 'starter');

        $this->assertSame(PlanChangeResult::SCHEDULED, $result->status);
        $this->assertSame(PlanChangeResult::DOWNGRADE, $result->direction);
        $this->assertNotNull($result->effectiveAt);
        $this->assertCount(1, $this->provider->scheduleCalls);
        $this->assertSame('price_starter', $this->provider->scheduleCalls[0]['priceId']);
        $this->assertSame([], $this->provider->changeCalls);
    }

    public function test_choosing_the_current_plan_cancels_a_scheduled_change(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $sub = $this->subscribed(User::factory()->create(), 'pro');

        $result = $this->service()->changePlan($sub, 'pro');

        $this->assertSame(PlanChangeResult::UNCHANGED, $result->status);
        $this->assertCount(1, $this->provider->cancelScheduleCalls);
        $this->assertSame([], $this->provider->changeCalls);
        $this->assertSame([], $this->provider->scheduleCalls);
    }

    public function test_a_plan_of_equal_rank_switches_immediately(): void
    {
        $this->plan('a', 1000, 1);
        $this->plan('b', 1000, 1);
        $sub = $this->subscribed(User::factory()->create(), 'a');

        $this->assertSame(PlanChangeResult::CHANGED, $this->service()->changePlan($sub, 'b')->status);
    }

    public function test_an_unknown_or_inactive_plan_is_refused(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('old', 500, 0, active: false);
        $sub = $this->subscribed(User::factory()->create(), 'starter');

        foreach (['nope', 'old'] as $code) {
            try {
                $this->service()->changePlan($sub, $code);
                $this->fail('Expected PlanChangeException for '.$code);
            } catch (PlanChangeException) {
                $this->assertSame([], $this->provider->changeCalls);
            }
        }
    }

    public function test_a_plan_of_another_group_is_refused(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('addon', 500, 1, 'addons');
        $sub = $this->subscribed(User::factory()->create(), 'starter');

        $this->expectException(PlanChangeException::class);
        $this->service()->changePlan($sub, 'addon');
    }

    public function test_a_plan_without_a_provider_price_is_refused(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('free', 0, 0, withPrice: false);
        $sub = $this->subscribed(User::factory()->create(), 'starter');

        $this->expectException(PlanChangeException::class);
        $this->service()->changePlan($sub, 'free');
    }

    public function test_a_local_subscription_needs_checkout_not_a_plan_change(): void
    {
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $local = CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'local_x',
            'stripe_status' => 'active', 'stripe_price' => 'local:demo',
        ]);

        $this->expectException(PlanChangeException::class);
        $this->service()->changePlan($local, 'pro');
    }

    public function test_a_failed_payment_surfaces_as_plan_change_exception(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $sub = $this->subscribed(User::factory()->create(), 'starter');
        $this->provider->changeFails = PlanChangeException::paymentFailed();

        $this->expectException(PlanChangeException::class);
        $this->service()->changePlan($sub, 'pro');
    }

    public function test_preview_asks_the_provider_for_an_immediate_charge_on_upgrade_only(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $starter = $this->subscribed(User::factory()->create(), 'starter');
        $pro = $this->subscribed(User::factory()->create(), 'pro');

        $up = $this->service()->previewPlanChange($starter, 'pro');
        $down = $this->service()->previewPlanChange($pro, 'starter');

        $this->assertTrue($up->immediate);
        $this->assertSame(1500, $up->amountDue);
        $this->assertFalse($down->immediate);
        $this->assertSame(0, $down->amountDue);
    }

    // ---- checkout() must not open a second paid subscription -----------------

    public function test_checkout_with_a_live_paid_subscription_in_the_group_requires_a_plan_change(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $live = $this->subscribed($user, 'starter');

        try {
            $this->service()->checkout('pro', $user, 'https://x.test/ok', 'https://x.test/no', 'stripe');
            $this->fail('Expected PlanChangeRequiredException');
        } catch (PlanChangeRequiredException $e) {
            $this->assertTrue($live->is($e->subscription));
            $this->assertSame('pro', $e->planCode);
        }

        $this->assertNull($this->provider->subscriptionCall);
    }

    public function test_checkout_is_allowed_with_only_a_local_subscription(): void
    {
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'local_x',
            'stripe_status' => 'active', 'stripe_price' => 'local:demo',
        ]);

        $this->service()->checkout('pro', $user, 'https://x.test/ok', 'https://x.test/no', 'stripe');

        $this->assertNotNull($this->provider->subscriptionCall);
    }

    public function test_checkout_is_allowed_when_the_paid_subscription_is_in_another_group(): void
    {
        $this->plan('pro', 3000, 2);
        $this->plan('addon', 500, 1, 'addons');
        $user = User::factory()->create();
        $this->subscribed($user, 'addon', 'addons');

        $this->service()->checkout('pro', $user, 'https://x.test/ok', 'https://x.test/no', 'stripe');

        $this->assertNotNull($this->provider->subscriptionCall);
    }

    public function test_checkout_is_allowed_after_the_paid_subscription_ended(): void
    {
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $this->subscribed($user, 'starter', status: 'canceled');
        $expired = $this->subscribed($user, 'starter');
        $expired->forceFill(['ends_at' => now()->subDay()])->save();

        $this->service()->checkout('pro', $user, 'https://x.test/ok', 'https://x.test/no', 'stripe');

        $this->assertNotNull($this->provider->subscriptionCall);
    }
}
