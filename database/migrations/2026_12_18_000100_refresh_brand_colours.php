<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New look: navy blue, gold and pink. Colours still on the old green/gold
 * defaults are moved to the new palette; colours an admin chose are kept.
 */
return new class extends Migration
{
    private const CHANGES = [
        'primary_color' => ['#1f6f5c', '#23395d'],
        'secondary_color' => ['#c89b3c', '#b8923a'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        foreach (self::CHANGES as $key => [$old, $new]) {
            DB::table('settings')->where('key', $key)
                ->where(fn ($q) => $q->whereNull('value')->orWhere('value', '')->orWhereRaw('LOWER(value) = ?', [$old]))
                ->update(['value' => $new]);
        }
        if (! DB::table('settings')->where('key', 'accent_color')->exists()) {
            DB::table('settings')->insert(['key' => 'accent_color', 'group' => 'general', 'type' => 'color', 'value' => '#c4607d', 'created_at' => now(), 'updated_at' => now()]);
        }
        Settings::flush();
    }

    public function down(): void
    {
        foreach (self::CHANGES as $key => [$old, $new]) {
            DB::table('settings')->where('key', $key)->where('value', $new)->update(['value' => $old]);
        }
        DB::table('settings')->where('key', 'accent_color')->delete();
        Settings::flush();
    }
};
