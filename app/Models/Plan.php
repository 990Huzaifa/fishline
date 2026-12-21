<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    use HasFactory;

    protected $fillable = [
        'slug',
        'name',
        'price',
        'currency',
        'billing_interval',
        'score_limit',
        'score_period',
        'trial_days',
        'scores_expire',
        'scores_rollover',
        'revenuecat_product_id',
        'product_ids',
        'features',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'score_limit' => 'integer',
        'trial_days' => 'integer',
        'scores_expire' => 'boolean',
        'scores_rollover' => 'boolean',
        'product_ids' => 'array',
        'features' => 'array',
        'is_active' => 'boolean',
    ];

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class, 'plan_id');
    }

    public static function free(): self
    {
        return static::where('slug', 'free')->firstOrFail();
    }

    public static function matchProduct(?string $productId): ?self
    {
        if (!$productId) {
            return null;
        }

        $candidate = strtolower(trim($productId));
        if (str_contains($candidate, ':')) {
            $candidate = substr($candidate, strrpos($candidate, ':') + 1);
        }

        $normalized = str_replace(['_', ' '], '-', $candidate);

        $plans = static::where('is_active', true)->where('slug', '!=', 'free')->get();
        foreach ($plans as $plan) {
            $ids = array_map('strtolower', $plan->product_ids ?? []);
            $ids[] = strtolower((string) $plan->slug);
            $ids[] = strtolower((string) $plan->revenuecat_product_id);

            foreach ($ids as $id) {
                if ($id === '') {
                    continue;
                }

                if ($normalized === str_replace('_', '-', $id)) {
                    return $plan;
                }
            }
        }

        if (str_contains($normalized, 'elite') || str_contains($normalized, 'pro')) {
            return null;
        }

        if (preg_match('/(^|[-_.])(weekly|monthly|yearly|annual)($|[-_.])/', $normalized, $matches)) {
            $slug = $matches[2] === 'annual' ? 'yearly' : $matches[2];

            return static::where('slug', $slug)->where('is_active', true)->first();
        }

        return null;
    }
}
