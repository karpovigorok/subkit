<?php

namespace Tests\Unit;

use App\Models\User;
use SubKit\Models\Plan;
use SubKit\Models\PlanProviderPrice;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

class PlanGroupTierTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    private function plan(string $code, int $price, string $interval = 'monthly', array $extra = []): Plan
    {
        return Plan::create(array_merge([
            'code' => $code, 'name' => $code, 'interval' => $interval,
            'price' => $price, 'is_active' => true, 'version' => 1,
        ], $extra));
    }

    public function test_group_and_tier_default_to_default_and_zero(): void
    {
        $plan = $this->plan('basic', 500)->fresh();

        $this->assertSame('default', $plan->group);
        $this->assertSame(0, $plan->tier);
    }

    public function test_higher_tier_ranks_above_regardless_of_price(): void
    {
        $starter = $this->plan('starter', 2000, extra: ['tier' => 1]);
        $pro = $this->plan('pro', 1000, extra: ['tier' => 2]);

        $this->assertLessThan(0, $starter->compareTo($pro));
        $this->assertGreaterThan(0, $pro->compareTo($starter));
    }

    public function test_equal_tiers_compare_by_monthly_price(): void
    {
        $cheap = $this->plan('cheap', 1000);
        $dear = $this->plan('dear', 2000);

        $this->assertLessThan(0, $cheap->compareTo($dear));
        $this->assertGreaterThan(0, $dear->compareTo($cheap));
    }

    public function test_yearly_price_is_compared_as_a_monthly_equivalent(): void
    {
        $monthly = $this->plan('monthly', 1000);
        $yearlyCheaper = $this->plan('yearly-cheaper', 9600, 'yearly'); // 800 / month
        $yearlyDearer = $this->plan('yearly-dearer', 14400, 'yearly');  // 1200 / month

        $this->assertLessThan(0, $yearlyCheaper->compareTo($monthly));
        $this->assertGreaterThan(0, $yearlyDearer->compareTo($monthly));
        $this->assertSame(0, $monthly->compareTo($this->plan('same', 12000, 'yearly')));
    }

    public function test_checkout_passes_the_plan_group_as_the_subscription_type(): void
    {
        $provider = new FakeProvider;
        app(ProviderRegistry::class)->register($provider);
        $plan = $this->plan('team-pro', 2900, extra: ['group' => 'team']);
        PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'fake', 'provider_price_id' => 'price_team']);
        $user = User::factory()->create();

        app(SubscriptionService::class)->checkout('team-pro', $user, 'https://x.test/ok', 'https://x.test/no', 'fake');

        $this->assertSame('team', $provider->subscriptionCall['type']);
    }

    public function test_free_plan_creates_a_local_subscription_of_its_group(): void
    {
        $this->plan('team-free', 0, extra: ['group' => 'team']);
        $user = User::factory()->create();

        app(SubscriptionService::class)->checkout('team-free', $user, 'https://x.test/ok', 'https://x.test/no');

        $this->assertSame('team', $user->subscriptions()->firstOrFail()->type);
    }
}
