<?php

namespace Tests\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Contracts\PaymentProviderContract;
use SubKit\Models\TopUp;
use SubKit\Services\PlanChangePreview;

/** Records what SubKit hands to a provider, so tests never touch Stripe. */
class FakeProvider implements PaymentProviderContract
{
    /** @var array<string, mixed>|null */
    public ?array $subscriptionCall = null;

    /** @var array<string, mixed>|null */
    public ?array $topUpCall = null;

    public function name(): string
    {
        return 'fake';
    }

    public function createCheckoutSession(
        Model $user,
        string $priceId,
        string $successUrl,
        string $cancelUrl,
        ?int $trialDays = null,
        array $options = [],
        array $extras = [],
        string $type = 'default',
    ): string {
        $this->subscriptionCall = compact('priceId', 'options', 'extras', 'type');

        return 'https://fake.test/subscription';
    }

    public function createTopUpCheckoutSession(
        Model $user,
        TopUp $topUp,
        string $priceId,
        string $successUrl,
        string $cancelUrl,
        array $extras = [],
    ): string {
        $this->topUpCall = compact('topUp', 'priceId', 'extras');

        return 'https://fake.test/top-up';
    }

    /** @var list<array{subscription: CashierSubscription, immediately: bool}> */
    public array $cancelCalls = [];

    /** @var list<CashierSubscription> */
    public array $resumeCalls = [];

    public function cancelSubscription(CashierSubscription $subscription, bool $immediately = false): void
    {
        $this->cancelCalls[] = compact('subscription', 'immediately');
    }

    public function resumeSubscription(CashierSubscription $subscription): void
    {
        $this->resumeCalls[] = $subscription;
    }

    /** @var list<array{subscription: CashierSubscription, priceId: string}> */
    public array $changeCalls = [];

    /** @var list<array{subscription: CashierSubscription, priceId: string}> */
    public array $scheduleCalls = [];

    /** @var list<CashierSubscription> */
    public array $cancelScheduleCalls = [];

    public ?\Throwable $changeFails = null;

    public function changePlan(CashierSubscription $subscription, string $newPriceId): void
    {
        if ($this->changeFails) {
            throw $this->changeFails;
        }

        $this->changeCalls[] = ['subscription' => $subscription, 'priceId' => $newPriceId];
    }

    public function schedulePlanChange(CashierSubscription $subscription, string $newPriceId): CarbonInterface
    {
        $this->scheduleCalls[] = ['subscription' => $subscription, 'priceId' => $newPriceId];

        return now()->addDays(10);
    }

    public function cancelScheduledPlanChange(CashierSubscription $subscription): void
    {
        $this->cancelScheduleCalls[] = $subscription;
    }

    public function previewPlanChange(CashierSubscription $subscription, string $newPriceId, bool $immediately): PlanChangePreview
    {
        return new PlanChangePreview($immediately ? 1500 : 0, 'usd', $immediately ? now() : now()->addDays(10), $immediately);
    }

    public function createBillingPortalSession(Model $user, string $returnUrl): string
    {
        return 'https://fake.test/portal';
    }
}
