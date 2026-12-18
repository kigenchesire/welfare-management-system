<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A few members joined without a mobile number. They are kept as members
 * (flagged, no login) until the Secretary adds one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE members MODIFY phone VARCHAR(30) NULL');
        } else {
            Schema::table('members', fn (Blueprint $t) => $t->string('phone', 30)->nullable()->change());
        }
    }

    public function down(): void
    {
        // Left nullable: members without a phone may exist by now.
    }
};
