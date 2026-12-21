<?php

namespace Tests\Feature;

use Tests\TestCase;

class UserLoginReportTest extends TestCase
{
    public function test_report_shows_who_has_and_has_not_signed_in(): void
    {
        $active = $this->activeMember('Alice Signedin');
        $never = $this->activeMember('Bob Neverin');

        // Alice signs in twice.
        foreach ([1, 2] as $i) {
            $this->post('/login', ['login' => $active->phone, 'password' => '123456'])->assertRedirect(route('dashboard'));
            $this->post('/logout');
        }

        $admin = $this->admin();
        $page = $this->actingAs($admin)->get(route('reports.show', 'user-logins'))->assertOk()
            ->assertSee('Never signed in')->assertSee('Have signed in')
            ->assertSee('Alice Signedin')->assertSee('Bob Neverin');

        // Filters (checked on the report rows: names also appear in the admin's notifications menu).
        $names = fn (array $q) => collect(app(\App\Services\ReportService::class)->build('user-logins', new \Illuminate\Http\Request($q))['rows'])->pluck(0)->all();
        $this->assertContains('Bob Neverin', $names(['access' => 'never']));
        $this->assertNotContains('Alice Signedin', $names(['access' => 'never']));
        $this->assertSame(['Alice Signedin'], $names(['access' => 'logged_in', 'role' => 'Member']));
        $this->actingAs($admin)->get(route('reports.show', ['user-logins', 'access' => 'never']))->assertOk();

        $report = app(\App\Services\ReportService::class)->build('user-logins', new \Illuminate\Http\Request(['role' => 'Member']));
        $alice = collect($report['rows'])->firstWhere(0, 'Alice Signedin');
        $this->assertSame('Yes', $alice[5]);
        $this->assertSame('2', $alice[6]);
        $bob = collect($report['rows'])->firstWhere(0, 'Bob Neverin');
        $this->assertSame('Never', $bob[5]);
        $this->assertSame('0', $bob[6]);
        $this->assertSame('2', $report['summary'][0][1]);   // two member accounts
        $this->assertSame('1', $report['summary'][2][1]);   // one never signed in

        // Exports work and the Secretary (member reports) can see it; a member cannot.
        $this->actingAs($admin)->get(route('reports.show', ['user-logins', 'export' => 'pdf']))->assertOk();
        $this->actingAs($admin)->get(route('reports.show', ['user-logins', 'export' => 'excel']))->assertOk();
        $this->actingAs($this->staff('Secretary'))->get(route('reports.show', 'user-logins'))->assertOk();
        $this->actingAs($never->user)->get(route('reports.show', 'user-logins'))->assertForbidden();
    }
}
