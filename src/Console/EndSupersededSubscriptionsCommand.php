<?php

namespace SubKit\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use SubKit\Services\LocalSubscriptions;
use SubKit\Services\SupersededSubscriptions;

class EndSupersededSubscriptionsCommand extends Command
{
    protected $signature = 'subkit:end-superseded-subscriptions {--dry-run : List the affected subscriptions without changing anything}';

    protected $aliases = ['subkit:end-superseded-local-plans'];

    protected $description = 'Leave one live subscription per plan group: end local (demo) ones, cancel older paid ones at the provider (no refund)';

    public function handle(SupersededSubscriptions $superseded): int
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
            ->whereHas('subscriptions', fn ($q) => $q
                ->whereIn('stripe_status', LocalSubscriptions::LIVE_STATUSES)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now())), '>=', 2)
            ->each(function (Model $billable) use ($superseded, $dryRun, &$affected): void {
                foreach ($superseded->sweep($billable, $dryRun) as $subscription) {
                    $affected++;
                    $this->line(($dryRun ? 'Would end' : 'Ended').' '.(LocalSubscriptions::isLocal($subscription) ? 'local' : 'paid')
                        .' subscription '.$subscription->stripe_id.' ('.$subscription->type.') of '.class_basename($billable).' #'.$billable->getKey());
                }
            });

        $this->info(($dryRun ? 'To fix: ' : 'Fixed: ').$affected);

        return self::SUCCESS;
    }
}
