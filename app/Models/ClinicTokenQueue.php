<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The running token of one queue: a clinic, doctor, date and session (0 = from before clinics had sessions). */
class ClinicTokenQueue extends Model
{
    protected $table = 'clinic_token_queues';

    protected $fillable = [
        'clinic_id',
        'doctor_id',
        'queue_date',
        'session_id',
        'current_token',
        'updated_by',
    ];

    protected $casts = [
        'current_token' => 'integer',
        'session_id' => 'integer',
    ];

    protected static function booted(): void
    {
        // Any change drops the cached running token, once it is committed (before that, a reader
        // would put the old number straight back), so the next read shows the new token.
        $forget = function (self $queue) {
            $key = self::runningTokenCacheKey($queue->clinic_id, $queue->doctor_id, (string) $queue->queue_date, $queue->session_id);
            DB::afterCommit(fn () => Cache::forget($key));
        };

        static::saved($forget);
        static::deleted($forget);
    }

    /** Cache key for the running token of a doctor's session on a date (Y-m-d). */
    public static function runningTokenCacheKey(int|string $clinicId, int|string $doctorId, string $date, int|string $sessionId): string
    {
        return "clinic_running_token:{$clinicId}:{$doctorId}:{$date}:{$sessionId}";
    }
}
