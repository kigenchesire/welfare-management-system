<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\Member;
use App\Models\SmsLog;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\SmsService;
use App\Support\Settings;
use Illuminate\Http\Request;

/** Announcements, internal notifications and SMS logs. */
class CommunicationController extends Controller
{
    // ---------- Notifications (every signed-in user) ----------

    public function notifications(Request $request)
    {
        return view('communication.notifications', [
            'notifications' => AppNotification::where('user_id', $request->user()->id)->latest()->paginate(30),
        ]);
    }

    public function readNotification(Request $request, AppNotification $notification)
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->update(['read_at' => now()]);

        return $notification->url ? redirect($notification->url) : back();
    }

    public function readAll(Request $request)
    {
        AppNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return back()->with('success', 'All notifications marked as read.');
    }

    // ---------- Announcements ----------

    public function announcements()
    {
        return view('communication.announcements', ['announcements' => Announcement::with('creator')->latest()->get()]);
    }

    public function storeAnnouncement(Request $request, SmsService $sms)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string'],
        ]);
        $members = Member::active()->get();
        $announcement = Announcement::create($data + [
            'sent_sms' => $request->boolean('send_sms'),
            'recipients' => $members->count(),
            'created_by' => auth()->id(),
        ]);

        NotificationService::toAllMembers('announcement', $data['title'], $data['body'], route('member.dashboard'));
        NotificationService::toRoles(['Administrator', 'Chairperson', 'Secretary', 'Treasurer'], 'announcement', $data['title'], $data['body']);

        if ($request->boolean('send_sms')) {
            $group = Settings::get('short_name') ?: Settings::get('group_name');
            $sms->sendLater($members->map(fn ($m) => [$m->phone, $group.': '.$data['title'].'. '.$data['body'], $m])->all(), 'announcement');
        }
        AuditLogger::log('announcement.created', $announcement, null, $data + ['sms' => $request->boolean('send_sms')]);

        return back()->with('success', 'Announcement sent to '.$members->count().' member(s).');
    }

    // ---------- SMS ----------

    public function smsLogs(Request $request)
    {
        $logs = SmsLog::with('member')
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('category'), fn ($q, $c) => $q->where('category', $c))
            ->latest()->paginate(50)->withQueryString();

        $quota = SmsService::quota();

        // Monthly cards for the last 12 months: SMS sent (160 characters each), messages, not delivered.
        $from = now()->startOfMonth()->subMonths(11);
        $rows = SmsLog::where('created_at', '>=', $from)->whereIn('status', ['sent', 'failed', 'blocked'])
            ->get(['status', 'units', 'created_at']);
        $months = [];
        for ($d = now()->startOfMonth(); $d->gte($from); $d->subMonth()) {
            $months[$d->format('Y-m')] = ['label' => $d->format('M Y'), 'sms' => 0, 'messages' => 0, 'failed' => 0];
        }
        foreach ($rows as $r) {
            $k = $r->created_at->format('Y-m');
            if (! isset($months[$k])) {
                continue;
            }
            if ($r->status === 'sent') {
                $months[$k]['sms'] += $r->units;
                $months[$k]['messages']++;
            } else {
                $months[$k]['failed']++;
            }
        }

        $byCategory = SmsLog::where('status', 'sent')->whereBetween('created_at', [$quota['start'], $quota['end']])
            ->selectRaw('category, SUM(units) as total')->groupBy('category')->orderByDesc('total')->pluck('total', 'category');

        $failed = SmsLog::where('status', 'failed')->selectRaw('COUNT(*) as messages, COALESCE(SUM(units), 0) as sms')->first();

        return view('communication.sms-logs', compact('logs', 'quota', 'months', 'byCategory', 'failed'));
    }

    /** One message to one member, from the "Send SMS" pop-up. */
    public function sendSingle(Request $request, SmsService $sms)
    {
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'message' => ['required', 'string', 'max:480'],
        ], ['member_id.required' => 'Choose the member to send the SMS to.']);

        $member = Member::findOrFail($data['member_id']);
        $text = trim(preg_replace("/[ \t]+/", ' ', $data['message']));
        if (! $member->phone) {
            return back()->withInput()->with('error', $member->full_name.' has no mobile number. Add one on their profile first.');
        }
        if (! $sms->gatewayReady()) {
            return back()->withInput()->with('error', 'SMS sending is disabled or the gateway is not configured. Nothing was sent.');
        }
        if ($blocked = SmsService::quotaBlockReason(SmsService::units($text))) {
            return back()->withInput()->with('error', $blocked.' Nothing was sent.');
        }

        $log = $sms->send($member->phone, $text, 'direct', $member);
        AuditLogger::log('sms.direct', $member, null, ['sms_log_id' => $log?->id, 'units' => $log?->units, 'status' => $log?->status]);

        if ($log && $log->status === 'sent') {
            return back()->with('success', 'SMS sent to '.$member->full_name.' ('.$member->phone.'), using '.$log->units.' SMS.');
        }

        return back()->withInput()->with('error', 'The SMS to '.$member->full_name.' was not sent ('.($log->status ?? 'invalid number').'). '
            .($log?->status === 'failed' ? 'It is listed as failed in SMS Logs and can be resent from there.' : ''));
    }

    // ---------- SMS to members by wallet balance ----------

    /** Live count for the "SMS by wallet balance" pop-up: who matches, who will receive it and how many SMS it uses. */
    public function balancePreview(Request $request)
    {
        $f = $this->balanceFilter($request);
        $members = $this->membersByBalance($f);
        $summary = $this->balanceSummary($members, $f['message'] ?? null);
        $quota = SmsService::quota();
        $first = $members->first(fn ($m) => $m->phone);

        return response()->json($summary + [
            'range' => $this->rangeLabel($f),
            'remaining' => $quota['limit'] > 0 ? $quota['remaining'] : null,
            'example' => $first && ! empty($f['message']) ? $this->personalise($f['message'], $first) : null,
            'list' => $members->take(300)->map(fn ($m) => [
                'name' => $m->full_name,
                'member_no' => $m->member_no,
                'phone' => $m->phone,
                'balance' => money($m->wallet_balance),
                'negative' => (float) $m->wallet_balance < 0,
            ])->values(),
        ]);
    }

    /** Send one (personalised) SMS to every active member whose wallet balance is in the chosen range. */
    public function sendByBalance(Request $request, SmsService $sms)
    {
        $f = $this->balanceFilter($request, true);
        $members = $this->membersByBalance($f);
        $summary = $this->balanceSummary($members, $f['message']);
        $range = $this->rangeLabel($f);

        if (! $summary['recipients']) {
            return back()->withInput()->with('error', 'No active member with a mobile number has a wallet balance '.$range.'. Nothing was sent.');
        }
        if (! $sms->gatewayReady()) {
            return back()->withInput()->with('error', 'SMS sending is disabled or the gateway is not configured. Nothing was sent.');
        }
        if ($blocked = SmsService::quotaBlockReason($summary['sms'])) {
            return back()->withInput()->with('error', 'This needs '.number_format($summary['sms']).' SMS. '.$blocked.' Nothing was sent.');
        }

        $messages = $members->filter(fn ($m) => $m->phone)
            ->map(fn ($m) => [$m->phone, $this->personalise($f['message'], $m), $m])->values()->all();
        $sms->sendLater($messages, 'balance');

        AuditLogger::log('sms.by_balance', null, null, [
            'range' => $range, 'mode' => $f['mode'], 'min' => $f['min'] ?? null, 'max' => $f['max'] ?? null,
            'recipients' => $summary['recipients'], 'sms' => $summary['sms'], 'message' => $f['message'],
        ]);

        return back()->with('success', 'Sending '.number_format($summary['recipients']).' message(s) ('.number_format($summary['sms']).' SMS) to members with a balance '.$range.'.'
            .($summary['no_phone'] ? ' '.$summary['no_phone'].' matching member(s) have no mobile number and were skipped.' : '')
            .' They appear in the log below within a minute.');
    }

    /** The filter from the pop-up: below X, between X and Y, above X, or every active member. */
    private function balanceFilter(Request $request, bool $needMessage = false): array
    {
        $data = $request->validate([
            'mode' => ['required', 'in:below,between,above,all'],
            'min' => ['nullable', 'numeric', 'required_if:mode,between,above'],
            'max' => ['nullable', 'numeric', 'required_if:mode,below,between'],
            'message' => [$needMessage ? 'required' : 'nullable', 'string', 'max:480'],
        ], [
            'min.required_if' => 'Enter the lower amount.',
            'max.required_if' => 'Enter the upper amount.',
            'message.required' => 'Type the message to send.',
        ]);
        if ($data['mode'] === 'between' && (float) $data['min'] > (float) $data['max']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['max' => 'The upper amount must be the same as or more than the lower amount.']);
        }
        if (isset($data['message'])) {
            $data['message'] = trim(preg_replace("/[ \t]+/", ' ', $data['message']));
        }

        return $data;
    }

    /**
     * Active members whose wallet balance matches. A member without a wallet counts as 0.
     * below = less than the amount; between = from the lower to the upper amount (both included); above = more than the amount.
     */
    private function membersByBalance(array $f): \Illuminate\Support\Collection
    {
        $bal = 'COALESCE(wallets.balance, 0)';

        return Member::query()
            ->leftJoin('wallets', 'wallets.member_id', '=', 'members.id')
            ->where('members.status', 'active')
            ->select('members.*', \Illuminate\Support\Facades\DB::raw($bal.' as wallet_balance'))
            ->when($f['mode'] === 'below', fn ($q) => $q->whereRaw($bal.' < ?', [(float) $f['max']]))
            ->when($f['mode'] === 'between', fn ($q) => $q->whereRaw($bal.' BETWEEN ? AND ?', [(float) $f['min'], (float) $f['max']]))
            ->when($f['mode'] === 'above', fn ($q) => $q->whereRaw($bal.' > ?', [(float) $f['min']]))
            ->orderBy('wallet_balance')->orderBy('members.full_name')
            ->get();
    }

    private function balanceSummary(\Illuminate\Support\Collection $members, ?string $message): array
    {
        $withPhone = $members->filter(fn ($m) => $m->phone);

        return [
            'members' => $members->count(),
            'recipients' => $withPhone->count(),
            'no_phone' => $members->count() - $withPhone->count(),
            'sms' => $message ? (int) $withPhone->sum(fn ($m) => SmsService::units($this->personalise($message, $m))) : $withPhone->count(),
        ];
    }

    /** Fill in {first_name}, {name}, {balance} and {member_no} for one member. */
    private function personalise(string $template, Member $m): string
    {
        return trim(strtr($template, [
            '{first_name}' => \Illuminate\Support\Str::before(trim($m->full_name), ' '),
            '{name}' => $m->full_name,
            '{balance}' => money($m->wallet_balance ?? $m->balance),
            '{member_no}' => (string) $m->member_no,
        ]));
    }

    private function rangeLabel(array $f): string
    {
        return match ($f['mode']) {
            'below' => 'below '.money($f['max']),
            'between' => 'between '.money($f['min']).' and '.money($f['max']),
            'above' => 'above '.money($f['min']),
            default => 'of any amount',
        };
    }

    /** Resend every failed message (disabled and blocked ones are left alone). */
    public function resendFailed(SmsService $sms)
    {
        if (! $sms->gatewayReady()) {
            return back()->with('error', 'SMS sending is disabled or the gateway is not configured, so nothing was resent.');
        }
        if ($blocked = SmsService::quotaBlockReason()) {
            return back()->with('error', $blocked.' Nothing was resent.');
        }

        $queued = $sms->resendFailed();
        if (! $queued['messages']) {
            return back()->with('success', 'There are no failed messages to resend.');
        }
        AuditLogger::log('sms.resend_failed', null, null, $queued);

        return back()->with('success', 'Resending '.number_format($queued['messages']).' failed message(s) ('.number_format($queued['units']).' SMS). '
            .'They show as "Pending" until the gateway answers - refresh in a minute to see the results.');
    }

    public function testSms(Request $request, SmsService $sms)
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $log = $sms->send($data['phone'], 'Test message from '.Settings::get('group_name').'.', 'test');

        return back()->with($log && $log->status === 'sent' ? 'success' : 'error',
            'Test SMS status: '.($log->status ?? 'invalid number').($log && $log->status !== 'sent' ? ' - '.$log->response : ''));
    }
}
