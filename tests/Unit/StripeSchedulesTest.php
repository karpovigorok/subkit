<?php

namespace Tests\Unit;

use Laravel\Cashier\Subscription as CashierSubscription;
use Mockery;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeObject;
use SubKit\Services\StripeSchedules;
use Tests\TestCase;

/** The request SubKit sends to Stripe for a scheduled downgrade (a fake client records it). */
class StripeSchedulesTest extends TestCase
{
    /** @var list<array{string, mixed}> */
    private array $calls = [];

    private function subscription(callable $update, array $phase = []): CashierSubscription
    {
        $schedules = new class($this->calls, $update, $phase)
        {
            public function __construct(private array &$calls, private $update, private array $phase) {}

            public function create(array $params): StripeObject
            {
                $this->calls[] = ['create', $params];

                return StripeObject::constructFrom([
                    'id' => 'sub_sched_1',
                    'phases' => [['start_date' => 1000, 'end_date' => 2000] + $this->phase],
                ]);
            }

            public function update(string $id, array $params): StripeObject
            {
                $this->calls[] = ['update', $params];

                return ($this->update)($params);
            }

            public function release(string $id): void
            {
                $this->calls[] = ['release', $id];
            }
        };

        $stripe = (object) [
            'subscriptionSchedules' => $schedules,
            'prices' => new class
            {
                public function retrieve(string $id): StripeObject
                {
                    return StripeObject::constructFrom(['id' => $id, 'recurring' => ['interval' => 'month', 'interval_count' => 1]]);
                }
            },
            'subscriptions' => new class
            {
                public function retrieve(string $id, array $params = []): StripeObject
                {
                    return StripeObject::constructFrom([
                        'id' => $id, 'schedule' => null,
                        'items' => ['data' => [['quantity' => 2, 'price' => ['id' => 'price_pro']]]],
                    ]);
                }
            },
        ];

        $owner = new class($stripe)
        {
            public function __construct(private object $stripe) {}

            public function stripe(): object
            {
                return $this->stripe;
            }
        };

        $subscription = new CashierSubscription(['stripe_id' => 'sub_1']);
        $subscription->setRelation('owner', $owner);

        return $subscription;
    }

    public function test_the_downgrade_keeps_the_current_price_until_the_period_ends_then_one_period_of_the_new_price(): void
    {
        $subscription = $this->subscription(fn () => StripeObject::constructFrom([]));

        $end = (new StripeSchedules)->scheduleChange($subscription, 'price_starter');

        $this->assertSame(2000, $end->getTimestamp());
        $update = collect($this->calls)->firstWhere(0, 'update')[1];
        $this->assertSame('release', $update['end_behavior']);
        $this->assertSame(['subkit_pending_price' => 'price_starter'], $update['metadata']);
        $this->assertSame([
            'items' => [['price' => 'price_pro', 'quantity' => 2]],
            'start_date' => 1000, 'end_date' => 2000,
        ], $update['phases'][0]);
        $this->assertSame([
            'items' => [['price' => 'price_starter', 'quantity' => 2]],
            'proration_behavior' => 'none',
            'duration' => ['interval' => 'month', 'interval_count' => 1],
        ], $update['phases'][1]);
    }

    public function test_a_downgrade_during_a_trial_keeps_the_trial(): void
    {
        $subscription = $this->subscription(fn () => StripeObject::constructFrom([]), ['trial_end' => 2000]);

        (new StripeSchedules)->scheduleChange($subscription, 'price_starter');

        $phases = collect($this->calls)->firstWhere(0, 'update')[1]['phases'];
        $this->assertSame(2000, $phases[0]['trial_end']);
        $this->assertArrayNotHasKey('trial_end', $phases[1]);
    }

    public function test_an_older_api_version_that_does_not_know_duration_gets_iterations(): void
    {
        $attempt = 0;
        $subscription = $this->subscription(function (array $params) use (&$attempt) {
            if ($attempt++ === 0) {
                throw InvalidRequestException::factory('Received unknown parameter: phases[duration]');
            }

            return StripeObject::constructFrom([]);
        });

        (new StripeSchedules)->scheduleChange($subscription, 'price_starter');

        $updates = collect($this->calls)->where(0, 'update')->values();
        $this->assertCount(2, $updates);
        $this->assertSame(1, $updates[1][1]['phases'][1]['iterations']);
        $this->assertArrayNotHasKey('duration', $updates[1][1]['phases'][1]);
    }

    public function test_a_failed_update_releases_the_schedule_it_created(): void
    {
        $subscription = $this->subscription(fn () => throw InvalidRequestException::factory('Something else is wrong'));

        try {
            (new StripeSchedules)->scheduleChange($subscription, 'price_starter');
            $this->fail('Expected the Stripe error to surface');
        } catch (InvalidRequestException) {
        }

        $this->assertSame(['release', 'sub_sched_1'], collect($this->calls)->last());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
