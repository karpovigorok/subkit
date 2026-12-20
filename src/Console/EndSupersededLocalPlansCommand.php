<?php

namespace SubKit\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use SubKit\Services\LocalSubscriptions;

class EndSupersededLocalPlansCommand extends Command
{
    protected $signature = 'subkit:end-superseded-local-plans {--dry-run : List the affected billables without changing anything}';

    protected $description = 'End the local (demo) subscription of billables that also hold a real Stripe subscription';

    public function handle(): int
    {
        /** @var class-string<Model>|null $model */
        $model = config('subkit.billable_model');

        if (! $model) {
            $this->error('Set subkit.billable_model first.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $affected = 0;

        $model::query()
            ->whereHas('subscriptions', fn ($q) => $q->where('stripe_id', 'like', LocalSubscriptions::ID_LIKE)->where('stripe_status', 'active')->whereNull('ends_at'))
            ->whereHas('subscriptions', fn ($q) => $q->where('stripe_id', 'not like', LocalSubscriptions::ID_LIKE)->whereIn('stripe_status', ['active', 'trialing', 'past_due'])->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now())))
            ->each(function (Model $billable) use ($dryRun, &$affected): void {
                $affected++;
                $this->line(($dryRun ? 'Would end' : 'Ending').' local subscription of '.class_basename($billable).' #'.$billable->getKey());

                if (! $dryRun) {
                    LocalSubscriptions::endAllFor($billable);
                }
            });

        $this->info(($dryRun ? 'To fix: ' : 'Fixed: ').$affected);

        return self::SUCCESS;
    }
}
