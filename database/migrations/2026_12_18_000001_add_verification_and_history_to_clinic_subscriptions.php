<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_subscriptions', function (Blueprint $table) {
            // unsubmitted (checkout not done), submitted (app reported payment, Razorpay
            // not confirmed yet) or verified.
            if (! Schema::hasColumn('clinic_subscriptions', 'verification_status')) {
                $table->string('verification_status', 12)->default('unsubmitted')->after('payment_status');
            }

            // test or live: the Razorpay account the subscription was created in.
            if (! Schema::hasColumn('clinic_subscriptions', 'razorpay_mode')) {
                $table->string('razorpay_mode', 4)->nullable()->after('razorpay_subscription_id');
            }
        });

        Schema::table('subscription_payments', function (Blueprint $table) {
            // The access period this payment paid for, for the subscription history.
            if (! Schema::hasColumn('subscription_payments', 'period_start')) {
                $table->timestamp('period_start')->nullable()->after('paid_at');
            }

            if (! Schema::hasColumn('subscription_payments', 'period_end')) {
                $table->timestamp('period_end')->nullable()->after('period_start');
            }

            if (! Schema::hasColumn('subscription_payments', 'is_trial')) {
                $table->boolean('is_trial')->default(false)->after('period_end');
            }
        });

        // Existing rows: mode from their plan, and paid ones count as verified.
        DB::table('clinic_subscriptions')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'clinic_subscriptions.plan_id')
            ->whereNull('clinic_subscriptions.razorpay_mode')
            ->update(['clinic_subscriptions.razorpay_mode' => DB::raw('subscription_plans.razorpay_mode')]);
        DB::table('clinic_subscriptions')->where('payment_status', 'paid')->update(['verification_status' => 'verified']);
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            foreach (['period_start', 'period_end', 'is_trial'] as $column) {
                if (Schema::hasColumn('subscription_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('clinic_subscriptions', function (Blueprint $table) {
            foreach (['verification_status', 'razorpay_mode'] as $column) {
                if (Schema::hasColumn('clinic_subscriptions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
