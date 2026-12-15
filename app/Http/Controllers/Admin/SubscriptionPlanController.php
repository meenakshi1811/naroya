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

        return view('admin.subscription-plans.index', [
            'plans' => $plans,
            'stats' => $stats,
            'razorpayReady' => app(RazorpayClient::class)->isConfigured(),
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

        SubscriptionPlan::create($validated + [
            'total_count' => SubscriptionPlan::defaultTotalCount($validated['period'], (int) $validated['interval']),
            'razorpay_plan_id' => $remote['id'],
            'is_active' => true,
        ]);

        return redirect()->route('admin.subscription-plans')->with('success', 'Plan "' . $validated['name'] . '" added and created in Razorpay.');
    }

    public function update(Request $request, SubscriptionPlan $plan)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $plan->fill($validated);
        $plan->is_active = $request->boolean('is_active');
        $plan->save();

        return redirect()->route('admin.subscription-plans')->with('success', 'Plan "' . $plan->name . '" updated.');
    }
}
