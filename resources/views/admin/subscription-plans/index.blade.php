@extends('admin.admin')
@section('content')
@include('admin.clinics.partials.styles')

@php
    $money = fn ($plan) => ($plan->currency === 'INR' ? '₹' : $plan->currency . ' ') . number_format($plan->amount, 2);
@endphp

<div class="container-fluid cm">
    <div class="cm-page-header">
        <div>
            <h1 class="cm-title">Subscription plans</h1>
            <p class="cm-subtitle">Plans clinics buy in the doctor app. Razorpay charges them automatically every billing period.</p>
        </div>
        <div class="cm-header-actions">
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#planCreateModal" @disabled(! $razorpayReady)>
                <i class="bi bi-plus-lg me-1"></i> New plan
            </button>
        </div>
    </div>

    @include('admin.clinics.partials.alerts')

    @unless($razorpayReady)
        <div class="cm-alert cm-alert-error" role="alert">
            <i class="bi bi-exclamation-octagon-fill"></i>
            <div>Razorpay keys are not set on this server (<code>RAZORPAY_KEY</code> and <code>RAZORPAY_SECRET</code> in <code>.env</code>), so new plans can't be created yet.</div>
        </div>
    @endunless

    <div class="cm-stats">
        <div class="cm-stat">
            <span class="cm-stat-icon cm-tone-green"><i class="bi bi-tags"></i></span>
            <div>
                <div class="cm-stat-label">Plans on sale</div>
                <div class="cm-stat-value">{{ number_format($stats['plans_on_sale']) }}</div>
            </div>
        </div>
        <div class="cm-stat">
            <span class="cm-stat-icon cm-tone-teal"><i class="bi bi-hospital"></i></span>
            <div>
                <div class="cm-stat-label">Active subscriptions</div>
                <div class="cm-stat-value">{{ number_format($stats['active_subscribers']) }}</div>
            </div>
        </div>
        <div class="cm-stat">
            <span class="cm-stat-icon cm-tone-blue"><i class="bi bi-arrow-repeat"></i></span>
            <div>
                <div class="cm-stat-label">Renewing automatically</div>
                <div class="cm-stat-value">{{ number_format($stats['renewing']) }}</div>
            </div>
        </div>
    </div>

    <div class="cm-card">
        @if($plans->isEmpty())
            <div class="cm-empty">
                <span class="cm-empty-icon"><i class="bi bi-tags"></i></span>
                <h3>No plans yet</h3>
                <p>Add the first plan; it appears in the doctor app once it's on sale.</p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table cm-table">
                    <thead>
                        <tr>
                            <th>Plan</th>
                            <th>Price</th>
                            <th>Billing</th>
                            <th>Trial</th>
                            <th>Active subscriptions</th>
                            <th>Status</th>
                            <th>Razorpay plan</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($plans as $plan)
                            <tr class="{{ $plan->is_active ? '' : 'cm-row-muted' }}">
                                <td>
                                    <div class="fw-semibold" style="color: var(--cm-ink);">{{ $plan->name }}</div>
                                    @if($plan->description)
                                        <div class="cm-small cm-muted">{{ \Illuminate\Support\Str::limit($plan->description, 80) }}</div>
                                    @endif
                                </td>
                                <td class="cm-nowrap fw-semibold">{{ $money($plan) }}</td>
                                <td class="cm-nowrap">
                                    {{ $plan->billing_label }}
                                    <div class="cm-small cm-muted">{{ $plan->total_count }} {{ $plan->total_count === 1 ? 'cycle' : 'cycles' }}</div>
                                </td>
                                <td class="cm-nowrap">
                                    @if($plan->trial_days > 0)
                                        {{ $plan->trial_days }} days
                                        <div class="cm-small cm-muted">₹{{ number_format($plan->trial_fee, 2) }} upfront</div>
                                    @else
                                        <span class="cm-muted">—</span>
                                    @endif
                                </td>
                                <td>{{ number_format($plan->active_subscribers) }}</td>
                                <td>
                                    @if($plan->is_active)
                                        <span class="cm-badge cm-badge-green cm-badge-dot">On sale</span>
                                    @else
                                        <span class="cm-badge cm-badge-gray cm-badge-dot">Off sale</span>
                                    @endif
                                </td>
                                <td class="cm-small cm-muted cm-nowrap">
                                    {{ $plan->razorpay_plan_id ?? '—' }}
                                    @if($plan->razorpay_mode)
                                        <div>
                                            <span class="cm-badge {{ $plan->razorpay_mode === 'live' ? 'cm-badge-green' : 'cm-badge-amber' }}">{{ ucfirst($plan->razorpay_mode) }}</span>
                                            @if($plan->razorpay_mode !== $razorpayMode)
                                                <span title="The app only offers plans from the Razorpay account whose keys are configured now.">not offered with current keys</span>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#planEditModal{{ $plan->id }}">
                                        <i class="bi bi-pencil me-1"></i> Edit
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- New plan --}}
    <div class="modal fade cm-modal" id="planCreateModal" tabindex="-1" aria-labelledby="planCreateTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route('admin.subscription-plans.store') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="planCreateTitle">New plan</h5>
                        <p class="cm-muted cm-small mb-0">The price and billing period can't be changed later (Razorpay doesn't allow it).</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="plan_name" class="form-label">Name</label>
                        <input type="text" id="plan_name" name="name" class="form-control" maxlength="255" required value="{{ old('name') }}" placeholder="e.g. Clinic Monthly">
                    </div>
                    <div class="mb-3">
                        <label for="plan_description" class="form-label">Description<span class="cm-optional">Optional</span></label>
                        <textarea id="plan_description" name="description" class="form-control" rows="2" maxlength="1000">{{ old('description') }}</textarea>
                    </div>
                    <div class="row g-3">
                        <div class="col-6">
                            <label for="plan_amount" class="form-label">Price</label>
                            <div class="input-group">
                                <span class="input-group-text">₹</span>
                                <input type="number" id="plan_amount" name="amount" class="form-control" min="1" step="0.01" required value="{{ old('amount') }}">
                            </div>
                            <input type="hidden" name="currency" value="INR">
                        </div>
                        <div class="col-6">
                            <label for="plan_period" class="form-label">Bill every</label>
                            <div class="input-group">
                                <input type="number" id="plan_interval" name="interval" class="form-control" min="1" max="12" required value="{{ old('interval', 1) }}" aria-label="How many periods">
                                <select id="plan_period" name="period" class="form-select">
                                    @foreach(['monthly' => 'month(s)', 'yearly' => 'year(s)', 'weekly' => 'week(s)'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('period', 'monthly') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row g-3 mt-0">
                        <div class="col-4">
                            <label for="plan_trial_days" class="form-label">Trial days</label>
                            <input type="number" id="plan_trial_days" name="trial_days" class="form-control" min="0" max="365" value="{{ old('trial_days', 0) }}">
                        </div>
                        <div class="col-4">
                            <label for="plan_trial_fee" class="form-label">Trial fee</label>
                            <div class="input-group">
                                <span class="input-group-text">₹</span>
                                <input type="number" id="plan_trial_fee" name="trial_fee" class="form-control" min="0" step="0.01" value="{{ old('trial_fee', 0) }}">
                            </div>
                        </div>
                        <div class="col-4">
                            <label for="plan_total_count" class="form-label">Billing cycles<span class="cm-optional">Optional</span></label>
                            <input type="number" id="plan_total_count" name="total_count" class="form-control" min="1" max="1000" value="{{ old('total_count') }}" placeholder="about 10 years">
                        </div>
                    </div>
                    <p class="cm-small cm-muted mt-2 mb-0">Trial days count from the clinic's sign-up; the trial fee is charged at checkout and regular billing starts when the trial ends. 0 days = no trial.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create plan</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Edit a plan: name, description and on-sale only --}}
    @foreach($plans as $plan)
        <div class="modal fade cm-modal" id="planEditModal{{ $plan->id }}" tabindex="-1" aria-labelledby="planEditTitle{{ $plan->id }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" action="{{ route('admin.subscription-plans.update', $plan) }}" class="modal-content">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="planEditTitle{{ $plan->id }}">Edit plan</h5>
                            <p class="cm-muted cm-small mb-0">{{ $money($plan) }} · {{ $plan->billing_label }}. For a new price, add a new plan and take this one off sale.</p>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="plan_name_{{ $plan->id }}" class="form-label">Name</label>
                            <input type="text" id="plan_name_{{ $plan->id }}" name="name" class="form-control" maxlength="255" required value="{{ $plan->name }}">
                        </div>
                        <div class="mb-3">
                            <label for="plan_description_{{ $plan->id }}" class="form-label">Description<span class="cm-optional">Optional</span></label>
                            <textarea id="plan_description_{{ $plan->id }}" name="description" class="form-control" rows="2" maxlength="1000">{{ $plan->description }}</textarea>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-4">
                                <label for="plan_trial_days_{{ $plan->id }}" class="form-label">Trial days</label>
                                <input type="number" id="plan_trial_days_{{ $plan->id }}" name="trial_days" class="form-control" min="0" max="365" required value="{{ $plan->trial_days }}">
                            </div>
                            <div class="col-4">
                                <label for="plan_trial_fee_{{ $plan->id }}" class="form-label">Trial fee</label>
                                <div class="input-group">
                                    <span class="input-group-text">₹</span>
                                    <input type="number" id="plan_trial_fee_{{ $plan->id }}" name="trial_fee" class="form-control" min="0" step="0.01" required value="{{ $plan->trial_fee }}">
                                </div>
                            </div>
                            <div class="col-4">
                                <label for="plan_total_count_{{ $plan->id }}" class="form-label">Billing cycles</label>
                                <input type="number" id="plan_total_count_{{ $plan->id }}" name="total_count" class="form-control" min="1" max="1000" required value="{{ $plan->total_count }}">
                            </div>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="plan_active_{{ $plan->id }}" name="is_active" value="1" @checked($plan->is_active)>
                            <label class="form-check-label" for="plan_active_{{ $plan->id }}">On sale in the doctor app</label>
                        </div>
                        <p class="cm-small cm-muted mt-2 mb-0">Taking a plan off sale doesn't stop existing subscriptions; they keep renewing.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
    @endforeach
</div>

@if($errors->any() && old('period'))
    <script>
        // Re-open the "New plan" form after a validation error.
        document.addEventListener('DOMContentLoaded', function () {
            new bootstrap.Modal(document.getElementById('planCreateModal')).show();
        });
    </script>
@endif
@endsection
