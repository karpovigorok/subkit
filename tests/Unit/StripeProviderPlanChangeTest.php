<?php

namespace Tests\Unit;

use Laravel\Cashier\Exceptions\IncompletePayment;
use Laravel\Cashier\Payment;
use Laravel\Cashier\Subscription as CashierSubscription;
use Mockery;
use Mockery\MockInterface;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Providers\Stripe\StripeProvider;
use SubKit\Services\StripeSchedules;
use Tests\TestCase;

class StripeProviderPlanChangeTest extends TestCase
{
    private function schedulesMock(): MockInterface
    {
        return $this->mock(StripeSchedules::class, function (MockInterface $mock): void {
            $mock->shouldReceive('release')->byDefault();
        });
    }

    private function subscription(bool $onTrial): MockInterface
    {
        $sub = Mockery::mock(CashierSubscription::class);
        $sub->shouldReceive('errorIfPaymentFails')->andReturnSelf();
        $sub->shouldReceive('onTrial')->andReturn($onTrial);

        return $sub;
    }

    public function test_upgrade_invoices_the_prorated_difference_and_errors_if_payment_fails(): void
    {
        $schedules = $this->schedulesMock();
        $sub = $this->subscription(false);
        $sub->shouldReceive('alwaysInvoice')->once()->andReturnSelf();
        $sub->shouldReceive('swap')->once()->with('price_pro')->andReturnSelf();
        $sub->shouldReceive('noProrate')->never();
        $schedules->shouldReceive('release')->once()->with($sub);

        (new StripeProvider)->changePlan($sub, 'price_pro');
    }

    public function test_upgrade_inside_a_trial_does_not_invoice(): void
    {
        $this->schedulesMock();
        $sub = $this->subscription(true);
        $sub->shouldReceive('noProrate')->once()->andReturnSelf();
        $sub->shouldReceive('swap')->once()->with('price_pro')->andReturnSelf();
        $sub->shouldReceive('alwaysInvoice')->never();

        (new StripeProvider)->changePlan($sub, 'price_pro');
    }

    public function test_a_failed_payment_becomes_a_plan_change_exception(): void
    {
        $this->schedulesMock();
        $sub = $this->subscription(false);
        $sub->shouldReceive('alwaysInvoice')->andReturnSelf();
        $sub->shouldReceive('swap')->andThrow(new IncompletePayment(Mockery::mock(Payment::class), 'declined'));

        $this->expectException(PlanChangeException::class);
        (new StripeProvider)->changePlan($sub, 'price_pro');
    }

    public function test_cancelling_releases_a_schedule_first_because_stripe_refuses_to_cancel_under_one(): void
    {
        foreach ([false, true] as $immediately) {
            $order = [];
            $sub = Mockery::mock(CashierSubscription::class);
            $schedules = $this->schedulesMock();
            $schedules->shouldReceive('release')->once()->with($sub)->andReturnUsing(function () use (&$order) {
                $order[] = 'release';
            });
            $sub->shouldReceive($immediately ? 'cancelNow' : 'cancel')->once()->andReturnUsing(function () use (&$order) {
                $order[] = 'cancel';
            });

            (new StripeProvider)->cancelSubscription($sub, $immediately);

            $this->assertSame(['release', 'cancel'], $order);
        }
    }

    public function test_scheduling_and_cancelling_go_through_the_schedules_seam(): void
    {
        $sub = Mockery::mock(CashierSubscription::class);
        $at = now()->addDays(7);
        $schedules = $this->schedulesMock();
        $schedules->shouldReceive('scheduleChange')->once()->with($sub, 'price_starter')->andReturn($at);
        $schedules->shouldReceive('release')->once()->with($sub);

        $provider = new StripeProvider;

        $this->assertSame($at, $provider->schedulePlanChange($sub, 'price_starter'));
        $provider->cancelScheduledPlanChange($sub);
    }
}
