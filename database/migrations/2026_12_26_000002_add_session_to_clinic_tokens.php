<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic tokens are numbered per session: each clinic, doctor, date and session has its own tokens
 * and its own running token. A booking also keeps its session's number and hours (startTime and
 * endTime), so it still shows what was booked after the clinic changes its schedule.
 *
 * Bookings and running tokens from today on are moved to the day's session when the day has just
 * one. With two sessions there is no telling which one was meant, so those, and everything older,
 * keep an empty session.
 */
return new class extends Migration
{
    private const OLD_UNIQUE = 'clinic_token_queues_clinic_doctor_date_unique';
    private const NEW_UNIQUE = 'clinic_token_queues_session_unique';

    public function up(): void
    {
        Schema::table('appointment', function (Blueprint $table) {
            if (! Schema::hasColumn('appointment', 'session_id')) {
                $table->unsignedBigInteger('session_id')->nullable()->after('token_no');
            }

            if (! Schema::hasColumn('appointment', 'session_number')) {
                $table->unsignedTinyInteger('session_number')->nullable()->after('session_id');
            }
        });

        if (! Schema::hasColumn('clinic_token_queues', 'session_id')) {
            Schema::table('clinic_token_queues', function (Blueprint $table) {
                // 0 = a queue from before sessions. NULL would let the unique index repeat a queue.
                $table->unsignedBigInteger('session_id')->default(0)->after('doctor_id');
            });
        }

        $indexes = collect(Schema::getIndexes('clinic_token_queues'))->pluck('name');

        Schema::table('clinic_token_queues', function (Blueprint $table) use ($indexes) {
            if (! $indexes->contains(self::NEW_UNIQUE)) {
                $table->unique(['clinic_id', 'doctor_id', 'queue_date', 'session_id'], self::NEW_UNIQUE);
            }

            if ($indexes->contains(self::OLD_UNIQUE)) {
                $table->dropUnique(self::OLD_UNIQUE);
            }
        });

        $this->moveCurrentTokensToTheirSession();
    }

    public function down(): void
    {
        if (Schema::hasColumn('clinic_token_queues', 'session_id')) {
            // Back to one running token per clinic, doctor and day: keep the one used last.
            $keep = DB::table('clinic_token_queues')->orderBy('updated_at')->orderBy('id')->get()
                ->keyBy(fn ($queue) => $queue->clinic_id . '|' . $queue->doctor_id . '|' . $queue->queue_date)
                ->pluck('id');
            DB::table('clinic_token_queues')->whereNotIn('id', $keep)->delete();

            Schema::table('clinic_token_queues', function (Blueprint $table) {
                $table->unique(['clinic_id', 'doctor_id', 'queue_date'], self::OLD_UNIQUE);
                $table->dropUnique(self::NEW_UNIQUE);
                $table->dropColumn('session_id');
            });
        }

        Schema::table('appointment', function (Blueprint $table) {
            foreach (['session_number', 'session_id'] as $column) {
                if (Schema::hasColumn('appointment', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function moveCurrentTokensToTheirSession(): void
    {
        $today = Carbon::now()->toDateString();

        // "clinic|weekday" => the session's id, for weekdays with exactly one session.
        $onlySession = DB::table('clinic_sessions')->whereNull('deleted_at')->get()
            ->groupBy(fn ($session) => $session->clinic_id . '|' . $session->day)
            ->filter(fn ($sessions) => $sessions->count() === 1)
            ->map(fn ($sessions) => $sessions->first()->id);

        $sessionFor = fn ($clinicId, $date) => $onlySession->get(
            $clinicId . '|' . strtolower(Carbon::parse($date)->englishDayOfWeek)
        );

        $bookedDays = DB::table('appointment')
            ->where('is_clinic_booking', 1)
            ->whereNotNull('clinic_id')
            ->whereNull('session_id')
            ->where('varAppointment', '>=', $today)
            ->distinct()
            ->get(['clinic_id', 'varAppointment']);

        foreach ($bookedDays as $day) {
            if ($sessionId = $sessionFor($day->clinic_id, $day->varAppointment)) {
                DB::table('appointment')
                    ->where('is_clinic_booking', 1)
                    ->whereNull('session_id')
                    ->where('clinic_id', $day->clinic_id)
                    ->where('varAppointment', $day->varAppointment)
                    ->update(['session_id' => $sessionId, 'session_number' => 1]);
            }
        }

        foreach (DB::table('clinic_token_queues')->where('session_id', 0)->where('queue_date', '>=', $today)->get() as $queue) {
            if ($sessionId = $sessionFor($queue->clinic_id, $queue->queue_date)) {
                DB::table('clinic_token_queues')->where('id', $queue->id)->update(['session_id' => $sessionId]);
            }
        }
    }
};
