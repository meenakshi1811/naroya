<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClinicSubscription;
use App\Models\SubscriptionPlan;
use App\Services\RazorpayClient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Admin portal: the subscription plans clinics can buy. Each new plan is also created
 * in Razorpay (which bills it automatically). Razorpay does not allow a plan's price or
 * billing period to change, so only the name, description and on-sale switch are
 * editable; for a new price, add a new plan and take the old one off sale.
 */
class SubscriptionPlanController extends Controller
{
    public function index()
    {
        $plans = SubscriptionPlan::withCount([
            'subscriptions as active_subscribers' => fn ($query) => $query
                ->where('payment_status', 'paid')
                ->where('end_date', '>', now()),
        ])->orderByDesc('is_active')->orderBy('amount')->get();

        $stats = [
            'plans_on_sale' => $plans->where('is_active', true)->count(),
            'active_subscribers' => $plans->sum('active_subscribers'),
            'renewing' => ClinicSubscription::where('payment_status', 'paid')->where('end_date', '>', now())->where('auto_renew', true)->count(),
        ];

        $razorpay = app(RazorpayClient::class);

        return view('admin.subscription-plans.index', [
            'plans' => $plans,
            'stats' => $stats,
            'razorpayReady' => $razorpay->isConfigured(),
            'razorpayMode' => $razorpay->mode(),
        ]);
    }

    public function store(Request $request, RazorpayClient $razorpay)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'amount' => 'required|numeric|min:1|max:9999999',
            'currency' => ['required', Rule::in(['INR'])],
            'period' => ['required', Rule::in(SubscriptionPlan::PERIODS)],
            'interval' => 'required|integer|min:1|max:12',
            'total_count' => 'nullable|integer|min:1|max:1000',
            'trial_days' => 'nullable|integer|min:0|max:365',
            'trial_fee' => 'nullable|numeric|min:0|max:99999',
        ]);

        try {
            $remote = $razorpay->createPlan(
                $validated['name'],
                (float) $validated['amount'],
                $validated['currency'],
                $validated['period'],
                (int) $validated['interval'],
                $validated['description'] ?? null
            );
        } catch (RuntimeException $e) {
            report($e);

            return back()->withInput()->with('error', 'Razorpay did not create the plan: ' . $e->getMessage());
        }

        SubscriptionPlan::create([
            'total_count' => $validated['total_count'] ?? SubscriptionPlan::defaultTotalCount($validated['period'], (int) $validated['interval']),
            'trial_days' => (int) ($validated['trial_days'] ?? 0),
            'trial_fee' => (float) ($validated['trial_fee'] ?? 0),
            'razorpay_plan_id' => $remote['id'],
            'razorpay_mode' => $razorpay->mode(),
            'is_active' => true,
        ] + $validated);

        return redirect()->route('admin.subscription-plans')->with('success', 'Plan "' . $validated['name'] . '" added and created in Razorpay.');
    }

    public function update(Request $request, SubscriptionPlan $plan)
    {
        // Trial terms and billing cycles are ours, so they can change; they apply to new subscriptions.
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'total_count' => 'required|integer|min:1|max:1000',
            'trial_days' => 'required|integer|min:0|max:365',
            'trial_fee' => 'required|numeric|min:0|max:99999',
        ]);

        $plan->fill($validated);
        $plan->is_active = $request->boolean('is_active');
        $plan->save();

        return redirect()->route('admin.subscription-plans')->with('success', 'Plan "' . $plan->name . '" updated.');
    }
}
