<?php

use App\Services\SmsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 1. The phone number becomes the member's identifier: National ID is optional
 *    and member login usernames become the phone number (+2547XXXXXXXX).
 * 2. Resource documents (constitution, minutes, ...) visible to every user.
 * 3. "resources.manage" permission for Administrator and Chairperson.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- National ID optional ----
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE members MODIFY national_id VARCHAR(30) NULL');
        } else {
            Schema::table('members', fn (Blueprint $t) => $t->string('national_id', 30)->nullable()->change());
        }

        // ---- Member logins use the phone number ----
        $members = DB::table('members')->whereNotNull('user_id')->whereNull('deleted_at')->get(['user_id', 'phone']);
        foreach ($members as $m) {
            $username = SmsService::normalizePhone($m->phone);
            if (! $username) {
                continue;
            }
            $taken = DB::table('users')->where('username', $username)->where('id', '!=', $m->user_id)->exists();
            if (! $taken) {
                DB::table('users')->where('id', $m->user_id)->update(['username' => $username]);
            }
        }

        // ---- Resource documents ----
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->string('category', 30)->default('other')->index();
            $table->string('description', 255)->nullable();
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // ---- Permission ----
        if (Schema::hasTable('permissions')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $perm = Permission::findOrCreate('resources.manage', 'web');
            foreach (['Administrator', 'Chairperson'] as $roleName) {
                Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($perm);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
        Permission::where('name', 'resources.manage')->delete();
        // National ID stays nullable: members may already exist without one.
    }
};
