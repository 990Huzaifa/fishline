<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserScoreAllowance;
use Carbon\Carbon;

class ScoreAllowanceService
{
    public function grantFreeScore(User $user): UserScoreAllowance
    {
        $free = Plan::free();

        return UserScoreAllowance::firstOrCreate(
            ['user_id' => $user->id],
            [
                'plan_id' => $free->id,
                'scores_limit' => $free->score_limit,
                'scores_used' => 0,
                'free_score_used' => false,
                'period_starts_at' => now(),
                'period_ends_at' => null,
            ]
        );
    }

    public function incrementUsage(User $user): array
    {
        $allowance = $this->ensure($user);
        $this->refreshAllowance($allowance);
        $allowance->refresh()->load('plan');

        $allowance->increment('scores_used');

        if ($allowance->plan && $allowance->plan->slug === 'free') {
            $allowance->free_score_used = true;
            $allowance->save();
        }

        return $this->present($allowance->fresh(['plan', 'subscription.scorePlan']));
    }

    public function snapshot(User $user): array
    {
        $allowance = $this->ensure($user);
        $this->refreshAllowance($allowance);

        return $this->present($allowance->fresh(['plan', 'subscription.scorePlan']));
    }

    public function syncFromWebhook(User $user, Subscription $subscription, array $event): void
    {
        $plan = Plan::find($subscription->plan_id);
        if (!$plan || $plan->slug === 'free') {
            return;
        }

        $type = strtoupper((string) ($event['type'] ?? ''));
        $periodType = strtoupper((string) ($event['period_type'] ?? ''));
        $isTrialConversion = filter_var($event['is_trial_conversion'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($type === 'CANCELLATION') {
            return;
        }

        if ($type === 'EXPIRATION') {
            $this->expireSubscription($subscription);
            return;
        }

        if (!$isTrialConversion && ($periodType === 'TRIAL' || $subscription->is_trial)) {
            $this->ensure($user);
            return;
        }

        $grantsScores = [
            'INITIAL_PURCHASE',
            'RENEWAL',
            'PRODUCT_CHANGE',
            'NON_RENEWING_PURCHASE',
        ];

        if (!in_array($type, $grantsScores, true)) {
            return;
        }

        $start = !empty($event['purchased_at_ms'])
            ? Carbon::createFromTimestampMs((int) $event['purchased_at_ms'])
            : now();

        $expiresAt = $subscription->expires_at
            ? Carbon::parse($subscription->expires_at)
            : null;

        $this->allocatePaid($user, $plan, $subscription, $start, $expiresAt);
    }

    public function expireSubscription(Subscription $subscription): void
    {
        $allowance = UserScoreAllowance::where('subscription_id', $subscription->id)->first();
        if (!$allowance) {
            $allowance = UserScoreAllowance::where('user_id', $subscription->user_id)->first();
        }

        if (!$allowance) {
            return;
        }

        if ($allowance->subscription_id && (int) $allowance->subscription_id !== (int) $subscription->id) {
            $linked = Subscription::find($allowance->subscription_id);
            if ($linked && $this->subscriptionEntitled($linked)) {
                return;
            }
        }

        $this->expirePaidScores($allowance);
    }

    public function refreshDuePeriods(): void
    {
        UserScoreAllowance::with(['plan', 'subscription.scorePlan'])
            ->where(function ($query) {
                $query->where(function ($period) {
                    $period->whereNotNull('period_ends_at')
                        ->where('period_ends_at', '<=', now());
                })->orWhereHas('subscription', function ($subscription) {
                    $subscription->whereNotNull('expires_at')
                        ->where('expires_at', '<=', now());
                })->orWhere(function ($paid) {
                    $paid->whereHas('plan', function ($plan) {
                        $plan->where('slug', '!=', 'free');
                    })->where(function ($missing) {
                        $missing->whereNull('subscription_id')
                            ->orWhereDoesntHave('subscription');
                    });
                });
            })
            ->orderBy('id')
            ->chunkById(100, function ($allowances) {
                foreach ($allowances as $allowance) {
                    $this->refreshAllowance($allowance);
                }
            });
    }

    private function allocatePaid(
        User $user,
        Plan $plan,
        Subscription $subscription,
        Carbon $start,
        ?Carbon $subscriptionExpiresAt
    ): void {
        $allowance = $this->ensure($user);
        $end = $this->scorePeriodEnd($plan, $start, $subscriptionExpiresAt);

        $allowance->update([
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'scores_limit' => $plan->score_limit,
            'scores_used' => 0,
            'period_starts_at' => $start,
            'period_ends_at' => $end,
        ]);
    }

    private function refreshAllowance(UserScoreAllowance $allowance): void
    {
        $allowance->loadMissing(['plan', 'subscription.scorePlan']);

        if ($this->isPaidPlan($allowance->plan) && !$this->subscriptionEntitled($allowance->subscription)) {
            $this->expirePaidScores($allowance);
            return;
        }

        for ($i = 0; $i < 24; $i++) {
            if (!$allowance->period_ends_at || $allowance->period_ends_at->isFuture()) {
                return;
            }

            $subscription = $allowance->subscription;
            $plan = $allowance->plan;

            if (!$this->isPaidPlan($plan) || !$this->subscriptionEntitled($subscription)) {
                $this->expirePaidScores($allowance);
                return;
            }

            $start = $allowance->period_ends_at->copy();
            $subscriptionEnd = Carbon::parse($subscription->expires_at);
            if ($start->gte($subscriptionEnd)) {
                $this->expirePaidScores($allowance);
                return;
            }

            $end = $this->scorePeriodEnd($plan, $start, $subscriptionEnd);
            if ($end->greaterThan($subscriptionEnd)) {
                $end = $subscriptionEnd->copy();
            }

            $allowance->update([
                'scores_limit' => $this->nextPeriodLimit($plan, $allowance),
                'scores_used' => 0,
                'period_starts_at' => $start,
                'period_ends_at' => $end,
            ]);
            $allowance->refresh()->load(['plan', 'subscription.scorePlan']);
        }
    }

    private function nextPeriodLimit(Plan $plan, UserScoreAllowance $allowance): int
    {
        $limit = (int) $plan->score_limit;

        if (!$plan->scores_rollover) {
            return $limit;
        }

        $unused = max(0, (int) $allowance->scores_limit - (int) $allowance->scores_used);

        return $limit + $unused;
    }

    private function isPaidPlan(?Plan $plan): bool
    {
        return $plan && $plan->slug !== 'free';
    }

    private function subscriptionEntitled(?Subscription $subscription): bool
    {
        if (!$subscription) {
            return false;
        }

        if (!in_array($subscription->status, ['active', 'canceled'], true)) {
            return false;
        }

        if ($subscription->is_trial) {
            return false;
        }

        if (!$subscription->expires_at || Carbon::parse($subscription->expires_at)->lte(now())) {
            return false;
        }

        return true;
    }

    private function expirePaidScores(UserScoreAllowance $allowance): void
    {
        $allowance->loadMissing('plan');

        if (!$this->isPaidPlan($allowance->plan)) {
            return;
        }

        $free = Plan::free();

        $allowance->update([
            'plan_id' => $free->id,
            'subscription_id' => null,
            'scores_limit' => 0,
            'scores_used' => 0,
            'free_score_used' => true,
            'period_ends_at' => null,
        ]);
    }

    private function scorePeriodEnd(Plan $plan, Carbon $start, ?Carbon $subscriptionExpiresAt): Carbon
    {
        if ($plan->billing_interval === 'year' && $plan->score_period === 'month') {
            return $start->copy()->addMonth();
        }

        if ($subscriptionExpiresAt && $subscriptionExpiresAt->greaterThan($start)) {
            return $subscriptionExpiresAt->copy();
        }

        return match ($plan->score_period) {
            'week' => $start->copy()->addWeek(),
            'month' => $start->copy()->addMonth(),
            default => $start->copy()->addMonth(),
        };
    }

    private function ensure(User $user): UserScoreAllowance
    {
        $existing = UserScoreAllowance::where('user_id', $user->id)->first();
        if ($existing) {
            return $existing;
        }

        return $this->grantFreeScore($user);
    }

    private function present(UserScoreAllowance $allowance): array
    {
        $allowance->loadMissing(['plan', 'subscription.scorePlan']);
        $plan = $allowance->plan;
        $subscription = $allowance->subscription;

        $periodOpen = $allowance->period_ends_at === null || $allowance->period_ends_at->isFuture();
        $paidExpired = $this->isPaidPlan($plan) && !$this->subscriptionEntitled($subscription);
        $remaining = ($periodOpen && !$paidExpired)
            ? max(0, (int) $allowance->scores_limit - (int) $allowance->scores_used)
            : 0;

        return [
            'plan' => $plan ? $this->presentPlan($plan) : null,
            'scores_limit' => (int) $allowance->scores_limit,
            'scores_used' => (int) $allowance->scores_used,
            'scores_remaining' => $remaining,
            'free_score_used' => (bool) $allowance->free_score_used,
            'period_starts_at' => optional($allowance->period_starts_at)->toIso8601String(),
            'period_ends_at' => optional($allowance->period_ends_at)->toIso8601String(),
            'can_score' => $remaining > 0,
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'platform' => $subscription->platform,
                'renewal_period' => $subscription->renewal_period,
                'is_trial' => (bool) $subscription->is_trial,
                'trial_ends_at' => $subscription->trial_ends_at
                    ? Carbon::parse($subscription->trial_ends_at)->toIso8601String()
                    : null,
                'expires_at' => $subscription->expires_at
                    ? Carbon::parse($subscription->expires_at)->toIso8601String()
                    : null,
                'canceled_at' => $subscription->canceled_at
                    ? Carbon::parse($subscription->canceled_at)->toIso8601String()
                    : null,
                'plan' => $subscription->scorePlan
                    ? $this->presentPlan($subscription->scorePlan)
                    : null,
            ] : null,
        ];
    }

    public function presentPlan(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'slug' => $plan->slug,
            'name' => $plan->name,
            'price' => (float) $plan->price,
            'currency' => $plan->currency,
            'billing_interval' => $plan->billing_interval,
            'score_limit' => (int) $plan->score_limit,
            'score_period' => $plan->score_period,
            'trial_days' => (int) $plan->trial_days,
            'scores_expire' => (bool) $plan->scores_expire,
            'scores_rollover' => (bool) $plan->scores_rollover,
            'revenuecat_product_id' => $plan->revenuecat_product_id,
            'features' => $plan->features,
        ];
    }
}
