<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\LanetMembersSeeder;
use Tests\TestCase;

class LanetMembersSeederTest extends TestCase
{
    public function test_import_replaces_test_data_and_keeps_admin(): void
    {
        $this->activeMember('Old Test Member');
        $staff = $this->staff('Treasurer');
        $admin = $this->admin();

        $this->seed(LanetMembersSeeder::class);

        $this->assertSame(124, Member::count());
        $this->assertDatabaseMissing('members', ['full_name' => 'Old Test Member']);
        $this->assertNull(User::find($staff->id));
        $this->assertTrue($admin->fresh()->hasRole('Administrator'));
        $this->assertSame(120, User::role('Member')->count());

        // Membership number from the list, phone in 07 format, login = phone / 123456.
        $jude = Member::findOrFail(1);
        $this->assertSame('LWG0001', $jude->member_no);
        $this->assertSame('0721842696', $jude->phone);
        $this->assertSame('0721842696', $jude->user->username);
        $this->assertTrue($jude->user->must_change_password);
        $this->assertNotNull($jude->wallet);
        $this->post('/login', ['login' => '0721842696', 'password' => '123456'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($jude->user);
        auth()->logout();

        // Raw "707244252" on the form becomes 0707244252.
        $this->assertSame('0707244252', Member::findOrFail(25)->phone);

        // Parents and parents-in-law are all "parent"; labels and separators are handled.
        $this->assertSame(
            ['Geoffrey Kihara', 'Jane Njambi', 'John Kamau', 'Jane Muthua'],
            Beneficiary::where('member_id', 2)->where('category', 'parent')->orderBy('id')->pluck('name')->all()
        );
        $this->assertSame(0, Beneficiary::where('category', 'parent_in_law')->count());
        $this->assertDatabaseMissing('beneficiaries', ['name' => 'Samwel Omari']); // marked deceased
        $this->assertDatabaseMissing('beneficiaries', ['name' => 'N/A']);

        // Members without a mobile number are flagged and have no login.
        $flagged = Member::withoutPhone()->get();
        $this->assertCount(4, $flagged);
        $this->assertTrue($flagged->every(fn ($m) => $m->user_id === null && $m->status_reason === Member::NO_PHONE_FLAG));
        $this->actingAs($admin)->get(route('members.index'))->assertOk()->assertSee('no mobile number');

        // New registrations continue after the highest imported number.
        $this->assertSame(135, $this->activeMember()->id);
    }

    public function test_adding_a_phone_to_a_flagged_member_creates_their_login(): void
    {
        $this->seed(LanetMembersSeeder::class);
        $m = Member::findOrFail(4); // John Githu, no phone on the form

        $this->actingAs($this->staff('Secretary'))->put(route('members.update', $m), [
            'full_name' => $m->full_name, 'phone' => '+254 799 000 111', 'registration_date' => $m->registration_date->toDateString(),
        ])->assertRedirect(route('members.show', $m));

        $m->refresh();
        $this->assertSame('0799000111', $m->phone);
        $this->assertNull($m->status_reason);
        $this->assertSame('0799000111', $m->user->username);
        $this->assertTrue($m->user->hasRole('Member'));
        $this->assertDatabaseHas('sms_logs', ['member_id' => $m->id, 'category' => 'credentials']);
    }

    public function test_opening_balances_come_from_the_balances_list(): void
    {
        $this->seed(LanetMembersSeeder::class);

        $this->assertEquals(30200, (float) \App\Models\Wallet::sum('balance'));
        $this->assertSame(124, \App\Models\Wallet::count());
        $this->assertEquals(1250, Member::findOrFail(1)->balance);
        $this->assertEquals(0, Member::findOrFail(4)->balance); // not on the balances list

        $owing = Member::findOrFail(34);
        $this->assertEquals(-2600, $owing->balance);
        $tx = $owing->walletTransactions()->sole();
        $this->assertSame('opening_balance', $tx->type);
        $this->assertSame('debit', $tx->direction);
        $this->assertStringContainsString('registration form no. 51', $tx->description);

        // The next deposit clears what is owed first.
        $this->actingAs($this->admin())->post(route('payments.store'), [
            'member_id' => $owing->id, 'amount' => 3000, 'payment_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertEquals(400, (float) $owing->wallet->fresh()->balance);

        $this->actingAs($this->admin())->get(route('wallets.show', $owing))->assertOk()->assertSee('Opening balance');
        $this->actingAs($owing->user)->get(route('member.wallet'))->assertOk()->assertSee('Opening balance');
    }

    public function test_running_twice_gives_the_same_result(): void
    {
        $this->seed(LanetMembersSeeder::class);
        $first = [Member::count(), User::count(), Beneficiary::count(), Member::max('id')];
        $this->seed(LanetMembersSeeder::class);
        $this->assertSame($first, [Member::count(), User::count(), Beneficiary::count(), Member::max('id')]);
    }
}
