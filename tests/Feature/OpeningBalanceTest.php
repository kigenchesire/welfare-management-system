<?php

namespace Tests\Feature;

use App\Services\WalletService;
use Tests\TestCase;

class OpeningBalanceTest extends TestCase
{
    public function test_treasurer_can_set_and_correct_the_opening_balance(): void
    {
        $m = $this->activeMember();
        $treasurer = $this->staff('Treasurer');
        $wallets = app(WalletService::class);

        // Member already has activity: a deposit of 1,000.
        $this->actingAs($treasurer)->post(route('payments.store'), [
            'member_id' => $m->id, 'amount' => 1000, 'payment_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        // Set an opening balance of -600 (owed): current balance moves 1,000 -> 400.
        $this->actingAs($treasurer)->put(route('wallets.opening', $m), ['opening_balance' => -600, 'reason' => 'Owed before joining the system'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertEquals(-600, $wallets->openingBalance($m));
        $this->assertEquals(400, (float) $m->wallet->fresh()->balance);

        // Correct it to 250 in credit: +850 posted, balance 1,250.
        $this->actingAs($treasurer)->put(route('wallets.opening', $m), ['opening_balance' => 250, 'reason' => 'Corrected figure']);
        $this->assertEquals(250, $wallets->openingBalance($m));
        $this->assertEquals(1250, (float) $m->wallet->fresh()->balance);
        $this->assertSame(2, $m->walletTransactions()->where('type', 'opening_balance')->count());

        // Same figure again: nothing posted.
        $this->actingAs($treasurer)->put(route('wallets.opening', $m), ['opening_balance' => '250.00', 'reason' => 'No change']);
        $this->assertSame(2, $m->walletTransactions()->where('type', 'opening_balance')->count());

        // The ledger still adds up, and the change is audited.
        $net = $m->walletTransactions()->get()->sum(fn ($t) => $t->direction === 'credit' ? $t->amount : -$t->amount);
        $this->assertEquals(1250, $net);
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallet.opening_balance_changed', 'auditable_id' => $m->id]);

        $this->actingAs($treasurer)->get(route('wallets.show', $m))->assertOk()->assertSee('Edit opening balance')->assertSee('Opening balance');
    }

    public function test_reason_is_required_and_only_adjusters_can_change_it(): void
    {
        $m = $this->activeMember();
        $this->actingAs($this->staff('Treasurer'))->put(route('wallets.opening', $m), ['opening_balance' => 100])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->staff('Secretary'))->put(route('wallets.opening', $m), ['opening_balance' => 100, 'reason' => 'x'])
            ->assertForbidden();
        $this->actingAs($m->user)->put(route('wallets.opening', $m), ['opening_balance' => 100, 'reason' => 'x'])
            ->assertForbidden();
        $this->assertEquals(0, (float) $m->wallet->fresh()->balance);
    }
}
