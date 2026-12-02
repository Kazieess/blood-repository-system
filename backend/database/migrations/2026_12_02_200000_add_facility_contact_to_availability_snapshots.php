<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('availability_snapshots', function (Blueprint $table) {
            $table->json('facility_contact')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('availability_snapshots', function (Blueprint $table) {
            $table->dropColumn('facility_contact');
        });
    }
};
