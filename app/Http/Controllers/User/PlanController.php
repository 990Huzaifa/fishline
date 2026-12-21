<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\ScoreAllowanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class PlanController extends Controller
{
    protected ScoreAllowanceService $scoreAllowance;

    public function __construct(ScoreAllowanceService $scoreAllowance)
    {
        $this->scoreAllowance = $scoreAllowance;
    }

    public function index(): JsonResponse
    {
        $plans = Plan::where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan) => $this->scoreAllowance->presentPlan($plan));

        return response()->json(['plans' => $plans]);
    }

    public function scoring(): JsonResponse
    {
        return response()->json($this->scoreAllowance->snapshot(Auth::user()));
    }
}
