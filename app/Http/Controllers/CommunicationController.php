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
