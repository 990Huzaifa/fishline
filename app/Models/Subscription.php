<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'plan_id',
        'plan',
        'platform',
        'status',
        'is_trial',
        'renewal_period',
        'transaction_id',
        'expires_at',
        'trial_ends_at',
        'canceled_at',
        'last_released_at',
    ];

    protected $casts = [
        'is_trial' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scorePlan()
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }
}
