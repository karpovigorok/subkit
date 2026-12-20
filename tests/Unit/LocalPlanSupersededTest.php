<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Events\SubscriptionCreated;
use SubKit\Models\Plan;
use SubKit\Models\PlanLimit;
use Tests\TestCase;

class LocalPlanSupersededTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    private function plan(string $code, int $maxLocations, ?string $stripePrice = null): void
    {
        $plan = Plan::firstOrCreate(['code' => $code], [
            'name' => $code, 'interval' => 'monthly',
            'price' => $stripePrice ? 1900 : null, 'is_active' => true, 'version' => 1,
        ]);
        PlanLimit::firstOrCreate(['plan_id' => $plan->id, 'key' => 'max_locations'], ['value' => (string) $maxLocations, 'type' => 'int']);

        if ($stripePrice) {
            $plan->providerPrices()->firstOrCreate(['provider' => 'stripe', 'provider_price_id' => $stripePrice]);
        }
    }

    private function subscribe(User $user, string $stripeId, string $price, string $status = 'active'): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default',
            'stripe_id' => $stripeId.'_'.$user->id, 'stripe_status' => $status, 'stripe_price' => $price,
        ]);
    }

    private function userWithLocalAndPaid(bool $localFirst): User
    {
        $this->plan('demo', 10);
        $this->plan('starter', 100, 'price_starter');
        $user = User::factory()->create();

        $create = [
            fn () => $this->subscribe($user, 'local_demo', 'local:demo'),
            fn () => $this->subscribe($user, 'sub_starter', 'price_starter'),
        ];

        foreach ($localFirst ? $create : array_reverse($create) as $fn) {
            $fn();
        }

        return $user;
    }

    private function statusOf(User $user, string $stripeIdPrefix): string
    {
        return $user->subscriptions()->where('stripe_id', 'like', $stripeIdPrefix.'%')->first()->stripe_status;
    }

    public function test_paid_subscription_wins_over_local_whatever_the_row_order(): void
    {
        foreach ([true, false] as $localFirst) {
            $user = $this->userWithLocalAndPaid($localFirst);

            $this->assertSame(100, $user->getCapabilities()['limits']['max_locations'], 'localFirst='.var_export($localFirst, true));
        }
    }

    public function test_local_subscription_alone_keeps_its_limits(): void
    {
        $this->plan('demo', 10);
        $user = User::factory()->create();
        $this->subscribe($user, 'local_demo', 'local:demo');

        $this->assertSame(10, $user->getCapabilities()['limits']['max_locations']);
    }

    public function test_paid_subscription_created_ends_the_local_one(): void
    {
        $this->plan('demo', 10);
        $this->plan('starter', 100, 'price_starter');
        $user = User::factory()->create();
        $this->subscribe($user, 'local_demo', 'local:demo');
        $this->assertSame(10, $user->getCapabilities()['limits']['max_locations']);

        $paid = $this->subscribe($user, 'sub_starter', 'price_starter');
        SubscriptionCreated::dispatch($user, $paid, []);

        $local = $user->subscriptions()->where('stripe_id', 'like', 'local_%')->first();
        $this->assertSame('canceled', $local->stripe_status);
        $this->assertNotNull($local->ends_at);
        $this->assertSame('active', $this->statusOf($user, 'sub_starter'));
        $this->assertSame(100, $user->getCapabilities()['limits']['max_locations']);
    }

    public function test_local_subscription_created_does_not_end_anything(): void
    {
        $this->plan('demo', 10);
        $user = User::factory()->create();
        $local = $this->subscribe($user, 'local_demo', 'local:demo');

        SubscriptionCreated::dispatch($user, $local, []);

        $this->assertSame('active', $this->statusOf($user, 'local_demo'));
    }

    public function test_flag_off_keeps_the_local_subscription_but_capabilities_still_prefer_paid(): void
    {
        config(['subkit.end_local_plans_on_paid' => false]);
        $user = $this->userWithLocalAndPaid(localFirst: true);
        $paid = $user->subscriptions()->where('stripe_id', 'like', 'sub_starter%')->first();

        SubscriptionCreated::dispatch($user, $paid, []);

        $this->assertSame('active', $this->statusOf($user, 'local_demo'));
        $this->assertSame(100, $user->getCapabilities()['limits']['max_locations']);
    }

    public function test_command_dry_run_changes_nothing(): void
    {
        $user = $this->userWithLocalAndPaid(localFirst: true);

        $this->artisan('subkit:end-superseded-local-plans', ['--dry-run' => true])
            ->expectsOutputToContain('Would end')
            ->assertSuccessful();

        $this->assertSame('active', $this->statusOf($user, 'local_demo'));
    }

    public function test_command_ends_only_the_superseded_local_plan(): void
    {
        $superseded = $this->userWithLocalAndPaid(localFirst: true);
        $localOnly = User::factory()->create();
        $this->subscribe($localOnly, 'local_demo', 'local:demo');

        $this->artisan('subkit:end-superseded-local-plans')->assertSuccessful();

        $this->assertSame('canceled', $this->statusOf($superseded, 'local_demo'));
        $this->assertSame('active', $this->statusOf($superseded, 'sub_starter'));
        $this->assertSame('active', $this->statusOf($localOnly, 'local_demo'));
    }
}
