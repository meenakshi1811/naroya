<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic hours per day of the week, e.g. {"monday":[{"start":"09:00","end":"18:00"}], "sunday":[]}
 * (no sessions = holiday). Existing clinics get their current daily sessions on every day.
 * The old clinics.timings column is left as it was.
 */
return new class extends Migration
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function up(): void
    {
        if (! Schema::hasColumn('clinics', 'weekly_timings')) {
            Schema::table('clinics', function (Blueprint $table) {
                $table->json('weekly_timings')->nullable()->after('timings');
            });
        }

        DB::table('clinics')->whereNull('weekly_timings')->whereNotNull('timings')->orderBy('id')
            ->each(function ($clinic) {
                $sessions = json_decode((string) $clinic->timings, true);
                if (is_array($sessions) && $sessions !== []) {
                    DB::table('clinics')->where('id', $clinic->id)->update([
                        'weekly_timings' => json_encode(array_fill_keys(self::DAYS, array_values($sessions))),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('clinics', 'weekly_timings')) {
            Schema::table('clinics', function (Blueprint $table) {
                $table->dropColumn('weekly_timings');
            });
        }
    }
};
