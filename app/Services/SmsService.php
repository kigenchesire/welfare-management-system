<?php

namespace App\Services;

use App\Models\Member;
use App\Models\SmsLog;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only place that talks to an SMS gateway. Controllers and services call
 * send()/sendLater(); switching provider only needs a new branch in dispatch().
 *
 * Sending never throws: failures are written to sms_logs so financial
 * operations and case creation are never rolled back because of SMS.
 */
class SmsService
{
    /** One SMS = 160 characters. Longer messages count as several SMS against the limit. */
    public const CHARS_PER_SMS = 160;

    /** How many SMS a message uses: 1-160 characters = 1, 161-320 = 2, ... */
    public static function units(string $message): int
    {
        return max(1, (int) ceil(mb_strlen($message) / self::CHARS_PER_SMS));
    }

    public function config(): array
    {
        // Values saved in System Settings win; .env values are the fallback.
        return [
            'enabled' => Settings::bool('sms_enabled') || (bool) config('services.sms.enabled'),
            'provider' => Settings::get('sms_provider', 'africastalking'),
            'url' => Settings::get('sms_api_url', config('services.sms.url')),
            'username' => Settings::get('sms_username', config('services.sms.username')),
            'key' => Settings::get('sms_api_key', config('services.sms.key')),
            'sender' => Settings::get('sms_sender_id', config('services.sms.sender_id')),
        ];
    }

    public function send(?string $phone, string $message, string $category, ?Member $member = null): ?SmsLog
    {
        try {
            $phone = self::normalizePhone($phone);
            if (! $phone) {
                return null;
            }
            $cfg = $this->config();
            $log = SmsLog::create([
                'member_id' => $member?->id,
                'phone' => $phone,
                'message' => $message,
                'units' => self::units($message),
                'category' => $category,
                'status' => 'pending',
                'provider' => $cfg['provider'],
                'sent_by' => auth()->id(),
            ]);

            if (! $cfg['enabled'] || ! $cfg['url'] || ! $cfg['key']) {
                $log->update(['status' => 'disabled', 'response' => 'SMS sending is disabled or the gateway is not configured.']);

                return $log;
            }

            return $this->deliver($log, $cfg);
        } catch (\Throwable $e) {
            Log::warning('SMS sending failed: '.$e->getMessage());
            if (isset($log)) {
                $log->update(['status' => 'failed', 'response' => mb_substr($e->getMessage(), 0, 2000)]);
            }

            return $log ?? null;
        }
    }

