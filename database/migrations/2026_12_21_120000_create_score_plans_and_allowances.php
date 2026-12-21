<?php

use App\Models\Plan;
use App\Models\User;
use App\Models\UserScoreAllowance;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->decimal('price', 8, 2)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('billing_interval', 20);
            $table->unsignedInteger('score_limit');
            $table->string('score_period', 20);
            $table->unsignedTinyInteger('trial_days')->default(0);
            $table->boolean('scores_expire')->default(true);
            $table->boolean('scores_rollover')->default(false);
            $table->string('revenuecat_product_id')->nullable();
            $table->json('product_ids')->nullable();
            $table->json('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        (new PlanSeeder())->run();

        Schema::create('user_score_allowances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->unsignedBigInteger('plan_id');
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('restrict');
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->onDelete('set null');
            $table->unsignedInteger('scores_limit')->default(0);
            $table->unsignedInteger('scores_used')->default(0);
            $table->boolean('free_score_used')->default(false);
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->timestamps();

            $table->index('period_ends_at');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id')->nullable()->after('user_id');
            $table->boolean('is_trial')->default(false)->after('status');
            $table->timestamp('trial_ends_at')->nullable()->after('expires_at');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE subscriptions MODIFY `plan` VARCHAR(191) NOT NULL');
            DB::statement('ALTER TABLE subscriptions MODIFY `status` VARCHAR(32) NOT NULL');
            DB::statement('ALTER TABLE subscriptions MODIFY `renewal_period` VARCHAR(32) NOT NULL');
            DB::statement('ALTER TABLE subscriptions MODIFY `credits_per_month` BIGINT NULL');
            DB::statement('ALTER TABLE subscriptions MODIFY `total_credits` BIGINT NULL');
            DB::statement('ALTER TABLE subscriptions MODIFY `released_credits` BIGINT NULL');
        }

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('set null');
            $table->index('plan_id');
        });

        $free = Plan::where('slug', 'free')->first();
        if (!$free) {
            return;
        }

        User::query()->orderBy('id')->chunkById(200, function ($users) use ($free) {
            foreach ($users as $user) {
                $usedFree = ((int) $user->analysis_count) >= 1;

                UserScoreAllowance::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'plan_id' => $free->id,
                        'scores_limit' => 1,
                        'scores_used' => $usedFree ? 1 : 0,
                        'free_score_used' => $usedFree,
                        'period_starts_at' => $user->created_at,
                        'period_ends_at' => null,
                    ]
                );
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropForeign(['plan_id']);
            $table->dropIndex(['plan_id']);
            $table->dropColumn(['plan_id', 'is_trial', 'trial_ends_at']);
        });

        Schema::dropIfExists('user_score_allowances');
        Schema::dropIfExists('plans');
    }
};
