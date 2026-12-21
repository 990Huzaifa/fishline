<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserScoreAllowance extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'plan_id',
        'subscription_id',
        'scores_limit',
        'scores_used',
        'free_score_used',
        'period_starts_at',
        'period_ends_at',
    ];

    protected $casts = [
        'scores_limit' => 'integer',
        'scores_used' => 'integer',
        'free_score_used' => 'boolean',
        'period_starts_at' => 'datetime',
        'period_ends_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }
}
