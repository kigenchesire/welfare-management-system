<?php

namespace Database\Seeders;

use App\Models\Beneficiary;
use App\Models\Member;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\SmsService;
use App\Support\Settings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Loads the real Lanet Welfare member list and removes all test data.
 *
 *     php artisan migrate --force
 *     php artisan db:seed --class=LanetMembersSeeder --force
 *
 * Running it again gives the same result: everything below is cleared and the
 * members are loaded fresh from database/seeders/data/lanet_welfare_members.json.
 *
 * Cleared: members, beneficiaries, wallets, invoices, payments, welfare cases,
 * disbursements, office transactions, adjustments, notifications, announcements,
 * SMS logs, audit logs and every user account except Administrators.
 * Kept: Administrator logins, roles & permissions, System Settings, website
 * content, resource documents and the office account itself.
 *
 * Each member:
 * - gets the membership number from the list (id = number, so LWG0001 = no. 1)
 * - phone stored as 07XXXXXXXX; login username = that phone, password 123456
 *   (they are asked to change it at first sign-in)
 * - with no mobile number: kept as an active member with no login, flagged
 *   "No mobile number". Adding a phone (Edit member) creates the login.
 * - parents and parents-in-law are all recorded as "Parent" for now.
 * - opening wallet balance = actual_balance_kes from the Oct 2026 balances list,
 *   posted as an "Opening balance" ledger entry that also records the form number
 *   and the name on the balances list. Negative = the member owes; their next
 *   deposit clears it first. Members not on the balances list start at 0.
 * - membership numbers are the ones on the list; new members continue after the highest.
 * - no SMS is sent.
 */
class LanetMembersSeeder extends Seeder
{
    public const DATA_FILE = 'seeders/data/lanet_welfare_members.json';

    /** Test data tables emptied before the import. */
    private const WIPE = [
        'beneficiaries', 'wallet_transactions', 'wallets', 'case_disbursements', 'invoices', 'payments',
        'welfare_cases', 'financial_adjustments', 'office_transactions', 'notifications', 'announcements',
        'sms_logs', 'audit_logs', 'members', 'password_reset_tokens', 'personal_access_tokens',
    ];

    /** Values on the forms that mean "nobody". */
    private const EMPTY_VALUES = ['', '-', 'none', 'n/a', 'na', 'nil', 'no', 'single', 'deceased', "none given ('no')", 'none given'];

    private array $skippedDeceased = [];

    public function run(): void
    {
        $rows = $this->loadRows();

        if (! $this->confirmWipe()) {
            $this->command?->warn('Nothing was changed.');

            return;
        }

        // Roles, permissions, settings and the admin account must exist first.
        $this->call(DatabaseSeeder::class);

        $this->wipe();

        $admin = User::role('Administrator')->orderBy('id')->first();
        if ($admin) {
            auth()->setUser($admin); // recorded as the approver and in the audit log
        }

        $passwordHash = Hash::make(User::DEFAULT_PASSWORD); // hashed once, shared by all member logins
        $prefix = Settings::get('member_no_prefix', 'M');
        $today = now()->toDateString();
        $stats = ['members' => 0, 'logins' => 0, 'parent' => 0, 'spouse' => 0, 'child' => 0,
            'in_credit' => 0, 'owing' => 0, 'zero' => 0, 'not_listed' => 0, 'credit_total' => 0.0, 'owed_total' => 0.0];
        $flagged = [];

        DB::transaction(function () use ($rows, $admin, $passwordHash, $prefix, $today, &$stats, &$flagged) {
            foreach ($rows as $row) {
                $no = (int) $row['membership_no'];
                $phone = SmsService::localPhone($row['mobile_number'] ?? null);

                $member = new Member();
                $member->forceFill([
                    'id' => $no,
                    'member_no' => $prefix.str_pad((string) $no, 4, '0', STR_PAD_LEFT),
                    'full_name' => self::name($row['full_name']),
                    'national_id' => null,
                    'phone' => $phone,
                    'email' => null,
                    'residential_address' => self::text($row['residential_address'] ?? null, 255),
                    'alternative_contact' => self::contact($row['alternative_contact'] ?? null),
                    'registration_date' => $today,
                    'status' => 'active',
                    'status_reason' => $phone ? null : Member::NO_PHONE_FLAG,
                    'source' => 'office',
                    'approved_by' => $admin?->id,
                    'approved_at' => now(),
                ])->save();
                $this->openingBalance($member, $row, $admin, $stats);
                $stats['members']++;

                if ($phone) {
                    $user = new User();
                    $user->forceFill([
                        'name' => $member->full_name,
                        'username' => $phone,
                        'phone' => $phone,
                        'email' => null,
                        'password' => $passwordHash,
                        'is_active' => true,
                        'must_change_password' => true,
                    ])->save();
                    $user->assignRole('Member');
                    $member->forceFill(['user_id' => $user->id])->save();
                    $stats['logins']++;
                } else {
                    $flagged[] = [$member->member_no, $member->full_name];
                }

                $people = [
                    'spouse' => $this->spouses($row['spouse'] ?? null, $member),
                    'child' => $this->children($row['children'] ?? [], $member),
                    'parent' => $this->parents($row['parents_in_laws'] ?? null, $member),
                ];
                foreach ($people as $category => $names) {
                    foreach ($names as $name) {
                        Beneficiary::create(['member_id' => $member->id, 'name' => $name, 'category' => $category, 'created_by' => $admin?->id]);
                        $stats[$category]++;
                    }
                }
            }

            AuditLogger::log('members.imported', null, null, $stats + ['no_phone' => count($flagged)],
                'Loaded '.$stats['members'].' members from the Lanet Welfare member forms (test data cleared).');
        });

        auth()->forgetUser();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->report($stats, $flagged);
    }

