<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Laravel\Cashier\Subscription as CashierSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManageSubscriptionsPaymentMethodTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('subkit.billable_model', User::class);
    }

    /**
     * These tests render the component without an HTTP round trip, so the request has no user resolver.
     */
    private function signIn(User $user): void
    {
        $this->actingAs($user);
        request()->setUserResolver(fn () => $user);
    }

    private function render(?string $pmType, ?string $lastFour, string $theme): string
    {
        $user = User::factory()->create(['pm_type' => $pmType, 'pm_last_four' => $lastFour]);
        CashierSubscription::create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_x',
            'stripe_status' => 'active', 'stripe_price' => 'price_unknown',
        ]);

        $this->signIn($user);

        return Blade::render('<x-subkit::manage-subscriptions theme="'.$theme.'" />');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function themes(): array
    {
        return ['default' => ['default'], 'dark' => ['dark'], 'light' => ['light']];
    }

    #[DataProvider('themes')]
    public function test_widget_shows_the_stored_card(string $theme): void
    {
        $html = $this->render('visa', '4242', $theme);

        $this->assertStringContainsString('Payment', $html);
        $this->assertStringContainsString('Visa', $html);
        $this->assertStringContainsString('4242', $html);
    }

    public function test_widget_has_no_payment_line_without_a_stored_card(): void
    {
        $this->assertStringNotContainsString('Payment', $this->render(null, null, 'default'));
    }
}
