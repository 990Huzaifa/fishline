<?php

namespace App\Jobs;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ScoreAllowanceService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessRevenueCatWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $payload;

    public function __construct(array $payload)
    {
        $this->payload = $payload;
    }

    public function handle(ScoreAllowanceService $scoreAllowance): void
    {
        $event = $this->payload['event'] ?? $this->payload;

        if (!is_array($event) || empty($event['type'])) {
            Log::error('RevenueCat webhook missing event type', ['payload' => $this->payload]);
            return;
        }

        $type = strtoupper((string) $event['type']);

        if ($type === 'TEST') {
            return;
        }

        $user = $this->resolveUser($event);
        if (!$user) {
            Log::error('RevenueCat webhook: user not found', [
                'app_user_id' => $event['app_user_id'] ?? null,
                'type' => $type,
            ]);
            return;
        }

        $productId = $event['product_id'] ?? null;
        $scorePlan = Plan::matchProduct($productId);
        $plan = $scorePlan ? $scorePlan->slug : $this->normalizePlan($productId);
        $transactionId = $event['original_transaction_id']
            ?? $event['transaction_id']
            ?? null;

        $expiresAt = null;
        if (!empty($event['expiration_at_ms'])) {
            $expiresAt = Carbon::createFromTimestampMs((int) $event['expiration_at_ms']);
        }

        $platform = $this->mapPlatform($event['store'] ?? null);
        $renewalPeriod = $scorePlan
            ? $this->mapScoreRenewalPeriod($scorePlan)
            : $this->mapRenewalPeriod($plan ?? $productId);
        $isTrialConversion = filter_var($event['is_trial_conversion'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isTrial = strtoupper((string) ($event['period_type'] ?? '')) === 'TRIAL' && !$isTrialConversion;

        $subscription = null;
        if ($transactionId) {
            $subscription = Subscription::where('transaction_id', $transactionId)->first();
        }
        if (!$subscription) {
            $subscription = Subscription::where('user_id', $user->id)->first();
        }

        switch ($type) {
            case 'INITIAL_PURCHASE':
            case 'RENEWAL':
            case 'UNCANCELLATION':
            case 'PRODUCT_CHANGE':
            case 'NON_RENEWING_PURCHASE':
                if (!$plan) {
                    Log::error('RevenueCat webhook: unsupported plan', [
                        'product_id' => $productId,
                        'user_id' => $user->id,
                        'type' => $type,
                    ]);
                    return;
                }

                $data = [
                    'user_id' => $user->id,
                    'plan' => $plan,
                    'platform' => $platform,
                    'status' => $isTrial ? 'trialing' : 'active',
                    'is_trial' => $isTrial,
                    'renewal_period' => $renewalPeriod,
                    'transaction_id' => $transactionId,
                    'expires_at' => $expiresAt,
                    'trial_ends_at' => $isTrial ? $expiresAt : ($subscription?->trial_ends_at),
                    'canceled_at' => null,
                ];

                if ($scorePlan) {
                    $data['plan_id'] = $scorePlan->id;
                }

                if ($subscription) {
                    $subscription->update($data);
                } else {
                    $subscription = Subscription::create($data);
                }

                if ($scorePlan) {
                    $scoreAllowance->syncFromWebhook($user, $subscription->fresh(), $event);
                }
                break;

            case 'CANCELLATION':
                if (!$subscription) {
                    Log::error('RevenueCat CANCELLATION: subscription not found', [
                        'user_id' => $user->id,
                        'transaction_id' => $transactionId,
                    ]);
                    return;
                }
                $subscription->update([
                    'status' => 'canceled',
                    'is_trial' => false,
                    'canceled_at' => now(),
                    'expires_at' => $expiresAt ?? $subscription->expires_at,
                ]);
                break;

            case 'EXPIRATION':
                if (!$subscription) {
                    Log::error('RevenueCat EXPIRATION: subscription not found', [
                        'user_id' => $user->id,
                        'transaction_id' => $transactionId,
                    ]);
                    return;
                }
                $subscription->update([
                    'status' => 'expired',
                    'is_trial' => false,
                    'expires_at' => $expiresAt ?? now(),
                ]);
                if ($subscription->plan_id) {
                    $scoreAllowance->expireSubscription($subscription->fresh());
                }
                break;

            default:
                break;
        }
    }

    private function resolveUser(array $event): ?User
    {
        $appUserId = $event['app_user_id'] ?? null;

        if ($appUserId !== null && $appUserId !== '' && strtolower((string) $appUserId) !== 'anonymous') {
            // 1) Try as Laravel users.id
            if (is_numeric($appUserId)) {
                $user = User::find((int) $appUserId);
                if ($user) {
                    return $user;
                }
            }

            // 2) Try as email (app_user_id itself)
            if (filter_var($appUserId, FILTER_VALIDATE_EMAIL)) {
                $user = User::where('email', $appUserId)->first();
                if ($user) {
                    return $user;
                }
            }
        }

        // 3) Fallback: subscriber email attribute / top-level email
        $email = $event['subscriber_attributes']['$email']['value']
            ?? $event['subscriber_attributes']['email']['value']
            ?? $event['email']
            ?? null;

        if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return User::where('email', $email)->first();
        }

        return null;
    }

    private function normalizePlan(?string $productId): ?string
    {
        if (!$productId) {
            return null;
        }

        $allowed = [
            'elite-yearly',
            'elite-monthly',
            'pro-yearly',
            'pro-monthly',
            'elite_yearly',
            'elite_monthly',
            'pro_yearly',
            'pro_monthly',
        ];

        // Google/RC often sends "subscription_plans:elite-yearly"
        $candidate = $productId;
        if (str_contains($productId, ':')) {
            $candidate = substr($productId, strrpos($productId, ':') + 1);
        }

        $candidate = strtolower(trim($candidate));

        if (in_array($candidate, $allowed, true)) {
            return $candidate;
        }

        // Try hyphen <-> underscore variants
        $hyphen = str_replace('_', '-', $candidate);
        if (in_array($hyphen, $allowed, true)) {
            return $hyphen;
        }

        $underscore = str_replace('-', '_', $candidate);
        if (in_array($underscore, $allowed, true)) {
            return $underscore;
        }

        return null;
    }

    private function mapPlatform(?string $store): string
    {
        $store = strtoupper((string) $store);

        return match ($store) {
            'PLAY_STORE', 'GOOGLE', 'GOOGLE_PLAY' => 'google',
            'APP_STORE', 'APPLE', 'MAC_APP_STORE', 'IOS' => 'apple',
            default => 'apple',
        };
    }

    private function mapScoreRenewalPeriod(Plan $plan): string
    {
        return match ($plan->billing_interval) {
            'week' => 'weekly',
            'year' => 'yearly',
            default => 'monthly',
        };
    }

    private function mapRenewalPeriod(?string $productId): string
    {
        $productId = strtolower((string) $productId);

        if (str_contains($productId, 'year') || str_contains($productId, 'annual')) {
            return 'yearly';
        }

        return 'monthly';
    }
}
