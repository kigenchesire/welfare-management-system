<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 1. Every message is counted in SMS of 160 characters (a 200-character message
 *    is 2 SMS) - this is what the annual limit and the SMS dashboard count.
 * 2. Failed messages can be resent: attempts are counted.
 * 3. "sms.resend" permission for Administrator and Secretary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_logs', function (Blueprint $table) {
            $table->unsignedSmallInteger('units')->default(1)->after('message');
            $table->unsignedSmallInteger('attempts')->default(1)->after('status');
        });

        // Existing messages: 160 characters per SMS.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('UPDATE sms_logs SET units = GREATEST(1, CEIL(CHAR_LENGTH(message) / 160))');
        } else {
            DB::table('sms_logs')->orderBy('id')->select(['id', 'message'])->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    DB::table('sms_logs')->where('id', $r->id)->update(['units' => max(1, (int) ceil(mb_strlen((string) $r->message) / 160))]);
                }
            });
        }

        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $perm = Permission::findOrCreate('sms.resend', 'web');
            foreach (['Administrator', 'Secretary'] as $roleName) {
                Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($perm);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::table('sms_logs', function (Blueprint $table) {
            $table->dropColumn(['units', 'attempts']);
        });
        Permission::where('name', 'sms.resend')->delete();
    }
};
