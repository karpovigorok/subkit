<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Laravel\Cashier\Subscription as CashierSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use SubKit\Models\Plan;
use SubKit\Models\PlanAssignment;
use SubKit\Models\PlanProviderPrice;
use SubKit\Models\ScheduledPlanChange;
use SubKit\Services\SubscriptionService;
use Tests\TestCase;

/**
 * Widgets show a billable that already pays for a plan "Current plan" / "Upgrade" / "Downgrade"
 * (a change-plan form) instead of a checkout form that would start a second subscription.
 */
class PlanStateWidgetsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        app(SubscriptionService::class)->authorizeBillableUsing(null);

        parent::tearDown();
    }

    private function plan(string $code, int $price, int $tier, array $extra = [], bool $withPrice = true): Plan
    {
        $plan = Plan::create($extra + [
            'code' => $code, 'name' => ucfirst($code), 'interval' => 'monthly', 'price' => $price,
            'tier' => $tier, 'is_active' => true, 'version' => 1,
        ]);

        if ($withPrice) {
            PlanProviderPrice::create(['plan_id' => $plan->id, 'provider' => 'stripe', 'provider_price_id' => 'price_'.$code]);
        }

        return $plan;
    }

    private function sub(User $user, string $price, string $id = 'sub_x', string $status = 'active', $endsAt = null): CashierSubscription
    {
        return CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => $id,
            'stripe_status' => $status, 'stripe_price' => $price, 'ends_at' => $endsAt,
        ]);
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user);
        request()->setUserResolver(fn () => $user);
    }

    private function table(string $theme = 'default', string $attrs = ''): string
    {
        return Blade::render("<x-subkit::pricing-table theme=\"{$theme}\" success-url=\"/ok\" cancel-url=\"/no\" {$attrs} />");
    }

    private function standardPlans(): void
    {
        $this->plan('basic', 500, 0);
        $this->plan('starter', 1000, 1);
        $this->plan('pro', 3000, 2);
    }

    /** @return array<string, array{string}> */
    public static function themes(): array
    {
        return ['default' => ['default'], 'light' => ['light'], 'dark' => ['dark']];
    }

    #[DataProvider('themes')]
    public function test_pricing_table_marks_current_upgrade_and_downgrade(string $theme): void
    {
        $this->standardPlans();
        $user = User::factory()->create();
        $sub = $this->sub($user, 'price_starter');
        $this->signIn($user);

        $html = $this->table($theme);

        $this->assertStringContainsString('Current plan', $html);
        $this->assertStringContainsString('Upgrade', $html);
        $this->assertStringContainsString('Downgrade', $html);
        $this->assertStringContainsString(route('subkit.manage.change-plan', ['id' => $sub->id]), $html);
        $this->assertSame(2, substr_count($html, 'name="plan_code"'), 'one change form per other plan');
        $this->assertStringNotContainsString(route('subkit.checkout.redirect'), $html);
    }

    public function test_a_billable_without_a_subscription_sees_the_usual_checkout_buttons(): void
    {
        $this->standardPlans();
        $this->signIn(User::factory()->create());

        $html = $this->table();

        $this->assertStringContainsString(route('subkit.checkout.redirect'), $html);
        $this->assertStringNotContainsString('Current plan', $html);
        $this->assertStringNotContainsString(route('subkit.manage.change-plan', ['id' => 1]), $html);
    }

    public function test_a_demo_subscription_keeps_checkout_for_paid_plans_and_marks_the_demo_current(): void
    {
        $this->plan('demo', 0, 0, withPrice: false);
        $this->plan('starter', 1000, 1);
        $user = User::factory()->create();
        $this->sub($user, 'local:demo', 'local_abc');
        $this->signIn($user);

        $html = $this->table();

        $this->assertStringContainsString('Current plan', $html);
        $this->assertStringContainsString(route('subkit.checkout.redirect'), $html);
        $this->assertStringNotContainsString('Upgrade', $html);
    }

    public function test_a_pending_downgrade_is_shown_on_both_cards(): void
    {
        $this->standardPlans();
        $user = User::factory()->create();
        $sub = $this->sub($user, 'price_pro');
        ScheduledPlanChange::create([
            'subscription_id' => $sub->id, 'plan_id' => Plan::where('code', 'starter')->value('id'),
            'effective_at' => now()->addDays(9),
        ]);
        $this->signIn($user);

        $html = $this->table();

        $this->assertStringContainsString('Changes to Starter on '.now()->addDays(9)->format('M j, Y'), $html);
        $this->assertStringContainsString('Starts '.now()->addDays(9)->format('M j, Y'), $html);
    }

    public function test_a_free_plan_cannot_be_switched_to_from_a_paid_subscription(): void
    {
        $this->plan('free', 0, 0, withPrice: false);
        $this->plan('starter', 1000, 1);
        $user = User::factory()->create();
        $this->sub($user, 'price_starter');
        $this->signIn($user);

        $html = $this->table();

        $this->assertStringNotContainsString('Get Started Free', $html);
        $this->assertSame(0, substr_count($html, 'name="plan_code"'));
    }

    public function test_company_id_compares_against_the_companys_subscription(): void
    {
        $this->standardPlans();
        $member = User::factory()->create();
        $team = User::factory()->create();
        $this->sub($team, 'price_pro');
        app(SubscriptionService::class)->authorizeBillableUsing(fn (Authenticatable $a, Model $b, string $ability) => $ability === 'view');
        $this->signIn($member);

        $this->assertStringNotContainsString('Current plan', $this->table(), 'without the prop the member has no subscription');

        $html = Blade::render('<x-subkit::pricing-table success-url="/ok" cancel-url="/no" :company-id="$id" />', ['id' => (string) $team->id]);
        $this->assertStringContainsString('Current plan', $html);
        $this->assertStringContainsString('Downgrade', $html);
    }

    public function test_the_flash_message_of_a_plan_change_is_shown(): void
    {
        $this->standardPlans();
        $this->signIn(User::factory()->create());
        session()->flash('success', 'Your plan is now Pro.');
        session()->flash('errors', new ViewErrorBag);

        $this->assertStringContainsString('Your plan is now Pro.', $this->table());
    }

    // ── manage-subscriptions ────────────────────────────────────────────────

    private function manage(string $attrs = ''): string
    {
        return Blade::render("<x-subkit::manage-subscriptions {$attrs} />");
    }

    public function test_manage_subscriptions_lists_only_the_current_subscription_of_a_group(): void
    {
        $this->standardPlans();
        $user = User::factory()->create();
        $this->sub($user, 'price_starter', 'sub_old', 'canceled');
        $this->sub($user, 'price_pro', 'sub_new');
        $this->sub($user, 'local:basic', 'local_demo');
        $this->signIn($user);

        $html = $this->manage();

        $this->assertStringContainsString('Pro', $html);
        $this->assertStringNotContainsString('Starter', $html);
        $this->assertStringNotContainsString('Basic', $html);
        $this->assertSame(1, substr_count($html, 'subkit/subscriptions/'.CashierSubscription::where('stripe_id', 'sub_new')->value('id').'/cancel'));
    }

    public function test_show_history_lists_every_subscription(): void
    {
        $this->standardPlans();
        $user = User::factory()->create();
        $this->sub($user, 'price_starter', 'sub_old', 'canceled');
        $this->sub($user, 'price_pro', 'sub_new');
        $this->signIn($user);

        $html = $this->manage(':show-history="true"');

        $this->assertStringContainsString('Starter', $html);
        $this->assertStringContainsString('Pro', $html);
    }

    public function test_manage_subscriptions_shows_the_pending_downgrade_and_a_way_to_keep_the_plan(): void
    {
        $this->standardPlans();
        $user = User::factory()->create();
        $sub = $this->sub($user, 'price_pro');
        ScheduledPlanChange::create([
            'subscription_id' => $sub->id, 'plan_id' => Plan::where('code', 'starter')->value('id'), 'effective_at' => now()->addDays(4),
        ]);
        $this->signIn($user);

        $html = $this->manage();

        $this->assertStringContainsString('Changes to Starter on '.now()->addDays(4)->format('M j, Y'), $html);
        $this->assertStringContainsString('Keep current plan', $html);
        $this->assertStringContainsString(route('subkit.manage.change-plan', $sub->id), $html);
        $this->assertStringContainsString('value="pro"', $html);
    }

    // ── personal-offers ─────────────────────────────────────────────────────

    public function test_a_personal_offer_in_a_group_with_a_paid_subscription_offers_a_switch_not_a_claim(): void
    {
        $this->plan('starter', 1000, 1);
        $offer = $this->plan('pro-deal', 2000, 2, ['is_private' => true, 'name' => 'Pro Deal']);
        $user = User::factory()->create();
        $sub = $this->sub($user, 'price_starter');
        PlanAssignment::create(['plan_id' => $offer->id, 'assignable_type' => User::class, 'assignable_id' => $user->id]);
        $this->signIn($user);

        $html = Blade::render('<x-subkit::personal-offers success-url="/ok" />');

        $this->assertStringContainsString('Pro Deal', $html);
        $this->assertStringContainsString('Upgrade', $html);
        $this->assertStringContainsString(route('subkit.manage.change-plan', ['id' => $sub->id]), $html);
        $this->assertStringNotContainsString('Claim Offer', $html);
    }

    public function test_a_personal_offer_without_a_subscription_is_still_claimed_through_checkout(): void
    {
        $offer = $this->plan('pro-deal', 2000, 2, ['is_private' => true]);
        $user = User::factory()->create();
        PlanAssignment::create(['plan_id' => $offer->id, 'assignable_type' => User::class, 'assignable_id' => $user->id]);
        $this->signIn($user);

        $html = Blade::render('<x-subkit::personal-offers success-url="/ok" />');

        $this->assertStringContainsString('Claim Offer', $html);
        $this->assertStringContainsString(route('subkit.checkout.redirect'), $html);
    }
}
