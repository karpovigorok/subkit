<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Events\SubscriptionCanceled;
use SubKit\Events\SubscriptionPlanChanged;
use SubKit\Models\Plan;
use SubKit\Models\PlanLimit;
use SubKit\Models\PlanProviderPrice;
use SubKit\Models\ScheduledPlanChange;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

class PlanChangedWebhookTest extends TestCase
{
    private const CUSTOMER = 'cus_plan';

    private const STRIPE_SUB = 'sub_plan';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    private function plan(string $code, int $price, int $tier, ?int $maxLocations = null): Plan
    {
        $plan = Plan::create([
            'code' => $code, 'name' => ucfirst($code), 'interval' => 'monthly', 'price' => $price,
            'tier' => $tier, 'is_active' => true, 'version' => 1,
        ]);
        PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);

        if ($maxLocations !== null) {
            PlanLimit::create(['plan_id' => $plan->id, 'key' => 'max_locations', 'value' => (string) $maxLocations, 'type' => 'int']);
        }

        return $plan;
    }

    private function subscription(User $user, string $price): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => self::STRIPE_SUB,
            'stripe_status' => 'active', 'stripe_price' => $price,
        ]);
    }

    private function updated(string $currentPrice, ?string $previousPrice, array $extraCurrent = []): WebhookHandled
    {
        $items = fn (string $price) => ['data' => [['id' => 'si_1', 'price' => ['id' => $price]]]];

        return new WebhookHandled(['type' => 'customer.subscription.updated', 'data' => [
            'object' => array_merge(['id' => self::STRIPE_SUB, 'customer' => self::CUSTOMER, 'status' => 'active', 'items' => $items($currentPrice)], $extraCurrent),
            'previous_attributes' => $previousPrice === null ? ['quantity' => 1] : ['items' => $items($previousPrice)],
        ]]);
    }

    public function test_a_price_change_dispatches_plan_changed_with_both_plans_and_the_direction(): void
    {
        Event::fake([SubscriptionPlanChanged::class]);
        $starter = $this->plan('starter', 1000, 1);
        $pro = $this->plan('pro', 3000, 2);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $this->subscription($user, 'price_pro');

        Event::dispatch($this->updated('price_pro', 'price_starter'));

        Event::assertDispatched(SubscriptionPlanChanged::class, fn ($e) => $e->from->is($starter) && $e->to->is($pro) && $e->direction === 'upgrade' && $e->user->is($user));
    }

    public function test_a_downgrade_is_reported_as_one(): void
    {
        Event::fake([SubscriptionPlanChanged::class]);
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $this->subscription($user, 'price_starter');

        Event::dispatch($this->updated('price_starter', 'price_pro'));

        Event::assertDispatched(SubscriptionPlanChanged::class, fn ($e) => $e->direction === 'downgrade');
    }

    public function test_prices_that_match_no_plan_still_report_the_change_without_a_direction(): void
    {
        Event::fake([SubscriptionPlanChanged::class]);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $this->subscription($user, 'price_b');

        Event::dispatch($this->updated('price_b', 'price_a'));

        Event::assertDispatched(SubscriptionPlanChanged::class, fn ($e) => $e->from === null && $e->to === null && $e->direction === null);
    }

    public function test_no_event_without_a_price_change(): void
    {
        Event::fake([SubscriptionPlanChanged::class]);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $this->subscription($user, 'price_pro');

        Event::dispatch($this->updated('price_pro', null));       // only the quantity changed
        Event::dispatch($this->updated('price_pro', 'price_pro')); // same price

        Event::assertNotDispatched(SubscriptionPlanChanged::class);
    }

    public function test_capabilities_follow_the_new_plan_after_the_price_changes(): void
    {
        $this->plan('starter', 1000, 1, 3);
        $this->plan('pro', 3000, 2, 50);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_starter');

        $this->assertSame(3, $user->getCapabilities()['limits']['max_locations']);

        // Cashier updates the row, then dispatches WebhookHandled.
        $sub->forceFill(['stripe_price' => 'price_pro'])->save();
        Event::dispatch($this->updated('price_pro', 'price_starter'));

        $this->assertSame(50, $user->fresh()->getCapabilities()['limits']['max_locations']);
    }

    // ── the downgrade waiting for the end of the period ────────────────────

    private function fakeStripeAdapter(): FakeProvider
    {
        $provider = new class extends FakeProvider
        {
            public function name(): string
            {
                return 'stripe';
            }
        };
        app(ProviderRegistry::class)->register($provider);

        return $provider;
    }

    public function test_a_scheduled_downgrade_is_remembered_and_cleared_by_choosing_the_current_plan(): void
    {
        $this->fakeStripeAdapter();
        $starter = $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_pro');
        $service = app(SubscriptionService::class);

        $service->changePlan($sub, 'starter');

        $pending = $service->scheduledPlanChange($sub);
        $this->assertTrue($pending->plan->is($starter));
        $this->assertNotNull($pending->effective_at);

        $service->changePlan($sub, 'pro');

        $this->assertNull($service->scheduledPlanChange($sub));
    }

    public function test_an_immediate_upgrade_drops_a_pending_downgrade(): void
    {
        $this->fakeStripeAdapter();
        $this->plan('basic', 500, 0);
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_starter');
        $service = app(SubscriptionService::class);

        $service->changePlan($sub, 'basic');
        $this->assertNotNull($service->scheduledPlanChange($sub));

        $service->changePlan($sub, 'pro');
        $this->assertNull($service->scheduledPlanChange($sub));
    }

    public function test_the_pending_downgrade_is_cleared_when_the_price_changes_or_the_subscription_ends(): void
    {
        $starter = $this->plan('starter', 1000, 1);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_pro');

        foreach ([
            fn () => SubscriptionPlanChanged::dispatch($user, $sub, null, $starter, 'downgrade', []),
            fn () => SubscriptionCanceled::dispatch($user, $sub, []),
        ] as $event) {
            ScheduledPlanChange::create(['subscription_id' => $sub->id, 'plan_id' => $starter->id]);

            $event();

            $this->assertSame(0, ScheduledPlanChange::count());
        }
    }

    public function test_the_release_of_a_replaced_schedule_does_not_clear_the_new_downgrade(): void
    {
        $starter = $this->plan('starter', 1000, 1);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_pro');
        $pending = ScheduledPlanChange::create(['subscription_id' => $sub->id, 'plan_id' => $starter->id]);
        $savedAt = $pending->updated_at->getTimestamp();

        // Released while the new downgrade was being saved: the same second, or just before
        foreach ([$savedAt, $savedAt - 3] as $created) {
            Event::dispatch(new WebhookReceived([
                'type' => 'subscription_schedule.released', 'created' => $created,
                'data' => ['object' => ['released_subscription' => self::STRIPE_SUB, 'customer' => self::CUSTOMER]],
            ]));

            $this->assertSame(1, ScheduledPlanChange::count(), 'created='.$created);
        }

        // Released later (for example in the dashboard): the downgrade is gone
        Event::dispatch(new WebhookReceived([
            'type' => 'subscription_schedule.released', 'created' => $savedAt + 5,
            'data' => ['object' => ['released_subscription' => self::STRIPE_SUB, 'customer' => self::CUSTOMER]],
        ]));

        $this->assertSame(0, ScheduledPlanChange::count());
    }

    public function test_an_ended_schedule_clears_the_pending_downgrade(): void
    {
        $starter = $this->plan('starter', 1000, 1);
        $user = User::factory()->create(['stripe_id' => self::CUSTOMER]);
        $sub = $this->subscription($user, 'price_pro');

        foreach ([['subscription' => self::STRIPE_SUB], ['released_subscription' => self::STRIPE_SUB]] as $object) {
            ScheduledPlanChange::create(['subscription_id' => $sub->id, 'plan_id' => $starter->id]);

            Event::dispatch(new WebhookReceived(['type' => 'subscription_schedule.released', 'data' => ['object' => $object + ['customer' => self::CUSTOMER]]]));

            $this->assertSame(0, ScheduledPlanChange::count());
        }
    }
}