    /**
     * Check the allowance, hand the logged message to the gateway and record the outcome.
     * Never throws.
     */
    private function deliver(SmsLog $log, array $cfg): SmsLog
    {
        try {
            if ($blocked = self::quotaBlockReason($log->units)) {
                $log->update(['status' => 'blocked', 'response' => $blocked]);

                return $log;
            }

            [$ok, $response, $messageId] = $this->dispatch($cfg, $log->phone, $log->message);
            $log->update([
                'status' => $ok ? 'sent' : 'failed',
                'response' => mb_substr((string) $response, 0, 2000),
                'provider_message_id' => $messageId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('SMS sending failed: '.$e->getMessage());
            $log->update(['status' => 'failed', 'response' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        return $log;
    }

    public function gatewayReady(): bool
    {
        $cfg = $this->config();

        return $cfg['enabled'] && $cfg['url'] && $cfg['key'];
    }

    /**
     * Resend every FAILED message (not disabled or blocked ones). They are marked
     * pending at once - so a second click cannot send them twice - and sent after the
     * page has been returned. Each one is updated in place with the new result.
     *
     * @return array{messages: int, units: int}
     */
    public function resendFailed(): array
    {
        $ids = SmsLog::where('status', 'failed')->orderBy('id')->pluck('id')->all();
        if (! $ids) {
            return ['messages' => 0, 'units' => 0];
        }
        $units = (int) SmsLog::whereIn('id', $ids)->sum('units');
        foreach (array_chunk($ids, 500) as $chunk) {
            SmsLog::whereIn('id', $chunk)->where('status', 'failed')
                ->update(['status' => 'pending', 'response' => 'Queued for resending.']);
        }

        app()->terminating(function () use ($ids) {
            @set_time_limit(0);
            $cfg = $this->config();
            foreach (array_chunk($ids, 200) as $chunk) {
                foreach (SmsLog::whereIn('id', $chunk)->where('status', 'pending')->orderBy('id')->get() as $log) {
                    $log->increment('attempts');
                    $this->deliver($log, $cfg);
                }
            }
        });

        return ['messages' => count($ids), 'units' => $units];
    }

    /**
     * Send many messages after the HTTP response has been returned to the user,
     * so creating a case for hundreds of members stays fast.
     *
     * @param array<int, array{0: ?string, 1: string, 2: ?Member}> $messages [phone, text, member]
     */
    public function sendLater(array $messages, string $category): void
    {
        if (! $messages) {
            return;
        }
        $userId = auth()->id();
        $payload = array_map(fn ($m) => [$m[0], $m[1], $m[2]?->id], $messages);

        app()->terminating(function () use ($payload, $category, $userId) {
            @set_time_limit(0);
            if ($userId) {
                auth()->onceUsingId($userId);
            }
            foreach ($payload as [$phone, $text, $memberId]) {
                $this->send($phone, $text, $category, $memberId ? Member::withTrashed()->find($memberId) : null);
            }
        });
    }

    /**
     * The yearly SMS allowance: limit and expiry come from System Settings > SMS Gateway.
     * The SMS year runs for 12 months up to the expiry date (or the calendar year if no
     * expiry date is set). Only messages actually sent count against the limit, and each
     * counts as the number of 160-character SMS it uses.
     */
    public static function quota(): array
    {
        $limit = (int) Settings::get('sms_annual_limit', 0);
        $expiryRaw = Settings::get('sms_year_expiry');
        $expiry = null;
        if ($expiryRaw) {
            try {
                $expiry = \Illuminate\Support\Carbon::parse($expiryRaw)->endOfDay();
            } catch (\Throwable $e) {
                $expiry = null;
            }
        }
        $end = $expiry ?? now()->endOfYear();
        $start = $end->copy()->subYear()->addSecond();
        $sent = SmsLog::where('status', 'sent')->whereBetween('created_at', [$start, $end]);
        $used = (int) (clone $sent)->sum('units');

        return [
            'limit' => $limit,
            'used' => $used,
            'messages' => (clone $sent)->count(),
            'remaining' => $limit > 0 ? max(0, $limit - $used) : null,
            'percent' => $limit > 0 ? min(100, round($used / $limit * 100, 1)) : 0,
            'start' => $start,
            'end' => $end,
            'expiry_set' => (bool) $expiry,
            'expired' => $expiry !== null && now()->greaterThan($expiry),
            'days_left' => $expiry ? max(0, (int) now()->startOfDay()->diffInDays($expiry->copy()->startOfDay(), false)) : null,
        ];
    }

    /** Why a message of $units SMS may not be sent right now, or null when it may. */
    public static function quotaBlockReason(int $units = 1): ?string
    {
        $q = self::quota();
        if ($q['expired']) {
            return 'The SMS year expired on '.$q['end']->format('d M Y').'. Renew the SMS bundle and update the expiry date in System Settings.';
        }
        if ($q['limit'] > 0 && $q['used'] >= $q['limit']) {
            return 'The annual SMS limit of '.number_format($q['limit']).' SMS has been reached.';
        }
        if ($q['limit'] > 0 && $q['used'] + $units > $q['limit']) {
            return 'This message needs '.$units.' SMS but only '.number_format($q['remaining']).' of the annual limit '.($q['remaining'] === 1 ? 'is' : 'are').' left.';
        }

        return null;
    }

    /** Fill a template saved in settings with values. Common group values are added automatically. */
    public static function render(string $templateKey, array $vars = []): string
    {
        $vars += [
            'group' => Settings::get('short_name') ?: Settings::get('group_name'),
            'currency' => Settings::get('currency', 'KES'),
            'paybill' => Settings::get('paybill_number'),
            'account' => Settings::get('account_instructions'),
        ];
        $text = (string) Settings::get($templateKey, '');
        foreach ($vars as $k => $v) {
            $text = str_replace('{'.$k.'}', (string) $v, $text);
        }

        return trim($text);
    }

    /**
     * The format phones are stored and shown in: Kenyan numbers as 07XXXXXXXX / 01XXXXXXXX,
     * foreign numbers kept in international form (+46...). Null when there are no digits.
     */
    public static function localPhone(?string $phone): ?string
    {
        $raw = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '254') && strlen($digits) === 12) {
            return '0'.substr($digits, 3);
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return $digits;
        }
        if (strlen($digits) === 9 && in_array($digits[0], ['7', '1'], true)) {
            return '0'.$digits;
        }

        return (str_starts_with($raw, '+') || strlen($digits) > 10) ? '+'.$digits : $digits;
    }

    /** Convert local numbers (07.., 01..) to international format (+2547..). */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = '254'.substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '254'.$digits;
        }

        return '+'.$digits;
    }

   
    private function dispatch(array $cfg, string $phone, string $message): array
    {
        // TALKSASA CONFIGURATION
        $apiUrl = 'https://bulksms.talksasa.com/api/v3/sms/send';
        $apiKey = '5394|6gGTzaVRXVUQQTL1N7yAleB7f75ymj2oZaca6XVx94731451';
        $senderId = 'TALK-SASA';

        $res = Http::acceptJson()
            ->asJson()
            ->timeout(30)
            ->withToken($apiKey)
            ->post($apiUrl, [
                'recipient' => $phone,
                'sender_id' => $senderId,
                'type'      => 'plain',
                'message'   => $message,
            ]);

        $data = $res->json();

        $ok = $res->successful()
            && is_array($data)
            && ($data['status'] ?? null) === 'success';

        $messageId = data_get($data, 'data.message_id')
            ?? data_get($data, 'data.sms_id')
            ?? data_get($data, 'data.id');

        return [
            $ok,
            $res->body(),
            $messageId,
        ];
    }

    // private function dispatch(array $cfg, string $phone, string $message): array
    // {
    //     if ($cfg['provider'] === 'africastalking') {
    //         $payload = ['username' => $cfg['username'], 'to' => $phone, 'message' => $message];
    //         if ($cfg['sender']) {
    //             $payload['from'] = $cfg['sender'];
    //         }
    //         $res = Http::asForm()->acceptJson()->timeout(20)
    //             ->withHeaders(['apiKey' => $cfg['key']])
    //             ->post($cfg['url'], $payload);
    //         $recipient = $res->json('SMSMessageData.Recipients.0');
    //         $ok = $res->successful() && in_array($recipient['statusCode'] ?? null, [100, 101, 102], true);

    //         return [$ok, $res->body(), $recipient['messageId'] ?? null];
    //     }

    //     // Generic JSON gateway: POST {api_key, username, sender_id, phone, message} with a Bearer token.
    //     $res = Http::acceptJson()->timeout(20)->withToken($cfg['key'])->post($cfg['url'], [
    //         'api_key' => $cfg['key'],
    //         'username' => $cfg['username'],
    //         'sender_id' => $cfg['sender'],
    //         'phone' => $phone,
    //         'message' => $message,
    //     ]);

    //     return [$res->successful(), $res->body(), $res->json('message_id') ?? $res->json('id')];
    // }



}
