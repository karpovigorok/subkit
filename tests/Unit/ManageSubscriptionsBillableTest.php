<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Facades\SubKit;
use SubKit\Models\Plan;
use Tests\TestCase;

/**
 * The manage-subscriptions widget lists the subscriptions of the billable the host resolves
 * (e.g. the current team), under the host's per-ability rule, like cancel / resume / portal do.
 */
class ManageSubscriptionsBillableTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    private function billableWithSubscription(string $lastFour): User
    {
        $billable = User::factory()->create(['pm_type' => 'visa', 'pm_last_four' => $lastFour]);
        CashierSubscription::create([
            'user_id' => $billable->id, 'type' => 'default', 'stripe_id' => 'sub_'.$lastFour,
            'stripe_status' => 'active', 'stripe_price' => 'price_unknown',
        ]);

        return $billable;
    }

    /**
     * These tests render the component without an HTTP round trip, so the request has no user resolver.
     */
    private function signIn(User $user): void
    {
        $this->actingAs($user);
        request()->setUserResolver(fn () => $user);
    }

    private function widget(?string $companyId = null): string
    {
        return Blade::render(
            '<x-subkit::manage-subscriptions :company-id="$companyId" />',
            ['companyId' => $companyId],
        );
    }

    public function test_without_a_resolver_it_lists_the_authenticated_users_own_subscriptions(): void
    {
        $user = $this->billableWithSubscription('1111');
        $this->signIn($user);

        $this->assertStringContainsString('1111', $this->widget());
    }

    public function test_with_a_resolver_it_lists_the_resolved_billables_subscriptions(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('2222');
        SubKit::resolveBillableUsing(fn (Request $request) => $team);
        SubKit::authorizeBillableUsing(fn () => true);
        $this->signIn($actor);

        $html = $this->widget();

        $this->assertStringContainsString('2222', $html);
    }

    public function test_the_rule_is_asked_for_the_view_ability(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('3333');
        $asked = [];
        SubKit::resolveBillableUsing(fn () => $team);
        SubKit::authorizeBillableUsing(function (Authenticatable $user, Model $billable, string $ability) use (&$asked) {
            $asked[] = $ability;

            return true;
        });
        $this->signIn($actor);

        $this->widget();

        $this->assertSame(['view'], $asked);
    }

    public function test_a_user_the_rule_does_not_allow_sees_nothing(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('4444');
        SubKit::resolveBillableUsing(fn () => $team);
        SubKit::authorizeBillableUsing(fn () => false);
        $this->signIn($actor);

        $this->assertStringNotContainsString('4444', $this->widget());
    }

    public function test_a_resolver_returning_null_shows_nothing_instead_of_failing(): void
    {
        $this->billableWithSubscription('5555');
        SubKit::resolveBillableUsing(fn () => null);
        $this->signIn(User::factory()->create());

        $this->assertStringNotContainsString('5555', $this->widget());
    }

    public function test_company_id_lists_that_companys_subscriptions_without_a_resolver(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('7777');
        SubKit::authorizeBillableUsing(fn () => true);
        $this->signIn($actor);

        $this->assertStringContainsString('7777', $this->widget((string) $team->id));
    }

    public function test_company_id_asks_the_rule_for_the_view_ability(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('7778');
        $asked = [];
        SubKit::authorizeBillableUsing(function (Authenticatable $user, Model $billable, string $ability) use (&$asked) {
            $asked[] = $ability;

            return true;
        });
        $this->signIn($actor);

        $this->widget((string) $team->id);

        $this->assertSame(['view'], $asked);
    }

    public function test_company_id_shows_nothing_when_the_rule_denies_or_there_is_no_rule(): void
    {
        $actor = User::factory()->create();
        $team = $this->billableWithSubscription('8888');
        $this->signIn($actor);

        $this->assertStringNotContainsString('8888', $this->widget((string) $team->id));

        SubKit::authorizeBillableUsing(fn () => false);
        $this->assertStringNotContainsString('8888', $this->widget((string) $team->id));
    }

    public function test_company_id_naming_a_missing_billable_shows_nothing(): void
    {
        $this->signIn($this->billableWithSubscription('9999'));

        $this->assertStringNotContainsString('9999', $this->widget('999999'));
    }

    public function test_company_id_takes_precedence_over_the_resolver(): void
    {
        $actor = User::factory()->create();
        $resolved = $this->billableWithSubscription('1212');
        $named = $this->billableWithSubscription('3434');
        SubKit::resolveBillableUsing(fn () => $resolved);
        SubKit::authorizeBillableUsing(fn () => true);
        $this->signIn($actor);

        $html = $this->widget((string) $named->id);

        $this->assertStringContainsString('3434', $html);
        $this->assertStringNotContainsString('1212', $html);
    }

    public function test_a_guest_sees_no_subscriptions(): void
    {
        $this->billableWithSubscription('6666');

        $this->assertStringNotContainsString('6666', $this->widget());
    }

    public function test_local_subscription_shows_its_plan_name(): void
    {
        Plan::create(['code' => 'demo', 'name' => 'Demo Plan', 'interval' => 'monthly', 'price' => 0, 'is_active' => true, 'version' => 1]);
        $user = User::factory()->create();
        CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'local_abc',
            'stripe_status' => 'active', 'stripe_price' => 'local:demo',
        ]);
        $this->signIn($user);

        $this->assertStringContainsString('Demo Plan', $this->widget());
    }
}
