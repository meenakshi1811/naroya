<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per weekly session of a clinic (e.g. Wednesday 09:00 to 14:00), so each session has an
 * id that stays the same every week and that bookings and token queues can point at. Removed
 * sessions are soft-deleted: their id is never given to another session.
 *
 * The hours saved in clinics.weekly_timings (or the older clinics.timings) are copied in. Those
 * columns are left as they are but are no longer read.
 */
return new class extends Migration
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function up(): void
    {
        if (! Schema::hasTable('clinic_sessions')) {
            Schema::create('clinic_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('clinic_id');
                $table->string('day', 9); // monday to sunday
                $table->string('start_time', 5); // HH:mm, 24-hour
                $table->string('end_time', 5);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['clinic_id', 'day']);
            });
        }

        DB::table('clinics')->orderBy('id')->each(function ($clinic) {
            if (DB::table('clinic_sessions')->where('clinic_id', $clinic->id)->exists()) {
                return; // copied by an earlier run
            }

            $week = json_decode((string) $clinic->weekly_timings, true);
            if (! is_array($week)) {
                $daily = json_decode((string) $clinic->timings, true);
                $week = is_array($daily) ? array_fill_keys(self::DAYS, $daily) : [];
            }

            foreach (self::DAYS as $day) {
                $sessions = collect($week[$day] ?? [])
                    ->filter(fn ($session) => $this->isTime($session['start'] ?? null)
                        && $this->isTime($session['end'] ?? null)
                        && $session['start'] < $session['end'])
                    ->sortBy('start');

                foreach ($sessions as $session) {
                    DB::table('clinic_sessions')->insert([
                        'clinic_id' => $clinic->id,
                        'day' => $day,
                        'start_time' => $session['start'],
                        'end_time' => $session['end'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    /** Puts the current hours back in clinics.weekly_timings, where the older code reads them. */
    public function down(): void
    {
        if (! Schema::hasTable('clinic_sessions')) {
            return;
        }

        $sessions = DB::table('clinic_sessions')->whereNull('deleted_at')->orderBy('start_time')->get()->groupBy('clinic_id');

        foreach (DB::table('clinics')->pluck('id') as $clinicId) {
            $week = null;

            foreach ($sessions->get($clinicId, []) as $session) {
                $week ??= array_fill_keys(self::DAYS, []);
                $week[$session->day][] = ['start' => $session->start_time, 'end' => $session->end_time];
            }

            DB::table('clinics')->where('id', $clinicId)->update([
                'weekly_timings' => $week ? json_encode($week) : null,
            ]);
        }

        Schema::drop('clinic_sessions');
    }

    private function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{2}:\d{2}$/', $value) === 1;
    }
};
