<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            // Trial offer: days counted from the clinic's sign-up, and a one-time fee
            // charged at checkout (a Razorpay add-on) before billing starts.
            if (! Schema::hasColumn('subscription_plans', 'trial_days')) {
                $table->unsignedSmallInteger('trial_days')->default(0)->after('total_count');
            }

            if (! Schema::hasColumn('subscription_plans', 'trial_fee')) {
                $table->decimal('trial_fee', 10, 2)->default(0)->after('trial_days');
            }

            // test or live: a plan exists only in the Razorpay account that created it.
            if (! Schema::hasColumn('subscription_plans', 'razorpay_mode')) {
                $table->string('razorpay_mode', 4)->nullable()->after('razorpay_plan_id');
            }
        });

        Schema::table('clinic_subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('clinic_subscriptions', 'is_trial')) {
                $table->boolean('is_trial')->default(false)->after('auto_renew');
            }

            // When the trial ends and Razorpay's first regular charge is due (its start_at).
            if (! Schema::hasColumn('clinic_subscriptions', 'trial_end_at')) {
                $table->timestamp('trial_end_at')->nullable()->after('is_trial');
            }
        });

        // Razorpay delivers a webhook at least once; each event is applied once.
        if (! Schema::hasTable('razorpay_webhook_events')) {
            Schema::create('razorpay_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('event_id')->unique();
                $table->string('event', 60);
                $table->timestamp('created_at')->nullable();
            });
        }

        // Plans made before this belong to the account whose keys are configured now.
        $key = (string) config('services.razorpay.key');
        if ($key !== '') {
            DB::table('subscription_plans')->whereNull('razorpay_mode')->whereNotNull('razorpay_plan_id')
                ->update(['razorpay_mode' => str_starts_with($key, 'rzp_live_') ? 'live' : 'test']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('razorpay_webhook_events');

        Schema::table('clinic_subscriptions', function (Blueprint $table) {
            foreach (['is_trial', 'trial_end_at'] as $column) {
                if (Schema::hasColumn('clinic_subscriptions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('subscription_plans', function (Blueprint $table) {
            foreach (['trial_days', 'trial_fee', 'razorpay_mode'] as $column) {
                if (Schema::hasColumn('subscription_plans', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
