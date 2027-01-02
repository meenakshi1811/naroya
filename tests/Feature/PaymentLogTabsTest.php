<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Runs on its own in-memory database with only the columns the page reads. */
class PaymentLogTabsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'tabs', 'database.connections.tabs' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        $tables = [
            'patients' => ['name', 'lastname'],
            'users' => ['name', 'surname', 'email'],
            'appointment' => ['amount'],
            'payments' => ['patient_id', 'doctor_id', 'appointment_id', 'status', 'transaction_id', 'created_at'],
            'clinics' => ['name'],
            'subscription_plans' => ['name'],
            'clinic_subscriptions' => ['user_id', 'clinic_id', 'plan_id', 'status', 'razorpay_mode', 'auto_renew'],
            'subscription_payments' => ['clinic_subscription_id', 'razorpay_payment_id', 'amount', 'status', 'paid_at', 'period_end', 'is_trial'],
        ];

        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }

        DB::table('patients')->insert(['id' => 1, 'name' => 'Asha', 'lastname' => 'Patel']);
        DB::table('users')->insert(['id' => 1, 'name' => 'Ravi', 'surname' => 'Sharma', 'email' => 'ravi@example.test']);
        DB::table('appointment')->insert(['id' => 1, 'amount' => 500]);
        DB::table('payments')->insert(['patient_id' => 1, 'doctor_id' => 1, 'appointment_id' => 1, 'status' => 'success', 'transaction_id' => 'pay_appt', 'created_at' => '2027-01-01 10:00:00']);
        DB::table('clinics')->insert([['id' => 1, 'name' => 'Live Clinic'], ['id' => 2, 'name' => 'Test Clinic']]);
        DB::table('subscription_plans')->insert(['id' => 1, 'name' => 'Clinic Queue Monthly']);
        DB::table('clinic_subscriptions')->insert([
            ['id' => 1, 'user_id' => 1, 'clinic_id' => 1, 'plan_id' => 1, 'status' => 'active', 'razorpay_mode' => 'live', 'auto_renew' => 1],
            ['id' => 2, 'user_id' => 1, 'clinic_id' => 2, 'plan_id' => 1, 'status' => 'cancelled', 'razorpay_mode' => 'test', 'auto_renew' => 0],
        ]);
        DB::table('subscription_payments')->insert([
            ['clinic_subscription_id' => 1, 'razorpay_payment_id' => 'pay_trial', 'amount' => 199, 'status' => 'captured', 'paid_at' => '2027-01-01 10:00:00', 'period_end' => '2027-01-31 10:00:00', 'is_trial' => 1],
            ['clinic_subscription_id' => 1, 'razorpay_payment_id' => 'pay_regular', 'amount' => 999, 'status' => 'captured', 'paid_at' => '2027-01-31 10:00:00', 'period_end' => '2027-02-28 10:00:00', 'is_trial' => 0],
            ['clinic_subscription_id' => 2, 'razorpay_payment_id' => 'pay_fake', 'amount' => 999, 'status' => 'captured', 'paid_at' => '2026-12-20 10:00:00', 'period_end' => '2027-01-20 10:00:00', 'is_trial' => 0],
        ]);

        $admin = new Admin(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->id = 1;
        $this->actingAs($admin, 'web');
    }

    public function test_appointments_stay_the_default_tab_with_their_refund_button(): void
    {
        $this->get('/admin/payment-log')->assertOk()
            ->assertSee('Asha Patel')->assertSee('refund-btn')->assertSee('id="refundModal"', false)
            ->assertSee('tab=subscriptions')->assertDontSee('Live Clinic');
    }

    public function test_the_subscriptions_tab_shows_live_payments_and_their_total(): void
    {
        $this->get('/admin/payment-log?tab=subscriptions')->assertOk()
            ->assertSee('Live Clinic')->assertSee('Ravi Sharma')->assertSee('pay_trial')->assertSee('pay_regular')
            ->assertSee('1,198.00')->assertDontSee('pay_fake')
            ->assertDontSee('id="refundModal"', false)->assertDontSee('Asha Patel');
    }

    public function test_test_payments_are_listed_apart(): void
    {
        $this->get('/admin/payment-log?tab=subscriptions&mode=test')->assertOk()
            ->assertSee('pay_fake')->assertSee('not real money')->assertDontSee('pay_trial');
    }
}
