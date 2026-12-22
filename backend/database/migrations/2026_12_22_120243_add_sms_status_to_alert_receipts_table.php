<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_receipts', fn (Blueprint $table) => $table->string('sms_status', 16)->nullable());
    }

    public function down(): void
    {
        Schema::table('alert_receipts', fn (Blueprint $table) => $table->dropColumn('sms_status'));
    }
};
