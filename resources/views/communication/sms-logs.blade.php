@extends('layouts.app')
@section('title', 'SMS logs')

@section('content')
@unless(\App\Support\Settings::bool('sms_enabled'))
    <div class="alert alert-warning">SMS sending is currently disabled. Messages are logged with status "disabled". Configure the gateway in System Settings &rsaquo; SMS Gateway.</div>
@endunless
@if($block = \App\Services\SmsService::quotaBlockReason())
    <div class="alert alert-danger">{{ $block }} New messages are logged with status "blocked" and are not sent.</div>
@endif

{{-- Annual SMS allowance --}}
<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Annual limit', 'value' => $quota['limit'] > 0 ? number_format($quota['limit']) : 'No limit', 'hint' => 'messages per SMS year'])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Sent this SMS year', 'value' => number_format($quota['used']), 'hint' => $quota['start']->format('d M Y').' - '.$quota['end']->format('d M Y')])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Remaining', 'value' => $quota['remaining'] === null ? '-' : number_format($quota['remaining']), 'class' => ($quota['remaining'] !== null && $quota['remaining'] <= max(1, $quota['limit'] * 0.1)) ? 'text-danger' : 'text-brand'])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'SMS year expires', 'value' => $quota['expiry_set'] ? $quota['end']->format('d M Y') : 'Not set', 'class' => $quota['expired'] ? 'text-danger' : '', 'hint' => $quota['expiry_set'] ? ($quota['expired'] ? 'Expired - renew the bundle' : $quota['days_left'].' day(s) left') : 'Set it in System Settings &rsaquo; SMS Gateway'])</div>
</div>
@if($quota['limit'] > 0)
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex justify-content-between small mb-1">
                <span class="fw-semibold">Allowance used</span>
                <span>{{ number_format($quota['used']) }} / {{ number_format($quota['limit']) }} ({{ $quota['percent'] }}%)</span>
            </div>
            <div class="progress" style="height: 10px;">
                <div class="progress-bar {{ $quota['percent'] >= 90 ? 'bg-danger' : ($quota['percent'] >= 75 ? 'bg-warning' : 'bg-brand') }}" style="width: {{ $quota['percent'] }}%"></div>
            </div>
            @if($byCategory->count())
                <div class="d-flex flex-wrap gap-2 mt-3">
                    @foreach($byCategory as $cat => $total)
                        <span class="badge text-bg-light border fw-normal">{{ ucfirst(str_replace('_', ' ', $cat)) }}: <strong>{{ number_format($total) }}</strong></span>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
@endif

{{-- Sent SMS over time --}}
<h2 class="h6 fw-semibold mb-2">Sent SMS by month</h2>
<div class="row g-2 mb-4">
    @foreach($months as $m)
        <div class="col-6 col-md-4 col-lg-2">
            <div class="card h-100 sms-month-card">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">{{ $m['label'] }}</div>
                    <div class="fs-5 fw-bold {{ $m['sent'] ? 'text-brand' : 'text-muted' }}">{{ number_format($m['sent']) }}</div>
                    <div class="small {{ $m['failed'] ? 'text-danger' : 'text-muted' }}">{{ $m['failed'] }} not delivered</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<h2 class="h6 fw-semibold mb-2">Message log</h2>
<div class="card">
    <div class="card-body border-bottom">
        <form class="row g-2" method="GET">
            <div class="col-auto">
                <select name="status" class="form-select">
                    <option value="">All statuses</option>
                    @foreach(['sent', 'failed', 'blocked', 'pending', 'disabled'] as $st)
                        <option value="{{ $st }}" @selected(request('status') === $st)>{{ ucfirst($st) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <select name="category" class="form-select">
                    <option value="">All types</option>
                    @foreach(['case', 'invoice', 'payment', 'low_balance', 'announcement', 'credentials', 'registration', 'test'] as $c)
                        <option value="{{ $c }}" @selected(request('category') === $c)>{{ ucfirst(str_replace('_', ' ', $c)) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto"><button class="btn btn-primary">Filter</button></div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table mb-0">
            <thead><tr><th>Date</th><th>Phone</th><th>Member</th><th>Type</th><th>Message</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($logs as $l)
                <tr>
                    <td class="text-nowrap small">{{ $l->created_at->format('d M Y H:i') }}</td>
                    <td class="small">{{ $l->phone }}</td>
                    <td class="small">{{ $l->member?->full_name }}</td>
                    <td class="small">{{ ucfirst(str_replace('_', ' ', $l->category)) }}</td>
                    <td class="small" style="max-width: 380px;">{{ $l->message }}</td>
                    <td><span class="badge {{ status_badge($l->status) }}" title="{{ $l->response }}">{{ ucfirst($l->status) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-state">No SMS messages logged.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($logs->hasPages())<div class="card-footer bg-white">{{ $logs->links() }}</div>@endif
</div>
@endsection
