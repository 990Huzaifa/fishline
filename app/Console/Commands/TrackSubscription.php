<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Subscription;
use App\Services\ScoreAllowanceService;

class TrackSubscription extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:track-subscription';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Expire ended subscriptions and refresh score periods';

    /**
     * Execute the console command.
     */
    public function handle(ScoreAllowanceService $scoreAllowance)
    {
        $subscriptions = Subscription::whereIn('status', ['active', 'canceled'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($subscriptions as $subscription) {
            $subscription->status = 'expired';
            $subscription->is_trial = false;
            $subscription->save();

            if ($subscription->plan_id) {
                $scoreAllowance->expireSubscription($subscription);
            }
        }

        $scoreAllowance->refreshDuePeriods();
    }
}
