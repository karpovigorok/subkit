<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Cashier\Subscription;
use Mockery\MockInterface;
use Stripe\PaymentMethod;
use SubKit\Events\SubscriptionActivated;
use SubKit\Events\SubscriptionCreated;
use SubKit\Events\SubscriptionPaymentMethodChanged;
use SubKit\Services\StripePaymentMethods;
use Tests\TestCase;

class SyncPaymentMethodFromSubscriptionTest extends TestCase
{
    private function billable(): User
    {
        return User::factory()->create();
    }

    private function subscription(User $billable, string $stripeId = 'sub_paid'): Subscription
    {
        return $billable->subscriptions()->create([
            'type' => 'default',
            'stripe_id' => $stripeId,
            'stripe_status' => 'active',
            'stripe_price' => 'price_x',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?string $paymentMethodId = 'pm_1'): array
    {
        return ['data' => ['object' => ['default_payment_method' => $paymentMethodId]]];
    }

    private function stripeReturns(?PaymentMethod $paymentMethod): void
    {
        $this->mock(StripePaymentMethods::class, fn (MockInterface $mock) => $mock->shouldReceive('find')->andReturn($paymentMethod));
    }

    private function card(string $brand = 'visa', string $last4 = '4242'): PaymentMethod
    {
        return PaymentMethod::constructFrom(['id' => 'pm_1', 'type' => 'card', 'card' => ['brand' => $brand, 'last4' => $last4]]);
    }

    public function test_card_from_the_subscription_fills_the_team_payment_method(): void
    {
        $billable = $this->billable();
        $this->stripeReturns($this->card());

        SubscriptionCreated::dispatch($billable, $this->subscription($billable), $this->payload());

        $this->assertSame('visa', $billable->fresh()->pm_type);
        $this->assertSame('4242', $billable->fresh()->pm_last_four);
    }

    public function test_activation_event_syncs_too_for_subscriptions_created_incomplete(): void
    {
        $billable = $this->billable();
        $this->stripeReturns($this->card('mastercard', '4444'));

        SubscriptionActivated::dispatch($billable, $this->subscription($billable), $this->payload());

        $this->assertSame('mastercard', $billable->fresh()->pm_type);
        $this->assertSame('4444', $billable->fresh()->pm_last_four);
    }

    public function test_replaced_card_updates_the_stored_one(): void
    {
        $billable = $this->billable();
        $billable->forceFill(['pm_type' => 'visa', 'pm_last_four' => '4242'])->save();
        $this->stripeReturns($this->card('amex', '0005'));

        SubscriptionPaymentMethodChanged::dispatch($billable, $this->subscription($billable), $this->payload('pm_2'));

        $this->assertSame('amex', $billable->fresh()->pm_type);
        $this->assertSame('0005', $billable->fresh()->pm_last_four);
    }

    public function test_non_card_method_stores_its_type(): void
    {
        $billable = $this->billable();
        $this->stripeReturns(PaymentMethod::constructFrom(['id' => 'pm_1', 'type' => 'sepa_debit', 'sepa_debit' => ['last4' => '3000']]));

        SubscriptionCreated::dispatch($billable, $this->subscription($billable), $this->payload());

        $this->assertSame('sepa_debit', $billable->fresh()->pm_type);
        $this->assertSame('3000', $billable->fresh()->pm_last_four);
    }

    public function test_payload_without_a_payment_method_changes_nothing_and_does_not_call_stripe(): void
    {
        $billable = $this->billable();
        $this->mock(StripePaymentMethods::class, fn (MockInterface $mock) => $mock->shouldNotReceive('find'));

        SubscriptionCreated::dispatch($billable, $this->subscription($billable), $this->payload(null));

        $this->assertNull($billable->fresh()->pm_type);
    }

    public function test_local_subscription_is_ignored(): void
    {
        $billable = $this->billable();
        $this->mock(StripePaymentMethods::class, fn (MockInterface $mock) => $mock->shouldNotReceive('find'));

        SubscriptionCreated::dispatch($billable, $this->subscription($billable, 'local_demo'), $this->payload());

        $this->assertNull($billable->fresh()->pm_type);
    }

    public function test_stripe_failure_does_not_break_the_webhook_and_keeps_the_stored_card(): void
    {
        $billable = $this->billable();
        $billable->forceFill(['pm_type' => 'visa', 'pm_last_four' => '1111'])->save();
        $this->mock(StripePaymentMethods::class, fn (MockInterface $mock) => $mock->shouldReceive('find')->andThrow(new \RuntimeException('Stripe down')));

        SubscriptionCreated::dispatch($billable, $this->subscription($billable), $this->payload());

        $this->assertSame('1111', $billable->fresh()->pm_last_four);
    }
}
