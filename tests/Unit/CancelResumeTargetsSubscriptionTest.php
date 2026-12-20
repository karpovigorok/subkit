<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

/**
 * A billable can hold several subscriptions; cancel / resume must act on the one whose id was given,
 * not on whatever Cashier returns for `subscription('default')`.
 */
class CancelResumeTargetsSubscriptionTest extends TestCase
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
    }

    private function subscription(User $user, string $stripeId): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => $stripeId,
            'stripe_status' => 'active', 'stripe_price' => 'price_'.$stripeId,
        ]);
    }

    public function test_cancel_acts_on_the_requested_subscription_not_the_latest(): void
    {
        $user = User::factory()->create();
        $starter = $this->subscription($user, 'sub_starter');
        $this->subscription($user, 'sub_pro');

        app(SubscriptionService::class)->cancel($starter->id);

        $this->assertCount(1, $this->provider->cancelCalls);
        $this->assertTrue($starter->is($this->provider->cancelCalls[0]['subscription']));
        $this->assertFalse($this->provider->cancelCalls[0]['immediately']);
    }

    public function test_cancel_now_is_passed_through(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscription($user, 'sub_a');

        app(SubscriptionService::class)->cancel($sub->id, immediately: true);

        $this->assertTrue($this->provider->cancelCalls[0]['immediately']);
    }

    public function test_resume_acts_on_the_requested_subscription_not_the_latest(): void
    {
        $user = User::factory()->create();
        $starter = $this->subscription($user, 'sub_starter');
        $this->subscription($user, 'sub_pro');

        app(SubscriptionService::class)->resume($starter->id);

        $this->assertCount(1, $this->provider->resumeCalls);
        $this->assertTrue($starter->is($this->provider->resumeCalls[0]));
    }
}
