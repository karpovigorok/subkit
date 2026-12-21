<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Events\SubscriptionCreated;
use SubKit\Events\SubscriptionPlanChanged;
use SubKit\Models\Plan;
use SubKit\Services\ProviderRegistry;
use Tests\Support\FakeProvider;
use Tests\TestCase;

class SupersededSubscriptionsTest extends TestCase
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

        $this->provider = new class extends FakeProvider
        {
            public function name(): string
            {
                return 'stripe';
            }
        };
        app(ProviderRegistry::class)->register($this->provider);

        foreach (['starter' => [1, 'price_starter'], 'pro' => [2, 'price_pro']] as $code => [$tier, $price]) {
            Plan::create(['code' => $code, 'name' => $code, 'interval' => 'monthly', 'price' => 1000 * $tier, 'tier' => $tier, 'is_active' => true, 'version' => 1])
                ->providerPrices()->create(['provider' => 'stripe', 'provider_price_id' => $price]);
        }
    }

    private function subscribe(User $user, string $stripeId, string $price, string $type = 'default', array $extra = []): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => $type, 'stripe_id' => $stripeId,
            'stripe_status' => 'active', 'stripe_price' => $price,
        ] + $extra);
    }

    private function created(User $user, CashierSubscription $subscription): void
    {
        SubscriptionCreated::dispatch($user, $subscription, []);
    }

    public function test_a_new_paid_subscription_cancels_the_older_one_without_a_refund(): void
    {
        Event::fake([SubscriptionPlanChanged::class]);
        $user = User::factory()->create();
        $old = $this->subscribe($user, 'sub_old', 'price_starter');
        $new = $this->subscribe($user, 'sub_new', 'price_pro');

        $this->created($user, $new);

        $this->assertCount(1, $this->provider->cancelCalls);
        $this->assertSame($old->id, $this->provider->cancelCalls[0]['subscription']->id);
        $this->assertTrue($this->provider->cancelCalls[0]['immediately']);

        Event::assertDispatched(SubscriptionPlanChanged::class, fn ($e) => $e->subscription->id === $old->id
            && $e->from->code === 'starter' && $e->to->code === 'pro' && $e->direction === 'upgrade'
            && $e->payload['subkit_replaced_by'] === 'sub_new');
    }

    public function test_another_group_is_left_alone(): void
    {
        $user = User::factory()->create();
        $this->subscribe($user, 'sub_other', 'price_starter', 'addons');
        $new = $this->subscribe($user, 'sub_new', 'price_pro');

        $this->created($user, $new);

        $this->assertSame([], $this->provider->cancelCalls);
    }

    public function test_a_subscription_already_ending_at_period_end_is_left_alone(): void
    {
        $user = User::factory()->create();
        $this->subscribe($user, 'sub_old', 'price_starter', 'default', ['ends_at' => now()->addDays(5)]);

        $this->created($user, $this->subscribe($user, 'sub_new', 'price_pro'));

        $this->assertSame([], $this->provider->cancelCalls);
    }

    public function test_flag_off_cancels_nothing(): void
    {
        config(['subkit.end_superseded_paid_subscriptions' => false]);
        $user = User::factory()->create();
        $this->subscribe($user, 'sub_old', 'price_starter');

        $this->created($user, $this->subscribe($user, 'sub_new', 'price_pro'));

        $this->assertSame([], $this->provider->cancelCalls);
    }

    public function test_a_provider_failure_does_not_break_the_webhook(): void
    {
        $user = User::factory()->create();
        $old = $this->subscribe($user, 'sub_old', 'price_starter');
        $this->provider = new class extends FakeProvider
        {
            public function name(): string
            {
                return 'stripe';
            }

            public function cancelSubscription(CashierSubscription $subscription, bool $immediately = false): void
            {
                throw new \RuntimeException('Stripe is down');
            }
        };
        app(ProviderRegistry::class)->register($this->provider);

        $this->created($user, $this->subscribe($user, 'sub_new', 'price_pro'));

        $this->assertSame('active', $old->fresh()->stripe_status);
    }

    public function test_a_local_subscription_of_another_group_is_not_ended(): void
    {
        $user = User::factory()->create();
        $local = $this->subscribe($user, 'local_demo', 'local:starter', 'addons');

        $this->created($user, $this->subscribe($user, 'sub_new', 'price_pro'));

        $this->assertSame('active', $local->fresh()->stripe_status);
    }

    public function test_command_keeps_the_newest_and_the_dry_run_changes_nothing(): void
    {
        $user = User::factory()->create();
        $old = $this->subscribe($user, 'sub_old', 'price_starter', 'default', ['created_at' => now()->subDay()]);
        $new = $this->subscribe($user, 'sub_new', 'price_pro');
        $local = $this->subscribe($user, 'local_demo', 'local:starter');
        $single = User::factory()->create();
        $this->subscribe($single, 'sub_single', 'price_starter');

        $this->artisan('subkit:end-superseded-subscriptions', ['--dry-run' => true])
            ->expectsOutputToContain('Would end')->assertSuccessful();
        $this->assertSame([], $this->provider->cancelCalls);
        $this->assertSame('active', $local->fresh()->stripe_status);

        $this->artisan('subkit:end-superseded-subscriptions')->expectsOutputToContain('Fixed: 2')->assertSuccessful();

        $this->assertSame(['sub_old'], array_map(fn ($c) => $c['subscription']->stripe_id, $this->provider->cancelCalls));
        $this->assertSame('canceled', $local->fresh()->stripe_status);
        $this->assertSame('active', $new->fresh()->stripe_status);
    }

    public function test_command_on_a_tie_keeps_the_higher_tier(): void
    {
        $user = User::factory()->create();
        $at = now()->subHour();
        $this->subscribe($user, 'sub_a', 'price_pro', 'default', ['created_at' => $at]);
        $this->subscribe($user, 'sub_b', 'price_starter', 'default', ['created_at' => $at]);

        $this->artisan('subkit:end-superseded-subscriptions')->assertSuccessful();

        $this->assertSame(['sub_b'], array_map(fn ($c) => $c['subscription']->stripe_id, $this->provider->cancelCalls));
    }
}
