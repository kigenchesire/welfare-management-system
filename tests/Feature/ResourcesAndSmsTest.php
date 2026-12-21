<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Payment;
use App\Models\SmsLog;
use App\Services\SmsService;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResourcesAndSmsTest extends TestCase
{
    public function test_deposit_without_reference_uses_receipt_number(): void
    {
        $m = $this->activeMember();
        foreach ([1, 2] as $i) {
            $this->actingAs($this->staff('Treasurer'))->post(route('payments.store'), [
                'member_id' => $m->id, 'amount' => 500, 'payment_date' => now()->toDateString(),
            ])->assertSessionHasNoErrors();
        }
        $payments = Payment::orderBy('id')->get();
        $this->assertCount(2, $payments);
        foreach ($payments as $p) {
            $this->assertSame($p->receipt_no, $p->reference);
        }
        $this->assertEquals(1000, (float) $m->wallet->fresh()->balance);
    }

    private function enableSms(): void
    {
        Settings::set('sms_enabled', '1');
        Settings::set('sms_api_url', 'https://sms.test/send');
        Settings::set('sms_api_key', 'key');
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['message_id' => 'x']])]);
    }

    public function test_sms_is_blocked_when_annual_limit_is_reached(): void
    {
        $this->enableSms();
        Settings::set('sms_annual_limit', '2');
        $sms = app(SmsService::class);

        $this->assertSame('sent', $sms->send('0711000001', 'One', 'test')->status);
        $this->assertSame('sent', $sms->send('0711000002', 'Two', 'test')->status);
        $third = $sms->send('0711000003', 'Three', 'test');
        $this->assertSame('blocked', $third->status);
        Http::assertSentCount(2);

        $q = SmsService::quota();
        $this->assertSame(2, $q['used']);
        $this->assertSame(0, $q['remaining']);
    }

    public function test_sms_is_blocked_after_expiry_date(): void
    {
        $this->enableSms();
        Settings::set('sms_year_expiry', now()->subDay()->toDateString());
        $this->assertSame('blocked', app(SmsService::class)->send('0711000001', 'Hi', 'test')->status);
        Http::assertNothingSent();

        Settings::set('sms_year_expiry', now()->addMonth()->toDateString());
        $this->assertSame('sent', app(SmsService::class)->send('0711000001', 'Hi', 'test')->status);
    }

    public function test_long_messages_count_as_several_sms(): void
    {
        $this->assertSame(1, SmsService::units(str_repeat('a', 160)));
        $this->assertSame(2, SmsService::units(str_repeat('a', 161)));
        $this->assertSame(3, SmsService::units(str_repeat('a', 321)));

        $this->enableSms();
        Settings::set('sms_annual_limit', '3');
        $sms = app(SmsService::class);

        $this->assertSame('sent', $sms->send('0711000001', str_repeat('a', 200), 'test')->status); // 2 SMS
        $this->assertSame(2, SmsService::quota()['used']);
        $this->assertSame(1, SmsService::quota()['messages']);

        // Another 2-SMS message does not fit in the 1 SMS left; a short one does.
        $this->assertSame('blocked', $sms->send('0711000002', str_repeat('b', 200), 'test')->status);
        $this->assertSame('sent', $sms->send('0711000003', 'Short', 'test')->status);
        $this->assertSame(3, SmsService::quota()['used']);
        Http::assertSentCount(2);
    }

    public function test_resend_failed_retries_only_failed_messages(): void
    {
        $failed = SmsLog::create(['phone' => '+254711000001', 'message' => str_repeat('x', 170), 'units' => 2, 'category' => 'test', 'status' => 'failed', 'provider' => 'talksasa']);
        $disabled = SmsLog::create(['phone' => '+254711000002', 'message' => 'Hi', 'category' => 'test', 'status' => 'disabled', 'provider' => 'talksasa']);
        $blocked = SmsLog::create(['phone' => '+254711000003', 'message' => 'Hi', 'category' => 'test', 'status' => 'blocked', 'provider' => 'talksasa']);

        // Gateway off: nothing is touched.
        $this->actingAs($this->admin())->post(route('sms.resend-failed'))->assertSessionHas('error');
        $this->assertSame('failed', $failed->fresh()->status);

        $this->enableSms();
        $this->actingAs($this->admin())->get(route('sms.logs'))->assertOk()->assertSee('Resend 1 failed');
        $this->actingAs($this->admin())->post(route('sms.resend-failed'))->assertSessionHas('success');

        $this->assertSame('sent', $failed->fresh()->status);
        $this->assertSame(2, $failed->fresh()->attempts);
        $this->assertSame('disabled', $disabled->fresh()->status);
        $this->assertSame('blocked', $blocked->fresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['recipient'] === '+254711000001');

        // Roles without the permission cannot resend.
        $this->actingAs($this->staff('Chairperson'))->post(route('sms.resend-failed'))->assertForbidden();
    }

    public function test_send_a_single_sms_to_one_member(): void
    {
        $m = $this->activeMember('Jane Wanjiru');
        $secretary = $this->staff('Secretary');

        $this->actingAs($secretary)->get(route('members.show', $m))->assertOk()->assertSee('Send SMS')->assertSee('Dear Jane, ');
        $this->actingAs($secretary)->get(route('sms.logs'))->assertOk()->assertSee('sendSmsModal');

        // Gateway off: refused, nothing logged.
        $this->actingAs($secretary)->post(route('sms.send'), ['member_id' => $m->id, 'message' => 'Hello'])->assertSessionHas('error');
        $this->assertSame(0, SmsLog::where('category', 'direct')->count());

        $this->enableSms();
        $text = 'Dear Jane, '.str_repeat('please remember the meeting on Saturday. ', 5); // over 160 characters
        $this->actingAs($secretary)->post(route('sms.send'), ['member_id' => $m->id, 'message' => $text])
            ->assertSessionHas('success');
        $log = SmsLog::where('category', 'direct')->sole();
        $this->assertSame('sent', $log->status);
        $this->assertSame($m->id, $log->member_id);
        $this->assertSame(2, $log->units);
        Http::assertSent(fn ($r) => $r['recipient'] === SmsService::normalizePhone($m->phone));

        // Too long, no member, or no permission.
        $this->actingAs($secretary)->post(route('sms.send'), ['member_id' => $m->id, 'message' => str_repeat('a', 481)])->assertSessionHasErrors('message');
        $this->actingAs($secretary)->post(route('sms.send'), ['message' => 'Hi'])->assertSessionHasErrors('member_id');
        $this->actingAs($this->staff('Chairperson'))->post(route('sms.send'), ['member_id' => $m->id, 'message' => 'Hi'])->assertForbidden();
        $this->actingAs($m->user)->post(route('sms.send'), ['member_id' => $m->id, 'message' => 'Hi'])->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_single_sms_needs_a_phone_number(): void
    {
        $m = $this->activeMember();
        $m->forceFill(['phone' => null])->save();
        $this->enableSms();

        $this->actingAs($this->admin())->post(route('sms.send'), ['member_id' => $m->id, 'message' => 'Hello'])
            ->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_sms_logs_page_shows_usage_cards(): void
    {
        SmsLog::create(['phone' => '+254711000001', 'message' => 'x', 'category' => 'test', 'status' => 'sent', 'provider' => 'africastalking']);
        $this->actingAs($this->admin())->get(route('sms.logs'))->assertOk()
            ->assertSee('Annual limit')->assertSee('5,000')->assertSee('Sent SMS by month');
    }

    public function test_chairperson_uploads_and_every_member_can_read_resources(): void
    {
        Storage::fake('local');
        $chair = $this->staff('Chairperson');

        $this->actingAs($chair)->post(route('resources.store'), [
            'title' => 'Group Constitution', 'category' => 'constitution',
            'file' => UploadedFile::fake()->create('constitution.pdf', 120, 'application/pdf'),
        ])->assertRedirect(route('resources.index'))->assertSessionHasNoErrors();
        $doc = Document::firstOrFail();
        Storage::disk('local')->assertExists($doc->path);

        // Not a PDF: refused.
        $this->actingAs($chair)->post(route('resources.store'), [
            'title' => 'Photo', 'category' => 'other', 'file' => UploadedFile::fake()->image('x.jpg'),
        ])->assertSessionHasErrors('file');

        $member = $this->activeMember();
        $this->actingAs($member->user)->get(route('resources.index'))->assertOk()->assertSee('Group Constitution');
        $this->actingAs($member->user)->get(route('resources.show', $doc))->assertOk();
        $this->actingAs($member->user)->post(route('resources.store'), ['title' => 'X', 'category' => 'other'])->assertForbidden();
        $this->actingAs($member->user)->delete(route('resources.destroy', $doc))->assertForbidden();

        $this->actingAs($member->user)->get(route('resources.index'))->assertDontSee('Upload document');
        $this->actingAs($this->admin())->get(route('resources.index'))->assertOk()->assertSee('Upload document');
        $this->actingAs($this->admin())->delete(route('resources.destroy', $doc))->assertRedirect();
        $this->assertSame(0, Document::count());
        Storage::disk('local')->assertMissing($doc->path);
    }

    public function test_resources_require_sign_in(): void
    {
        $this->get(route('resources.index'))->assertRedirect(route('login'));
    }
}
