<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointment', function (Blueprint $table) {
            // The name typed for this booking (send-request-clinic). Kept on the booking
            // so it never overwrites the name the patient registered with.
            if (! Schema::hasColumn('appointment', 'patient_name')) {
                $table->string('patient_name')->nullable()->after('patient_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('appointment', function (Blueprint $table) {
            if (Schema::hasColumn('appointment', 'patient_name')) {
                $table->dropColumn('patient_name');
            }
        });
    }
};