    /**
     * Wallet with the member's balance from the balances list. The ledger entry keeps
     * the source details so the opening figure can always be traced back.
     */
    private function openingBalance(Member $member, array $row, ?User $admin, array &$stats): void
    {
        $raw = $row['actual_balance_kes'] ?? null;
        $amount = is_numeric($raw) ? round((float) $raw, 2) : 0.0;
        $wallet = Wallet::create(['member_id' => $member->id, 'balance' => $amount]);

        if (! is_numeric($raw)) {
            $stats['not_listed']++;

            return;
        }
        if ($amount == 0.0) {
            $stats['zero']++;

            return;
        }

        $details = [];
        if (! empty($row['name_on_balances_list'])) {
            $details[] = 'listed as "'.trim(preg_replace('/\s+/', ' ', $row['name_on_balances_list'])).'"';
        }
        if (! empty($row['form_no'])) {
            $details[] = 'registration form no. '.$row['form_no'];
        }
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'member_id' => $member->id,
            'reference' => 'OPB'.$member->member_no,
            'type' => 'opening_balance',
            'direction' => $amount > 0 ? 'credit' : 'debit',
            'amount' => abs($amount),
            'balance_before' => 0,
            'balance_after' => $amount,
            'description' => mb_substr('Opening balance from the Oct 2026 balances list'
                .($amount < 0 ? ' (amount owed)' : '').($details ? ' - '.implode('; ', $details) : ''), 0, 250),
            'recorded_by' => $admin?->id,
            'transaction_date' => now(),
        ]);

        if ($amount > 0) {
            $stats['in_credit']++;
            $stats['credit_total'] += $amount;
        } else {
            $stats['owing']++;
            $stats['owed_total'] += abs($amount);
        }
    }

    // ------------------------------------------------------------------ data

    private function loadRows(): array
    {
        $path = database_path(self::DATA_FILE);
        if (! is_file($path)) {
            throw new RuntimeException('Member list not found: '.$path);
        }
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $rows = $data['members'] ?? null;
        if (! is_array($rows) || ! $rows) {
            throw new RuntimeException('No "members" in '.$path);
        }

        // Check the whole file before touching the database.
        $numbers = [];
        $phones = [];
        foreach ($rows as $i => $row) {
            $no = $row['membership_no'] ?? null;
            if (! is_int($no) || $no < 1 || empty(trim((string) ($row['full_name'] ?? '')))) {
                throw new RuntimeException('Row '.($i + 1).' has no valid membership_no or full_name.');
            }
            if (isset($numbers[$no])) {
                throw new RuntimeException('Membership number '.$no.' appears twice.');
            }
            $numbers[$no] = true;
            if ($phone = SmsService::localPhone($row['mobile_number'] ?? null)) {
                if (isset($phones[$phone])) {
                    throw new RuntimeException('Phone '.$phone.' is used by two members ('.$phones[$phone].' and '.$row['full_name'].').');
                }
                $phones[$phone] = $row['full_name'];
            }
        }
        usort($rows, fn ($a, $b) => $a['membership_no'] <=> $b['membership_no']);

        return $rows;
    }

    /** Ask before deleting anything that looks like real financial records. */
    private function confirmWipe(): bool
    {
        $payments = Schema::hasTable('payments') ? DB::table('payments')->count() : 0;
        $cases = Schema::hasTable('welfare_cases') ? DB::table('welfare_cases')->count() : 0;
        $members = Schema::hasTable('members') ? DB::table('members')->count() : 0;
        if (! $this->command || ($payments === 0 && $cases === 0)) {
            return true;
        }

        return $this->command->confirm(
            "This deletes {$members} members, {$payments} payments and {$cases} welfare cases already in the system, then loads the Lanet member list. Continue?",
            false
        );
    }

    private function wipe(): void
    {
        $morph = (new User())->getMorphClass();
        $keep = User::withTrashed()->role('Administrator')->pluck('id');
        if ($keep->isEmpty()) {
            throw new RuntimeException('No Administrator account found - refusing to remove user accounts.');
        }

        // TRUNCATE also resets the id counters, but it commits at once, so inside a
        // transaction (the automated tests) rows are deleted instead.
        $inTransaction = DB::transactionLevel() > 0;
        Schema::disableForeignKeyConstraints();
        foreach (self::WIPE as $table) {
            if (Schema::hasTable($table)) {
                $inTransaction ? DB::table($table)->delete() : DB::table($table)->truncate();
            }
        }
        Schema::enableForeignKeyConstraints();

        // Every login except Administrators (staff test accounts and old member logins).
        $remove = User::withTrashed()->whereNotIn('id', $keep)->pluck('id');
        foreach ($remove->chunk(500) as $ids) {
            DB::table('model_has_roles')->where('model_type', $morph)->whereIn('model_id', $ids)->delete();
            DB::table('model_has_permissions')->where('model_type', $morph)->whereIn('model_id', $ids)->delete();
            DB::table('users')->whereIn('id', $ids)->delete();
        }
    }

    private function report(array $stats, array $flagged): void
    {
        if (! $this->command) {
            return;
        }
        $this->command->info("Loaded {$stats['members']} members ({$stats['logins']} with logins, password ".User::DEFAULT_PASSWORD.').');
        $this->command->info("Beneficiaries: {$stats['spouse']} spouses, {$stats['child']} children, {$stats['parent']} parents / parents-in-law.");
        $this->command->info(sprintf('Opening balances: %d in credit (%s), %d owing (%s), %d at zero, %d not on the balances list (start at 0). Net: %s.',
            $stats['in_credit'], money($stats['credit_total']), $stats['owing'], money($stats['owed_total']),
            $stats['zero'], $stats['not_listed'], money($stats['credit_total'] - $stats['owed_total'])));
        if ($flagged) {
            $this->command->warn(count($flagged).' member(s) have no mobile number (flagged, no login yet):');
            $this->command->table(['Member No', 'Name'], $flagged);
        }
        if ($this->skippedDeceased) {
            $this->command->line('Not added as beneficiaries because the form marks them deceased: '.implode('; ', $this->skippedDeceased).'.');
        }
    }

    // --------------------------------------------------------------- parsing

    private function spouses(?string $value, Member $member): array
    {
        // Several spouses are separated by ";". "Veronica / Njeri" is one person.
        return $this->people(explode(';', (string) $value), $member);
    }

    private function children(array $values, Member $member): array
    {
        return $this->people($values, $member);
    }

    /**
     * "Father: John; Mum: Mary", "Geoffrey Kihara / Jane Njambi", "Jadiel & Mary",
     * "In-laws: Benjamin Seroney, Jane Seroney" -> one parent per name.
     */
    private function parents(?string $value, Member $member): array
    {
        $names = [];
        foreach (explode(';', (string) $value) as $part) {
            $part = preg_replace('/^\s*(father|mother|mum|mom|dad|parents?)(\s*-?\s*in\s*-?\s*laws?)?\s*:\s*/i', '', $part);
            $part = preg_replace('/^\s*in\s*-?\s*laws?\s*:\s*/i', '', $part);
            foreach (preg_split('/\s*[\/&,]\s*/', $part) as $name) {
                $names[] = $name;
            }
        }

        return $this->people($names, $member);
    }

    /** Clean a list of names: drop blanks and placeholders, skip the deceased, remove duplicates. */
    private function people(array $values, Member $member): array
    {
        $out = [];
        foreach ($values as $value) {
            $raw = trim((string) $value);
            if (preg_match('/\(\s*deceased\s*\)/i', $raw)) {
                $this->skippedDeceased[] = self::name(preg_replace('/\(.*?\)/', '', $raw)).' ('.$member->member_no.')';
                continue;
            }
            $name = self::name($raw);
            if ($name !== null && ! in_array(mb_strtolower($name), array_map('mb_strtolower', $out), true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** "John mariga  kariuki (son)" -> "John Mariga Kariuki". Null for placeholders. */
    private static function name(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/', ' ', preg_replace('/\(.*?\)/', '', (string) $value)), " \t.,;:/&-");
        if (in_array(mb_strtolower($value), self::EMPTY_VALUES, true)) {
            return null;
        }
        $words = array_map(fn ($w) => $w === mb_strtolower($w) ? mb_strtoupper(mb_substr($w, 0, 1)).mb_substr($w, 1) : $w, explode(' ', $value));

        return mb_substr(implode(' ', $words), 0, 150);
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim(preg_replace('/\s+/', ' ', (string) $value));

        return in_array(mb_strtolower($value), self::EMPTY_VALUES, true) ? null : mb_substr($value, 0, $max);
    }

    /** Alternative contact: phone numbers in it are written as 07XXXXXXXX too. */
    private static function contact(?string $value): ?string
    {
        $value = self::text($value, 200);
        if ($value === null) {
            return null;
        }
        $value = preg_replace_callback('/\+?\d[\d ]{7,14}\d/', fn ($m) => SmsService::localPhone($m[0]) ?? $m[0], $value);

        return mb_substr($value, 0, 60);
    }
}
