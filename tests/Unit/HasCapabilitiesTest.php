<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Models\Plan;
use SubKit\Models\PlanLimit;
use Tests\TestCase;

class HasCapabilitiesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    private function makeUser(): User
    {
        return User::factory()->create();
    }

    private function makePlanWithLimits(string $code): Plan
    {
        $plan = Plan::create([
            'code' => $code,
            'name' => $code,
            'interval' => 'monthly',
            'price' => null,
            'is_active' => true,
            'version' => 1,
        ]);

        PlanLimit::create(['plan_id' => $plan->id, 'key' => 'max_locations', 'value' => '10',   'type' => 'int']);
        PlanLimit::create(['plan_id' => $plan->id, 'key' => 'can_export',    'value' => 'true', 'type' => 'bool']);

        return $plan;
    }

    private function localSub(User $user, string $planCode): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id,
            'type' => 'default',
            'stripe_id' => 'local_'.uniqid(),
            'stripe_status' => 'active',
            'stripe_price' => 'local:'.$planCode,
        ]);
    }

    private function cacheKey(User $user): string
    {
        return 'subkit.capabilities.'.$user->getMorphClass().'.'.$user->id;
    }

    private function sub(User $user, string $planCode, string $status, ?\DateTimeInterface $endsAt = null): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id,
            'type' => 'default',
            'stripe_id' => 'local_'.uniqid(),
            'stripe_status' => $status,
            'stripe_price' => 'local:'.$planCode,
            'ends_at' => $endsAt,
        ]);
    }

    // -------------------------------------------------------------------------

    public function test_returns_limits_for_local_subscription(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlanWithLimits('cap-plan-1');
        $this->localSub($user, $plan->code);

        $caps = $user->getCapabilities();

        $this->assertSame(10, $caps['limits']['max_locations']);
        $this->assertSame(true, $caps['limits']['can_export']);
    }

    public function test_returns_empty_limits_when_no_subscription(): void
    {
        $user = $this->makeUser();

        $caps = $user->getCapabilities();

        $this->assertSame(['limits' => []], $caps);
    }

    public function test_returns_empty_limits_for_null_stripe_price(): void
    {
        $user = $this->makeUser();
        CashierSubscription::create([
            'user_id' => $user->id,
            'type' => 'default',
            'stripe_id' => 'local_'.uniqid(),
            'stripe_status' => 'active',
            'stripe_price' => null,
        ]);

        $caps = $user->getCapabilities();

        $this->assertSame(['limits' => []], $caps);
    }

    public function test_result_is_cached_on_second_call(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlanWithLimits('cap-plan-2');
        $this->localSub($user, $plan->code);

        $first = $user->getCapabilities();
        $second = $user->getCapabilities();

        $this->assertSame($first, $second);
        $this->assertTrue(Cache::has($this->cacheKey($user)));
    }

    public function test_flush_cache_causes_re_resolution(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlanWithLimits('cap-plan-3');
        $this->localSub($user, $plan->code);

        $user->getCapabilities();
        $this->assertTrue(Cache::has($this->cacheKey($user)));

        $user->flushCapabilitiesCache();
        $this->assertFalse(Cache::has($this->cacheKey($user)));

        $caps = $user->getCapabilities();
        $this->assertSame(10, $caps['limits']['max_locations']);
    }

    public function test_free_limits_are_returned_without_a_usable_subscription(): void
    {
        config(['subkit.free_limits' => ['max_locations' => 1]]);

        $this->assertSame(['limits' => ['max_locations' => 1]], $this->makeUser()->getCapabilities());

        $noPrice = $this->makeUser();
        CashierSubscription::create(['user_id' => $noPrice->id, 'type' => 'default', 'stripe_id' => 'local_'.uniqid(), 'stripe_status' => 'active', 'stripe_price' => null]);
        $this->assertSame(['limits' => ['max_locations' => 1]], $noPrice->getCapabilities());

        $unknownPlan = $this->makeUser();
        $this->sub($unknownPlan, 'missing-plan', 'active');
        $this->assertSame(['limits' => ['max_locations' => 1]], $unknownPlan->getCapabilities());
    }

    public function test_trialing_and_past_due_give_plan_limits(): void
    {
        $plan = $this->makePlanWithLimits('cap-plan-4');

        foreach (['trialing', 'past_due'] as $status) {
            $user = $this->makeUser();
            $this->sub($user, $plan->code, $status);

            $this->assertSame(10, $user->getCapabilities()['limits']['max_locations'], $status);
        }
    }

    public function test_canceled_and_incomplete_give_free_limits(): void
    {
        config(['subkit.free_limits' => ['max_locations' => 1]]);
        $plan = $this->makePlanWithLimits('cap-plan-5');

        foreach (['canceled', 'incomplete'] as $status) {
            $user = $this->makeUser();
            $this->sub($user, $plan->code, $status);

            $this->assertSame(['limits' => ['max_locations' => 1]], $user->getCapabilities(), $status);
        }
    }

    public function test_ends_at_in_the_past_gives_free_limits_and_in_the_future_plan_limits(): void
    {
        config(['subkit.free_limits' => ['max_locations' => 1]]);
        $plan = $this->makePlanWithLimits('cap-plan-6');

        $expired = $this->makeUser();
        $this->sub($expired, $plan->code, 'active', now()->subDay());
        $this->assertSame(1, $expired->getCapabilities()['limits']['max_locations']);

        $grace = $this->makeUser();
        $this->sub($grace, $plan->code, 'active', now()->addDay());
        $this->assertSame(10, $grace->getCapabilities()['limits']['max_locations']);
    }

    public function test_cache_key_includes_the_model_type(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlanWithLimits('cap-plan-7');
        $this->localSub($user, $plan->code);

        $user->getCapabilities();

        $this->assertTrue(Cache::has('subkit.capabilities.'.$user->getMorphClass().'.'.$user->id));
        $this->assertFalse(Cache::has("subkit.capabilities.{$user->id}"));
        $this->assertFalse(Cache::has('subkit.capabilities.Other\\Model.'.$user->id));
    }
}
