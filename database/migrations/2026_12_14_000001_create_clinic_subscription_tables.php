<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plans the admin sells; each is mirrored as a Razorpay plan for auto-renewal.
        if (! Schema::hasTable('subscription_plans')) {
            Schema::create('subscription_plans', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->text('description')->nullable();
                $table->decimal('amount', 10, 2);
                $table->string('currency', 3)->default('INR');
                $table->string('period', 10)->default('monthly'); // weekly, monthly or yearly
                $table->unsignedSmallInteger('interval')->default(1); // bill every N periods
                $table->unsignedSmallInteger('total_count'); // billing cycles Razorpay keeps renewing for
                $table->string('razorpay_plan_id')->nullable()->unique();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();
            });
        }

        // A clinic owner's Razorpay subscription to a plan.
        if (! Schema::hasTable('clinic_subscriptions')) {
            Schema::create('clinic_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('clinic_id')->nullable()->index();
                $table->unsignedBigInteger('plan_id');
                $table->string('razorpay_subscription_id')->unique();
                // Razorpay's subscription status: created, authenticated, active, pending,
                // halted, cancelled, completed or expired.
                $table->string('status', 20)->default('created');
                $table->string('payment_status', 20)->default('pending'); // pending, paid or failed
                $table->decimal('amount', 10, 2);
                $table->string('currency', 3)->default('INR');
                $table->timestamp('start_date')->nullable();
                $table->timestamp('end_date')->nullable();
                $table->boolean('auto_renew')->default(true);
                $table->string('last_payment_id')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();
            });
        }

        // Every successful charge, so a payment is never counted twice.
        if (! Schema::hasTable('subscription_payments')) {
            Schema::create('subscription_payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('clinic_subscription_id')->index();
                $table->string('razorpay_payment_id')->unique();
                $table->decimal('amount', 10, 2);
                $table->string('currency', 3)->default('INR');
                $table->string('status', 20)->default('captured');
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        // The doctor who signed the clinic up, and when they accepted the terms.
        Schema::table('clinics', function (Blueprint $table) {
            if (! Schema::hasColumn('clinics', 'owner_id')) {
                $table->unsignedBigInteger('owner_id')->nullable()->index()->after('id');
            }

            if (! Schema::hasColumn('clinics', 'terms_accepted_at')) {
                $table->timestamp('terms_accepted_at')->nullable()->after('is_active');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('clinic_subscriptions');
        Schema::dropIfExists('subscription_plans');

        Schema::table('clinics', function (Blueprint $table) {
            foreach (['owner_id', 'terms_accepted_at'] as $column) {
                if (Schema::hasColumn('clinics', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
