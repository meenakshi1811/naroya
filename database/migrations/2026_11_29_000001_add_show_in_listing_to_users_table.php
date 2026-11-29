<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A doctor's own switch for appearing in the patient app's doctor lists
        // (home, view all, search). 1 = shown, the default; 0 = hidden.
        if (! Schema::hasColumn('users', 'show_in_listing')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedTinyInteger('show_in_listing')->default(1)->after('chrApproval');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'show_in_listing')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('show_in_listing');
            });
        }
    }
};
