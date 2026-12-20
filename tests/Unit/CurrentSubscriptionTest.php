<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Models\Plan;
use SubKit\Models\PlanProviderPrice;
use SubKit\Models\ScheduledPlanChange;
use SubKit\Services\SubscriptionService;
use Tests\TestCase;

class CurrentSubscriptionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function plan(string $code, int $price, int $tier, string $group = 'default', array $extra = [], bool $withPrice = true): Plan
    {
        $plan = Plan::create($extra + [
            'code' => $code, 'name' => ucfirst($code), 'interval' => 'monthly', 'price' => $price,
            'tier' => $tier, 'group' => $group, 'is_active' => true, 'version' => 1,
        ]);

        if ($withPrice) {
            PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);
        }

        return $plan;
    }

    private function sub(User $user, string $price, string $stripeId, string $group = 'default', string $status = 'active', $endsAt = null, $createdAt = null): CashierSubscription
    {
        $sub = CashierSubscription::create([
            'user_id' => $user->id, 'type' => $group, 'stripe_id' => $stripeId,
            'stripe_status' => $status, 'stripe_price' => $price, 'ends_at' => $endsAt,
        ]);

        if ($createdAt) {
            $sub->forceFill(['created_at' => $createdAt])->save();
        }

        return $sub;
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    public function test_a_real_subscription_wins_over_a_local_one_in_either_insertion_order(): void
    {
        foreach ([true, false] as $localFirst) {
            $user = User::factory()->create();
            $insert = [
                'local' => fn () => $this->sub($user, 'local:demo', 'local_'.uniqid()),
                'real' => fn () => $this->sub($user, 'price_starter', 'sub_'.uniqid()),
            ];
            $order = $localFirst ? ['local', 'real'] : ['real', 'local'];
            foreach ($order as $key) {
                $created[$key] = $insert[$key]();
            }

            $this->assertTrue($created['real']->is($this->service()->currentSubscription($user)));
        }
    }

    public function test_among_real_subscriptions_the_newest_wins(): void
    {
        $user = User::factory()->create();
        $this->sub($user, 'price_starter', 'sub_old', createdAt: now()->subDays(5));
        $new = $this->sub($user, 'price_pro', 'sub_new', createdAt: now()->subDay());

        $this->assertTrue($new->is($this->service()->currentSubscription($user)));
    }

    public function test_it_is_scoped_to_the_group(): void
    {
        $user = User::factory()->create();
        $this->sub($user, 'price_starter', 'sub_a');
        $addon = $this->sub($user, 'price_addon', 'sub_b', 'addons');

        $this->assertTrue($addon->is($this->service()->currentSubscription($user, 'addons')));
        $this->assertNull($this->service()->currentSubscription($user, 'unknown'));
    }

    public function test_ended_subscriptions_do_not_count_but_a_cancellation_at_period_end_does(): void
    {
        $user = User::factory()->create();
        $this->sub($user, 'price_starter', 'sub_canceled', status: 'canceled');
        $this->sub($user, 'price_starter', 'sub_expired', endsAt: now()->subDay());

        $this->assertNull($this->service()->currentSubscription($user));

        $grace = $this->sub($user, 'price_starter', 'sub_grace', endsAt: now()->addDays(3));

        $this->assertTrue($grace->is($this->service()->currentSubscription($user)));
    }

    public function test_current_plan_resolves_real_and_local_subscriptions(): void
    {
        $starter = $this->plan('starter', 1000, 1);
        $demo = $this->plan('demo', 0, 0, withPrice: false);
        $real = User::factory()->create();
        $local = User::factory()->create();
        $this->sub($real, 'price_starter', 'sub_r');
        $this->sub($local, 'local:demo', 'local_x');

        $this->assertTrue($starter->is($this->service()->currentPlan($real)));
        $this->assertTrue($demo->is($this->service()->currentPlan($local)));
        $this->assertNull($this->service()->currentPlan(User::factory()->create()));
    }

    public function test_available_changes_split_into_upgrades_and_downgrades_and_skip_unusable_plans(): void
    {
        $this->plan('basic', 500, 0);
        $current = $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $this->plan('business', 9000, 3);
        $this->plan('private-x', 2000, 2, extra: ['is_private' => true]);
        $this->plan('inactive-x', 2000, 2, extra: ['is_active' => false]);
        $this->plan('no-price', 2000, 2, withPrice: false);
        $this->plan('addon', 100, 2, 'addons');
        $sub = $this->sub(User::factory()->create(), 'price_starter', 'sub_s');

        $changes = $this->service()->availablePlanChanges($sub);

        $this->assertSame(['pro', 'business'], $changes['upgrades']->pluck('code')->all());
        $this->assertSame(['basic'], $changes['downgrades']->pluck('code')->all());
        $this->assertNotContains($current->code, $changes['upgrades']->pluck('code')->all());
    }

    // ── API ─────────────────────────────────────────────────────────────────

    public function test_api_current_returns_subscription_plan_pending_downgrade_and_options(): void
    {
        $starter = $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create();
        $sub = $this->sub($user, 'price_pro', 'sub_p');
        ScheduledPlanChange::create(['subscription_id' => $sub->id, 'plan_id' => $starter->id, 'effective_at' => now()->addDays(9)]);

        $json = $this->actingAs($user)->getJson('/api/subkit/subscriptions/current')
            ->assertOk()
            ->assertJsonPath('subscription.id', $sub->id)
            ->assertJsonPath('plan.code', 'pro')
            ->assertJsonPath('pending_plan.code', 'starter')
            ->assertJsonPath('requires_checkout', false)
            ->assertJsonPath('downgrades.0.code', 'starter')
            ->json();

        $this->assertNotNull($json['pending_plan']['effective_at']);
        $this->assertSame([], $json['upgrades']);
    }

    public function test_api_current_marks_a_local_subscription_as_requiring_checkout(): void
    {
        $this->plan('demo', 0, 0, withPrice: false);
        $this->plan('starter', 1000, 1);
        $user = User::factory()->create();
        $this->sub($user, 'local:demo', 'local_x');

        $this->actingAs($user)->getJson('/api/subkit/subscriptions/current')
            ->assertOk()
            ->assertJsonPath('plan.code', 'demo')
            ->assertJsonPath('requires_checkout', true)
            ->assertJsonPath('upgrades.0.code', 'starter');
    }

    public function test_api_current_without_a_subscription_is_empty_not_an_error(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/subkit/subscriptions/current')
            ->assertOk()
            ->assertJson(['subscription' => null, 'plan' => null, 'pending_plan' => null, 'upgrades' => [], 'downgrades' => []]);
    }

    public function test_api_current_for_another_billable_is_forbidden_without_a_rule(): void
    {
        $other = User::factory()->create();

        $this->actingAs(User::factory()->create())
            ->getJson('/api/subkit/subscriptions/current?company_id='.$other->id)
            ->assertForbidden();
    }

    public function test_api_current_requires_authentication(): void
    {
        $this->getJson('/api/subkit/subscriptions/current')->assertUnauthorized();
    }
}
