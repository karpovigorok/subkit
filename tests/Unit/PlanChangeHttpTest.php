<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Models\Plan;
use SubKit\Models\PlanProviderPrice;
use SubKit\Services\ProviderRegistry;
use SubKit\Services\SubscriptionService;
use Tests\Support\FakeProvider;
use Tests\TestCase;

class PlanChangeHttpTest extends TestCase
{
    private FakeProvider $provider;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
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

        foreach ([['starter', 1000, 1], ['pro', 3000, 2]] as [$code, $price, $tier]) {
            $plan = Plan::create([
                'code' => $code, 'name' => ucfirst($code), 'interval' => 'monthly', 'price' => $price,
                'tier' => $tier, 'is_active' => true, 'version' => 1,
            ]);
            PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);
        }
    }

    protected function tearDown(): void
    {
        app(SubscriptionService::class)->authorizeBillableUsing(null);

        parent::tearDown();
    }

    private function subscribed(User $user, string $planCode): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_'.uniqid(),
            'stripe_status' => 'active', 'stripe_price' => 'price_'.$planCode,
        ]);
    }

    // ── web ─────────────────────────────────────────────────────────────────

    public function test_web_upgrade_changes_the_plan_and_flashes_a_message(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->from('/billing')
            ->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])
            ->assertRedirect('/billing')
            ->assertSessionHas('success', 'Your plan is now Pro.');

        $this->assertSame('price_pro', $this->provider->changeCalls[0]['priceId']);
    }

    public function test_web_downgrade_is_scheduled_and_says_when(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'pro');

        $this->actingAs($user)->from('/billing')
            ->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'starter'])
            ->assertSessionHas('success');

        $this->assertStringContainsString('Starter', session('success'));
        $this->assertCount(1, $this->provider->scheduleCalls);
    }

    public function test_web_refused_change_returns_back_with_the_reason(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->from('/billing')
            ->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'nope'])
            ->assertRedirect('/billing')
            ->assertSessionHasErrors('plan');

        $this->assertSame([], $this->provider->changeCalls);
    }

    public function test_web_cannot_change_another_users_subscription(): void
    {
        $owner = User::factory()->create();
        $sub = $this->subscribed($owner, 'starter');

        $this->actingAs(User::factory()->create())
            ->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])
            ->assertForbidden();

        $this->assertSame([], $this->provider->changeCalls);
    }

    public function test_web_change_requires_authentication(): void
    {
        $sub = $this->subscribed(User::factory()->create(), 'starter');

        $this->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])->assertUnauthorized();
    }

    public function test_the_host_rule_is_asked_for_the_change_plan_ability(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $sub = $this->subscribed($owner, 'starter');
        $asked = [];
        app(SubscriptionService::class)->authorizeBillableUsing(function (Authenticatable $actor, Model $billable, string $ability) use (&$asked, $member) {
            $asked[] = $ability;

            return $actor->is($member) && $ability === 'change_plan';
        });

        $this->actingAs($member)->from('/billing')
            ->post("/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])
            ->assertSessionHas('success');

        $this->assertSame(['change_plan'], $asked);
    }

    // ── web checkout with a live paid subscription ─────────────────────────

    private function checkoutPayload(array $extra = []): array
    {
        return $extra + [
            'plan_code' => 'pro', 'success_url' => 'https://x.test/ok', 'cancel_url' => 'https://x.test/no',
        ];
    }

    public function test_web_checkout_does_not_open_a_second_subscription(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->from('/pricing')
            ->post('/subkit/checkout', $this->checkoutPayload())
            ->assertRedirect('/pricing')
            ->assertSessionHasErrors('plan')
            ->assertSessionHas('subkit_plan_change', ['subscription_id' => $sub->id, 'plan_code' => 'pro']);

        $this->assertNull($this->provider->subscriptionCall);
        $this->assertSame([], $this->provider->changeCalls);
    }

    public function test_web_checkout_with_confirm_change_changes_the_plan(): void
    {
        $user = User::factory()->create();
        $this->subscribed($user, 'starter');

        $this->actingAs($user)->from('/pricing')
            ->post('/subkit/checkout', $this->checkoutPayload(['confirm_change' => '1']))
            ->assertRedirect('https://x.test/ok')
            ->assertSessionHas('success', 'Your plan is now Pro.');

        $this->assertSame('price_pro', $this->provider->changeCalls[0]['priceId']);
        $this->assertNull($this->provider->subscriptionCall);
    }

    public function test_confirm_change_still_requires_the_change_plan_ability(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $this->subscribed($owner, 'starter');
        // The member may check out for the owner's billable, but not change its plan.
        app(SubscriptionService::class)->authorizeBillableUsing(
            fn (Authenticatable $actor, Model $billable, string $ability) => $ability === 'checkout'
        );

        $this->actingAs($member)->post('/subkit/checkout', $this->checkoutPayload(['company_id' => (string) $owner->id, 'confirm_change' => '1']))
            ->assertForbidden();

        $this->assertSame([], $this->provider->changeCalls);
    }

    // ── API ─────────────────────────────────────────────────────────────────

    public function test_api_change_plan_returns_the_outcome(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->postJson("/api/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])
            ->assertOk()
            ->assertJson(['status' => 'changed', 'direction' => 'upgrade', 'plan_code' => 'pro']);
    }

    public function test_api_downgrade_reports_when_it_takes_effect(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'pro');

        $response = $this->actingAs($user)->postJson("/api/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'starter'])
            ->assertOk()
            ->assertJson(['status' => 'scheduled', 'direction' => 'downgrade']);

        $this->assertNotNull($response->json('effective_at'));
    }

    public function test_api_refused_change_is_422_with_a_message(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->postJson("/api/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'nope'])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);
    }

    public function test_api_preview_returns_the_amount_and_changes_nothing(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->getJson("/api/subkit/subscriptions/{$sub->id}/change-plan/preview?plan_code=pro")
            ->assertOk()
            ->assertJson(['amount_due' => 1500, 'currency' => 'usd', 'immediate' => true]);

        $this->assertSame([], $this->provider->changeCalls);
    }

    public function test_api_cannot_touch_another_users_subscription(): void
    {
        $sub = $this->subscribed(User::factory()->create(), 'starter');
        $other = User::factory()->create();

        $this->actingAs($other)->postJson("/api/subkit/subscriptions/{$sub->id}/change-plan", ['plan_code' => 'pro'])->assertForbidden();
        $this->actingAs($other)->getJson("/api/subkit/subscriptions/{$sub->id}/change-plan/preview?plan_code=pro")->assertForbidden();
    }

    public function test_api_checkout_answers_409_pointing_to_change_plan(): void
    {
        $user = User::factory()->create();
        $sub = $this->subscribed($user, 'starter');

        $this->actingAs($user)->postJson('/api/subkit/checkout', $this->checkoutPayload())
            ->assertStatus(409)
            ->assertJson([
                'subscription_id' => $sub->id,
                'plan_code' => 'pro',
                'change_plan_url' => route('subkit.subscriptions.change-plan', ['id' => $sub->id]),
            ]);

        $this->assertNull($this->provider->subscriptionCall);
    }
}
