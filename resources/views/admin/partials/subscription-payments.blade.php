{{-- Subscriptions tab of the payment log: what clinics paid for their plans. View only. --}}
<div class="card-body table-responsive">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            {{ $mode === 'live' ? 'Total received' : 'Test total (not real money)' }}:
            <strong>₹{{ number_format($subscriptionTotal, 2) }}</strong>
        </div>
        <div class="btn-group btn-group-sm" role="group" aria-label="Live or test payments">
            <a href="{{ route('admin.payment-log', ['tab' => 'subscriptions']) }}" class="btn {{ $mode === 'live' ? 'btn-primary' : 'btn-outline-primary' }}">Live</a>
            <a href="{{ route('admin.payment-log', ['tab' => 'subscriptions', 'mode' => 'test']) }}" class="btn {{ $mode === 'test' ? 'btn-primary' : 'btn-outline-primary' }}">Test</a>
        </div>
    </div>

    <table id="subscriptionPaymentTable" class="table table-bordered table-striped">
        <thead>
            <tr>
                <th>#</th>
                <th>Clinic</th>
                <th>Owner</th>
                <th>Plan</th>
                <th>Type</th>
                <th>Amount</th>
                <th>Paid On</th>
                <th>Valid Until</th>
                <th>Subscription</th>
                <th>Auto-renew</th>
                <th>Razorpay Payment ID</th>
            </tr>
        </thead>
        <tbody>
            @foreach($subscriptionPayments as $index => $payment)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $payment->clinic_name ?? '-' }}</td>
                    <td>
                        {{ trim(($payment->owner_name ?? '') . ' ' . ($payment->owner_surname ?? '')) ?: '-' }}
                        @if($payment->owner_email)
                            <div class="text-muted small">{{ $payment->owner_email }}</div>
                        @endif
                    </td>
                    <td>{{ $payment->plan_name ?? '-' }}</td>
                    <td>{{ $payment->is_trial ? 'Trial' : 'Regular' }}</td>
                    <td data-order="{{ $payment->amount }}">₹{{ number_format($payment->amount, 2) }}</td>
                    <td data-order="{{ $payment->paid_at?->timestamp }}">{{ $payment->paid_at?->format('d M Y, h:i A') ?? '-' }}</td>
                    <td data-order="{{ $payment->period_end?->timestamp }}">{{ $payment->period_end?->format('d M Y') ?? '-' }}</td>
                    <td>{{ ucfirst($payment->subscription_status ?? '-') }}</td>
                    <td>{{ $payment->auto_renew ? 'On' : 'Off' }}</td>
                    <td>{{ $payment->razorpay_payment_id }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
