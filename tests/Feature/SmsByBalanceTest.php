<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\SmsLog;
use App\Models\Wallet;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsByBalanceTest extends TestCase
{
    /** @return array<string, Member> */
    private function membersWithBalances(): array
    {
        $set = fn (Member $m, float $b) => Wallet::updateOrCreate(['member_id' => $m->id], ['balance' => $b]);
        $out = [];
        foreach (['Owing Otieno' => -200, 'Zero Wanjiku' => 0, 'Low Kamau' => 1000, 'Exact Njeri' => 1050, 'High Mwangi' => 2000] as $name => $bal) {
            $out[$name] = $this->activeMember($name);
            $set($out[$name], $bal);
        }
        $out['NoPhone Achieng'] = $this->activeMember('NoPhone Achieng');
        $set($out['NoPhone Achieng'], 500);
        $out['NoPhone Achieng']->forceFill(['phone' => null])->save();

        $out['Suspended Kiptoo'] = $this->activeMember('Suspended Kiptoo');
        $set($out['Suspended Kiptoo'], 100);
        $out['Suspended Kiptoo']->forceFill(['status' => 'suspended'])->save();

        return $out;
    }

    private function enableSms(): void
    {
        Settings::set('sms_enabled', '1');
        Settings::set('sms_api_url', 'https://sms.test/send');
        Settings::set('sms_api_key', 'key');
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['message_id' => 'x']])]);
    }

    private function preview(array $q)
    {
        return $this->actingAs($this->staff('Treasurer'))->getJson(route('sms.balance.preview', $q));
    }

    public function test_preview_counts_members_in_each_range(): void
    {
        $this->membersWithBalances();

        // Below 1,050: -200, 0, 1,000 and the member without a phone (500). Suspended members are left out.
        $this->preview(['mode' => 'below', 'max' => 1050])->assertOk()
            ->assertJson(['members' => 4, 'recipients' => 3, 'no_phone' => 1, 'sms' => 3]);

        // Between 1,050 and 2,000 includes both ends.
        $this->preview(['mode' => 'between', 'min' => 1050, 'max' => 2000])->assertOk()
            ->assertJson(['members' => 2, 'recipients' => 2]);

        $this->preview(['mode' => 'above', 'min' => 1050])->assertOk()->assertJson(['members' => 1, 'recipients' => 1]);
        $this->preview(['mode' => 'below', 'max' => 0])->assertOk()->assertJson(['members' => 1]);
        $this->preview(['mode' => 'all'])->assertOk()->assertJson(['members' => 6, 'recipients' => 5]);

        // A personalised message is counted per member: a 150-character message plus the name goes over 160.
        $r = $this->preview(['mode' => 'below', 'max' => 1050, 'message' => '{name} '.str_repeat('a', 150)])->assertOk();
        // "Owing Otieno " and "Zero Wanjiku " take it to 163 characters (2 SMS each); "Low Kamau " to exactly 160 (1 SMS).
        $this->assertSame(5, $r->json('sms'));
        $this->assertStringStartsWith('Owing Otieno ', $r->json('example'));

        // Bad ranges are refused.
        $this->preview(['mode' => 'between', 'min' => 2000, 'max' => 1000])->assertStatus(422)->assertJsonValidationErrors('max');
        $this->preview(['mode' => 'below'])->assertStatus(422)->assertJsonValidationErrors('max');
    }

    public function test_sends_personalised_sms_to_members_below_an_amount(): void
    {
        $m = $this->membersWithBalances();
        $this->enableSms();

        $this->actingAs($this->staff('Secretary'))->get(route('sms.logs'))->assertOk()->assertSee('SMS by balance');

        $this->actingAs($this->staff('Secretary'))->post(route('sms.balance.send'), [
            'mode' => 'below', 'max' => 1050, 'min' => '',
            'message' => 'Dear {first_name}, your balance is {balance}.',
        ])->assertSessionHas('success');

        $logs = SmsLog::where('category', 'balance')->get();
        $this->assertCount(3, $logs);
        $this->assertEqualsCanonicalizing(
            [$m['Owing Otieno']->id, $m['Zero Wanjiku']->id, $m['Low Kamau']->id],
            $logs->pluck('member_id')->all()
        );
        $this->assertSame('Dear Owing, your balance is KES -200.00.', $logs->firstWhere('member_id', $m['Owing Otieno']->id)->message);
        $this->assertTrue($logs->every(fn ($l) => $l->status === 'sent'));
        Http::assertSentCount(3);
    }

    public function test_send_is_refused_when_the_allowance_is_too_small_or_gateway_off(): void
    {
        $this->membersWithBalances();
        $admin = $this->admin();
        $data = ['mode' => 'below', 'max' => 1050, 'message' => 'Hello'];

        // Gateway off.
        $this->actingAs($admin)->post(route('sms.balance.send'), $data)->assertSessionHas('error');

        // Needs 3 SMS, only 2 allowed.
        $this->enableSms();
        Settings::set('sms_annual_limit', '2');
        $this->actingAs($admin)->post(route('sms.balance.send'), $data)->assertSessionHas('error');

        // Nobody in range.
        Settings::set('sms_annual_limit', '0');
        $this->actingAs($admin)->post(route('sms.balance.send'), ['mode' => 'above', 'min' => 1000000, 'message' => 'Hi'])->assertSessionHas('error');

        // A message is required.
        $this->actingAs($admin)->post(route('sms.balance.send'), ['mode' => 'all'])->assertSessionHasErrors('message');

        Http::assertNothingSent();
        $this->assertSame(0, SmsLog::where('category', 'balance')->count());
    }

    public function test_only_permitted_roles_can_use_it(): void
    {
        $m = $this->activeMember();
        $this->actingAs($this->staff('Chairperson'))->getJson(route('sms.balance.preview', ['mode' => 'all']))->assertForbidden();
        $this->actingAs($this->staff('Chairperson'))->post(route('sms.balance.send'), ['mode' => 'all', 'message' => 'x'])->assertForbidden();
        $this->actingAs($m->user)->post(route('sms.balance.send'), ['mode' => 'all', 'message' => 'x'])->assertForbidden();
    }
}
