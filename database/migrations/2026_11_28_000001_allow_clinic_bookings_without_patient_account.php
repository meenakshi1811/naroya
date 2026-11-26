<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Clinic staff can book a token for a walk-in patient who has no Noraya account:
     * the booking keeps the name and mobile they typed, and patient_id stays empty.
     */
    public function up(): void
    {
        Schema::table('appointment', function (Blueprint $table) {
            if (! Schema::hasColumn('appointment', 'patient_mobile')) {
                $table->string('patient_mobile', 20)->nullable()->after('patient_name');
            }

            // The doctor or employee who booked the token (null when the patient booked it).
            if (! Schema::hasColumn('appointment', 'booked_by')) {
                $table->unsignedBigInteger('booked_by')->nullable()->after('is_clinic_booking');
            }
        });

        $this->setPatientIdNullable(true);
    }

    public function down(): void
    {
        // Bookings without a patient account must go before patient_id can be required again.
        DB::table('appointment')->whereNull('patient_id')->delete();
        $this->setPatientIdNullable(false);

        Schema::table('appointment', function (Blueprint $table) {
            foreach (['patient_mobile', 'booked_by'] as $column) {
                if (Schema::hasColumn('appointment', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /** Changes only NULL / NOT NULL, keeping whatever integer type the live column has. */
    private function setPatientIdNullable(bool $nullable): void
    {
        $column = DB::selectOne(
            'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['appointment', 'patient_id']
        );

        if (! $column || ($column->nullable === 'YES') === $nullable) {
            return;
        }

        DB::statement('ALTER TABLE appointment MODIFY patient_id ' . $column->type . ($nullable ? ' NULL' : ' NOT NULL'));
    }
};
